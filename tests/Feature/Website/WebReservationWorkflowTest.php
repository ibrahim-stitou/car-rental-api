<?php

namespace Tests\Feature\Website;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WebReservation;
use App\Modules\Notification\Notifications\AppNotification;
use App\Modules\Website\Notifications\WebReservationClientNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WebReservationWorkflowTest extends TestCase
{
    private Agency $agency;
    private Agency $otherAgency;
    private Vehicle $vehicle;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['website.turnstile.secret' => null]);

        $this->agency      = Agency::factory()->create(['show_on_website' => true]);
        $this->otherAgency = Agency::factory()->create(['show_on_website' => true]);
        $this->vehicle     = Vehicle::factory()->create([
            'agency_id' => $this->agency->id, 'category' => 'sedan', 'daily_rate' => 300,
            'show_on_website' => true, 'website_title' => ['fr' => 'Dacia Logan'],
        ]);

        $role = Role::firstOrCreate(['name' => 'website-manager', 'guard_name' => 'api']);
        $role->givePermissionTo(['view-website-requests', 'handle-website-requests', 'create-reservation', 'view-reservation']);

        $this->manager = User::factory()->create();
        $this->manager->assignRole($role);
        $this->manager->agencies()->attach($this->agency->id);
    }

    private function webRequest(array $attributes = []): WebReservation
    {
        return WebReservation::create([
            'reference'   => WebReservation::generateReference(),
            'vehicle_id'  => $this->vehicle->id,
            'agency_id'   => $this->agency->id,
            'first_name'  => 'Amine',
            'last_name'   => 'Alaoui',
            'email'       => 'amine@example.com',
            'phone'       => '+212 6 61 23 45 67',
            'driver_age'  => 30,
            'pickup_date' => now()->addDays(3)->setTime(10, 0),
            'return_date' => now()->addDays(6)->setTime(9, 0),
            'extras'      => [['code' => 'child_seat', 'quantity' => 1, 'pricing' => 'per_day', 'unit_price' => 30]],
            'status'      => WebReservation::STATUS_NEW,
            'locale'      => 'fr',
            ...$attributes,
        ]);
    }

    // ─── Visibility ───────────────────────────────────────────────────

    public function test_users_only_see_requests_of_their_agencies(): void
    {
        $mine  = $this->webRequest();
        $other = $this->webRequest(['agency_id' => $this->otherAgency->id]);

        $this->authAs($this->manager)->getJson('/api/v1/website/requests')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $mine->id);

        $this->authAs($this->manager)->getJson("/api/v1/website/requests/{$other->id}")->assertNotFound();

        $this->authAs($this->createSuperAdmin())->getJson('/api/v1/website/requests')->assertJsonPath('meta.total', 2);
    }

    public function test_users_without_permission_are_forbidden(): void
    {
        $this->authAs($this->createViewer())->getJson('/api/v1/website/requests')->assertForbidden();
    }

    // ─── Handling ─────────────────────────────────────────────────────

    public function test_first_contact_moves_the_request_to_contacted_and_takes_it_in_charge(): void
    {
        $request = $this->webRequest();

        $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/events", [
            'type' => 'call', 'outcome' => 'reached', 'body' => 'Client OK, passe demain avec son permis',
        ])->assertCreated()->assertJsonPath('data.status', 'contacted');

        $request->refresh();
        $this->assertNotNull($request->contacted_at);
        $this->assertSame($this->manager->id, $request->assigned_to);
        $this->assertSame(['call', 'status_change'], $request->events()->pluck('type')->sort()->values()->all());
    }

    public function test_a_note_does_not_count_as_a_contact(): void
    {
        $request = $this->webRequest();

        $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/events", ['type' => 'note', 'body' => 'À rappeler'])
            ->assertJsonPath('data.status', 'new');
    }

    public function test_convert_creates_the_reservation_with_the_request_values(): void
    {
        $request = $this->webRequest();
        $client  = Client::factory()->create();

        $response = $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/convert", ['client_id' => $client->id]);

        $response->assertCreated()->assertJsonPath('data.request.status', 'converted');

        $reservation = Reservation::findOrFail($response->json('data.reservation.id'));
        $this->assertSame($this->vehicle->id, $reservation->vehicle_id);
        $this->assertSame($client->id, $reservation->client_id);
        $this->assertEquals(300, $reservation->daily_rate);
        $this->assertSame(3, $reservation->total_days);
        $this->assertEquals(90, $reservation->additional_fees); // child seat 30 x 3 days
        $this->assertTrue($reservation->pickup_date->equalTo($request->pickup_date));
        $this->assertStringContainsString($request->reference, $reservation->notes);

        $request->refresh();
        $this->assertSame($reservation->id, $request->reservation_id);
        $this->assertSame($this->manager->id, $request->handled_by);

        Notification::assertSentTo(new AnonymousNotifiable, WebReservationClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'amine@example.com');

        // A converted request cannot be converted twice
        $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/convert", ['client_id' => $client->id])
            ->assertStatus(422);
    }

    public function test_convert_is_refused_on_a_conflict_and_the_request_stays_open(): void
    {
        $request = $this->webRequest();
        Reservation::factory()->create([
            'agency_id' => $this->agency->id, 'vehicle_id' => $this->vehicle->id, 'status' => 'confirmed',
            'pickup_date' => now()->addDays(4), 'return_date' => now()->addDays(10),
        ]);

        $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/convert", ['client_id' => Client::factory()->create()->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertSame('new', $request->fresh()->status);
    }

    public function test_convert_on_another_free_vehicle(): void
    {
        $request = $this->webRequest();
        Reservation::factory()->create([
            'agency_id' => $this->agency->id, 'vehicle_id' => $this->vehicle->id, 'status' => 'confirmed',
            'pickup_date' => now()->addDays(4), 'return_date' => now()->addDays(10),
        ]);
        $other = Vehicle::factory()->create(['agency_id' => $this->agency->id, 'category' => 'sedan', 'daily_rate' => 320]);

        $alternatives = $this->authAs($this->manager)->getJson("/api/v1/website/requests/{$request->id}/availability")
            ->assertJsonPath('data.available', false)
            ->json('data.alternatives');
        $this->assertContains($other->id, array_column($alternatives, 'id'));

        $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/convert", [
            'client_id' => Client::factory()->create()->id, 'vehicle_id' => $other->id,
        ])->assertCreated();

        $this->assertSame($other->id, $request->fresh()->vehicle_id);
    }

    public function test_reject_with_a_reason_and_notify_the_client(): void
    {
        $request = $this->webRequest();

        $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/reject", [
            'rejection_code' => 'vehicle_unavailable', 'reason' => 'Véhicule en maintenance', 'notify_client' => true,
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        Notification::assertSentTo(new AnonymousNotifiable, WebReservationClientNotification::class);

        $this->authAs($this->manager)->postJson("/api/v1/website/requests/{$request->id}/reject", ['rejection_code' => 'other', 'reason' => 'x'])
            ->assertStatus(422);
    }

    public function test_client_matches_ignore_phone_formatting(): void
    {
        $request = $this->webRequest();
        $match   = Client::factory()->create(['phone' => '0661-23-45-67', 'email' => 'autre@example.com']);
        Client::factory()->create(['phone' => '0600000000', 'email' => 'x@example.com']);

        $this->authAs($this->manager)->getJson("/api/v1/website/requests/{$request->id}/client-matches")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->id);
    }

    public function test_stats_count_late_first_contacts(): void
    {
        $this->webRequest();
        $late = $this->webRequest();
        WebReservation::whereKey($late->id)->update(['created_at' => now()->subHours(3)]);

        $this->authAs($this->manager)->getJson('/api/v1/website/requests/stats')
            ->assertOk()
            ->assertJsonPath('data.open', 2)
            ->assertJsonPath('data.late_first_contact', 1);
    }

    // ─── Notifications & expiry ───────────────────────────────────────

    public function test_a_website_request_notifies_the_agency_staff_and_the_client(): void
    {
        $this->postJson('/api/v1/public/reservation-requests', [
            'vehicle' => $this->vehicle->website_slug,
            'pickup_at' => now()->addDays(3)->setTime(10, 0)->toIso8601String(),
            'return_at' => now()->addDays(6)->setTime(9, 0)->toIso8601String(),
            'first_name' => 'Sara', 'last_name' => 'B', 'email' => 'sara@example.com', 'phone' => '+212600000000',
            'driver_age' => 28, 'consent' => true,
        ])->assertCreated();

        Notification::assertSentTo($this->manager, AppNotification::class);
        Notification::assertSentTo(new AnonymousNotifiable, WebReservationClientNotification::class);
    }

    public function test_admins_are_notified_when_nobody_in_the_agency_can_handle_requests(): void
    {
        $admin = $this->createSuperAdmin();
        $this->manager->agencies()->detach();

        $this->postJson('/api/v1/public/reservation-requests', [
            'vehicle' => $this->vehicle->website_slug,
            'pickup_at' => now()->addDays(3)->setTime(10, 0)->toIso8601String(),
            'return_at' => now()->addDays(6)->setTime(9, 0)->toIso8601String(),
            'first_name' => 'Sara', 'last_name' => 'B', 'email' => 'sara@example.com', 'phone' => '+212600000000',
            'driver_age' => 28, 'consent' => true,
        ])->assertCreated();

        Notification::assertSentTo($admin, AppNotification::class);
    }

    public function test_open_requests_expire_once_the_pickup_date_is_past(): void
    {
        $past      = $this->webRequest(['pickup_date' => now()->subHour(), 'return_date' => now()->addDays(2)]);
        $converted = $this->webRequest(['pickup_date' => now()->subHour(), 'return_date' => now()->addDays(2), 'status' => 'converted']);
        $future    = $this->webRequest();

        $this->artisan('website:expire-requests')->assertSuccessful();

        $this->assertSame('expired', $past->fresh()->status);
        $this->assertSame('converted', $converted->fresh()->status);
        $this->assertSame('new', $future->fresh()->status);
    }
}
