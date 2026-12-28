<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FamilyTaxLot extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'family_holding_id',
        'buy_date',
        'qty',
        'buy_price',
        'vests_lt_on',
        'source_broker',
        'is_estimated',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'buy_date' => 'date',
            'vests_lt_on' => 'date',
            'qty' => 'float',
            'buy_price' => 'float',
            'is_estimated' => 'boolean',
        ];
    }

    public function holding(): BelongsTo
    {
        return $this->belongsTo(FamilyHolding::class, 'family_holding_id');
    }
}
