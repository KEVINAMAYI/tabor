<?php

namespace App\Console\Commands;

use App\Models\EnrollmentProgression;
use App\Services\Finance\ProgressionBilling;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileUpcomingFees extends Command
{
    protected $signature = 'finance:reconcile-upcoming {trimester : Calendar trimester ID}
        {--enrollment= : Limit to one enrollment} {--apply= : Preview checksum to post the reviewed batch}';

    protected $description = 'Preview missing upcoming charges. Skip enrollments with unresolved items.';

    public function handle(ProgressionBilling $billing): int
    {
        return DB::transaction(function () use ($billing) {
            $apply = $this->option('apply');
            $progressions = EnrollmentProgression::where('status', 'upcoming')
                ->where('trimester_id', $this->argument('trimester'))
                ->whereHas('enrollment', fn ($q) => $q->where('status', 'active'))
                ->when($this->option('enrollment'), fn ($q, $id) => $q->where('enrollment_id', $id))
                ->orderBy('id')->lockForUpdate()->get();
            $batch = [];
            if ($progressions->isNotEmpty() && !\App\Models\AccountingPeriod::containingDate($progressions->first()->trimester->start_date->toDateString())->where('status', 'open')->exists()) {
                $this->warn('No open accounting period for this trimester. Open the period before applying the batch.');
                if ($apply) {
                    return self::FAILURE;
                }
            }
            $total = $skipped = 0;
            foreach ($progressions as $p) {
                $rows = $billing->run($p);
                $review = collect($rows)->contains(fn ($r) => str_starts_with($r['action'], 'Review'));
                if ($review) {
                    $skipped++;
                }
                $this->line("Enrollment {$p->enrollment_id} / T{$p->trimester_sequence}".($review ? ' — SKIPPED' : ''));
                foreach ($rows as $row) {
                    $this->line("  {$row['description']}  {$row['amount']}  {$row['action']}");
                }
                if (!$review && $rows) {
                    $batch[$p->id] = $rows;
                    $total += array_sum(array_column($rows, 'amount'));
                }
            }
            $this->info(count($batch)." to bill, {$skipped} for review. Net new items KES ".number_format($total, 2));
            if (!$batch) {
                return self::SUCCESS;
            }
            $checksum = hash('sha256', json_encode($batch, JSON_THROW_ON_ERROR));
            if (!$apply) {
                $this->comment("Preview only. After review, repeat with --apply={$checksum}");
                return self::SUCCESS;
            }
            if ($apply !== $checksum) {
                $this->error('Preview changed. Run a fresh preview.');
                return self::FAILURE;
            }
            foreach ($progressions as $p) {
                if (isset($batch[$p->id]) && $billing->run($p, true) !== $batch[$p->id]) {
                    throw new \RuntimeException('Billing changed. Rolling back batch.');
                }
            }
            $this->info('Reviewed batch posted.');
            return self::SUCCESS;
        });
    }
}

