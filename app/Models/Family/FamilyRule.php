<?php

namespace App\Models\Family;

use Illuminate\Database\Eloquent\Model;

class FamilyRule extends Model
{
    protected $connection = 'family';

    protected $fillable = [
        'scope',
        'target',
        'rule_type',
        'title',
        'config',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
