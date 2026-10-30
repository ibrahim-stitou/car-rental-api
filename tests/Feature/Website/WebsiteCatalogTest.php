<?php

namespace Tests\Feature\Website;

use App\Models\Agency;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WebsiteCatalogTest extends TestCase
{
    private const TEXTS = ['fr' => 'Dacia Logan', 'ar' => 'داسيا لوغان', 'en' => 'Dacia Logan'];

    private User $catalogAdmin;
    private Agency $agency;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->catalogAdmin   = $this->createSuperAdmin();
        $this->agency  = Agency::factory()->create(['show_on_website' => true]);
        $this->vehicle = Vehicle::factory()->create(['agency_id' => $this->agency->id, 'category' => 'sedan', 'daily_rate' => 300, 'seats' => 5]);
    }

    private function photos(int $count, int $width = 1600): array
    {
        return array_map(fn ($i) => UploadedFile::fake()->image("photo{$i}.jpg", $width, (int) ($width * 0.625)), range(1, $count));
    }

    private function completeSheet(): array
    {
        return [
            'website_title' => self::TEXTS,
            'website_short_description' => ['fr' => 'Économique', 'ar' => 'اقتصادية', 'en' => 'Economical'],
            'doors' => 4, 'luggage_large' => 2, 'luggage_small' => 1,
            'features' => ['bluetooth', 'usb'],
        ];
    }

    public function test_publication_requires_a_complete_checklist(): void
    {
        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/vehicles/{$this->vehicle->id}/publish")
            ->assertStatus(422)
            ->assertJsonPath('errors.checklist', fn ($missing) => in_array('photos', $missing) && in_array('title_ar', $missing) && in_array('doors', $missing));

        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/vehicles/{$this->vehicle->id}", $this->completeSheet())->assertOk();
        $this->authAs($this->catalogAdmin)->post("/api/v1/website/vehicles/{$this->vehicle->id}/photos", ['photos' => $this->photos(4)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.is_cover', true);

        $this->authAs($this->catalogAdmin)->getJson("/api/v1/website/vehicles/{$this->vehicle->id}")
            ->assertJsonPath('data.checklist.complete', true)
            ->assertJsonPath('data.checklist.score', 100);

        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/vehicles/{$this->vehicle->id}/publish")->assertOk()->assertJsonPath('data.show_on_website', true);
        $this->getJson('/api/v1/public/vehicles')->assertJsonPath('data.meta.total', 1);
    }

    public function test_a_placeholder_price_blocks_publication(): void
    {
        $this->vehicle->update(['daily_rate' => 0.10]);

        $checklist = $this->authAs($this->catalogAdmin)->getJson("/api/v1/website/vehicles/{$this->vehicle->id}")->json('data.checklist.missing');
        $this->assertContains('price', $checklist);
    }

    public function test_small_photos_are_refused(): void
    {
        $this->authAs($this->catalogAdmin)->post("/api/v1/website/vehicles/{$this->vehicle->id}/photos", ['photos' => $this->photos(1, 800)], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photos.0');
    }

    public function test_a_published_sheet_must_stay_complete(): void
    {
        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/vehicles/{$this->vehicle->id}", $this->completeSheet());
        $this->authAs($this->catalogAdmin)->post("/api/v1/website/vehicles/{$this->vehicle->id}/photos", ['photos' => $this->photos(4)], ['Accept' => 'application/json']);
        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/vehicles/{$this->vehicle->id}/publish")->assertOk();

        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/vehicles/{$this->vehicle->id}", ['website_title' => ['fr' => 'Dacia', 'ar' => '', 'en' => 'Dacia']])
            ->assertStatus(422)
            ->assertJsonPath('errors.checklist', ['title_ar']);

        $photoId = $this->vehicle->fresh()->getMedia('photos')->first()->id;
        $this->authAs($this->catalogAdmin)->deleteJson("/api/v1/website/vehicles/{$this->vehicle->id}/photos/{$photoId}")->assertStatus(422);
    }

    public function test_an_already_incomplete_published_sheet_can_still_be_edited(): void
    {
        // Published before the checklist existed: no photo, no translation
        $this->vehicle->update(['show_on_website' => true]);

        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/vehicles/{$this->vehicle->id}", ['doors' => 5])
            ->assertOk()
            ->assertJsonPath('data.doors', 5);

        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/vehicles/{$this->vehicle->id}", ['doors' => null])
            ->assertStatus(422)
            ->assertJsonPath('errors.checklist', ['doors']);
    }

    public function test_the_vehicle_form_can_no_longer_publish_directly(): void
    {
        $this->authAs($this->catalogAdmin)->putJson("/api/v1/vehicles/{$this->vehicle->id}", ['show_on_website' => true, 'color' => 'Noir']);

        $this->assertFalse($this->vehicle->fresh()->show_on_website);
    }

    public function test_photos_can_be_reordered_and_the_cover_changed(): void
    {
        $ids = $this->authAs($this->catalogAdmin)->post("/api/v1/website/vehicles/{$this->vehicle->id}/photos", ['photos' => $this->photos(3)], ['Accept' => 'application/json'])
            ->json('data.*.id');

        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/vehicles/{$this->vehicle->id}/photos/{$ids[2]}", ['is_cover' => true, 'alt' => 'Vue avant'])
            ->assertOk()
            ->assertJsonPath('data.0.id', $ids[2])
            ->assertJsonPath('data.0.alt', 'Vue avant');

        $covers = $this->vehicle->fresh()->getMedia('photos')->filter(fn ($m) => $m->getCustomProperty('is_cover'));
        $this->assertCount(1, $covers);

        $this->authAs($this->catalogAdmin)->putJson("/api/v1/website/vehicles/{$this->vehicle->id}/photos/order", ['media_ids' => [$ids[1], $ids[0], $ids[2]]])->assertOk();
        $this->assertSame([$ids[1], $ids[0], $ids[2]], $this->vehicle->fresh()->getMedia('photos')->sortBy('order_column')->pluck('id')->values()->all());

        $this->authAs($this->catalogAdmin)->putJson("/api/v1/website/vehicles/{$this->vehicle->id}/photos/order", ['media_ids' => [$ids[0]]])->assertStatus(422);
    }

    public function test_the_sheet_of_an_identical_vehicle_can_be_copied(): void
    {
        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/vehicles/{$this->vehicle->id}", $this->completeSheet());
        $this->authAs($this->catalogAdmin)->post("/api/v1/website/vehicles/{$this->vehicle->id}/photos", ['photos' => $this->photos(4)], ['Accept' => 'application/json']);
        $twin = Vehicle::factory()->create(['agency_id' => $this->agency->id, 'category' => 'sedan', 'daily_rate' => 300]);

        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/vehicles/{$twin->id}/copy-from/{$this->vehicle->id}", ['with_photos' => true])
            ->assertOk()
            ->assertJsonPath('data.website_title.fr', self::TEXTS['fr'])
            ->assertJsonPath('data.website_title.ar', self::TEXTS['ar'])
            ->assertJsonCount(4, 'data.photos')
            ->assertJsonPath('data.checklist.complete', true);

        $this->assertNotSame($twin->fresh()->website_slug, $this->vehicle->fresh()->website_slug);
    }

    public function test_agency_publication_checklist_and_unpublishing_hides_its_vehicles(): void
    {
        $agency = Agency::factory()->create(['show_on_website' => false]);

        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/agencies/{$agency->id}/publish")
            ->assertStatus(422)
            ->assertJsonPath('errors.checklist', fn ($missing) => in_array('coordinates', $missing) && in_array('opening_hours', $missing));

        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/agencies/{$agency->id}", [
            'latitude' => 35.76, 'longitude' => -5.83,
            'opening_hours' => ['monday' => [['open' => '08:30', 'close' => '19:00']]],
            'website_description' => ['fr' => 'Agence', 'ar' => 'وكالة', 'en' => 'Agency'],
        ])->assertOk();
        $this->authAs($this->catalogAdmin)->post("/api/v1/website/agencies/{$agency->id}/photos", ['photos' => $this->photos(1)], ['Accept' => 'application/json'])->assertOk();
        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/agencies/{$agency->id}/publish")->assertOk();

        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/agencies/{$agency->id}/pickup-points", ['name' => ['fr' => 'Aéroport'], 'type' => 'airport'])->assertCreated();
        $this->getJson("/api/v1/public/agencies/{$agency->slug}")->assertOk()->assertJsonPath('data.pickup_points.0.name', 'Aéroport');

        $this->authAs($this->catalogAdmin)->postJson("/api/v1/website/agencies/{$agency->id}/unpublish")->assertOk();
        $this->getJson("/api/v1/public/agencies/{$agency->slug}")->assertNotFound();
    }

    public function test_translated_content_and_conditions_reach_the_public_site(): void
    {
        $this->authAs($this->catalogAdmin)->putJson('/api/v1/website/content', [
            'title' => ['fr' => 'Location de voitures', 'ar' => 'كراء السيارات', 'en' => 'Car rental'],
            'show_prices' => true,
        ])->assertOk();

        $this->authAs($this->catalogAdmin)->putJson('/api/v1/website/conditions', ['min_driver_age' => 23])->assertOk();

        $this->getJson('/api/v1/public/site?locale=ar')
            ->assertJsonPath('data.website.title', 'كراء السيارات')
            ->assertJsonPath('data.conditions.min_driver_age', 23);
    }

    public function test_extras_crud(): void
    {
        $id = $this->authAs($this->catalogAdmin)->postJson('/api/v1/website/extras', [
            'code' => 'wifi', 'label' => ['fr' => 'Wi-Fi'], 'pricing' => 'per_day', 'price' => 25,
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/public/extras')->assertJsonPath('data.0.code', 'wifi');

        $this->authAs($this->catalogAdmin)->patchJson("/api/v1/website/extras/{$id}", ['is_active' => false])->assertOk();
        $this->getJson('/api/v1/public/extras')->assertJsonCount(0, 'data');
    }

    public function test_catalogue_requires_its_permission(): void
    {
        $this->authAs($this->createAgent())->getJson('/api/v1/website/vehicles')->assertForbidden();
    }
}
