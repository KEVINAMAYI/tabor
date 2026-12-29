<?php

namespace App\Services\Finance;

use App\Models\Trimester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class FeeReviewReminder
{
    public function addresses(): array
    {
        return DB::table('fee_review_recipients')->where('enabled',true)->orderBy('email')->pluck('email')->all();
    }

    public function save(string $input): void
    {
        $emails = array_values(array_unique(preg_split('/[,;\s]+/', strtolower(trim($input)), -1, PREG_SPLIT_NO_EMPTY)));
        validator(['emails'=>$emails],['emails'=>'array|max:50','emails.*'=>'email:rfc|max:254'])->validate();
        DB::transaction(function () use ($emails) {
            DB::table('fee_review_recipients')->where('enabled',true)->whereNotIn('email',$emails)
                ->update(['enabled'=>false,'updated_by'=>auth()->id(),'updated_at'=>now()]);
            foreach ($emails as $email) {
                DB::table('fee_review_recipients')->upsert([['email'=>$email,'enabled'=>true,
                    'updated_by'=>auth()->id(),'created_at'=>now(),'updated_at'=>now()]],['email'],['enabled','updated_at','updated_by']);
            }
        });
    }

    public function draft(Trimester $term, int $leadDays = 21): array
    {
        $prior = Trimester::whereDate('end_date','<',$term->start_date)->orderByDesc('end_date')->first();
        $period = $term->start_date->format('M Y').' – '.$term->end_date->format('M Y');
        $deadline = $prior?->end_date?->copy()->subDays($leadDays)->format('d M Y') ?? 'the next billing run';
        $courses = DB::table('trimester_fee_schedules as s')->join('courses as c','c.id','=','s.course_id')
            ->leftJoin('trimester_fee_schedule_rules as r','r.schedule_id','=','s.id')
            ->where('s.trimester_id',$term->id)->where(fn ($q)=>$q->whereNull('r.id')->orWhere('r.status','draft'))
            ->orderBy('c.code')->distinct()->pluck('c.code')->implode(', ');
        $list = $courses ? "Courses with drafts or default fees: {$courses}.\n\n" : '';
        $link = route('settings.trimester-fee-schedules', ['billing'=>$term->id]);
        return [
            'subject'=>"Tabor | Review fee schedules for {$period}",
            'body'=>"Dear Finance Team,\n\nPlease review the {$period} fee schedules before automatic billing begins on {$deadline}.\n\n"
                .$list."Check the exam and attachment fees for each intake and progression. Approve confirmed rates or select Do not charge where a fee should be excluded.\n\n"
                ."Drafts and missing rates leave standard billing in place. Changes to posted bills require separate approval.\n\n"
                ."Review schedules: {$link}\n\nTabor Training Institute",
        ];
    }

    public function deliver($date, int $leadDays): int
    {
        $next = Trimester::whereDate('start_date','>',$date)->orderBy('start_date')->first();
        $prior = $next ? Trimester::whereDate('end_date','<',$next->start_date)->orderByDesc('end_date')->first() : null;
        if (!$prior || $date->lt($prior->end_date->copy()->subDays(config('fee-schedules.review_days',30)))
            || $date->gte($prior->end_date->copy()->subDays($leadDays))) {
            return 0;
        }
        if (!app()->environment('testing') && in_array(config('mail.default'), ['log','array'], true)) {
            Log::warning('Configure a delivering mail transport for fee reminders.');
            return 0;
        }
        $message = $this->draft($next,$leadDays);
        $sent = 0;
        foreach (DB::table('fee_review_recipients')->where('enabled',true)->get() as $recipient) {
            $key = ['recipient_id'=>$recipient->id,'trimester_id'=>$next->id];
            DB::table('fee_review_deliveries')->insertOrIgnore($key);
            $delivery = DB::table('fee_review_deliveries')->where($key)->whereNull('sent_at');
            if (!(clone $delivery)->where(fn ($q)=>$q->whereNull('claimed_at')->orWhere('claimed_at','<',now()->subHour()))
                ->update(['claimed_at'=>now()])) {
                continue;
            }
            try {
                $result = Mail::raw($message['body'],fn ($mail)=>$mail->to($recipient->email)->subject($message['subject']));
                if (!$result) {
                    throw new \RuntimeException('Transport did not accept the reminder.');
                }
            } catch (\Throwable $e) {
                $delivery->update(['claimed_at'=>null]);
                Log::error('Fee reminder failed; retry next run', $key + ['exception'=>get_class($e)]);
                continue;
            }
            $delivery->update(['sent_at'=>now()]);
            $sent++;
        }
        return $sent;
    }
}

