<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FamilyHolding extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'family_member_id',
        'symbol',
        'yahoo_ticker',
        'sector',
        'normalized_sector',
        'corporate_group',
        'qty',
        'lt_qty',
        'avg_price',
        'est_value_inr',
        'valuation_mode',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'float',
            'lt_qty' => 'float',
            'avg_price' => 'float',
            'est_value_inr' => 'float',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'family_member_id');
    }

    public function taxLots(): HasMany
    {
        return $this->hasMany(FamilyTaxLot::class);
    }
}
