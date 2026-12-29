<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnrollmentFeeRule extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['terms' => 'array'];

    public function definition()
    {
        return $this->belongsTo(FeeDefinition::class, 'fee_definition_id');
    }

    public function applies(int $sequence): bool
    {
        return !$this->ended_by && $sequence >= $this->first_term
            && (!$this->last_term || $sequence <= $this->last_term)
            && (!$this->terms || in_array($sequence, $this->terms, true));
    }
}
