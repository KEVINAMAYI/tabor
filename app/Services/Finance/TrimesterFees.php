<?php

namespace App\Services\Finance;

use App\Models\{AccountingPeriod, Course, Enrollment, EnrollmentFeeRule, EnrollmentProgression, FeeDefinition, FeeItemAudit, JournalEntry, StudentFeeItem, Trimester, TrimesterFeeRule};
use App\Services\Accounting\JournalPostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrimesterFees
{
    public function prepare($date, bool $preview): array
    {
        $next = Trimester::whereDate('start_date','>',$date)->orderBy('start_date')->first();
        $prior = $next ? Trimester::whereDate('end_date','<',$next->start_date)->orderByDesc('end_date')->first() : null;
        if (!$prior || $date->lt($prior->end_date->copy()->subDays(config('fee-schedules.prepare_days',45)))) {
            return [];
        }
        $courses = Enrollment::where('status','active')->whereHas('progressions', fn ($q) =>
            $q->whereIn('trimester_id',[$prior->id,$next->id])->whereIn('status',['active','upcoming','completed']))
            ->distinct()->pluck('course_id');
        $alerts = [];
        foreach ($courses as $course) {
            if (!$preview) {
                $this->schedule($next->id,$course);
            }
            if ($date->gte($prior->end_date->copy()->subDays(config('fee-schedules.review_days',30)))) {
                $rules = $this->rules($next->id,$course);
                if ($rules->isEmpty() || $rules->contains('status','draft')) {
                    $alerts[] = "Check course #{$course} fee schedule for trimester #{$next->id}. Missing approvals use normal fees.";
                }
            }
        }
        return $alerts;
    }

    public function rules(int $term, int $course)
    {
        return TrimesterFeeRule::whereIn('schedule_id', DB::table('trimester_fee_schedules')
            ->where('trimester_id', $term)->where('course_id', $course)->select('id'))
            ->with(['definition','cohort'])->latest('id')->get();
    }

    public function resolve(EnrollmentProgression $p)
    {
        return $this->rules($p->trimester_id, $p->enrollment->course_id)->where('status', 'approved')
            ->filter(fn ($r) => $r->definition->active && $r->matches($p->enrollment->assigned_start_trimester_id, $p->trimester_sequence))
            ->sortByDesc(fn ($r) => $r->priority())->unique('fee_definition_id')
            ->reject(fn ($r) => $r->decision === 'default')->keyBy('fee_definition_id');
    }

    public function schedule(int $term, int $course): int
    {
        $key = ['trimester_id'=>$term, 'course_id'=>$course];
        $table = DB::table('trimester_fee_schedules');
        $id = (clone $table)->where($key)->value('id');
        if (!$id) {
            $table->insertOrIgnore($key + ['name'=>'Trimester fees', 'created_at'=>now(), 'updated_at'=>now()]);
            $id = (clone $table)->where($key)->value('id');
        }
        return (int) $id;
    }

    public function approve(int $id): void
    {
        DB::transaction(function () use ($id) {
            $schedule = TrimesterFeeRule::findOrFail($id)->schedule_id;
            DB::table('trimester_fee_schedules')->where('id',$schedule)->lockForUpdate()->first();
            $rule = TrimesterFeeRule::where('status','draft')->lockForUpdate()->findOrFail($id);
            if ($rule->decision === 'set' && $rule->amount === null) {
                throw ValidationException::withMessages(['schedule'=>'Enter a confirmed amount before approval.']);
            }
            TrimesterFeeRule::where($rule->only(['schedule_id','fee_definition_id','cohort_id','sequence']))
                ->where('status','approved')->update(['status'=>'superseded']);
            $rule->update(['status'=>'approved','approved_at'=>now(),'approved_by'=>auth()->id()]);
        });
    }

    /** Includes eligible students before a progression record exists. */
    public function roster(int $term, int $course)
    {
        $date = Trimester::findOrFail($term)->start_date;
        $prev = Trimester::whereDate('end_date','<',$date)->orderByDesc('end_date')->value('id');
        return Enrollment::where('course_id',$course)->where('status','active')
            ->with(['student','course','progressions','assignedStartTrimester'])->get()
            ->map(function ($e) use ($term,$prev) {
                $p = $e->progressions->firstWhere('trimester_id',$term);
                $last = $e->progressions->sortByDesc('trimester_sequence')->first();
                if ($p && !in_array($p->status,['active','upcoming','completed'])) {
                    return null;
                }
                if (!$p && $e->assigned_start_trimester_id != $term && (!$last || $last->trimester_id != $prev
                    || !in_array($last->status,['active','completed']) || $e->course->allows_continuous_intake
                    || $last->trimester_sequence >= $e->course->number_of_trimesters)) {
                    return null;
                }
                return ['enrollment'=>$e, 'p'=>$p, 'cohort'=>$e->assigned_start_trimester_id,
                    'label'=>$e->assignedStartTrimester?->start_date?->format('M Y') ?? 'Unassigned',
                    'seq'=>$p?->trimester_sequence ?? ($e->assigned_start_trimester_id == $term ? 1 : $last->trimester_sequence + 1)];
            })->filter()->values();
    }

    public function impact(TrimesterFeeRule $rule): array
    {
        $s = DB::table('trimester_fee_schedules')->find($rule->schedule_id);
        $rows = [];
        foreach ($this->roster($s->trimester_id,$s->course_id) as $row) {
            if (!$rule->matches($row['cohort'],$row['seq'])) {
                continue;
            }
            $e = $row['enrollment'];
            $p = $row['p'];
            $item = null;
            $target = $rule->decision === 'skip' ? 0 : $rule->amount;
            $state = 'Await progression';
            if ($p) {
                $items = StudentFeeItem::where('enrollment_id',$e->id)->where('fee_definition_id',$rule->fee_definition_id)
                    ->where(fn ($q) => $q->where('enrollment_progression_id',$p->id)
                        ->orWhere(fn ($q) => $q->whereNull('enrollment_progression_id')->where('trimester_id',$s->trimester_id)))->get();
                $item = $items->first();
                $individual = EnrollmentFeeRule::where('enrollment_id',$e->id)->where('fee_definition_id',$rule->fee_definition_id)
                    ->whereIn('kind',['override','charge'])->get()->contains(fn ($r) => $r->applies($row['seq']));
                $state = match (true) {
                    $individual => 'Individual rule',
                    $rule->decision === 'default' => 'Use defaults',
                    $rule->status === 'approved' && $this->resolve($p)->get($rule->fee_definition_id)?->id !== $rule->id => 'Other rule',
                    $items->count() > 1 => 'Review multiple items',
                    !$item => $rule->decision === 'skip' ? 'Excluded' : 'Missing',
                    !$item->enrollment_progression_id => 'Review unlinked',
                    (float)$item->amount === (float)$target => 'Correct',
                    $item->fee_rule_id || (!$item->course_fee_plan_id && !$item->schedule_rule_id)
                        || $item->audits()->where('action','!=','schedule_revision')->exists() => 'Protected / manual',
                    !in_array($item->status,['pending','overdue']) || (float)$item->amount_paid !== 0.0
                        || $item->allocations()->exists() || $item->balance != $item->amount => 'Payment review',
                    !AccountingPeriod::containingDate($item->charge_date)->where('status','open')->exists() => 'Closed period',
                    default => 'Review revision',
                };
            }
            $rows[] = ['cohort'=>$row['cohort'],'intake'=>$row['label'],'enrollment'=>$e->id,'student'=>$e->student?->admission_number,'item'=>$item?->id,
                'old'=>$item?->amount,'target'=>$target,'state'=>$state,'progression'=>$p?->id];
        }
        return $rows;
    }

    public function batches(TrimesterFeeRule $rule, array $impact): array
    {
        if ($rule->status !== 'approved' || $rule->definition->slug !== 'exam-fee') {
            return [];
        }
        $batches = [];
        foreach (collect($impact)->where('state','Review revision')->filter(fn ($r) => $r['cohort'])
            ->groupBy('cohort') as $cohort => $rows) {
            $rows = $rows->sortBy('item')->values();
            $batches[$cohort] = [
                'label'=>$rows->first()['intake'], 'count'=>$rows->count(),
                'before'=>$rows->sum('old'), 'after'=>$rows->sum('target'),
                'increases'=>$rows->sum(fn ($r) => max(0, $r['target'] - $r['old'])),
                'decreases'=>$rows->sum(fn ($r) => max(0, $r['old'] - $r['target'])),
                'snapshot'=>hash('sha256',json_encode([$rule->id,$cohort,$rows],JSON_THROW_ON_ERROR)),
                'items'=>$rows->pluck('item')->all(),
            ];
        }
        return $batches;
    }

    public function reviseCohort(int $ruleId, int $cohort, string $snapshot): int
    {
        return DB::transaction(function () use ($ruleId,$cohort,$snapshot) {
            $rule = TrimesterFeeRule::where('status','approved')->lockForUpdate()->findOrFail($ruleId);
            $s = DB::table('trimester_fee_schedules')->find($rule->schedule_id);
            $enrollments = Enrollment::where('course_id',$s->course_id)->where('assigned_start_trimester_id',$cohort)
                ->where('status','active')->orderBy('id')->lockForUpdate()->pluck('id');
            $ids = EnrollmentProgression::whereIn('enrollment_id',$enrollments)->where('trimester_id',$s->trimester_id)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $locked = StudentFeeItem::whereIn('enrollment_progression_id',$ids)->where('fee_definition_id',$rule->fee_definition_id)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $impact = $this->impact($rule);
            $batch = $this->batches($rule,$impact)[$cohort] ?? null;
            if (!$batch || !hash_equals($batch['snapshot'],$snapshot)) {
                throw ValidationException::withMessages(['schedule'=>'The cohort changed. Refresh and review the revised totals. No corrections were posted.']);
            }
            $rows = collect($impact)->keyBy('item');
            foreach ($batch['items'] as $id) {
                $row = $rows[$id];
                $this->applyRevision($rule,$locked[$id],$row,hash('sha256',json_encode($row)));
            }
            return count($batch['items']);
        },3);
    }

    /** Corrections require a fresh per-item confirmation. Never reallocate payments. */
    public function revise(int $ruleId, int $itemId, string $snapshot): void
    {
        DB::transaction(function () use ($ruleId,$itemId,$snapshot) {
            $rule = TrimesterFeeRule::where('status','approved')->lockForUpdate()->findOrFail($ruleId);
            $item = StudentFeeItem::lockForUpdate()->findOrFail($itemId);
            $row = collect($this->impact($rule))->firstWhere('item',$itemId);
            $this->applyRevision($rule,$item,$row,$snapshot);
        });
    }

    private function applyRevision(TrimesterFeeRule $rule, StudentFeeItem $item, ?array $row, string $snapshot): void
    {
            $ruleId = $rule->id;
            $itemId = $item->id;
            if ($item->schedule_rule_id === $ruleId || !AccountingPeriod::containingDate($item->charge_date)->where('status','open')->sharedLock()->first()) {
                throw ValidationException::withMessages(['schedule'=>'Already applied or period closed.']);
            }
            if (!$row || $row['state'] !== 'Review revision' || hash('sha256',json_encode($row)) !== $snapshot
                || $item->amount_paid != 0 || $item->balance != $item->amount
                || $item->amount != $row['old'] || $item->enrollment_progression_id != $row['progression']
                || $item->allocations()->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['schedule'=>'The bill changed or needs manual review. Refresh the preview.']);
            }
            $original = JournalEntry::where('source_type',StudentFeeItem::class)->where('source_id',$itemId)
                ->where('status','posted')->with('lines.account')->lockForUpdate()->get();
            $credit = $original->first()?->lines->firstWhere('credit','>',0);
            $debit = $original->first()?->lines->firstWhere('debit','>',0);
            // Walk verified adjustments so a subsequent approved version can correct the same bill.
            $booked = (float) ($credit?->credit ?? 0);
            foreach (DB::table('fee_schedule_reconciliations')->where('student_fee_item_id',$itemId)->orderBy('id')->lockForUpdate()->get() as $prior) {
                $posted = JournalEntry::whereKey($prior->journal_entry_id)->where('status','posted')
                    ->where('source_type','fee_schedule_reconciliation')->where('source_id',$prior->id)->lockForUpdate()->first();
                $lines = $posted?->lines()->lockForUpdate()->get();
                $difference = round($prior->after_amount - $prior->before_amount,2);
                $receivable = $lines?->firstWhere('account_id',$debit?->account_id);
                $revenue = $lines?->firstWhere('account_id',$credit?->account_id);
                if ($booked != $prior->before_amount || !$receivable || !$revenue || $lines->count() !== 2
                    || round($receivable->debit - $receivable->credit,2) !== $difference
                    || round($revenue->credit - $revenue->debit,2) !== $difference) {
                    throw ValidationException::withMessages(['schedule'=>"Check prior journal for bill #{$itemId}. No changes saved."]);
                }
                $booked = (float) $prior->after_amount;
            }
            if ($original->count() !== 1 || !$credit || !$debit || $original->first()->lines->count() !== 2
                || $credit->credit != $debit->debit || $booked != $item->amount) {
                throw ValidationException::withMessages(['schedule'=>'Original journal does not match. Finance must reconcile this item manually.']);
            }
            $delta = round($row['target'] - $item->amount,2);
            $id = DB::table('fee_schedule_reconciliations')->insertGetId(['rule_id'=>$ruleId,
                'student_fee_item_id'=>$itemId,'user_id'=>auth()->id(),'before_amount'=>$item->amount,
                'after_amount'=>$row['target'],'created_at'=>now(),'updated_at'=>now()]);
            $journal = app(JournalPostingService::class)->post([
                'entry_date'=>$item->charge_date,'source_type'=>'fee_schedule_reconciliation','source_id'=>$id,
                'description'=>"Schedule #{$ruleId}, correction to fee #{$itemId}",'created_by'=>auth()->id(),
                'lines'=>[
                    ['account_code'=>$debit->account->account_code, 'debit'=>max(0,$delta),'credit'=>max(0,-$delta)],
                    ['account_code'=>$credit->account->account_code, 'credit'=>max(0,$delta),'debit'=>max(0,-$delta)],
                ],
            ]);
            DB::table('fee_schedule_reconciliations')->where('id',$id)->update(['journal_entry_id'=>$journal->id]);
            $data = ['amount'=>$row['target'],'balance'=>$row['target'],'schedule_rule_id'=>$ruleId,
                'billing_source'=>'Approved revision','status'=>$row['target'] > 0 ? 'pending' : 'paid'];
            FeeItemAudit::create(['student_fee_item_id'=>$itemId,'user_id'=>auth()->id(),'action'=>'schedule_revision',
                'old_values'=>$item->only(array_keys($data)),'new_values'=>$data,'reason'=>"Schedule rule #{$ruleId}"]);
            $item->update($data);
    }
}

