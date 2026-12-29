<?php

namespace App\Console\Commands;

use App\Models\Enrollment;
use App\Models\EnrollmentProgression;
use App\Models\Trimester;
use App\Services\EnrollmentProgressionService;
use App\Services\FeeGenerationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessTrimesterTransitions extends Command
{
    protected $signature = 'finance:process-trimester-transitions
        {--date= : Process transitions as of this date YYYY-MM-DD}
        {--dry-run : Preview only}';

    protected $description = 'Close completed progressions, activate current trimester progressions, and reconcile active and upcoming charges daily';

    protected array $billableEnrollmentStatuses = [
        'active',
        'course_completed',
        'pending_graduation',
        'graduated',
    ];

    protected int $nextProgressionLeadDays = 21;

    public function handle(): int
    {
        $processDate = $this->option('date')
            ? now()->parse($this->option('date'))->startOfDay()
            : now()->startOfDay();

        if ($this->option('dry-run')) {
            $this->warn('DRY RUN: no records will be changed.');
        }

        try {
            $dry = (bool) $this->option('dry-run');
            $calendar = app(\App\Services\Accounting\FinancialCalendar::class);
            foreach ($calendar->sync($processDate, $this->nextProgressionLeadDays, $dry) as $change) {
                $this->line(($dry ? 'Preview: ' : '').$change);
                if (!$dry) {
                    Log::info('Financial calendar: '.$change);
                }
            }
            DB::transaction(function () use ($processDate) {
                $this->syncTrimesterStatuses($processDate);

                $this->completeEndedProgressions($processDate);

                $activeTrimester = $this->getActiveTrimester($processDate);
                if ($activeTrimester) {
                    $this->ensureActiveProgressionsForTrimester($activeTrimester, $processDate);
                    $this->prepareUpcomingProgressions($activeTrimester, $processDate);
                }
            });

            foreach (app(\App\Services\Finance\TrimesterFees::class)->prepare($processDate,$dry) as $alert) {
                $this->warn($alert);
                if (!$dry) {
                    Log::notice($alert);
                }
            }
            // A historical replay or dry run must never send real notifications.
            if (!$dry && !$this->option('date')) {
                try {
                    $sent = app(\App\Services\Finance\FeeReviewReminder::class)->deliver($processDate,$this->nextProgressionLeadDays);
                    if ($sent) {
                        $this->info("Fee reminders accepted by mail transport: {$sent}");
                    }
                } catch (\Throwable $error) {
                    Log::error('Fee review notification failed', ['exception'=>get_class($error)]);
                }
            }
            if ($this->reconcileBilling($processDate) > 0) {
                return self::FAILURE;
            }
            $this->info('Trimester transitions processed successfully.');

            return self::SUCCESS;
        } catch (\Throwable $th) {
            Log::error('Trimester transition processing failed', [
                'message' => $th->getMessage(),
                'trace' => $th->getTraceAsString(),
            ]);

            $this->error($th->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Runs outside the academic transaction, including days between trimesters.
     * A failed posting rolls back just that student's billing.
     */
    private function reconcileBilling($date): int
    {
        $dry = (bool) $this->option('dry-run');
        $checked = $held = $failed = $items = 0;
        $net = 0;
        $next = Trimester::whereDate('start_date', '>', $date)->orderBy('start_date')->orderBy('id')->first();
        $current = $this->getActiveTrimester($date);
        $ids = array_filter([$current?->id, $next?->id]);

        foreach (EnrollmentProgression::whereIn('trimester_id', $ids)
            ->whereIn('status', ['active', 'upcoming'])
            ->whereHas('enrollment', fn ($q) => $q->where('status', 'active'))
            ->lazyById(100) as $candidate) {
            try {
                $result = DB::transaction(function () use ($candidate, $date, $current, $next, $dry) {
                    $enrollment = Enrollment::whereKey($candidate->enrollment_id)->where('status', 'active')
                        ->when(!$dry, fn ($q) => $q->lockForUpdate())->first();
                    if (!$enrollment?->course) {
                        return null;
                    }
                    $p = $enrollment->progressions()->whereKey($candidate->id)
                        ->when(!$dry, fn ($q) => $q->lockForUpdate())->first();
                    if (!$p || $p->student_id != $enrollment->student_id) {
                        return null;
                    }
                    if ($p->status === 'upcoming' && $p->trimester_id == $next?->id) {
                        $prior = $enrollment->progressions()->where('trimester_sequence', $p->trimester_sequence - 1)
                            ->whereIn('status', ['completed','active'])->first();
                        if (!$prior?->trimester || $enrollment->course->allows_continuous_intake
                            || $p->trimester_sequence > $enrollment->course->number_of_trimesters
                            || $date->lt($prior->trimester->end_date->copy()->subDays($this->nextProgressionLeadDays))) {
                            return null;
                        }
                    } elseif ($p->status !== 'active' || $p->trimester_id != $current?->id) {
                        return null;
                    }

                    $billing = app(\App\Services\Finance\ProgressionBilling::class);
                    $rows = $billing->run($p);
                    $issues = collect($rows)->pluck('action')->filter(fn ($action) => str_starts_with($action, 'Review'))->values()->all();
                    $billable = array_values(array_filter($rows, fn ($row) => !str_starts_with($row['action'], 'Review')));
                    $chargeDate = ($p->started_at ?? $p->trimester->start_date)->toDateString();
                    if ($rows && !\App\Models\AccountingPeriod::containingDate($chargeDate)->where('status', 'open')
                        ->when(!$dry, fn ($q) => $q->sharedLock())->first()) {
                        $billable = [];
                        $issues[] = "No open accounting period for {$chargeDate}";
                    }
                    if ($billing->needsDiscountDecision($p)) {
                        $issues[] = 'Previous two discounts differ. Confirm the approved amount in Student Fee Items';
                    }
                    if (!$dry && $billable && $billing->run($p, true) !== $rows) {
                        throw new \RuntimeException('Charges changed during billing');
                    }
                    return ['issues'=>$issues, 'rows'=>$billable];
                }, 3);
                if (!$result) {
                    continue;
                }
                $checked++;
                if ($result['issues']) {
                    $held++;
                    $message = "Enrollment {$candidate->enrollment_id} review: ".implode(', ', $result['issues']);
                    $this->warn($message);
                    if (!$dry) {
                        Log::warning($message);
                    }
                }
                foreach ($result['rows'] as $row) {
                    $items++;
                    $net += $row['amount'];
                    $this->line("Enrollment {$candidate->enrollment_id} T{$candidate->trimester_sequence} | {$row['description']} | {$row['amount']} | {$row['action']}");
                }
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                $this->error("Billing failed for progression {$candidate->id}. See log. Will retry next run.");
            }
        }
        $summary = "Billing checked {$checked}, for review {$held}, failed {$failed}, ".($dry ? 'would post' : 'posted')
            ." {$items} items, net KES ".number_format($net, 2);
        $this->info($summary);
        if (!$dry) {
            Log::info($summary);
        }
        return $failed;
    }

    protected function syncTrimesterStatuses($processDate): void
    {
        if ($this->option('dry-run')) {
            $this->line('Would sync trimester statuses.');
            return;
        }

        Trimester::query()
            ->whereDate('end_date', '<', $processDate)
            ->where('status', '!=', 'closed')
            ->update(['status' => 'closed']);

        Trimester::query()
            ->whereDate('start_date', '<=', $processDate)
            ->whereDate('end_date', '>=', $processDate)
            ->update(['status' => 'active']);

        Trimester::query()
            ->whereDate('start_date', '>', $processDate)
            ->where('status', '!=', 'upcoming')
            ->update(['status' => 'upcoming']);
    }

    protected function getActiveTrimester($processDate): ?Trimester
    {
        return Trimester::query()
            ->whereDate('start_date', '<=', $processDate)
            ->whereDate('end_date', '>=', $processDate)
            ->orderByDesc('start_date')
            ->first();
    }

    protected function prepareUpcomingProgressions(Trimester $current, $processDate): void
    {
        if ($processDate->lt($current->end_date->copy()->subDays($this->nextProgressionLeadDays))) {
            return;
        }

        $next = Trimester::query()
            ->whereDate('start_date', '>', $current->end_date)
            ->orderBy('start_date')
            ->orderBy('id')
            ->first();

        if (!$next) {
            $this->warn("No next trimester is configured after {$current->end_date->toDateString()}.");
            return;
        }

        $count = 0;
        Enrollment::query()
            ->where('status', 'active')
            ->whereNotNull('assigned_start_trimester_id')
            ->whereHas('course', fn($query) => $query->where('allows_continuous_intake', false))
            ->whereHas('progressions', fn($query) => $query
                ->where('trimester_id', $current->id)->where('status', 'active'))
            ->with(['course', 'progressions' => fn($query) => $query->orderByDesc('trimester_sequence')])
            ->lockForUpdate()
            ->chunkById(100, function ($enrollments) use ($current, $next, &$count) {
                foreach ($enrollments as $enrollment) {
                    $latest = $enrollment->progressions->first();
                    if ($latest?->trimester_id !== $current->id || $latest->status !== 'active') {
                        continue;
                    }

                    $nextSequence = $latest->trimester_sequence + 1;
                    if ($nextSequence > (int) $enrollment->course->number_of_trimesters) {
                        continue;
                    }

                    if (!$this->option('dry-run')) {
                        $enrollment->progressions()->firstOrCreate(
                            ['trimester_sequence' => $nextSequence],
                            [
                                'student_id' => $enrollment->student_id,
                                'trimester_id' => $next->id,
                                'status' => 'upcoming',
                                'started_at' => $next->start_date,
                            ]
                        );
                    }
                    $count++;
                }
            });

        $action = $this->option('dry-run') ? 'Would prepare' : 'Prepared';
        $this->info("{$action} {$count} upcoming progression(s) for {$next->name} starting {$next->start_date->toDateString()}.");
    }

    protected function completeEndedProgressions($processDate): void
    {
        // Standard (trimester-calendar) courses: their real end date IS
        // their linked trimester's end_date.
        $standardCandidates = EnrollmentProgression::query()
            ->where('status', 'active')
            ->whereHas('enrollment.course', fn($q) => $q->where('allows_continuous_intake', false))
            ->whereHas('trimester', function ($q) use ($processDate) {
                $q->whereDate('end_date', '<', $processDate);
            })
            ->with('trimester')
            ->get();

        // Continuous-intake courses (German levels, Barista, ICT
        // Certificate, ...) don't follow their linked trimester's calendar
        // at all — their real end date is started_at + the course's own
        // duration (EnrollmentProgression::computedDateRange()). A German
        // progression attached to a trimester that already closed is often
        // still genuinely running for weeks afterward, so each one has to
        // be checked individually rather than via a single date comparison.
        $continuousCandidates = EnrollmentProgression::query()
            ->where('status', 'active')
            ->whereHas('enrollment.course', fn($q) => $q->where('allows_continuous_intake', true))
            ->with(['enrollment.course', 'trimester'])
            ->get()
            ->filter(fn(EnrollmentProgression $p) => $processDate->gt($p->computedEndDate()));

        if ($this->option('dry-run')) {
            $this->line("Would complete {$standardCandidates->count()} ended active standard progression(s).");
            $this->line("Would complete {$continuousCandidates->count()} ended active continuous-intake progression(s).");
            return;
        }

        // completed_at is always stamped with the progression's real end
        // date — never $processDate. StudentLedgerService/progressionDates()
        // prefers completed_at over the trimester's own end_date once it's
        // set, so if this cron is ever delayed (e.g. the schedule:run cron
        // missing for a stretch) that would otherwise backdate every
        // affected statement's shown period to "whenever the cron finally
        // ran" instead of when the trimester/course genuinely ended.
        foreach ($standardCandidates as $progression) {
            $progression->update([
                'status' => 'completed',
                'completed_at' => $progression->trimester?->end_date?->toDateString() ?? $processDate->toDateString(),
            ]);
        }

        foreach ($continuousCandidates as $progression) {
            $progression->update([
                'status' => 'completed',
                'completed_at' => $progression->computedEndDate()->toDateString(),
            ]);

            $this->completeEnrollmentIfContinuousIntakeFinished($progression);
        }
    }

    /**
     * A continuous-intake enrollment (German level, Barista, ICT
     * Certificate, ...) has no "next trimester" to roll into once its last
     * progression finishes — unlike a multi-trimester course, there's no
     * ambiguity about whether the enrollment itself is done. Left alone,
     * Enrollment.status stays 'active' forever (nothing else ever
     * transitions it), so the student view's sidebar badge disagrees with
     * the progression's own "Completed" status. Standard multi-trimester
     * courses are deliberately left untouched here — MarkCourseCompletedAction
     * staying a manual, admin-driven step for those is the existing,
     * intentional design.
     */
    protected function completeEnrollmentIfContinuousIntakeFinished(EnrollmentProgression $progression): void
    {
        $enrollment = $progression->enrollment;

        if (!$enrollment || $enrollment->status !== 'active') {
            return;
        }

        if ((int) $progression->trimester_sequence < (int) $enrollment->course->number_of_trimesters) {
            return;
        }

        app(\App\Services\EnrollmentStatusService::class)->markCourseCompleted($enrollment);
    }

    protected function ensureActiveProgressionsForTrimester(Trimester $activeTrimester, $processDate): void
    {
        Enrollment::query()
            ->with(['course', 'progressions.trimester'])
            ->whereIn('status', $this->billableEnrollmentStatuses)
            ->whereNotNull('assigned_start_trimester_id')
            ->whereHas('course')
            ->chunkById(100, function ($enrollments) use ($activeTrimester, $processDate) {
                foreach ($enrollments as $enrollment) {
                    $this->processEnrollment($enrollment, $activeTrimester, $processDate);
                }
            });
    }

    protected function processEnrollment(Enrollment $enrollment, Trimester $activeTrimester, $processDate): void
    {
        if (!$enrollment->course) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Skip if enrollment has not reached its assigned start trimester
        |--------------------------------------------------------------------------
        */

        $assignedStart = $enrollment->assignedStartTrimester;

        if (
            $assignedStart &&
            $assignedStart->start_date &&
            $processDate->lt($assignedStart->start_date)
        ) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | If active progression already exists for this trimester, only ensure fees
        |--------------------------------------------------------------------------
        */

        $existingForTrimester = EnrollmentProgression::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('trimester_id', $activeTrimester->id)
            ->first();

        if ($existingForTrimester) {
            if (!in_array($existingForTrimester->status, ['upcoming', 'active'], true)) {
                return;
            }

            if ($existingForTrimester->status === 'upcoming') {
                $prior = $enrollment->progressions->firstWhere('trimester_sequence', $existingForTrimester->trimester_sequence - 1);
                if ($enrollment->status !== 'active' || ($prior && $prior->status !== 'completed')) {
                    return;
                }

                if ($this->option('dry-run')) {
                    $this->line("Would activate T{$existingForTrimester->trimester_sequence} for enrollment {$enrollment->id}.");
                }
            }

            if (!$this->option('dry-run')) {
                $existingForTrimester->update([
                    'status' => 'active',
                    'started_at' => $existingForTrimester->started_at
                        ?? $activeTrimester->start_date,
                ]);
            }

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Decide whether next progression should be created now
        |--------------------------------------------------------------------------
        */

        $lastProgression = EnrollmentProgression::query()
            ->where('enrollment_id', $enrollment->id)
            ->orderByDesc('trimester_sequence')
            ->first();

        if (!$lastProgression) {
            $this->createFirstProgressionIfDue($enrollment, $activeTrimester);
            return;
        }

        if ($enrollment->course->allows_continuous_intake || $lastProgression->status !== 'completed') {
            return;
        }

        $nextSequence = (int) $lastProgression->trimester_sequence + 1;

        if ($nextSequence > (int) $enrollment->course->number_of_trimesters) {
            return;
        }

        // Never roll a student into a new trimester once they're
        // course_completed/pending_graduation/graduated — MarkCourseCompletedAction
        // doesn't verify all trimesters are actually finished before setting
        // that status, so number_of_trimesters alone isn't a reliable guard.
        if ($enrollment->status !== 'active') {
            return;
        }

        if ($this->option('dry-run')) {
            $this->line("Would create T{$nextSequence} progression for enrollment {$enrollment->id}.");
            return;
        }

        EnrollmentProgression::create([
            'student_id' => $enrollment->student_id,
            'enrollment_id' => $enrollment->id,
            'trimester_id' => $activeTrimester->id,
            'trimester_sequence' => $nextSequence,
            'status' => 'active',
            'started_at' => $activeTrimester->start_date,
        ]);
    }

    protected function createFirstProgressionIfDue(Enrollment $enrollment, Trimester $activeTrimester): void
    {
        if ((int) $enrollment->assigned_start_trimester_id !== (int) $activeTrimester->id) {
            return;
        }

        if ($this->option('dry-run')) {
            $this->line("Would create first progression for enrollment {$enrollment->id}.");
            return;
        }

        app(EnrollmentProgressionService::class)
            ->createFirstProgression($enrollment);

        app(FeeGenerationService::class)
            ->generateStudentOnceFees($enrollment);
    }
}
