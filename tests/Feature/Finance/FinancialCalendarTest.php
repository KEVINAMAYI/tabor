<?php

use App\Models\AccountingPeriod;
use App\Models\FinancialYear;
use App\Models\Trimester;
use App\Services\Accounting\FinancialCalendar;
use Carbon\CarbonImmutable;

test('daily transitions provision the calendar and open January for advance charges', function () {
    $year = \App\Models\AcademicYear::create(['name'=>'2026','start_date'=>'2026-01-01','end_date'=>'2026-12-31','active'=>true]);
    foreach ([[3,'2026-09-01','2026-12-18'],[1,'2027-01-01','2027-04-30']] as [$no,$from,$to]) {
        Trimester::create(['academic_year_id'=>$year->id,'trimester_number'=>$no,'name'=>"T{$no}",
            'start_date'=>$from,'end_date'=>$to,'status'=>'upcoming']);
    }
    $run = fn ($date, $dry = false) => $this->artisan('finance:process-trimester-transitions',
        ['--date'=>$date,'--dry-run'=>$dry])->assertSuccessful();
    $run('2026-11-27',true);
    expect(FinancialYear::count())->toBe(0);
    $run('2026-11-27');
    $run('2026-12-29');
    $run('2026-12-29');
    $year = FinancialYear::whereName('FY2027')->sole();
    $months = AccountingPeriod::whereFinancialYearId($year->id)->orderBy('period_number')->get();
    expect($months)->toHaveCount(12)->and($months->where('status','open')->count())->toBe(1)
        ->and($months->first()->isOpen())->toBeTrue();
    $run('2027-02-01');
    expect($months[0]->fresh()->status)->toBe('closed')->and($months[1]->fresh()->status)->toBe('open');
});

test('existing years are filled, manual closures and locks survive, and leap days are covered', function () {
    $year = FinancialYear::create(['name'=>'FY2028','start_date'=>'2028-01-01','end_date'=>'2028-12-31','active'=>true]);
    $calendar = app(FinancialCalendar::class);
    $calendar->sync(CarbonImmutable::parse('2028-01-01'));
    $feb = AccountingPeriod::where('period_number',2)->sole();
    expect($feb->end_date->toDateString())->toBe('2028-02-29');
    $feb->update(['status'=>'locked']);
    $jan = AccountingPeriod::where('period_number',1)->sole();
    $jan->update(['status'=>'closed','closed_at'=>now()]);
    $calendar->sync(CarbonImmutable::parse('2028-01-15'));
    expect($jan->fresh()->status)->toBe('closed');
    $calendar->sync(CarbonImmutable::parse('2028-02-29'));
    expect($feb->fresh()->status)->toBe('locked')->and(FinancialYear::count())->toBe(1);
});

