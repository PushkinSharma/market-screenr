<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlphaExperiment extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'family_member_id',
        'symbol',
        'sleeve',
        'status',
        'entry_date',
        'entry_price',
        'qty',
        'capital_deployed_inr',
        'broker',
        'benchmark_symbol',
        'benchmark_entry_price',
        'thesis',
        'catalyst',
        'stop_loss_price',
        'trailing_stop_mode',
        'target_price',
        'exit_date',
        'exit_price',
        'exit_reason',
        'brokerage_and_taxes_inr',
        'post_mortem_notes',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'exit_date' => 'date',
            'entry_price' => 'float',
            'qty' => 'float',
            'capital_deployed_inr' => 'float',
            'benchmark_entry_price' => 'float',
            'stop_loss_price' => 'float',
            'target_price' => 'float',
            'exit_price' => 'float',
            'brokerage_and_taxes_inr' => 'float',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'family_member_id');
    }
}
