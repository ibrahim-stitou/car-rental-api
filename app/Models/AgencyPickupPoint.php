<?php

namespace App\Models;

use App\Core\Traits\HasUuid;
use App\Core\Traits\HasWebsiteTranslations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyPickupPoint extends Model
{
    use HasUuid, HasWebsiteTranslations;

    public const TYPES = ['airport', 'train_station', 'hotel', 'address', 'other'];

    protected $fillable = [
        'agency_id', 'name', 'type', 'address', 'latitude', 'longitude', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'name'       => 'array',
            'latitude'   => 'decimal:7',
            'longitude'  => 'decimal:7',
            'is_active'  => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function agency(): BelongsTo { return $this->belongsTo(Agency::class); }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
