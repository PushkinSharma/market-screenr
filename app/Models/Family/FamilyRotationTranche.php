<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FamilyRotationTranche extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'family_member_id',
        'financial_year',
        'planned_date',
        'action_type',
        'source_name',
        'target_name',
        'planned_qty',
        'planned_amount_inr',
        'trigger_price',
        'estimated_gain_inr',
        'tax_bucket',
        'broker_slab_pct',
        'status',
        'executed_at',
        'actual_gain_inr',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'planned_date' => 'date',
            'executed_at' => 'datetime',
            'planned_qty' => 'float',
            'planned_amount_inr' => 'float',
            'trigger_price' => 'float',
            'estimated_gain_inr' => 'float',
            'broker_slab_pct' => 'float',
            'actual_gain_inr' => 'float',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'family_member_id');
    }
}
