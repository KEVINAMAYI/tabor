<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseFeePlan;
use App\Models\Enrollment;
use App\Models\EnrollmentProgression;
use App\Models\FeeCategory;
use App\Models\FeeDefinition;
use App\Models\Intake;
use App\Models\Student;
use App\Models\StudentFeeItem;
use App\Models\Trimester;
use App\Models\User;
use App\Services\AcademicCalendarService;
use App\Services\EnrollmentProgressionService;
use Illuminate\Support\Facades\Artisan;

function makeRolloverEnrollment(string $suffix, string $status = 'active'): array
{
    $periodDates = ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'];
    $year = \App\Models\FinancialYear::create($periodDates + ['name' => 'Test year']);
    \App\Models\AccountingPeriod::create($periodDates + ['financial_year_id' => $year->id,
        'name' => 'Test period', 'period_number' => 1, 'status' => 'open']);
    $intake = Intake::create(['name' => "Intake {$suffix}", 'starts_at' => '2026-01-01']);

    $course = Course::create([
        'title' => "Test Course {$suffix}",
        'code' => "TC-{$suffix}",
        'number_of_trimesters' => '2',
        'allows_continuous_intake' => false,
    ]);

    $category = FeeCategory::create(['code' => "tuition-{$suffix}", 'name' => 'Tuition']);
    $feeDefinition = FeeDefinition::create([
        'fee_category_id' => $category->id,
        'name' => 'Tuition',
        'scope' => 'student',
        'default_amount' => 1000,
        'active' => true,
    ]);
    CourseFeePlan::create([
        'course_id' => $course->id,
        'fee_definition_id' => $feeDefinition->id,
        'charge_timing' => 'every_trimester',
        'amount' => 1000,
        'mandatory' => true,
    ]);

    $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'active' => true]);
    $t1 = Trimester::create([
        'academic_year_id' => $year->id,
        'name' => 'Trimester 1',
        'trimester_number' => 1,
        'start_date' => '2026-01-01',
        'end_date' => '2026-04-30',
        'status' => 'closed',
    ]);

    $user = User::factory()->create();
    $student = Student::create([
        'first_name' => 'Test',
        'last_name' => 'Student',
        'email' => $user->email,
        'user_id' => $user->id,
    ]);

    $enrollment = Enrollment::create([
        'course_id' => $course->id,
        'intake_id' => $intake->id,
        'student_id' => $student->id,
        'status' => $status,
        'assigned_start_trimester_id' => $t1->id,
        'admission_date' => '2026-01-01',
    ]);

    $progression = app(EnrollmentProgressionService::class)->createFirstProgression($enrollment);
    app(\App\Services\FeeGenerationService::class)->generateChargesForProgression($progression);
    $progression->update(['status' => 'completed', 'completed_at' => '2026-04-30']);

    return compact('course', 'student', 'enrollment', 'progression', 't1');
}

test('ensureNextTrimesterWithinLeadTime creates the next trimester only within the lead window', function () {
    $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'active' => true]);
    $t1 = Trimester::create([
        'academic_year_id' => $year->id,
        'name' => 'Trimester 1',
        'trimester_number' => 1,
        'start_date' => '2026-01-01',
        'end_date' => '2026-04-30',
        'status' => 'active',
    ]);

    $service = app(AcademicCalendarService::class);

    // 30 days before end_date — outside the 14-day lead window.
    $tooEarly = $service->ensureNextTrimesterWithinLeadTime($t1, 14, now()->parse('2026-04-01'));
    expect($tooEarly)->toBeNull()
        ->and(Trimester::count())->toBe(1);

    // 10 days before end_date — within the window.
    $created = $service->ensureNextTrimesterWithinLeadTime($t1, 14, now()->parse('2026-04-20'));
    expect($created)->not->toBeNull()
        ->and($created->trimester_number)->toBe(2)
        ->and($created->status)->toBe('upcoming');
});

test('the next trimester derives its dates from the reference trimester duration, not hardcoded quarters', function () {
    $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'active' => true]);

    // A deliberately non-quarter-aligned custom trimester: 2 months long.
    $t1 = Trimester::create([
        'academic_year_id' => $year->id,
        'name' => 'Trimester 1',
        'trimester_number' => 1,
        'start_date' => '2026-02-10',
        'end_date' => '2026-04-10',
        'status' => 'active',
    ]);

    $created = app(AcademicCalendarService::class)
        ->ensureNextTrimesterWithinLeadTime($t1, 14, now()->parse('2026-04-05'));

    expect($created->start_date->toDateString())->toBe('2026-04-11')
        ->and($created->end_date->toDateString())->toBe('2026-06-09'); // same 59-day duration as T1 (Feb 10 - Apr 10)
});

test('a course_completed enrollment is never rolled into a new progression, even with trimester capacity remaining', function () {
    ['t1' => $t1, 'enrollment' => $enrollment] = makeRolloverEnrollment('cc', status: 'course_completed');

    Trimester::create([
        'academic_year_id' => $t1->academic_year_id,
        'name' => 'Trimester 2',
        'trimester_number' => 2,
        'start_date' => '2026-05-01',
        'end_date' => '2026-08-31',
        'status' => 'active',
    ]);

    Artisan::call('finance:process-trimester-transitions', ['--date' => '2026-05-10']);

    expect(EnrollmentProgression::where('enrollment_id', $enrollment->id)->count())->toBe(1);
});

test('an active enrollment correctly rolls into the next trimester with new charges', function () {
    ['t1' => $t1, 'enrollment' => $enrollment, 'student' => $student] = makeRolloverEnrollment('active', status: 'active');

    Trimester::create([
        'academic_year_id' => $t1->academic_year_id,
        'name' => 'Trimester 2',
        'trimester_number' => 2,
        'start_date' => '2026-05-01',
        'end_date' => '2026-08-31',
        'status' => 'active',
    ]);

    Artisan::call('finance:process-trimester-transitions', ['--date' => '2026-05-10']);

    $progressions = EnrollmentProgression::where('enrollment_id', $enrollment->id)->orderBy('trimester_sequence')->get();

    expect($progressions)->toHaveCount(2)
        ->and($progressions->last()->trimester_sequence)->toBe(2)
        ->and($progressions->last()->status)->toBe('active');

    expect(StudentFeeItem::where('student_id', $student->id)->count())->toBe(2);
});

test('an unpaid balance from a prior trimester is still counted after rolling into the next one', function () {
    ['t1' => $t1, 'enrollment' => $enrollment, 'student' => $student] = makeRolloverEnrollment('carry', status: 'active');

    // T1's charge (1000) is left unpaid on purpose.
    $t1Balance = StudentFeeItem::where('student_id', $student->id)->sum('balance');
    expect((float) $t1Balance)->toBe(1000.0);

    Trimester::create([
        'academic_year_id' => $t1->academic_year_id,
        'name' => 'Trimester 2',
        'trimester_number' => 2,
        'start_date' => '2026-05-01',
        'end_date' => '2026-08-31',
        'status' => 'active',
    ]);

    Artisan::call('finance:process-trimester-transitions', ['--date' => '2026-05-10']);

    // T1's unpaid 1000 + T2's new 1000 charge = 2000 total outstanding.
    // Nothing archives or zeroes out the old trimester's StudentFeeItem —
    // it simply persists alongside the new one.
    $totalBalance = StudentFeeItem::where('student_id', $student->id)->sum('balance');
    expect((float) $totalBalance)->toBe(2000.0);
});

test('a continuous-intake (German) progression is not completed early just because its linked trimester closed, but is completed once its own duration elapses', function () {
    // Reproduces a real production bug (Clinton Ayaye Omwario, Sep 2026):
    // a German course progression started 2026-08-24, attached to a
    // trimester ending 2026-08-31 (unrelated — just whichever trimester
    // happened to be "active" at enrollment time). The old code marked it
    // "completed" the moment the trimester's own end_date passed (a few
    // days later), even though the course's real 2-month duration
    // (allows_continuous_intake) meant it should still be running until
    // 2026-10-23.
    $intake = Intake::create(['name' => 'Intake german-rollover', 'starts_at' => '2026-01-01']);
    $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'active' => true]);

    $trimester = Trimester::create([
        'academic_year_id' => $year->id,
        'name' => 'Trimester Aug', 'trimester_number' => 1,
        'start_date' => '2026-05-01', 'end_date' => '2026-08-31', 'status' => 'closed',
    ]);

    $course = Course::create([
        'title' => 'German Language', 'code' => 'GLB1',
        'number_of_trimesters' => '1', 'allows_continuous_intake' => true,
    ]);

    $user = User::factory()->create();
    $student = Student::create(['first_name' => 'German', 'last_name' => 'Rollover', 'email' => $user->email, 'user_id' => $user->id]);

    $enrollment = Enrollment::create([
        'course_id' => $course->id, 'intake_id' => $intake->id, 'student_id' => $student->id,
        'status' => 'active', 'assigned_start_trimester_id' => $trimester->id, 'admission_date' => '2026-08-24',
    ]);

    $progression = EnrollmentProgression::create([
        'student_id' => $student->id, 'enrollment_id' => $enrollment->id, 'trimester_id' => $trimester->id,
        'trimester_sequence' => 1, 'status' => 'active', 'started_at' => '2026-08-24',
    ]);

    expect($progression->computedEndDate()->toDateString())->toBe('2026-10-23');

    // A week after the trimester closed, but the German course's own
    // 2-month window (ending 2026-10-23) hasn't elapsed yet.
    Artisan::call('finance:process-trimester-transitions', ['--date' => '2026-09-05']);
    expect($progression->fresh()->status)->toBe('active');

    // Now the German course's own duration has genuinely elapsed.
    Artisan::call('finance:process-trimester-transitions', ['--date' => '2026-10-24']);
    expect($progression->fresh()->status)->toBe('completed')
        ->and($progression->fresh()->completed_at->toDateString())->toBe('2026-10-23');
});

test('daily job catches up during a calendar gap and retries closed periods without duplicate fees or discounts', function () {
    ['t1' => $first, 'enrollment' => $enrollment, 'student' => $student] = makeRolloverEnrollment('gap');
    $next = Trimester::create(['academic_year_id' => $first->academic_year_id,
        'name' => 'Second', 'trimester_number' => 2, 'start_date' => '2026-05-15',
        'end_date' => '2026-08-31', 'status' => 'upcoming']);
    $p = $enrollment->progressions()->create(['student_id' => $student->id, 'trimester_id' => $next->id,
        'trimester_sequence' => 2, 'status' => 'upcoming', 'started_at' => $next->start_date]);
    $discount = FeeDefinition::create(['name' => 'Discount','slug' => 'discount','scope' => 'student',
        'active' => true,'applies_once' => false,'default_amount' => 0]);
    \App\Models\EnrollmentFeeRule::create(['enrollment_id' => $enrollment->id, 'fee_definition_id' => $discount->id,
        'first_term' => 2, 'value' => 100, 'kind' => 'discount','reason' => 'Test','created_by' => $student->user_id]);
    $run = fn ($dry = false) => $this->artisan('finance:process-trimester-transitions',
        ['--date' => '2026-05-02','--dry-run' => $dry])->assertSuccessful();
    $period = \App\Models\AccountingPeriod::firstOrFail();
    $period->update(['status' => 'closed']);
    $run();
    expect($p->feeItems()->count())->toBe(0);
    $period->update(['status' => 'open']);
    $run(true);
    expect($p->feeItems()->count())->toBe(0);
    $run();
    $run();
    expect($p->fresh()->status)->toBe('upcoming')->and($p->feeItems()->count())->toBe(2)
        ->and((float) $p->feeItems()->sum('amount'))->toEqual(900);
});

test('daily billing compares consecutive discount totals and respects a finance decision', function () {
    ['t1'=>$t1, 'student'=>$student, 'course'=>$course, 'enrollment'=>$e, 'progression'=>$p1] = makeRolloverEnrollment('match');
    $course->update(['number_of_trimesters'=>3]);
    $periods = [1=>$p1];
    foreach ([2=>['2026-05-01','2026-08-31','completed'],3=>['2026-09-01','2026-12-31','upcoming']] as $seq=>[$from,$to,$status]) {
        $t = Trimester::create(['academic_year_id'=>$t1->academic_year_id,'name'=>"T$seq",'trimester_number'=>$seq,
            'start_date'=>$from,'end_date'=>$to,'status'=>$seq===2?'closed':'upcoming']);
        $periods[$seq] = $e->progressions()->create(['student_id'=>$student->id,'trimester_id'=>$t->id,
            'trimester_sequence'=>$seq,'status'=>$status,'started_at'=>$from]);
    }
    $def = FeeDefinition::create(['name'=>'Discount','slug'=>'discount','scope'=>'student','active'=>true,'default_amount'=>0]);
    $credit = fn ($seq,$amount) => $periods[$seq]->feeItems()->create(['student_id'=>$student->id,
        'enrollment_id'=>$e->id,'trimester_id'=>$periods[$seq]->trimester_id,'fee_definition_id'=>$def->id,
        'description'=>'Discount','amount'=>-$amount,'balance'=>-$amount,'status'=>'paid','charge_date'=>$periods[$seq]->started_at]);
    $credit(1,100);
    $credit(1,50);
    $billing = app(\App\Services\Finance\ProgressionBilling::class);
    $p = $periods[3];
    expect($billing->needsDiscountDecision($p))->toBeFalse()
        ->and(collect($billing->run($p))->where('amount','<',0))->toHaveCount(0);
    $latest = $credit(2,150.01);
    $run = fn () => $this->artisan('finance:process-trimester-transitions',['--date'=>'2026-08-25'])->assertSuccessful();
    $run();
    expect($billing->needsDiscountDecision($p))->toBeTrue()->and($p->feeItems()->count())->toBe(0);
    $latest->update(['amount'=>-150,'balance'=>-150]);
    $run();
    $run();
    expect($p->feeItems()->count())->toBe(2)->and((float)$p->feeItems()->sum('amount'))->toEqual(850);
    $p->feeItems()->where('amount','<',0)->update(['amount'=>-125,'balance'=>-125]);
    $run();
    expect((float)$p->feeItems()->sum('amount'))->toEqual(875);
});
