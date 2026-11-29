<?php

namespace Tests\Feature\Analytics;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Expense;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\Vehicle;
use App\Models\Vignette;
use Tests\TestCase;

class FinanceAnalyticsTest extends TestCase
{
    private Agency $agency;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agency  = Agency::factory()->create();
        $this->vehicle = Vehicle::factory()->create([
            'agency_id' => $this->agency->id, 'status' => 'available',
            'purchase_date' => now()->subYear()->toDateString(), 'purchase_price' => 100000,
        ]);
    }

    private function paidReservation(float $amount, string $date): Reservation
    {
        $reservation = Reservation::factory()->create([
            'agency_id' => $this->agency->id, 'vehicle_id' => $this->vehicle->id,
            'client_id' => Client::factory()->create()->id,
            'status' => 'completed', 'total_amount' => $amount,
            'pickup_date' => now()->parse($date)->subDays(3), 'return_date' => now()->parse($date),
        ]);
        ReservationPayment::create(['reservation_id' => $reservation->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => $date]);

        return $reservation;
    }

    // ─── Reservation: the car must belong to the agency ───────────────────

    public function test_reservation_refuses_a_vehicle_of_another_agency(): void
    {
        $other = Vehicle::factory()->create(['agency_id' => Agency::factory()->create()->id, 'status' => 'available']);

        $this->authAs($this->createSuperAdmin())->postJson('/api/v1/reservations', [
            'agency_id' => $this->agency->id, 'vehicle_id' => $other->id,
            'client_id' => Client::factory()->create()->id,
            'pickup_date' => now()->addDay()->toDateTimeString(), 'return_date' => now()->addDays(4)->toDateTimeString(),
            'pickup_location' => 'Agence', 'return_location' => 'Agence', 'daily_rate' => 300, 'payment_method' => 'cash',
        ])->assertStatus(422)->assertJsonValidationErrors('vehicle_id');
    }

    // ─── Cost records linked to an expense ────────────────────────────────

    public function test_vignette_can_be_recorded_as_an_expense_that_follows_it(): void
    {
        $user = $this->createSuperAdmin();
        $payload = [
            'vehicle_id' => $this->vehicle->id, 'year' => (int) date('Y'),
            'issue_date' => now()->toDateString(), 'expiry_date' => now()->addYear()->toDateString(),
            'amount' => 700, 'payment_method' => 'cash', 'create_expense' => true,
        ];

        $id = $this->authAs($user)->postJson('/api/v1/vignettes', $payload)->assertStatus(201)->json('data.id');
        $vignette = Vignette::findOrFail($id);
        $this->assertNotNull($vignette->expense_id);
        $this->assertDatabaseHas('expenses', ['id' => $vignette->expense_id, 'vehicle_id' => $this->vehicle->id, 'category' => 'vignette', 'amount' => 700]);

        // The expense follows the amount, and goes away with the vignette
        $this->authAs($user)->putJson("/api/v1/vignettes/{$id}", ['amount' => 850])->assertOk();
        $this->assertDatabaseHas('expenses', ['id' => $vignette->expense_id, 'amount' => 850]);

        $this->authAs($user)->deleteJson("/api/v1/vignettes/{$id}")->assertOk();
        $this->assertSoftDeleted('expenses', ['id' => $vignette->expense_id]);
    }

    public function test_vignette_without_the_option_creates_no_expense(): void
    {
        $this->authAs($this->createSuperAdmin())->postJson('/api/v1/vignettes', [
            'vehicle_id' => $this->vehicle->id, 'year' => (int) date('Y'),
            'issue_date' => now()->toDateString(), 'expiry_date' => now()->addYear()->toDateString(), 'amount' => 700,
        ])->assertStatus(201);

        $this->assertSame(0, Expense::where('vehicle_id', $this->vehicle->id)->count());
    }

    // ─── Analytics ────────────────────────────────────────────────────────

    public function test_vehicle_balance_measures_payback_against_the_purchase_price(): void
    {
        $this->paidReservation(30000, now()->subMonths(2)->toDateString());
        Expense::create(['vehicle_id' => $this->vehicle->id, 'agency_id' => $this->agency->id, 'title' => 'Vidange', 'category' => 'maintenance', 'amount' => 10000, 'expense_date' => now()->subMonth()->toDateString()]);

        $this->authAs($this->createSuperAdmin())->getJson("/api/v1/analytics/vehicles/{$this->vehicle->id}")
            ->assertOk()
            ->assertJsonPath('data.balance.revenue', 30000)
            ->assertJsonPath('data.balance.expenses', 10000)
            ->assertJsonPath('data.balance.net', 20000)
            ->assertJsonPath('data.balance.payback_percent', 20)
            ->assertJsonPath('data.balance.remaining_to_payback', 80000)
            ->assertJsonPath('data.balance.expenses_by_category.0.category', 'maintenance');
    }

    public function test_overview_splits_cash_in_out_and_investments_for_the_period(): void
    {
        $this->paidReservation(5000, now()->toDateString());
        Expense::create(['vehicle_id' => $this->vehicle->id, 'agency_id' => $this->agency->id, 'title' => 'Pneus', 'category' => 'repair', 'amount' => 1200, 'expense_date' => now()->toDateString()]);
        Vehicle::factory()->create(['agency_id' => $this->agency->id, 'purchase_date' => now()->toDateString(), 'purchase_price' => 90000]);

        $this->authAs($this->createSuperAdmin())
            ->getJson('/api/v1/analytics/overview?' . http_build_query(['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString(), 'agency_id' => $this->agency->id]))
            ->assertOk()
            ->assertJsonPath('data.cash.cash_in', 5000)
            ->assertJsonPath('data.cash.cash_out', 1200)
            ->assertJsonPath('data.cash.investments', 90000)
            ->assertJsonPath('data.cash.net', -86200)
            ->assertJsonStructure(['data' => ['monthly', 'receivables' => ['buckets'], 'upcoming', 'activity', 'expenses', 'revenue', 'fleet' => ['summary'], 'alerts']]);
    }

    public function test_analytics_require_authentication(): void
    {
        $this->getJson('/api/v1/analytics/fleet')->assertStatus(401);
    }
}
