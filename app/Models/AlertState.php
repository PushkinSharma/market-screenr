<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AlertState extends Model
{
    protected $fillable = [
        'alert_key',
        'status',
        'snoozed_until',
    ];

    protected function casts(): array
    {
        return [
            'snoozed_until' => 'date',
        ];
    }
}
