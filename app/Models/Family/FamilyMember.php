<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FamilyMember extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'slug',
        'name',
        'mandate',
        'deployable_cash_inr',
        'us_equity_inr',
        'fresh_capital_plan',
        'tax_profile',
        'watchlist',
        'next_buys',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'deployable_cash_inr' => 'float',
            'us_equity_inr' => 'float',
            'fresh_capital_plan' => 'array',
            'tax_profile' => 'array',
            'watchlist' => 'array',
            'next_buys' => 'array',
            'is_demo' => 'boolean',
        ];
    }

    public function holdings(): HasMany
    {
        return $this->hasMany(FamilyHolding::class);
    }

    public function mutualFunds(): HasMany
    {
        return $this->hasMany(FamilyMutualFund::class);
    }

    public function realizedGains(): HasMany
    {
        return $this->hasMany(FamilyRealizedGain::class);
    }

    public function rotationTranches(): HasMany
    {
        return $this->hasMany(FamilyRotationTranche::class);
    }

    public function alphaExperiments(): HasMany
    {
        return $this->hasMany(AlphaExperiment::class);
    }
}
