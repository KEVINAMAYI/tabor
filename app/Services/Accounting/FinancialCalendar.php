<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriod;
use App\Models\FinancialYear;
use App\Models\Trimester;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class FinancialCalendar
{
    public function sync(\DateTimeInterface $asOf, int $leadDays = 21, bool $preview = false): array
    {
        $today = CarbonImmutable::instance($asOf)->startOfDay();
        $next = Trimester::whereDate('start_date', '>', $today)->orderBy('start_date')->orderBy('id')->first();
        $prior = $next ? Trimester::whereDate('end_date', '<', $next->start_date)
            ->orderByDesc('end_date')->first() : null;
        $advance = $prior && $today->gte($prior->end_date->copy()->subDays($leadDays))
            ? CarbonImmutable::instance($next->start_date) : null;

        return DB::transaction(function () use ($today, $advance, $preview) {
            $changes = [];
            $years = [$today->year];
            if ($today->month === 12) {
                $years[] = $today->year + 1;
            }
            if ($advance) {
                $years[] = $advance->year;
            }
            foreach (array_unique($years) as $number) {
                $start = $today->setDate($number, 1, 1);
                $end = $start->endOfYear();
                $matches = FinancialYear::whereDate('start_date', '<=', $end)
                    ->whereDate('end_date', '>=', $start)->lockForUpdate()->get();
                $year = $matches->first();
                if ($year && ($matches->count() !== 1 || !$year->start_date->isSameDay($start)
                    || !$year->end_date->isSameDay($end) || !$year->active)) {
                    $changes[] = "Skipped FY{$number}: inactive or custom financial calendar.";
                    continue;
                }
                if (!$year) {
                    $changes[] = "Create FY{$number}";
                    $year = new FinancialYear(['name' => "FY{$number}", 'start_date' => $start,
                        'end_date' => $end->startOfDay(), 'active' => true]);
                    if (!$preview) {
                        $year->save();
                    }
                }
                $periods = AccountingPeriod::where(function ($q) use ($start, $end) {
                    $q->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start);
                })->when($year->exists, fn ($q) => $q->orWhere('financial_year_id', $year->id))
                    ->lockForUpdate()->get();
                for ($month = 1; $month <= 12; $month++) {
                    $from = $start->addMonths($month - 1);
                    $to = $from->endOfMonth()->startOfDay();
                    $period = $periods->first(fn ($p) => $p->financial_year_id == $year->id && $p->period_number == $month);
                    if ($period && (!$period->schedule_managed || $period->status === 'locked' || $period->closed_by
                        || $period->closed_at || !$period->start_date->isSameDay($from) || !$period->end_date->isSameDay($to))) {
                        continue;
                    }
                    if (!$period && $periods->contains(fn ($p) => $p->start_date->lte($to) && $p->end_date->gte($from))) {
                        $changes[] = 'Skipped overlapping period '.$from->format('F Y');
                        continue;
                    }
                    $open = $today->isSameMonth($from) || ($advance && $advance->isSameMonth($from));
                    if ($period && (!$open || $period->isOpen())) {
                        continue;
                    }
                    $period ??= new AccountingPeriod(['financial_year_id' => $year->id, 'period_number' => $month,
                        'name' => $from->format('F Y'), 'start_date' => $from, 'end_date' => $to, 'schedule_managed' => true]);
                    $period->status = $open ? 'open' : 'closed';
                    $period->closed_at = $to->lt($today) ? now() : null;
                    $changes[] = ($period->exists ? 'Update ' : 'Create ').$period->name.' ('.$period->status.')';
                    if (!$preview) {
                        $period->save();
                    }
                }
            }

            // Also catch prior December and missed runs after downtime.
            $expired = AccountingPeriod::where('schedule_managed', true)->where('status', 'open')
                ->whereNull('closed_by')->whereDate('end_date', '<', $today)->lockForUpdate()->get();
            foreach ($expired as $period) {
                $changes[] = 'Close '.$period->name;
                if (!$preview) {
                    $period->update(['status' => 'closed', 'closed_at' => now()]);
                }
            }
            return $changes;
        }, 3);
    }
}

