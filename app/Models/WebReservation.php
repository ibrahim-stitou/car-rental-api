<?php

namespace App\Models;

use App\Core\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WebReservation extends Model
{
    use HasUuid;

    public const STATUS_NEW              = 'new';
    public const STATUS_CONTACTED        = 'contacted';
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment'; // reserved for online payment
    public const STATUS_CONVERTED        = 'converted';
    public const STATUS_REJECTED         = 'rejected';
    public const STATUS_CANCELLED        = 'cancelled';
    public const STATUS_EXPIRED          = 'expired';

    /** Requests still waiting for a manager decision. */
    public const OPEN_STATUSES = [self::STATUS_NEW, self::STATUS_CONTACTED];

    public const STATUSES = [
        self::STATUS_NEW, self::STATUS_CONTACTED, self::STATUS_AWAITING_PAYMENT, self::STATUS_CONVERTED,
        self::STATUS_REJECTED, self::STATUS_CANCELLED, self::STATUS_EXPIRED,
    ];

    protected $fillable = [
        'reference', 'tracking_token', 'vehicle_id', 'client_id', 'agency_id', 'return_agency_id', 'pickup_point_id',
        'first_name', 'last_name', 'email', 'phone', 'driver_age', 'flight_number',
        'pickup_date', 'return_date', 'pickup_location', 'delivery_requested', 'delivery_address',
        'message', 'extras', 'estimated_total', 'currency', 'locale',
        'status', 'assigned_to', 'contacted_at', 'handled_by', 'handled_at', 'rejection_code', 'rejection_reason',
        'reservation_id', 'payment_status', 'amount_due_online', 'ip_address', 'consent_at', 'utm',
    ];

    protected $hidden = ['ip_address'];

    protected function casts(): array
    {
        return [
            'pickup_date'        => 'datetime',
            'return_date'        => 'datetime',
            'contacted_at'       => 'datetime',
            'handled_at'         => 'datetime',
            'consent_at'         => 'datetime',
            'delivery_requested' => 'boolean',
            'extras'             => 'array',
            'utm'                => 'array',
            'estimated_total'    => 'decimal:2',
            'amount_due_online'  => 'decimal:2',
            'driver_age'         => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $request) {
            $request->tracking_token ??= Str::random(48);
        });
    }

    public function vehicle(): BelongsTo      { return $this->belongsTo(Vehicle::class); }
    public function client(): BelongsTo       { return $this->belongsTo(Client::class); }
    public function agency(): BelongsTo       { return $this->belongsTo(Agency::class); }
    public function returnAgency(): BelongsTo { return $this->belongsTo(Agency::class, 'return_agency_id'); }
    public function pickupPoint(): BelongsTo  { return $this->belongsTo(AgencyPickupPoint::class); }
    public function reservation(): BelongsTo  { return $this->belongsTo(Reservation::class); }
    public function assignee(): BelongsTo     { return $this->belongsTo(User::class, 'assigned_to'); }
    public function handler(): BelongsTo      { return $this->belongsTo(User::class, 'handled_by'); }
    public function events(): HasMany         { return $this->hasMany(WebReservationEvent::class)->latest(); }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function getIsOpenAttribute(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function getIsOneWayAttribute(): bool
    {
        return $this->return_agency_id !== null && $this->return_agency_id !== $this->agency_id;
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function getDaysAttribute(): int
    {
        return max(1, (int) ceil($this->pickup_date->diffInSeconds($this->return_date) / 86400));
    }

    /**
     * Next WEB-YYYY-NNNN reference. Based on the highest existing number (not a
     * count) so deletions never produce duplicates; callers retry on the unique
     * constraint in case of a concurrent insert.
     */
    public static function generateReference(): string
    {
        $prefix = 'WEB-' . date('Y') . '-';
        $last   = self::where('reference', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(reference) DESC')->orderByDesc('reference')
            ->value('reference');
        $next   = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
