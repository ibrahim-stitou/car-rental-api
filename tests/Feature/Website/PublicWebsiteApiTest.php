<?php

namespace Tests\Feature\Website;

use App\Models\Agency;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Models\WebReservation;
use App\Models\WebsiteExtra;
use App\Modules\Setting\Services\SettingService;
use Tests\TestCase;

class PublicWebsiteApiTest extends TestCase
{
    private Agency $agency;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();

        config(['website.api_key' => 'test-key', 'website.turnstile.secret' => null]);

        $this->agency = Agency::factory()->create([
            'name' => 'Itiban Tanger', 'city' => 'Tanger', 'show_on_website' => true,
            'latitude' => 35.7594651, 'longitude' => -5.8339543,
        ]);
        $this->vehicle = $this->publishedVehicle(['brand' => 'Dacia', 'model' => 'Logan', 'year' => 2025, 'daily_rate' => 300]);

        WebsiteExtra::create(['code' => 'child_seat', 'label' => ['fr' => 'Siège enfant', 'en' => 'Child seat'], 'pricing' => 'per_day', 'price' => 30, 'max_quantity' => 2, 'sort_order' => 0]);
        WebsiteExtra::create(['code' => 'full_tank', 'label' => ['fr' => 'Plein'], 'pricing' => 'per_rental', 'price' => 500, 'sort_order' => 1]);
    }

    private function publishedVehicle(array $attributes = []): Vehicle
    {
        return Vehicle::factory()->create([
            'agency_id' => $this->agency->id,
            'category' => 'sedan',
            'show_on_website' => true,
            'website_title' => ['fr' => 'Dacia Logan', 'ar' => 'داسيا لوغان', 'en' => 'Dacia Logan'],
            ...$attributes,
        ]);
    }

    private function period(int $fromDays = 3, int $toDays = 6): array
    {
        return [now()->addDays($fromDays)->setTime(10, 0)->toIso8601String(), now()->addDays($toDays)->setTime(9, 0)->toIso8601String()];
    }

    private function requestPayload(array $overrides = []): array
    {
        [$pickup, $return] = $this->period();

        return [
            'vehicle'    => $this->vehicle->website_slug,
            'pickup_at'  => $pickup,
            'return_at'  => $return,
            'first_name' => 'Amine',
            'last_name'  => 'Alaoui',
            'email'      => 'Amine@Example.com',
            'phone'      => '+212 600 000 000',
            'driver_age' => 30,
            'consent'    => true,
            'locale'     => 'fr',
            ...$overrides,
        ];
    }

    private function submit(array $payload, string $ip = '10.0.0.1')
    {
        return $this->withHeaders(['X-Website-Key' => 'test-key', 'X-Client-Ip' => $ip])
            ->postJson('/api/v1/public/reservation-requests', $payload);
    }

    // ─── CATALOGUE ────────────────────────────────────────────────────

    public function test_lists_only_published_vehicles_without_internal_fields(): void
    {
        Vehicle::factory()->create(['agency_id' => $this->agency->id, 'category' => 'sedan', 'show_on_website' => false]);
        $this->publishedVehicle(['is_active' => false]);

        $hiddenAgency = Agency::factory()->create(['show_on_website' => false]);
        Vehicle::factory()->create(['agency_id' => $hiddenAgency->id, 'category' => 'sedan', 'show_on_website' => true]);

        $response = $this->getJson('/api/v1/public/vehicles');

        $response->assertOk()->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.data.0.slug', $this->vehicle->website_slug)
            ->assertJsonPath('data.data.0.price_per_day', 300);

        $json = $response->getContent();
        $this->assertStringNotContainsString($this->vehicle->registration_number, $json);
        $this->assertStringNotContainsString($this->vehicle->vin, $json);
        $this->assertStringNotContainsString($this->vehicle->id, $json);
    }

    public function test_texts_follow_the_requested_locale(): void
    {
        $this->getJson('/api/v1/public/vehicles?locale=ar')->assertJsonPath('data.data.0.title', 'داسيا لوغان');
        $this->getJson('/api/v1/public/extras?locale=en')->assertJsonPath('data.0.label', 'Child seat');
        // Missing translation falls back to French
        $this->getJson('/api/v1/public/extras?locale=ar')->assertJsonPath('data.1.label', 'Plein');
    }

    public function test_a_zero_price_override_falls_back_to_the_daily_rate(): void
    {
        $this->vehicle->update(['website_price_override' => 0]);
        $this->getJson('/api/v1/public/vehicles')->assertJsonPath('data.data.0.price_per_day', 300);

        $this->vehicle->update(['website_price_override' => 250]);
        $this->getJson('/api/v1/public/vehicles')->assertJsonPath('data.data.0.price_per_day', 250);
    }

    public function test_vehicle_detail_by_slug_and_404_when_unpublished(): void
    {
        $this->getJson("/api/v1/public/vehicles/{$this->vehicle->website_slug}")
            ->assertOk()
            ->assertJsonPath('data.agency.slug', $this->agency->slug)
            ->assertJsonPath('data.conditions.min_driver_age', 21)
            ->assertJsonMissingPath('data.agency.ice')
            ->assertJsonMissingPath('data.agency.bank_rib');

        $this->vehicle->update(['show_on_website' => false]);
        $this->getJson("/api/v1/public/vehicles/{$this->vehicle->website_slug}")->assertNotFound();
    }

    public function test_search_on_a_period_flags_and_filters_booked_vehicles(): void
    {
        $free = $this->publishedVehicle(['model' => 'Sandero']);
        [$pickup, $return] = $this->period();

        Reservation::factory()->create([
            'agency_id' => $this->agency->id, 'vehicle_id' => $this->vehicle->id, 'status' => 'confirmed',
            'pickup_date' => now()->addDays(4), 'return_date' => now()->addDays(8),
        ]);

        $flags = collect($this->getJson('/api/v1/public/vehicles?' . http_build_query(['pickup_at' => $pickup, 'return_at' => $return]))->json('data.data'))
            ->pluck('available', 'slug');
        $this->assertFalse($flags[$this->vehicle->website_slug]);
        $this->assertTrue($flags[$free->website_slug]);

        $this->getJson('/api/v1/public/vehicles?' . http_build_query(['pickup_at' => $pickup, 'return_at' => $return, 'available_only' => 1]))
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.data.0.slug', $free->website_slug);
    }

    public function test_cancelled_reservations_do_not_block_the_vehicle(): void
    {
        Reservation::factory()->create([
            'agency_id' => $this->agency->id, 'vehicle_id' => $this->vehicle->id, 'status' => 'cancelled',
            'pickup_date' => now()->addDays(4), 'return_date' => now()->addDays(8),
        ]);
        [$pickup, $return] = $this->period();

        $this->getJson("/api/v1/public/vehicles/{$this->vehicle->website_slug}/quote?" . http_build_query(['pickup_at' => $pickup, 'return_at' => $return]))
            ->assertJsonPath('data.available', true);
    }

    public function test_quote_counts_started_days_extras_and_fee_notices(): void
    {
        [$pickup, $return] = $this->period(3, 6); // 71 hours => 3 days
        $other = Agency::factory()->create(['show_on_website' => true]);

        $this->getJson("/api/v1/public/vehicles/{$this->vehicle->website_slug}/quote?" . http_build_query([
            'pickup_at' => $pickup, 'return_at' => $return, 'delivery' => 1, 'return_agency' => $other->slug,
            'extras' => ['child_seat' => 5, 'full_tank' => 1], 'locale' => 'fr',
        ]))
            ->assertOk()
            ->assertJsonPath('data.days', 3)
            ->assertJsonPath('data.rental_total', 900)
            ->assertJsonPath('data.extras.0.quantity', 2) // capped to max_quantity
            ->assertJsonPath('data.extras_total', 680)     // 30 x 3 days x 2 + 500
            ->assertJsonPath('data.estimated_total', 1580)
            ->assertJsonPath('data.fees_may_apply', ['delivery' => true, 'one_way' => true])
            ->assertJsonCount(2, 'data.notices');
    }

    public function test_an_empty_translation_saved_as_a_list_reads_as_null(): void
    {
        WebsiteExtra::where('code', 'child_seat')->update(['description' => '[]']);

        $this->getJson('/api/v1/public/extras')
            ->assertOk()
            ->assertJsonPath('data.0.description', null);
    }

    public function test_prices_are_hidden_when_disabled_in_settings(): void
    {
        app(SettingService::class)->updateGroup('website', ['show_prices' => 'false']);

        $this->getJson('/api/v1/public/vehicles')->assertJsonPath('data.data.0.price_per_day', null);
    }

    public function test_agencies_never_expose_fiscal_or_bank_data(): void
    {
        $response = $this->getJson('/api/v1/public/agencies')->assertOk()->assertJsonPath('data.0.slug', $this->agency->slug);

        foreach (['ice', 'rc', 'tax_id', 'patente', 'bank_rib', 'bank_account', 'capital'] as $field) {
            $response->assertJsonMissingPath("data.0.{$field}");
        }
        $this->assertStringNotContainsString($this->agency->bank_rib, $response->getContent());
    }

    // ─── RESERVATION REQUESTS ─────────────────────────────────────────

    public function test_submit_creates_a_request_with_a_server_side_total(): void
    {
        $response = $this->submit($this->requestPayload([
            'extras' => [['code' => 'child_seat', 'quantity' => 1]],
            'estimated_total' => 1, // ignored: never trusted from the browser
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.estimated_total', 990) // 300 x 3 + 30 x 3
            ->assertJsonPath('data.can_cancel', true);

        $request = WebReservation::firstOrFail();
        $this->assertSame('amine@example.com', $request->email);
        $this->assertSame($this->agency->id, $request->agency_id);
        $this->assertSame('10.0.0.1', $request->ip_address);
        $this->assertSame('WEB-' . date('Y') . '-0001', $request->reference);
        $this->assertSame(1, $request->events()->where('type', 'status_change')->count());
        // Staff and client notifications are traced in the timeline
        $this->assertSame(['client_received', 'staff_new_request'], $request->events()->where('type', 'notification_sent')->pluck('outcome')->sort()->values()->all());
    }

    public function test_references_are_sequential(): void
    {
        $this->submit($this->requestPayload())->assertCreated();
        $this->submit($this->requestPayload(['email' => 'b@example.com']))->assertCreated();

        $this->assertSame(
            ['WEB-' . date('Y') . '-0001', 'WEB-' . date('Y') . '-0002'],
            WebReservation::orderBy('reference')->pluck('reference')->all()
        );
    }

    public function test_submit_is_refused_when_the_vehicle_is_booked(): void
    {
        Reservation::factory()->create([
            'agency_id' => $this->agency->id, 'vehicle_id' => $this->vehicle->id, 'status' => 'active',
            'pickup_date' => now()->addDays(2), 'return_date' => now()->addDays(4),
        ]);

        $this->submit($this->requestPayload())
            ->assertStatus(422)
            ->assertJsonPath('errors.vehicle.0', 'vehicle_unavailable');
    }

    public function test_submit_business_rules_return_stable_codes(): void
    {
        config(['website.rate_limits.submit_per_minute' => 50]);

        $this->submit($this->requestPayload(['pickup_at' => now()->addMinutes(30)->toIso8601String()]))
            ->assertJsonPath('errors.pickup_at.0', 'pickup_too_soon');

        $this->submit($this->requestPayload(['return_at' => now()->addDays(3)->setTime(15, 0)->toIso8601String()]))
            ->assertJsonPath('errors.return_at.0', 'rental_too_short');

        $this->submit($this->requestPayload(['driver_age' => 19]))
            ->assertJsonPath('errors.driver_age.0', 'driver_too_young');

        $this->submit($this->requestPayload(['pickup_point_id' => '00000000-0000-0000-0000-000000000000']))
            ->assertJsonPath('errors.pickup_point_id.0', 'pickup_point_invalid');

        $this->submit($this->requestPayload(['website' => 'http://spam.example']))
            ->assertJsonPath('errors.website.0', 'bot_detected');

        $this->submit($this->requestPayload(['consent' => false]))
            ->assertJsonPath('errors.consent.0', 'consent_required');

        $this->assertSame(0, WebReservation::count());
    }

    public function test_one_way_and_delivery_point_are_recorded(): void
    {
        $point = $this->agency->pickupPoints()->create(['name' => ['fr' => 'Aéroport'], 'type' => 'airport']);
        $returnAgency = Agency::factory()->create(['show_on_website' => true]);

        // The website sends delivery_requested with the chosen point and no free address
        $this->submit($this->requestPayload(['delivery_requested' => true, 'pickup_point_id' => $point->id, 'return_agency' => $returnAgency->slug]))
            ->assertCreated()
            ->assertJsonPath('data.pickup_point', 'Aéroport')
            ->assertJsonPath('data.delivery_requested', true)
            ->assertJsonPath('data.return_agency.slug', $returnAgency->slug);
    }

    public function test_delivery_needs_a_point_or_an_address(): void
    {
        $this->submit($this->requestPayload(['delivery_requested' => true]))
            ->assertStatus(422)
            ->assertJsonPath('errors.delivery_address.0', 'delivery_address_required');

        $this->submit($this->requestPayload(['delivery_requested' => true, 'delivery_address' => 'Hôtel Continental, Tanger']), '10.0.0.2')
            ->assertCreated()
            ->assertJsonPath('data.delivery_requested', true);
    }

    public function test_client_can_track_and_cancel_with_the_token_only(): void
    {
        $token = $this->submit($this->requestPayload())->json('data.tracking_token');

        $this->getJson("/api/v1/public/reservation-requests/{$token}")
            ->assertOk()
            ->assertJsonMissingPath('data.email')
            ->assertJsonMissingPath('data.phone');

        $this->postJson("/api/v1/public/reservation-requests/{$token}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/public/reservation-requests/{$token}/cancel")->assertStatus(422);
        $this->getJson('/api/v1/public/reservation-requests/unknown-token')->assertNotFound();
    }

    public function test_submissions_are_rate_limited_per_forwarded_ip(): void
    {
        config(['website.rate_limits.submit_per_minute' => 2]);

        $this->submit([], '10.1.1.1')->assertStatus(422);
        $this->submit([], '10.1.1.1')->assertStatus(422);
        $this->submit([], '10.1.1.1')->assertStatus(429)->assertHeader('Retry-After');

        // Another visitor behind the same website server is not affected
        $this->submit([], '10.1.1.2')->assertStatus(422);

        // Without the shared key the forwarded IP is ignored
        $this->flushHeaders()->withHeaders(['X-Client-Ip' => '10.1.1.1'])->postJson('/api/v1/public/reservation-requests', [])->assertStatus(422);
    }
}
