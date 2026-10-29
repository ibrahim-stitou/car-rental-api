<?php

namespace App\Models;

use App\Core\Traits\HasUuid;
use App\Core\Traits\HasMediaCollections;
use App\Core\Traits\HasWebsiteTranslations;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Auditable as AuditableTrait;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Vehicle extends Model implements HasMedia, Auditable
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory, HasUuid, SoftDeletes, InteractsWithMedia, HasMediaCollections, HasWebsiteTranslations, AuditableTrait;

    /** Equipment codes selectable for the website sheet. */
    public const FEATURES = [
        'gps', 'bluetooth', 'carplay', 'android_auto', 'usb', 'rear_camera', 'parking_sensors',
        'cruise_control', 'heated_seats', 'sunroof', 'keyless', 'isofix', 'abs', 'airbags',
    ];

    protected $fillable = [
        'agency_id', 'brand', 'model', 'year', 'registration_number',
        'vin', 'color', 'category', 'fuel_type', 'transmission',
        'seats', 'daily_rate', 'hourly_rate', 'monthly_rate', 'deposit_amount', 'mileage', 'average_consumption',
        'status', 'condition', 'is_active', 'notes', 'has_adblue', 'description',
        'show_on_website', 'website_description', 'website_price_override',
        'website_slug', 'website_title', 'website_short_description', 'website_long_description',
        'doors', 'luggage_large', 'luggage_small', 'has_ac', 'features',
        'website_featured', 'website_sort_order', 'website_published_at',
        'min_driver_age', 'min_license_years', 'mileage_policy', 'mileage_limit_per_day', 'website_deposit_amount',
    ];

    protected $auditExclude = ['updated_at'];

    protected function casts(): array
    {
        return [
            'year'           => 'integer',
            'seats'          => 'integer',
            'daily_rate'     => 'decimal:2',
            'hourly_rate'    => 'decimal:2',
            'monthly_rate'   => 'decimal:2',
            'deposit_amount' => 'decimal:2',
            'mileage'        => 'integer',
            'average_consumption'     => 'decimal:2',
            'is_active'               => 'boolean',
            'has_adblue'              => 'boolean',
            'show_on_website'         => 'boolean',
            'website_price_override'  => 'decimal:2',
            'website_title'             => 'array',
            'website_short_description' => 'array',
            'website_long_description'  => 'array',
            'features'                  => 'array',
            'doors'                     => 'integer',
            'luggage_large'             => 'integer',
            'luggage_small'             => 'integer',
            'has_ac'                    => 'boolean',
            'website_featured'          => 'boolean',
            'website_sort_order'        => 'integer',
            'website_published_at'      => 'datetime',
            'min_driver_age'            => 'integer',
            'min_license_years'         => 'integer',
            'mileage_limit_per_day'     => 'integer',
            'website_deposit_amount'    => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $vehicle) {
            if (blank($vehicle->website_slug)) {
                $vehicle->website_slug = static::uniqueWebsiteSlug(
                    "{$vehicle->brand} {$vehicle->model} {$vehicle->year}",
                    $vehicle->id
                );
            }
        });
    }

    // Accessors
    public function getFullNameAttribute(): string
    {
        return "{$this->brand} {$this->model} {$this->year}";
    }

    public function getIsAvailableAttribute(): bool
    {
        return $this->status === 'available';
    }

    /**
     * Price per day displayed on the website ("X MAD / jour"). An override of 0
     * (sent by the admin form when the field is left empty) means "no override".
     */
    public function getWebsitePriceAttribute(): float
    {
        $override = (float) $this->website_price_override;

        return $override > 0 ? $override : (float) $this->daily_rate;
    }

    // Relations
    public function agency(): BelongsTo { return $this->belongsTo(Agency::class); }
    public function technicalInspections(): HasMany { return $this->hasMany(TechnicalInspection::class); }
    public function vignettes(): HasMany { return $this->hasMany(Vignette::class); }
    public function insurances(): HasMany { return $this->hasMany(Insurance::class); }
    public function reservations(): HasMany { return $this->hasMany(Reservation::class); }
    public function maintenances(): HasMany { return $this->hasMany(Maintenance::class); }
    public function claims(): HasMany { return $this->hasMany(Claim::class); }
    public function webReservations(): HasMany { return $this->hasMany(WebReservation::class); }

    // Scopes
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('show_on_website', true)
            ->whereHas('agency', fn ($q) => $q->published());
    }

    // Media
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photos')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
        $this->addMediaCollection('registration_card')->singleFile();
        $this->addMediaCollection('documents');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(200)->height(150)->sharpen(5)->nonQueued();
        $this->addMediaConversion('medium')
            ->width(800)->height(600)->nonQueued();
        $this->addMediaConversion('large')
            ->performOnCollections('photos')
            ->width(1600)->height(1000)->format('webp')->nonQueued();
    }

    /** Website photos: cover first, then by manual order. */
    public function websitePhotos()
    {
        return $this->getMedia('photos')
            ->sortBy(fn (Media $media) => [$media->getCustomProperty('is_cover') ? 0 : 1, $media->order_column])
            ->values();
    }

    public static function uniqueWebsiteSlug(string $source, ?string $ignoreId = null): string
    {
        $base = Str::slug($source) ?: 'vehicule';
        $slug = $base;
        $i    = 2;
        while (static::withTrashed()->where('website_slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }
}
