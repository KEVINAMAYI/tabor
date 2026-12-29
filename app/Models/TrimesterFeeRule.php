<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrimesterFeeRule extends Model
{
    protected $table = 'trimester_fee_schedule_rules';
    protected $guarded = ['id'];

    public function definition()
    {
        return $this->belongsTo(FeeDefinition::class, 'fee_definition_id');
    }

    public function cohort()
    {
        return $this->belongsTo(Trimester::class, 'cohort_id');
    }

    public function matches($cohort, int $term): bool
    {
        return (!$this->cohort_id || $this->cohort_id == $cohort)
            && (!$this->sequence || $this->sequence == $term);
    }

    public function priority(): int
    {
        return ($this->cohort_id ? 2 : 0) + ($this->sequence ? 1 : 0);
    }
}

