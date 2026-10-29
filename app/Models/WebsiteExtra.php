<?php

namespace App\Models;

use App\Core\Traits\HasUuid;
use App\Core\Traits\HasWebsiteTranslations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class WebsiteExtra extends Model
{
    use HasUuid, HasWebsiteTranslations;

    public const PRICING = ['per_day', 'per_rental'];

    protected $fillable = [
        'code', 'label', 'description', 'pricing', 'price', 'max_quantity', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'label'        => 'array',
            'description'  => 'array',
            'price'        => 'decimal:2',
            'max_quantity' => 'integer',
            'is_active'    => 'boolean',
            'sort_order'   => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('code');
    }

    public function totalFor(int $days, int $quantity = 1): float
    {
        $quantity = max(1, min($quantity, $this->max_quantity));
        $units    = $this->pricing === 'per_day' ? max(1, $days) : 1;

        return round((float) $this->price * $units * $quantity, 2);
    }
}
