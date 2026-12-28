<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BenchmarkPrice extends Model
{
    protected $fillable = [
        'symbol',
        'trade_date',
        'open',
        'high',
        'low',
        'close',
        'volume',
    ];

    protected function casts(): array
    {
        return [
            'trade_date' => 'date',
        ];
    }
}
