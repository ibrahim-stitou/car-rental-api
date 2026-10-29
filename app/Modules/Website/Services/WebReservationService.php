<?php

namespace App\Modules\Website\Services;

use App\Models\Client;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WebReservation;
use App\Modules\Reservation\Services\ReservationService;
use App\Modules\Reservation\Services\VehicleAvailabilityService;
use App\Modules\Website\Notifications\WebReservationClientNotification;
use App\Modules\Website\Support\WebsiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Back-office workflow of website requests: contact, assign, convert into a
 * real reservation (through ReservationService, same rules as the admin
 * form) or reject.
 */
class WebReservationService
{
    public const CONTACT_TYPES   = ['call', 'whatsapp', 'email'];
    public const EVENT_TYPES     = ['call', 'whatsapp', 'email', 'note'];
    public const REJECTION_CODES = ['vehicle_unavailable', 'incomplete_file', 'client_unreachable', 'client_declined', 'duplicate', 'other'];

    /** Response time promised on the website ("sous 2 h ouvrées"). */
    public const RESPONSE_DELAY_MINUTES = 120;

    public function __construct(
        protected ReservationService $reservations,
        protected VehicleAvailabilityService $availability,
        protected WebsiteNotifier $notifier,
    ) {}

    // ─── Read ───────────────────────────────────────────────────────────────

    public function list(array $filters, ?User $user, int $perPage = 15): LengthAwarePaginator
    {
        return $this->scoped($user)
            ->with(['vehicle.media', 'agency:id,name,city', 'returnAgency:id,name,city', 'assignee:id,first_name,last_name'])
            ->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->whereIn('status', (array) $v))
            ->when(! empty($filters['open']), fn (Builder $q) => $q->open())
            ->when($filters['agency_id'] ?? null, fn (Builder $q, $v) => $q->where('agency_id', $v))
            ->when($filters['vehicle_id'] ?? null, fn (Builder $q, $v) => $q->where('vehicle_id', $v))
            ->when($filters['assigned_to'] ?? null, fn (Builder $q, $v) => $v === 'none' ? $q->whereNull('assigned_to') : $q->where('assigned_to', $v))
            ->when($filters['date_from'] ?? null, fn (Builder $q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['date_to'] ?? null, fn (Builder $q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when($filters['search'] ?? null, fn (Builder $q, $term) => $q->where(fn (Builder $s) => $s
                ->where('reference', 'like', "%{$term}%")
                ->orWhere('first_name', 'like', "%{$term}%")
                ->orWhere('last_name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%")))
            ->orderByRaw("CASE WHEN status = 'new' THEN 0 WHEN status = 'contacted' THEN 1 ELSE 2 END")
            ->latest()
            ->paginate(min($perPage, 100));
    }

    public function find(string $id, ?User $user): WebReservation
    {
        return $this->scoped($user)
            ->with([
                'vehicle.media', 'vehicle.agency:id,name', 'agency', 'returnAgency', 'pickupPoint', 'client',
                'reservation:id,reservation_number,status,total_amount',
                'assignee:id,first_name,last_name', 'handler:id,first_name,last_name',
                'events.user:id,first_name,last_name',
            ])
            ->findOrFail($id);
    }

    public function stats(?User $user): array
    {
        $counts = $this->scoped($user)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $total  = (int) $counts->sum();

        return [
            'total'           => $total,
            'by_status'       => collect(WebReservation::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)]),
            'open'            => (int) (($counts['new'] ?? 0) + ($counts['contacted'] ?? 0)),
            'today'           => $this->scoped($user)->whereDate('created_at', today())->count(),
            // New requests not contacted within the promised delay
            'late_first_contact' => $this->scoped($user)->where('status', WebReservation::STATUS_NEW)
                ->where('created_at', '<', now()->subMinutes(self::RESPONSE_DELAY_MINUTES))->count(),
            'conversion_rate' => $total > 0 ? round(100 * ($counts['converted'] ?? 0) / $total, 1) : 0,
            'avg_first_contact_minutes' => (int) round((float) $this->scoped($user)->whereNotNull('contacted_at')
                ->selectRaw('AVG(TIMESTAMPDIFF(MINUTE, created_at, contacted_at)) as avg_minutes')->value('avg_minutes')),
            'vehicles_on_site' => Vehicle::published()->count(),
        ];
    }

    // ─── Handling ───────────────────────────────────────────────────────────

    public function assign(WebReservation $request, ?string $userId, User $actor): WebReservation
    {
        $request->update(['assigned_to' => $userId]);
        $request->events()->create([
            'type'    => 'note',
            'outcome' => 'assigned',
            'meta'    => ['assigned_to' => $userId],
            'user_id' => $actor->id,
        ]);

        return $request;
    }

    /**
     * Logs a call / WhatsApp / e-mail / note. The first contact moves a new
     * request to "contacted" and takes it in charge if nobody has it yet.
     */
    public function addEvent(WebReservation $request, array $data, User $actor): WebReservation
    {
        DB::transaction(function () use ($request, $data, $actor) {
            $request->events()->create([
                'type'    => $data['type'],
                'outcome' => $data['outcome'] ?? null,
                'body'    => $data['body'] ?? null,
                'user_id' => $actor->id,
            ]);

            if (in_array($data['type'], self::CONTACT_TYPES, true) && $request->status === WebReservation::STATUS_NEW) {
                $request->update([
                    'status'       => WebReservation::STATUS_CONTACTED,
                    'contacted_at' => now(),
                    'assigned_to'  => $request->assigned_to ?? $actor->id,
                ]);
                $this->logStatus($request, WebReservation::STATUS_NEW, WebReservation::STATUS_CONTACTED, $actor);
            }
        });

        return $request;
    }

    /**
     * Is the requested (or another) vehicle free on the requested period, and
     * which equivalent vehicles of the agency are, to propose an alternative.
     */
    public function availability(WebReservation $request, ?string $vehicleId = null): array
    {
        $vehicle  = $vehicleId ? Vehicle::findOrFail($vehicleId) : $request->vehicle;
        $conflict = $this->availability->conflictingReservation(
            $vehicle->id, $request->pickup_date, $request->return_date, null, ['client:id,first_name,last_name']
        );

        $alternatives = Vehicle::query()
            ->where('agency_id', $request->agency_id ?? $vehicle->agency_id)
            ->where('id', '!=', $vehicle->id)
            ->where('is_active', true)
            ->where('category', $vehicle->category)
            ->tap(fn (Builder $q) => $this->availability->scopeAvailable($q, $request->pickup_date, $request->return_date))
            ->orderByRaw('ABS(daily_rate - ?)', [(float) $vehicle->daily_rate])
            ->limit(8)
            ->get(['id', 'brand', 'model', 'year', 'registration_number', 'daily_rate', 'transmission', 'fuel_type']);

        return [
            'vehicle_id' => $vehicle->id,
            'available'  => $this->availability->isAvailable($vehicle, $request->pickup_date, $request->return_date),
            'conflict'   => $conflict ? [
                'id'                 => $conflict->id,
                'reservation_number' => $conflict->reservation_number,
                'status'             => $conflict->status,
                'pickup_date'        => $conflict->pickup_date?->toISOString(),
                'return_date'        => $conflict->return_date?->toISOString(),
                'client'             => $conflict->client?->full_name,
            ] : null,
            'alternatives' => $alternatives->map(fn (Vehicle $v) => [
                'id'                  => $v->id,
                'full_name'           => $v->full_name,
                'registration_number' => $v->registration_number,
                'daily_rate'          => (float) $v->daily_rate,
                'transmission'        => $v->transmission,
                'fuel_type'           => $v->fuel_type,
            ])->values(),
        ];
    }

    /** Existing clients with the same e-mail or phone number (last 9 digits). */
    public function clientMatches(WebReservation $request): Collection
    {
        $digits = substr(preg_replace('/\D+/', '', (string) $request->phone), -9);

        return Client::query()
            ->where(function (Builder $q) use ($request, $digits) {
                $q->where('email', $request->email);
                if (strlen($digits) === 9) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '.', ''), '+', '') LIKE ?", ["%{$digits}"]);
                }
            })
            ->limit(10)
            ->get(['id', 'first_name', 'last_name', 'company_name', 'client_type', 'email', 'phone', 'id_number', 'driving_license_number', 'is_blacklisted']);
    }

    /** Reservation form values derived from the request (the manager can change them). */
    public function conversionDefaults(WebReservation $request): array
    {
        $request->loadMissing(['vehicle', 'agency', 'returnAgency', 'pickupPoint']);

        $pickupLocation = $request->pickupPoint?->translate('name', 'fr')
            ?? ($request->delivery_requested ? $request->delivery_address : null)
            ?? $request->agency?->name
            ?? '';

        $extrasTotal = collect($request->extras ?? [])->sum(fn ($line) => ($line['unit_price'] ?? 0) * ($line['quantity'] ?? 1)
            * (($line['pricing'] ?? 'per_day') === 'per_day' ? $request->days : 1));

        return [
            'agency_id'       => $request->agency_id ?? $request->vehicle?->agency_id,
            'vehicle_id'      => $request->vehicle_id,
            'client_id'       => $request->client_id,
            'pickup_date'     => $request->pickup_date->format('Y-m-d H:i:s'),
            'return_date'     => $request->return_date->format('Y-m-d H:i:s'),
            'pickup_location' => $pickupLocation ?: ($request->agency?->name ?? ''),
            'return_location' => $request->returnAgency?->name ?? ($pickupLocation ?: ($request->agency?->name ?? '')),
            'rental_unit'     => 'day',
            'daily_rate'      => $request->vehicle?->website_price,
            'additional_fees' => round($extrasTotal, 2),
            'notes'           => trim("Demande web {$request->reference}" . ($request->message ? " — {$request->message}" : '')),
        ];
    }

    /**
     * Creates the reservation through ReservationService (totals, numbering,
     * contract rules) after the same conflict check as the admin form.
     */
    public function convert(WebReservation $request, array $data, User $actor)
    {
        $result = DB::transaction(function () use ($request, $data, $actor) {
            $locked = WebReservation::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! $locked->is_open) {
                throw ValidationException::withMessages(['status' => ['Cette demande a déjà été traitée.']]);
            }

            $conflict = $this->availability->conflictingReservation($data['vehicle_id'], $data['pickup_date'], $data['return_date']);
            if ($conflict) {
                throw ValidationException::withMessages(['vehicle_id' => [
                    "Ce véhicule est déjà réservé du {$conflict->pickup_date->format('d/m/Y H:i')} au {$conflict->return_date->format('d/m/Y H:i')} "
                    . "(réservation {$conflict->reservation_number}). Choisissez un autre véhicule ou d'autres dates.",
                ]]);
            }

            $reservation = $this->reservations->create($data);

            $from = $locked->status;
            $locked->update([
                'status'         => WebReservation::STATUS_CONVERTED,
                'reservation_id' => $reservation->id,
                'client_id'      => $data['client_id'],
                'vehicle_id'     => $data['vehicle_id'],
                'handled_by'     => $actor->id,
                'handled_at'     => now(),
                'assigned_to'    => $locked->assigned_to ?? $actor->id,
                'contacted_at'   => $locked->contacted_at ?? now(),
            ]);
            $this->logStatus($locked, $from, WebReservation::STATUS_CONVERTED, $actor, ['reservation_id' => $reservation->id]);

            return $locked;
        });

        $this->notifier->client($result, WebReservationClientNotification::ACCEPTED);

        return $result;
    }

    public function reject(WebReservation $request, string $code, ?string $reason, bool $notifyClient, User $actor): WebReservation
    {
        if (! $request->is_open) {
            throw ValidationException::withMessages(['status' => ['Cette demande a déjà été traitée.']]);
        }

        DB::transaction(function () use ($request, $code, $reason, $actor) {
            $from = $request->status;
            $request->update([
                'status'           => WebReservation::STATUS_REJECTED,
                'rejection_code'   => $code,
                'rejection_reason' => $reason,
                'handled_by'       => $actor->id,
                'handled_at'       => now(),
            ]);
            $this->logStatus($request, $from, WebReservation::STATUS_REJECTED, $actor, ['rejection_code' => $code]);
        });

        if ($notifyClient) {
            $this->notifier->client($request, WebReservationClientNotification::REJECTED, $reason);
        }

        return $request;
    }

    /** Open requests whose pickup time has passed. */
    public function expireStale(): int
    {
        $expired = 0;

        WebReservation::open()->where('pickup_date', '<', now())->each(function (WebReservation $request) use (&$expired) {
            $from = $request->status;
            $request->update(['status' => WebReservation::STATUS_EXPIRED, 'handled_at' => now()]);
            $request->events()->create(['type' => 'status_change', 'meta' => ['from' => $from, 'to' => WebReservation::STATUS_EXPIRED, 'by' => 'system']]);
            $expired++;
        });

        return $expired;
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    private function scoped(?User $user): Builder
    {
        return WebsiteAccess::scope(WebReservation::query(), $user);
    }

    private function logStatus(WebReservation $request, ?string $from, string $to, User $actor, array $meta = []): void
    {
        $request->events()->create([
            'type'    => 'status_change',
            'meta'    => ['from' => $from, 'to' => $to, 'by' => 'user', ...$meta],
            'user_id' => $actor->id,
        ]);
    }
}
