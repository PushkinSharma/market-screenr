<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CorporateEvent extends Model
{
    protected $fillable = [
        'company_id',
        'symbol',
        'event_type',
        'event_date',
        'title',
        'what_to_watch',
        'source',
        'url',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'metadata' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function typeLabel(): string
    {
        return match ($this->event_type) {
            'earnings' => 'Quarterly Results',
            'board_meeting' => 'Board Meeting',
            'dividend' => 'Dividend / Action',
            'capex' => 'Capex / Catalyst',
            'review' => 'Action Checkpoint',
            default => 'Reminder',
        };
    }
}
