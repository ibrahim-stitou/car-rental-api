<?php

namespace App\Modules\Website\Services;

use App\Models\Agency;
use App\Models\Vehicle;
use App\Models\WebReservation;
use App\Modules\Setting\Services\SettingService;
use App\Modules\Website\Notifications\WebReservationClientNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Write side of the public website: reservation requests sent by visitors.
 *
 * Business errors are returned as stable codes (e.g. "vehicle_unavailable")
 * that the website translates in the visitor's language.
 */
class ReservationRequestService
{
    private const REFERENCE_ATTEMPTS = 5;

    public function __construct(
        protected PublicCatalogService $catalog,
        protected SettingService $settings,
        protected TurnstileVerifier $turnstile,
        protected WebsiteNotifier $notifier,
    ) {}

    public function submit(array $data, string $ip): WebReservation
    {
        if (! $this->catalog->bookingEnabled()) {
            throw ValidationException::withMessages(['form' => ['booking_disabled']]);
        }

        if (! $this->turnstile->verify($data['turnstile_token'] ?? null, $ip)) {
            throw ValidationException::withMessages(['turnstile_token' => ['bot_detected']]);
        }

        $vehicle = Vehicle::published()->where('website_slug', $data['vehicle'])->with('agency')->first()
            ?? throw ValidationException::withMessages(['vehicle' => ['vehicle_not_found']]);

        $pickup = Carbon::parse($data['pickup_at']);
        $return = Carbon::parse($data['return_at']);
        $this->assertPeriod($pickup, $return);

        $locale     = $data['locale'] ?? config('website.default_locale');
        $conditions = $this->catalog->conditionsFor($vehicle, $locale);

        if ((int) $data['driver_age'] < $conditions['min_driver_age']) {
            throw ValidationException::withMessages(['driver_age' => ['driver_too_young']]);
        }

        $pickupPointId = $data['pickup_point_id'] ?? null;
        if ($pickupPointId && ! $vehicle->agency->pickupPoints()->active()->whereKey($pickupPointId)->exists()) {
            throw ValidationException::withMessages(['pickup_point_id' => ['pickup_point_invalid']]);
        }

        $returnAgency = null;
        if (! empty($data['return_agency'])) {
            $returnAgency = Agency::published()->where('slug', $data['return_agency'])->first()
                ?? throw ValidationException::withMessages(['return_agency' => ['agency_not_found']]);
        }

        if (! $this->catalog->isAvailable($vehicle, $pickup, $return)) {
            throw ValidationException::withMessages(['vehicle' => ['vehicle_unavailable']]);
        }

        $delivery = (bool) ($data['delivery_requested'] ?? false) || $pickupPointId !== null;
        $oneWay   = $returnAgency !== null && $returnAgency->id !== $vehicle->agency_id;
        $extras   = $this->normalizeExtras($data['extras'] ?? []);
        $quote    = $this->catalog->quote($vehicle, $pickup, $return, $extras, $locale, $delivery, $oneWay);

        $attributes = [
            'vehicle_id'         => $vehicle->id,
            'agency_id'          => $vehicle->agency_id,
            'return_agency_id'   => $returnAgency?->id,
            'pickup_point_id'    => $pickupPointId,
            'first_name'         => $data['first_name'],
            'last_name'          => $data['last_name'],
            'email'              => mb_strtolower($data['email']),
            'phone'              => $data['phone'],
            'driver_age'         => $data['driver_age'],
            'flight_number'      => $data['flight_number'] ?? null,
            'pickup_date'        => $pickup,
            'return_date'        => $return,
            'pickup_location'    => $vehicle->agency->name,
            'delivery_requested' => $delivery,
            'delivery_address'   => $data['delivery_address'] ?? null,
            'message'            => $data['message'] ?? null,
            'extras'             => collect($quote['extras'])->map(fn ($line) => [
                'code'       => $line['code'],
                'quantity'   => $line['quantity'],
                'pricing'    => $line['pricing'],
                'unit_price' => $line['unit_price'],
            ])->all(),
            // Full amounts are stored even when prices are hidden on the site
            'estimated_total'    => $quote['estimated_total'],
            'currency'           => 'MAD',
            'locale'             => $locale,
            'status'             => WebReservation::STATUS_NEW,
            'ip_address'         => $ip,
            'consent_at'         => now(),
            'utm'                => $data['utm'] ?? null,
        ];

        $request = $this->createWithUniqueReference($attributes);

        $this->notifier->requestCreated($request);
        $this->notifier->client($request, WebReservationClientNotification::RECEIVED);

        return $request;
    }

    public function findByToken(string $token): WebReservation
    {
        return WebReservation::where('tracking_token', $token)
            ->with(['vehicle.media', 'agency:id,slug,name,city,phone,whatsapp', 'returnAgency:id,slug,name,city', 'pickupPoint'])
            ->firstOrFail();
    }

    public function cancelByToken(string $token): WebReservation
    {
        $request = $this->findByToken($token);

        if (! $request->is_open) {
            throw ValidationException::withMessages(['status' => ['request_not_cancellable']]);
        }

        DB::transaction(function () use ($request) {
            $from = $request->status;
            $request->update(['status' => WebReservation::STATUS_CANCELLED, 'handled_at' => now()]);
            $request->events()->create([
                'type' => 'status_change',
                'meta' => ['from' => $from, 'to' => WebReservation::STATUS_CANCELLED, 'by' => 'client'],
            ]);
        });

        $this->notifier->requestCancelledByClient($request);

        return $request->fresh(['vehicle.media', 'agency', 'returnAgency', 'pickupPoint']);
    }

    /** @return array<string,int> code => quantity */
    public function normalizeExtras(array $extras): array
    {
        return collect($extras)
            ->filter(fn ($line) => is_array($line) && ! empty($line['code']))
            ->mapWithKeys(fn ($line) => [(string) $line['code'] => max(1, (int) ($line['quantity'] ?? 1))])
            ->all();
    }

    private function assertPeriod(Carbon $pickup, Carbon $return): void
    {
        $rules = $this->settings->getGroup('reservation');

        if ($pickup->lt(now()->addHours(config('website.min_lead_hours')))) {
            throw ValidationException::withMessages(['pickup_at' => ['pickup_too_soon']]);
        }

        $minHours = (int) ($rules['min_rental_hours'] ?? 24);
        if ($pickup->diffInMinutes($return) < $minHours * 60) {
            throw ValidationException::withMessages(['return_at' => ['rental_too_short']]);
        }

        $maxDays = (int) ($rules['max_rental_days'] ?? 90);
        if ($maxDays > 0 && $pickup->diffInDays($return) > $maxDays) {
            throw ValidationException::withMessages(['return_at' => ['rental_too_long']]);
        }
    }

    /**
     * The reference is derived from the highest existing one, so two
     * simultaneous submissions can compute the same value: retry on the
     * unique constraint instead of failing with a 500.
     */
    private function createWithUniqueReference(array $attributes): WebReservation
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($attributes) {
                    $request = WebReservation::create($attributes + ['reference' => WebReservation::generateReference()]);
                    $request->events()->create([
                        'type' => 'status_change',
                        'meta' => ['from' => null, 'to' => WebReservation::STATUS_NEW, 'by' => 'website'],
                    ]);

                    return $request;
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::REFERENCE_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }
}
