<?php

namespace Database\Seeders;

use App\Models\{Course,FeeDefinition,Trimester,TrimesterFeeRule};
use App\Services\Finance\TrimesterFees;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MarchApril2027FeeSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $term = Trimester::whereDate('start_date','2027-01-01')->whereDate('end_date','2027-04-30')->sole();
            $basic = ['Housekeeping Services'=>1500,'Client dietary interventions'=>1500,
                'Psychosocial Support'=>1500,'Pre-departure Process'=>1500];
            $care = ['First Aid Services'=>1500,'Caregiving Catering Services'=>1500,'Special Needs Care Support'=>1500];
            $rows = [
                ['OTM6','2025-05','exam-fee','approved','Assessment p1',[
                    'Principles of Action Research'=>1500,'Administrative Services in OTM'=>3000,
                    'Management of Orthopaedic and Trauma Unit'=>3000,'Orthopaedic and Trauma Surgical Procedures'=>3000]],
                ['OTM6','2026-05','exam-fee','approved','Assessment p1',[
                    'Communication Skills'=>1500,'Basic Hospital Procedures'=>1500,'Psychosocial Health Support'=>1500,
                    'Human Anatomy and Physiology II'=>1500,'Management of Soft Tissue Injuries'=>3000]],
                ['MOTSC6',null,'exam-fee','draft','Assessment p1. Confirm cohort and whether both modules apply.',[
                    'M1 Digital Literacy'=>1500,'M1 Communication Skills'=>1500,'M1 Mortuary Microbiology'=>3000,
                    'M1 Maintenance of Mortuary Premises'=>3000,'M2 Basic Human Anatomy and Physiology'=>1500,
                    'M2 Psychosocial Support'=>3000,'M2 Preparation of Mortuary Chemicals'=>3000]],
                ['PTT5',null,'exam-fee','draft','Assessment p2. Confirm participating cohorts.',[
                    'Digital Literacy'=>1500,'Human Anatomy and Physiology'=>1500,'Prevention of Nosocomial Infections'=>3000]],
                ['HSS5','2026-09','exam-fee','draft','Assessment p2. Confirm modules 1 (6000) and 2 (4500).',$basic+$care],
                ['HSS5','2026-01','exam-fee','approved','Assessment p2',[
                    'Digital Literacy'=>1500,'Communication Skills'=>1500,'Human Anatomy and Physiology'=>1500,
                    'Medical Terminologies'=>1500,'Common Diseases Control'=>1500,'Hospital Store Procedures'=>3000,
                    'Infection Prevention and Control'=>3000]],
                ['HSS4','2026-09','exam-fee','approved','Assessment p3. Caregiver Level 4',$basic+$care],
                ['HSS5','2026-01','attachment-fee','approved','Attachment instruction',['Attachment'=>5000]],
                ['HSS5','2025-05','attachment-fee','approved','Attachment instruction',['Attachment'=>15000]],
                ['HSS5','2026-09','attachment-fee','draft','Confirm existing T2 attachment plan. No revised rate supplied.',[]],
                ['OTM6','2025-09','exam-fee','draft','Not listed. Confirm exam rate.',[]],
            ];
            foreach (['2025-05','2025-09'] as $cohort) {
                $rows[] = ['HSS5',$cohort,'exam-fee','approved','Assessment p2',[
                    'Work Ethics and Practices'=>1500,'Entrepreneurial Skills'=>1500,'Medical Legal Ethics'=>1500,
                    'Health Facility Procedures'=>3000,'Patient Care Support'=>3000]];
            }
            foreach ($rows as [$code,$month,$slug,$status,$note,$parts]) {
                $key = "2027-03-$code-$month-$slug";
                if (TrimesterFeeRule::where('import_key',$key)->exists()) {
                    continue;
                }
                $course = Course::where('code',$code)->sole();
                $cohort = $month ? Trimester::whereDate('start_date',$month.'-01')->sole()->id : null;
                $fee = FeeDefinition::where('slug',$slug)->sole();
                $schedule = app(TrimesterFees::class)->schedule($term->id,$course->id);
                $scope = ['schedule_id'=>$schedule,'cohort_id'=>$cohort,'sequence'=>null,'fee_definition_id'=>$fee->id];
                if (TrimesterFeeRule::where($scope)->exists()) {
                    throw new \RuntimeException("Review conflicting schedule $key");
                }
                $rule = TrimesterFeeRule::create($scope+['decision'=>'set','amount'=>$parts ? array_sum($parts) : null,
                    'source'=>"March–April 2027 · $note",'import_key'=>$key,'status'=>$status,
                    'approved_at'=>$status==='approved'?now():null]);
                foreach ($parts as $name=>$amount) {
                    DB::table('trimester_fee_schedule_components')->insert(['rule_id'=>$rule->id,'name'=>$name,'amount'=>$amount]);
                }
            }
        });
    }
}

