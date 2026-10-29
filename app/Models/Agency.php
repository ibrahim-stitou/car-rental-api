<?php

namespace App\Models;

use App\Core\Traits\HasUuid;
use App\Core\Traits\HasMediaCollections;
use App\Core\Traits\HasWebsiteTranslations;
use Database\Factories\AgencyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Auditable as AuditableTrait;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Agency extends Model implements HasMedia, Auditable
{
    /** @use HasFactory<AgencyFactory> */
    use HasFactory, HasUuid, SoftDeletes, InteractsWithMedia, HasMediaCollections, HasWebsiteTranslations, AuditableTrait;

    protected $fillable = [
        'name', 'address', 'city', 'country', 'phone', 'phone2',
        'email', 'is_active', 'manager_id',
        'legal_form', 'capital', 'rc', 'tax_id', 'patente', 'ice',
        'bank_name', 'bank_branch', 'bank_address', 'bank_account', 'bank_rib',
        'slug', 'show_on_website', 'website_description', 'latitude', 'longitude',
        'google_maps_url', 'whatsapp', 'opening_hours', 'services', 'website_sort_order',
    ];

    protected $auditExclude = ['updated_at'];

    protected function casts(): array
    {
        return [
            'is_active'           => 'boolean',
            'show_on_website'     => 'boolean',
            'website_description' => 'array',
            'opening_hours'       => 'array',
            'services'            => 'array',
            'latitude'            => 'decimal:7',
            'longitude'           => 'decimal:7',
            'website_sort_order'  => 'integer',
        ];
    }

    // Relations
    public function manager(): BelongsTo { return $this->belongsTo(User::class, 'manager_id'); }
    public function vehicles(): HasMany { return $this->hasMany(Vehicle::class); }
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'agency_client')->using(AgencyClient::class);
    }
    public function reservations(): HasMany { return $this->hasMany(Reservation::class); }
    public function pickupPoints(): HasMany { return $this->hasMany(AgencyPickupPoint::class)->orderBy('sort_order'); }
    public function webReservations(): HasMany { return $this->hasMany(WebReservation::class); }
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'agency_user')
            ->using(AgencyUser::class)
            ->withPivot(['stamp_path', 'signature_path'])
            ->withTimestamps();
    }

    // Media
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
        $this->addMediaCollection('documents');
        $this->addMediaCollection('photos')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('medium')
            ->performOnCollections('photos')
            ->width(800)->height(600)->format('webp')->nonQueued();
        $this->addMediaConversion('large')
            ->performOnCollections('photos')
            ->width(1600)->height(1000)->format('webp')->nonQueued();
    }

    // Scopes
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('show_on_website', true);
    }

    // Slug
    protected static function booted(): void
    {
        static::saving(function (self $agency) {
            if (blank($agency->slug)) {
                $agency->slug = static::uniqueSlug(trim($agency->name . ' ' . ($agency->city ?? '')), $agency->id);
            }
        });
    }

    public static function uniqueSlug(string $source, ?string $ignoreId = null): string
    {
        $base = Str::slug($source) ?: 'agence';
        $slug = $base;
        $i    = 2;
        while (static::withTrashed()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }
}
