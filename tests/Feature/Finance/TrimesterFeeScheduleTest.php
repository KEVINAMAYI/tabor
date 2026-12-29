<?php

use App\Models\{AcademicYear,Course,CourseFeePlan,Enrollment,EnrollmentProgression,FeeDefinition,Intake,Student,Trimester,TrimesterFeeRule,User};
use App\Services\Finance\{ProgressionBilling,TrimesterFees};
use Livewire\Volt\Volt;

function feeScheduleCase(): array
{
    $year=AcademicYear::create(['name'=>'2027','start_date'=>'2027-01-01','end_date'=>'2027-12-31','active'=>true]);
    $t=Trimester::create(['academic_year_id'=>$year->id,'name'=>'T1','trimester_number'=>1,'start_date'=>'2027-01-01','end_date'=>'2027-04-30','status'=>'upcoming']);
    $c=Course::create(['title'=>'Schedule Course','code'=>'HSS5','number_of_trimesters'=>6,'allows_continuous_intake'=>false]);
    $user=User::factory()->create();
    $student=Student::create(['first_name'=>'Schedule','last_name'=>'Student','email'=>$user->email,'user_id'=>$user->id,'admission_number'=>'S123']);
    $e=Enrollment::create(['course_id'=>$c->id,'intake_id'=>Intake::create(['name'=>'January','starts_at'=>'2027-01-01'])->id,
        'student_id'=>$student->id,'status'=>'active','assigned_start_trimester_id'=>$t->id,'admission_date'=>'2027-01-01']);
    $p=$e->progressions()->create(['student_id'=>$student->id,'trimester_id'=>$t->id,'trimester_sequence'=>1,
        'status'=>'upcoming','started_at'=>'2027-01-01']);
    $fee=FeeDefinition::create(['slug'=>'exam-fee','name'=>'Exam Fee','active'=>true,'scope'=>'trimester','default_amount'=>5000,'applies_once'=>false]);
    CourseFeePlan::create(['course_id'=>$c->id,'fee_definition_id'=>$fee->id,'amount'=>5000,'charge_timing'=>'every_trimester']);
    $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('finance-manager'));
    return compact('t','c','p','fee','user');
}

test('schedule grid saves a calculated draft, previews it and protects posted charges on later approval',function(){
    extract(feeScheduleCase());
    $this->actingAs($user);
    $ui=Volt::test('admin.settings.trimester-fee-schedules')->assertSee('Jan 2027')
        ->set('cohort',$t->id)->set('parts',[['name'=>'Unit A','amount'=>'6000'],['name'=>'Unit B','amount'=>'4500']])
        ->set('note','Assessment')->call('saveDraft')->assertHasNoErrors()->assertSee('10,500.00');
    $rule=TrimesterFeeRule::sole();
    $billing=app(ProgressionBilling::class);
    expect($billing->run($p)[0]['amount'])->toEqual(5000);
    $ui->call('approve',hash('sha256',$rule->toJson()))->assertHasNoErrors();
    $billing->run($p,true);
    $billing->run($p,true);
    expect($p->feeItems()->sole()->schedule_rule_id)->toBe($rule->id)
        ->and((float)$p->feeItems()->sole()->amount)->toEqual(10500);
    $new=$rule->replicate();
    $new->fill(['status'=>'draft','amount'=>11000])->save();
    app(TrimesterFees::class)->approve($new->id);
    expect($rule->fresh()->status)->toBe('superseded')->and($billing->run($p,true))->toBe([])
        ->and((float)$p->feeItems()->sole()->amount)->toEqual(10500);
    $p->feeItems()->update(['amount_paid'=>100,'balance'=>10400,'status'=>'partial']);
    expect(app(TrimesterFees::class)->impact($new->fresh())[0]['state'])->toBe('Payment review');
});

test('matching cohort and progression outrank global fees and exclusion blocks a default',function(){
    extract(feeScheduleCase());
    $service=app(TrimesterFees::class);
    $base=['schedule_id'=>$service->schedule($t->id,$c->id),'fee_definition_id'=>$fee->id,'status'=>'approved'];
    TrimesterFeeRule::create($base+['decision'=>'set','amount'=>4500]);
    TrimesterFeeRule::create($base+['decision'=>'set','amount'=>5500,'sequence'=>1]);
    TrimesterFeeRule::create($base+['decision'=>'set','amount'=>6500,'cohort_id'=>$t->id]);
    $billing=app(ProgressionBilling::class);
    expect($billing->run($p)[0]['amount'])->toEqual(6500);
    TrimesterFeeRule::create($base+['decision'=>'skip','cohort_id'=>$t->id,'sequence'=>1]);
    expect($billing->run($p,true))->toBe([])->and($p->feeItems()->count())->toBe(0);
});


test('an approved correction to a verified unpaid exam posts only its balanced difference',function(){
    extract(feeScheduleCase());
    $this->actingAs($user);
    $this->seed(\Database\Seeders\ChartOfAccountsSeeder::class);
    app(\App\Services\Accounting\FinancialCalendar::class)->sync(\Carbon\Carbon::parse('2027-01-05'));
    app(ProgressionBilling::class)->run($p,true);
    $item=$p->feeItems()->sole();
    $service=app(TrimesterFees::class);
    $rule=TrimesterFeeRule::create(['schedule_id'=>$service->schedule($t->id,$c->id),'fee_definition_id'=>$fee->id,
        'status'=>'approved','decision'=>'set','amount'=>6500]);
    $row=$service->impact($rule)[0];
    expect($row['state'])->toBe('Review revision');
    $hash=hash('sha256',json_encode($row));
    $service->revise($rule->id,$item->id,$hash);
    expect((float)$item->fresh()->amount)->toEqual(6500)->and($item->audits()->count())->toBe(1);
    $lines=\App\Models\JournalEntry::where('source_type','fee_schedule_reconciliation')->sole()->lines;
    expect((float)$lines->sum('debit'))->toEqual(1500)->and((float)$lines->sum('credit'))->toEqual(1500);
    expect(fn ()=>$service->revise($rule->id,$item->id,$hash))->toThrow(\Illuminate\Validation\ValidationException::class);
});

test('a copied schedule starts as a separate draft and accepts multiple cohorts', function(){
    extract(feeScheduleCase());
    $t2 = Trimester::create(['academic_year_id'=>$t->academic_year_id,'name'=>'T2','trimester_number'=>2,
        'start_date'=>'2027-05-01','end_date'=>'2027-08-31','status'=>'upcoming']);
    $this->actingAs($user);
    $ui=Volt::test('admin.settings.trimester-fee-schedules')->set('term',$t->id)->set('fee',$fee->id)
        ->set('cohort',$t->id)->set('amount','5000')->set('note','Test')->call('saveDraft')->assertHasNoErrors();
    $ui->set('copyTo',$t2->id)->call('copyForward',TrimesterFeeRule::sole()->id)->assertSet('term',$t2->id)
        ->set('additional',[$t2->id])->call('saveDraft')->assertHasNoErrors();
    expect(TrimesterFeeRule::where('status','draft')->count())->toBe(3);
});

test('bulk preview rejects stale totals and corrects only unpaid bills including repeated revisions on statements', function(){
    extract(feeScheduleCase());
    $this->actingAs($user);
    $this->seed(\Database\Seeders\ChartOfAccountsSeeder::class);
    app(\App\Services\Accounting\FinancialCalendar::class)->sync(\Carbon\Carbon::parse('2027-01-05'));
    $service=app(TrimesterFees::class);
    $billing=app(ProgressionBilling::class);
    $billing->run($p,true);
    $list=[$p];
    foreach ([2,3] as $n) {
        $newUser=User::factory()->create();
        $student=$p->student->replicate();
        $student->fill(['user_id'=>$newUser->id,'email'=>$newUser->email,'admission_number'=>"B$n"])->save();
        $enrollment=$p->enrollment->replicate();
        $enrollment->fill(['student_id'=>$student->id])->save();
        $other=$p->replicate();
        $other->fill(['student_id'=>$student->id,'enrollment_id'=>$enrollment->id])->save();
        $billing->run($other,true);
        $list[]=$other;
    }
    $rule=TrimesterFeeRule::create(['schedule_id'=>$service->schedule($t->id,$c->id),'fee_definition_id'=>$fee->id,
        'status'=>'approved','decision'=>'set','amount'=>6500,'cohort_id'=>$t->id]);
    $preview=fn ($r)=>$service->batches($r,$service->impact($r))[$t->id];
    $before=$preview($rule);
    expect($before['count'])->toBe(3);
    $paid=$list[2]->feeItems()->sole();
    $payment=\App\Models\Payment::create(['student_id'=>$paid->student_id,'enrollment_id'=>$paid->enrollment_id,
        'payment_date'=>'2027-01-05','method'=>'mpesa','amount'=>500,'status'=>'completed','reference'=>'SCHEDULE-PAY']);
    $allocation=$paid->allocations()->create(['payment_id'=>$payment->id,'amount_allocated'=>500]);
    $paid->update(['amount_paid'=>500,'balance'=>4500,'status'=>'partial']);
    $payments=$payment->fresh()->getAttributes();
    $allocations=$allocation->fresh()->getAttributes();
    expect(fn ()=>$service->reviseCohort($rule->id,$t->id,$before['snapshot']))->toThrow(\Illuminate\Validation\ValidationException::class);
    $batch=$preview($rule);
    expect($batch['count'])->toBe(2);
    $ui=Volt::test('admin.settings.trimester-fee-schedules')->set('term',$t->id)->call('inspect',$rule->id)
        ->assertSee('Approve cohort corrections')->call('approveCohort',$t->id,$batch['snapshot'])->assertHasNoErrors();
    $statement=fn ()=>app(\App\Services\Finance\StudentLedgerService::class)->buildProgressionStatement($p->student,$p->fresh());
    expect($statement()['closing_balance'])->toEqual(6500)
        ->and((float)$list[1]->feeItems()->sole()->amount)->toEqual(6500);
    $replacement=$rule->replicate();
    $replacement->fill(['status'=>'draft','amount'=>4000])->save();
    $service->approve($replacement->id);
    expect($statement()['closing_balance'])->toEqual(6500);
    $replacement->refresh();
    $service->reviseCohort($replacement->id,$t->id,$preview($replacement)['snapshot']);
    expect($statement()['closing_balance'])->toEqual(4000)
        ->and((float)$paid->fresh()->amount)->toEqual(5000)
        ->and($payment->fresh()->getAttributes())->toBe($payments)
        ->and($allocation->fresh()->getAttributes())->toBe($allocations);
    expect(fn ()=>$service->reviseCohort($replacement->id,$t->id,$batch['snapshot']))->toThrow(\Illuminate\Validation\ValidationException::class);
});

test('30 day reminder goes privately once per recipient and the date override never sends',function(){
    extract(feeScheduleCase());
    $this->actingAs($user);
    config(['mail.default'=>'array']);
    Trimester::create(['academic_year_id'=>$t->academic_year_id,'name'=>'T2','trimester_number'=>2,
        'start_date'=>'2027-05-01','end_date'=>'2027-08-31','status'=>'upcoming']);
    $mailer=app(\App\Services\Finance\FeeReviewReminder::class);
    $ui=Volt::test('admin.settings.trimester-fee-schedules')->set('recipients','bad-address')
        ->call('saveRecipients')->assertHasErrors(['emails.0']);
    $mailer->save('first@example.org, second@example.org; FIRST@example.org');
    $date=\Carbon\Carbon::parse('2027-03-31');
    $this->artisan('finance:process-trimester-transitions',['--date'=>'2027-03-31','--dry-run'=>true])->assertSuccessful();
    expect($mailer->deliver($date->copy()->subDay(),21))->toBe(0)->and($mailer->deliver($date,21))->toBe(2)
        ->and($mailer->deliver($date->copy()->addDay(),21))->toBe(0);
    $messages=\Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    foreach($messages as $message){
        expect($message->getOriginalMessage()->getTo())->toHaveCount(1);
    }
    $mailer->save('');
    expect($mailer->addresses())->toBe([]);
});

