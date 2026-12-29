<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidateBrief extends Model
{
    protected $fillable = [
        'company_id',
        'symbol',
        'verdict',
        'conviction',
        'opinion_summary',
        'business_summary',
        'why_now',
        'key_risk',
        'sector_story',
        'buy_zone_low',
        'buy_zone_high',
        'stop_loss',
        'target_price',
        'suggested_allocation_pct',
        'suggested_amount_inr',
        'horizon',
        'next_event_date',
        'next_event_label',
        'authored_by',
        'reviewed_at',
        'is_active',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'buy_zone_low' => 'float',
            'buy_zone_high' => 'float',
            'stop_loss' => 'float',
            'target_price' => 'float',
            'suggested_allocation_pct' => 'float',
            'suggested_amount_inr' => 'float',
            'next_event_date' => 'date',
            'reviewed_at' => 'datetime',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function verdictLabel(): string
    {
        return match ($this->verdict) {
            'enter' => 'Enter Now',
            'buy_on_dip' => 'Buy on Dip',
            'watch' => 'Watch',
            'avoid' => 'Pass / Avoid',
            default => ucfirst((string) $this->verdict),
        };
    }
}
