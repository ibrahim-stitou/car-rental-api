<?php

namespace App\Models;

use App\Core\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebReservationEvent extends Model
{
    use HasUuid;

    public const TYPES = ['status_change', 'call', 'whatsapp', 'email', 'note', 'notification_sent'];

    protected $fillable = ['web_reservation_id', 'type', 'outcome', 'body', 'meta', 'user_id'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function webReservation(): BelongsTo { return $this->belongsTo(WebReservation::class); }
    public function user(): BelongsTo           { return $this->belongsTo(User::class); }
}
