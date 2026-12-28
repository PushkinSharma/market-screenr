<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FamilyMutualFund extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'family_member_id',
        'name',
        'amc',
        'fund_manager',
        'category',
        'plan',
        'value_inr',
        'gain_inr',
        'sip_inr',
        'action',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'value_inr' => 'float',
            'gain_inr' => 'float',
            'sip_inr' => 'float',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'family_member_id');
    }
}
