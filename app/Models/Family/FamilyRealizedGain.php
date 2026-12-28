<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FamilyRealizedGain extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'family_member_id',
        'financial_year',
        'asset_class',
        'symbol_or_fund',
        'realized_gain_inr',
        'trade_date',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'realized_gain_inr' => 'float',
            'trade_date' => 'date',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'family_member_id');
    }
}
