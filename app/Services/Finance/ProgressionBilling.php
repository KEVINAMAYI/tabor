<?php

namespace App\Services\Finance;

use App\Models\EnrollmentFeeRule;
use App\Models\EnrollmentProgression;
use App\Models\FeeDefinition;
use App\Models\StudentFeeItem;
use App\Services\FeeGenerationService;
use Illuminate\Support\Facades\DB;

class ProgressionBilling
{
    /** Compare posted discount totals in cents, never the last two individual rows. */
    private function priorDiscounts(EnrollmentProgression $p): ?array
    {
        $term = (int) $p->trimester_sequence;
        // An explicit schedule, including an ended rule, owns its eligibility decisions.
        if ($term < 3 || EnrollmentFeeRule::where('enrollment_id', $p->enrollment_id)
            ->whereIn('kind', ['discount', 'percent'])->exists()) {
            return null;
        }
        $credits = StudentFeeItem::where('enrollment_id', $p->enrollment_id)
            ->where('student_id', $p->student_id)
            ->whereHas('feeDefinition', fn ($q) => $q->where('slug', 'discount')->where('active', true));
        if ((clone $credits)->where('enrollment_progression_id', $p->id)->exists()) {
            return null;
        }

        $totals = $credits->where('amount', '<', 0)->whereNotIn('status', ['cancelled', 'waived'])
            ->whereHas('progression', fn ($q) => $q->where('enrollment_id', $p->enrollment_id)
                ->whereIn('status', ['active', 'completed'])
                ->whereIn('trimester_sequence', [$term - 2, $term - 1]))
            ->with('progression')->get()
            ->groupBy('progression.trimester_sequence')
            ->map(fn ($rows) => $rows->sum(fn ($row) => (int) round(-100 * $row->amount)));

        return isset($totals[$term - 2], $totals[$term - 1])
            ? [$totals[$term - 2], $totals[$term - 1]] : null;
    }

    public function needsDiscountDecision(EnrollmentProgression $p): bool
    {
        $pair = $this->priorDiscounts($p);
        return $pair !== null && $pair[0] !== $pair[1];
    }

    /** Preview and posting use the same calculation. Posted rows always win. */
    public function run(EnrollmentProgression $progression, bool $post = false): array
    {
        return DB::transaction(function () use ($progression, $post) {
            $p = EnrollmentProgression::with('enrollment.course', 'trimester')
                ->when($post, fn ($q) => $q->lockForUpdate())->findOrFail($progression->id);
            if (!in_array($p->status, ['upcoming', 'active'], true)
                || !$p->enrollment?->course || $p->student_id != $p->enrollment->student_id
                || ($p->status === 'upcoming' && $p->enrollment->status !== 'active')) {
                return [];
            }

            $date = $p->started_at ?? $p->trimester?->start_date ?? throw new \DomainException('Missing billing date.');
            $items = $p->feeItems()->get();
            $orphans = StudentFeeItem::where('enrollment_id', $p->enrollment_id)
                ->where('trimester_id', $p->trimester_id)->whereNull('enrollment_progression_id')->get();
            $rules = EnrollmentFeeRule::with('definition')->where('enrollment_id', $p->enrollment_id)
                ->whereNull('ended_by')->get()->filter(fn ($r) => $r->applies($p->trimester_sequence) && $r->definition->active);
            $rows = [];
            foreach ($orphans as $item) {
                $rows[] = ['action' => 'Review unlinked #'.$item->id, 'description' => $item->description, 'amount' => $item->amount];
            }
            $existing = $items->concat($orphans);
            $add = function ($definition, $amount, $origin, $plan = null, $rule = null, $scheduled = null) use (&$rows, $p, $post, $date, $items) {
                $amount = round($amount, 2);
                $rows[] = ['action' => $origin, 'description' => $definition->name, 'amount' => $amount, 'definition' => $definition->id, 'plan' => $plan?->id, 'rule' => $rule?->id, 'schedule' => $scheduled?->id, 'date' => \Illuminate\Support\Carbon::parse($date)->toDateString()];
                $item = new StudentFeeItem([
                    'student_id' => $p->student_id, 'enrollment_id' => $p->enrollment_id,
                    'enrollment_progression_id' => $p->id, 'trimester_id' => $p->trimester_id,
                    'fee_definition_id' => $definition->id, 'course_fee_plan_id' => $plan?->id,
                    'schedule_rule_id' => $scheduled?->id, 'billing_source' => $origin,
                    'fee_rule_id' => $rule?->id, 'description' => $definition->name,
                    'amount' => $amount, 'amount_paid' => 0, 'balance' => $amount,
                    'charge_date' => $date, 'due_date' => $amount > 0 ? $date : null,
                    'status' => $amount > 0 ? 'pending' : 'paid',
                ]);
                if ($post) {
                    $item->save();
                }
                $items->push($item);
            };

            $plans = app(FeeGenerationService::class)->plansForProgression($p)
                ->sortByDesc(fn ($plan) => $plan->charge_timing === 'specific_trimester');
            $targets = $plans->unique('fee_definition_id')->pluck('feeDefinition', 'fee_definition_id');
            $previous = $p->enrollment->progressions()->where('trimester_sequence', $p->trimester_sequence - 1)
                ->whereIn('status', ['active', 'completed'])->first();
            $prior = $previous ? $previous->feeItems()->with('feeDefinition')->get() : collect();
            $priorExam = $prior->first(fn ($item) => $item->feeDefinition?->slug === 'exam-fee');
            if ($priorExam && $priorExam->feeDefinition->active) {
                $targets->put($priorExam->fee_definition_id, $priorExam->feeDefinition);
            }
            foreach ($rules->whereIn('kind', ['charge', 'override']) as $rule) {
                $targets->put($rule->fee_definition_id, $rule->definition);
            }
            $scheduled = app(TrimesterFees::class)->resolve($p);
            foreach ($scheduled as $schedule) {
                $targets->put($schedule->fee_definition_id, $schedule->definition);
            }
            // A missing course plan must not leave a continuing student without tuition.
            $tuition = $prior->first(fn ($item) => $item->feeDefinition?->slug === 'tuition_fee');
            if ($tuition && $tuition->feeDefinition->active) {
                $targets->put($tuition->fee_definition_id, $tuition->feeDefinition);
            }
            foreach ($targets as $id => $definition) {
                $plan = $plans->firstWhere('fee_definition_id', $id);
                $rule = $rules->whereIn('kind', ['charge', 'override'])->firstWhere('fee_definition_id', $id);
                if (!$definition || $existing->contains('fee_definition_id', $id)
                    || $existing->contains(fn ($item) => !$item->fee_definition_id && strcasecmp(trim($item->description), trim($definition->name)) === 0)
                    || ($plan && $existing->contains('course_fee_plan_id', $plan->id))
                    || ($rule && $items->contains('fee_rule_id', $rule->id))) {
                    continue;
                }
                $schedule = $scheduled->get($id);
                if ($schedule && !$rule) {
                    if ($schedule->decision === 'set') {
                        $add($definition, $schedule->amount, 'Schedule #'.$schedule->id, $plan, null, $schedule);
                    }
                    continue;
                }
                $amount = $plan?->amount;
                $origin = 'Course plan';
                if ($rule && ($rule->kind === 'override' || !$plan || $schedule)) {
                    $amount = $rule->value;
                    $origin = 'Rule #'.$rule->id;
                } elseif (!$plan && $definition->slug === 'tuition_fee') {
                    $amount = $p->enrollment->course->price ?? $tuition?->amount;
                    $origin = 'Standard tuition fallback';
                } elseif ($definition->slug === 'exam-fee' && $plan?->charge_timing !== 'specific_trimester') {
                    $exam = $prior->where('fee_definition_id', $id)->where('amount', '>=', 0);
                    if ($exam?->count() > 1) {
                        $rows[] = ['action' => 'Review multiple prior exams', 'description' => $definition->name, 'amount' => null];
                        $amount ??= $p->enrollment->course->exam_fee;
                    }
                    if ($exam?->count() === 1 && $exam->first()->status !== 'waived') {
                        $amount = $exam->first()->amount;
                        $origin = 'Previous exam';
                    }
                }
                if ($amount !== null) {
                    $add($definition, $amount, $origin, $plan, $origin === 'Course plan' ? null : $rule);
                }
            }

            if ($tuition && $scheduled->get($tuition->fee_definition_id)?->decision !== 'skip' && !$items->contains('fee_definition_id', $tuition->fee_definition_id)) {
                $rows[] = ['action' => 'Review missing tuition plan', 'description' => 'Tuition Fee', 'amount' => null];
            }

            $pair = $this->priorDiscounts($p);
            if ($pair && $pair[0] === $pair[1] && $items->contains(fn ($item) => $item->amount > 0)
                && !$orphans->contains(fn ($item) => $item->amount < 0)) {
                $discount = FeeDefinition::where('slug', 'discount')->where('active', true)->firstOrFail();
                $add($discount, -$pair[0] / 100, 'Matching discounts from previous two terms');
            }

            foreach ($rules->whereIn('kind', ['discount', 'percent']) as $rule) {
                $discount = FeeDefinition::where('slug', 'discount')->where('active', true)->firstOrFail();
                if ($existing->contains('fee_definition_id', $discount->id) || $items->contains('fee_rule_id', $rule->id)) {
                    continue;
                }
                $credit = $rule->kind === 'percent'
                    ? round($items->where('fee_definition_id', $rule->fee_definition_id)->where('amount', '>', 0)
                        ->where('status', '!=', 'waived')->sum('amount') * $rule->value / 100, 2)
                    : $rule->value;
                if ($credit > 0) {
                    $add($discount, -$credit, 'Rule #'.$rule->id, null, $rule);
                }
            }
            if ($post && collect($rows)->contains(fn ($row) => str_starts_with($row['action'], 'Review'))) {
                logger()->warning('Billing requires review', ['progression' => $p->id, 'actions' => array_column($rows, 'action')]);
            }
            return $rows;
        });
    }
}
