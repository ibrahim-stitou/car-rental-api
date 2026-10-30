<?php

namespace App\Modules\Website\Services;

use App\Models\Agency;
use App\Models\AgencyPickupPoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Modules\Website\Jobs\RevalidateWebsite;
use App\Modules\Website\Support\WebsiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Back-office management of what the public website shows. Publication is
 * only possible once the completeness checklist is satisfied, and a
 * published sheet must stay complete.
 */
class WebsiteCatalogService
{
    /** Website sheet fields copied between two identical vehicles. */
    public const COPYABLE_VEHICLE_FIELDS = [
        'website_title', 'website_short_description', 'website_long_description',
        'doors', 'luggage_large', 'luggage_small', 'has_ac', 'features',
        'min_driver_age', 'min_license_years', 'mileage_policy', 'mileage_limit_per_day', 'website_deposit_amount',
    ];

    public function __construct(protected PublicCatalogService $catalog) {}

    // ─── Checklists ─────────────────────────────────────────────────────────

    /**
     * @return array{complete: bool, score: int, missing: string[]}
     */
    public function vehicleChecklist(Vehicle $vehicle): array
    {
        $vehicle->loadMissing(['media', 'agency']);
        $photos = $vehicle->getMedia('photos');

        $checks = [
            'active'             => $vehicle->is_active && $vehicle->status !== 'out_of_service',
            'agency_published'   => (bool) $vehicle->agency?->show_on_website && $vehicle->agency?->is_active,
            'photos'             => $photos->count() >= config('website.min_vehicle_photos'),
            'cover'              => $photos->contains(fn (Media $m) => $m->getCustomProperty('is_cover')),
            'slug'               => filled($vehicle->website_slug),
            'specs'              => filled($vehicle->category) && filled($vehicle->transmission) && filled($vehicle->fuel_type) && $vehicle->seats > 0,
            'doors'              => $vehicle->doors > 0,
            'luggage'            => $vehicle->luggage_large !== null || $vehicle->luggage_small !== null,
            'price'              => $vehicle->website_price >= config('website.min_publish_price'),
            'deposit'            => $this->catalog->conditionsFor($vehicle, 'fr')['deposit_amount'] > 0,
        ];

        $checks += $this->translationChecks($vehicle, 'website_title', 'title');
        $checks += $this->translationChecks($vehicle, 'website_short_description', 'short_description');

        return $this->checklistResult($checks);
    }

    public function agencyChecklist(Agency $agency): array
    {
        $agency->loadMissing('media');

        $checks = [
            'active'        => $agency->is_active,
            'address'       => filled($agency->address) && filled($agency->city),
            'phone'         => filled($agency->phone),
            'coordinates'   => $agency->latitude !== null && $agency->longitude !== null,
            'opening_hours' => ! empty($agency->opening_hours),
            'photos'        => $agency->getMedia('photos')->isNotEmpty(),
        ];

        $checks += $this->translationChecks($agency, 'website_description', 'description');

        return $this->checklistResult($checks);
    }

    /** One check per website locale, e.g. title_fr, title_ar, title_en. */
    private function translationChecks($model, string $attribute, string $prefix): array
    {
        $missing = $model->missingTranslations($attribute);

        return collect(config('website.locales'))
            ->mapWithKeys(fn ($locale) => ["{$prefix}_{$locale}" => ! in_array($locale, $missing, true)])
            ->all();
    }

    private function checklistResult(array $checks): array
    {
        $missing = array_keys(array_filter($checks, fn ($ok) => ! $ok));
        $total   = count($checks);

        return [
            'complete' => $missing === [],
            'score'    => $total > 0 ? (int) round(100 * ($total - count($missing)) / $total) : 0,
            'missing'  => $missing,
        ];
    }

    /** 422 whose errors.checklist lists the missing item codes (title_ar, photos…). */
    private function assertComplete(array $checklist, string $message): void
    {
        if (! $checklist['complete']) {
            throw ValidationException::withMessages(['checklist' => $checklist['missing'], 'message' => [$message]]);
        }
    }

    /**
     * A published sheet may be edited as long as the edit does not remove
     * anything: items that were already missing (e.g. photos deleted since
     * publication) must not block fixing the rest of the sheet.
     */
    private function assertNothingRemoved(array $before, array $after, string $message): void
    {
        $removed = array_values(array_diff($after['missing'], $before['missing']));

        if ($removed !== []) {
            throw ValidationException::withMessages(['checklist' => $removed, 'message' => [$message]]);
        }
    }

    // ─── Vehicles ───────────────────────────────────────────────────────────

    public function vehicles(array $filters, ?User $user, int $perPage = 15): LengthAwarePaginator
    {
        return WebsiteAccess::scope(Vehicle::query(), $user)
            ->with(['agency:id,name,city,show_on_website,is_active', 'media'])
            ->when($filters['agency_id'] ?? null, fn (Builder $q, $v) => $q->where('agency_id', $v))
            ->when(isset($filters['published']), fn (Builder $q) => $q->where('show_on_website', (bool) $filters['published']))
            ->when(! isset($filters['include_inactive']), fn (Builder $q) => $q->where('is_active', true))
            ->when($filters['search'] ?? null, fn (Builder $q, $term) => $q->where(fn (Builder $s) => $s
                ->where('brand', 'like', "%{$term}%")
                ->orWhere('model', 'like', "%{$term}%")
                ->orWhere('registration_number', 'like', "%{$term}%")))
            ->orderByDesc('show_on_website')
            ->orderBy('website_sort_order')
            ->orderBy('brand')
            ->paginate(min($perPage, 100));
    }

    public function findVehicle(string $id, ?User $user): Vehicle
    {
        return WebsiteAccess::scope(Vehicle::query(), $user)->with(['agency', 'media'])->findOrFail($id);
    }

    public function updateVehicle(Vehicle $vehicle, array $data): Vehicle
    {
        $before = $vehicle->show_on_website ? $this->vehicleChecklist($vehicle) : null;
        $vehicle->fill($data);

        if ($before) {
            $this->assertNothingRemoved($before, $this->vehicleChecklist($vehicle), 'Un véhicule publié doit rester complet : dépubliez-le avant de retirer ces informations.');
        }

        $previousSlug = $vehicle->getOriginal('website_slug');
        $vehicle->save();

        $this->revalidateVehicle($vehicle, $previousSlug);

        return $vehicle->fresh(['agency', 'media']);
    }

    public function publishVehicle(Vehicle $vehicle): Vehicle
    {
        $this->assertComplete($this->vehicleChecklist($vehicle), 'Fiche incomplète : complétez les éléments manquants avant de publier.');

        $vehicle->forceFill(['show_on_website' => true, 'website_published_at' => $vehicle->website_published_at ?? now()])->save();
        $this->revalidateVehicle($vehicle);

        return $vehicle;
    }

    public function unpublishVehicle(Vehicle $vehicle): Vehicle
    {
        $vehicle->forceFill(['show_on_website' => false])->save();
        $this->revalidateVehicle($vehicle);

        return $vehicle;
    }

    /** Copies the website sheet (texts, equipment, conditions, optionally photos) of an identical vehicle. */
    public function copyVehicleSheet(Vehicle $target, Vehicle $source, bool $withPhotos): Vehicle
    {
        DB::transaction(function () use ($target, $source, $withPhotos) {
            $target->fill($source->only(self::COPYABLE_VEHICLE_FIELDS))->save();

            if ($withPhotos) {
                foreach ($source->websitePhotos() as $photo) {
                    $photo->copy($target, 'photos');
                }
            }
        });

        return $target->fresh(['agency', 'media']);
    }

    // ─── Agencies ───────────────────────────────────────────────────────────

    public function agencies(?User $user)
    {
        return WebsiteAccess::scope(Agency::query(), $user, 'id')
            ->with(['media', 'pickupPoints'])
            ->withCount(['vehicles as published_vehicles_count' => fn ($q) => $q->where('show_on_website', true)->where('is_active', true)])
            ->orderBy('website_sort_order')
            ->orderBy('name')
            ->get();
    }

    public function findAgency(string $id, ?User $user): Agency
    {
        return WebsiteAccess::scope(Agency::query(), $user, 'id')->with(['media', 'pickupPoints'])->findOrFail($id);
    }

    public function updateAgency(Agency $agency, array $data): Agency
    {
        $before = $agency->show_on_website ? $this->agencyChecklist($agency) : null;
        $agency->fill($data);

        if ($before) {
            $this->assertNothingRemoved($before, $this->agencyChecklist($agency), 'Une agence publiée doit rester complète : dépubliez-la avant de retirer ces informations.');
        }

        $previousSlug = $agency->getOriginal('slug');
        $agency->save();
        $this->revalidate(['agencies', "agency:{$agency->slug}", "agency:{$previousSlug}", 'vehicles']);

        return $agency->fresh(['media', 'pickupPoints']);
    }

    public function publishAgency(Agency $agency): Agency
    {
        $this->assertComplete($this->agencyChecklist($agency), 'Fiche agence incomplète : complétez les éléments manquants avant de publier.');

        $agency->forceFill(['show_on_website' => true])->save();
        $this->revalidate(['agencies', "agency:{$agency->slug}", 'vehicles', 'site']);

        return $agency;
    }

    /** Unpublishing an agency hides all of its vehicles from the website. */
    public function unpublishAgency(Agency $agency): Agency
    {
        $agency->forceFill(['show_on_website' => false])->save();
        $this->revalidate(['agencies', "agency:{$agency->slug}", 'vehicles', 'site']);

        return $agency;
    }

    public function savePickupPoint(Agency $agency, array $data, ?AgencyPickupPoint $point = null): AgencyPickupPoint
    {
        $point ??= new AgencyPickupPoint(['agency_id' => $agency->id]);
        $point->fill($data)->save();
        $this->revalidate(["agency:{$agency->slug}", 'vehicles']);

        return $point;
    }

    public function deletePickupPoint(Agency $agency, AgencyPickupPoint $point): void
    {
        $point->delete();
        $this->revalidate(["agency:{$agency->slug}", 'vehicles']);
    }

    // ─── Photos (vehicles and agencies) ─────────────────────────────────────

    /** @param UploadedFile[] $files */
    public function uploadPhotos(HasMedia $model, array $files): void
    {
        $minWidth = (int) config('website.min_photo_width');

        foreach ($files as $index => $file) {
            [$width] = @getimagesize($file->getRealPath()) ?: [0];
            if ($width < $minWidth) {
                throw ValidationException::withMessages(["photos.{$index}" => [
                    "Photo trop petite ({$width} px de large) : minimum {$minWidth} px pour un affichage net sur le site.",
                ]]);
            }
        }

        $hasCover = $model->getMedia('photos')->contains(fn (Media $m) => $m->getCustomProperty('is_cover'));

        foreach ($files as $index => $file) {
            $media = $model->uploadMedia($file, 'photos');
            if (! $hasCover && $index === 0) {
                $media->setCustomProperty('is_cover', true)->save();
                $hasCover = true;
            }
        }

        $this->revalidateModel($model);
    }

    /** @param int[] $mediaIds new order of the photos */
    public function reorderPhotos(HasMedia $model, array $mediaIds): void
    {
        $owned = $model->getMedia('photos')->pluck('id')->all();
        if (array_diff($mediaIds, $owned) !== [] || count($mediaIds) !== count($owned)) {
            throw ValidationException::withMessages(['media_ids' => ['La liste doit contenir exactement toutes les photos de la fiche.']]);
        }

        Media::setNewOrder($mediaIds);
        $this->revalidateModel($model);
    }

    public function updatePhoto(HasMedia $model, int $mediaId, array $data): Media
    {
        $media = $model->getMedia('photos')->firstWhere('id', $mediaId)
            ?? throw ValidationException::withMessages(['media_id' => ['Photo introuvable sur cette fiche.']]);

        DB::transaction(function () use ($model, $media, $data) {
            if (array_key_exists('alt', $data)) {
                $media->setCustomProperty('alt', $data['alt']);
            }

            if (! empty($data['is_cover'])) {
                foreach ($model->getMedia('photos') as $other) {
                    if ($other->id !== $media->id && $other->getCustomProperty('is_cover')) {
                        $other->forgetCustomProperty('is_cover')->save();
                    }
                }
                $media->setCustomProperty('is_cover', true);
            }

            $media->save();
        });

        $this->revalidateModel($model);

        return $media;
    }

    public function deletePhoto(HasMedia $model, int $mediaId): void
    {
        $media = $model->getMedia('photos')->firstWhere('id', $mediaId)
            ?? throw ValidationException::withMessages(['media_id' => ['Photo introuvable sur cette fiche.']]);

        if ($model->show_on_website) {
            $remaining = $model->getMedia('photos')->count() - 1;
            $required  = $model instanceof Vehicle ? config('website.min_vehicle_photos') : 1;
            if ($remaining < $required) {
                throw ValidationException::withMessages(['media_id' => ["Fiche publiée : au moins {$required} photo(s) requise(s). Ajoutez-en une autre avant de supprimer celle-ci."]]);
            }
        }

        $wasCover = (bool) $media->getCustomProperty('is_cover');
        $media->delete();

        if ($wasCover && ($next = $model->fresh()->getMedia('photos')->first())) {
            $next->setCustomProperty('is_cover', true)->save();
        }

        $this->revalidateModel($model);
    }

    // ─── Revalidation ───────────────────────────────────────────────────────

    public function revalidate(array $tags): void
    {
        RevalidateWebsite::dispatchAfterResponse(array_values(array_filter($tags, fn ($tag) => ! str_ends_with($tag, ':'))));
    }

    private function revalidateVehicle(Vehicle $vehicle, ?string $previousSlug = null): void
    {
        $this->revalidate(['vehicles', "vehicle:{$vehicle->website_slug}", "vehicle:{$previousSlug}", "agency:{$vehicle->agency?->slug}"]);
    }

    private function revalidateModel(HasMedia $model): void
    {
        $model instanceof Vehicle
            ? $this->revalidateVehicle($model)
            : $this->revalidate(['agencies', "agency:{$model->slug}"]);
    }
}
