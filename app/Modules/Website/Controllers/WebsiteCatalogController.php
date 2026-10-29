<?php

namespace App\Modules\Website\Controllers;

use App\Core\Http\Controllers\BaseController;
use App\Models\AgencyPickupPoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Modules\Website\Resources\WebsiteAgencyResource;
use App\Modules\Website\Resources\WebsiteVehicleResource;
use App\Modules\Website\Services\WebsiteCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the public website shows: vehicle sheets, agencies, photos, pickup
 * points. Publication requires a complete checklist (see WebsiteCatalogService).
 */
class WebsiteCatalogController extends BaseController
{
    private const TEXT = 'nullable|array:fr,ar,en';
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function __construct(protected WebsiteCatalogService $service) {}

    // ─── Vehicles ───────────────────────────────────────────────────────────

    /**
     * @OA\Get(path="/website/vehicles", summary="Fiches web des véhicules (avec checklist)", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="agency_id", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="published", in="query", @OA\Schema(type="boolean")),
     *   @OA\Parameter(name="search", in="query", @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function vehicles(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'agency_id'        => 'nullable|uuid',
            'published'        => 'nullable|boolean',
            'include_inactive' => 'nullable|boolean',
            'search'           => 'nullable|string|max:100',
            'per_page'         => 'nullable|integer|min:1|max:100',
        ]);

        return $this->paginated($this->service->vehicles($filters, $this->user(), (int) ($filters['per_page'] ?? 15)), WebsiteVehicleResource::class);
    }

    public function vehicle(string $id): JsonResponse
    {
        return $this->success(new WebsiteVehicleResource($this->service->findVehicle($id, $this->user())));
    }

    /**
     * @OA\Patch(path="/website/vehicles/{id}", summary="Modifier la fiche web d'un véhicule", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success"),
     *   @OA\Response(response=422, description="Validation / fiche publiée incomplète (errors.checklist)")
     * )
     */
    public function updateVehicle(Request $request, string $id): JsonResponse
    {
        $vehicle = $this->service->findVehicle($id, $this->user());

        $data = $request->validate([
            'website_slug'              => ['sometimes', 'required', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('vehicles', 'website_slug')->ignore($vehicle->id)],
            'website_title'             => self::TEXT,
            'website_title.*'           => 'nullable|string|max:120',
            'website_short_description' => self::TEXT,
            'website_short_description.*' => 'nullable|string|max:300',
            'website_long_description'  => self::TEXT,
            'website_long_description.*' => 'nullable|string|max:5000',
            'doors'                     => 'nullable|integer|min:1|max:9',
            'luggage_large'             => 'nullable|integer|min:0|max:20',
            'luggage_small'             => 'nullable|integer|min:0|max:20',
            'has_ac'                    => 'nullable|boolean',
            'features'                  => 'nullable|array',
            'features.*'                => ['string', Rule::in(Vehicle::FEATURES)],
            'website_featured'          => 'nullable|boolean',
            'website_sort_order'        => 'nullable|integer|min:0|max:100000',
            'website_price_override'    => 'nullable|numeric|min:0',
            'website_deposit_amount'    => 'nullable|numeric|min:0',
            'min_driver_age'            => 'nullable|integer|min:18|max:99',
            'min_license_years'         => 'nullable|integer|min:0|max:50',
            'mileage_policy'            => 'nullable|in:unlimited,limited',
            'mileage_limit_per_day'     => 'nullable|required_if:mileage_policy,limited|integer|min:1',
        ]);

        return $this->success(new WebsiteVehicleResource($this->service->updateVehicle($vehicle, $data)), 'Fiche web enregistrée');
    }

    /**
     * @OA\Post(path="/website/vehicles/{id}/publish", summary="Publier un véhicule sur le site (checklist complète requise)", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Published"),
     *   @OA\Response(response=422, description="errors.checklist = éléments manquants")
     * )
     */
    public function publishVehicle(string $id): JsonResponse
    {
        $vehicle = $this->service->publishVehicle($this->service->findVehicle($id, $this->user()));

        return $this->success(new WebsiteVehicleResource($vehicle->fresh(['agency', 'media'])), 'Véhicule publié sur le site');
    }

    public function unpublishVehicle(string $id): JsonResponse
    {
        $vehicle = $this->service->unpublishVehicle($this->service->findVehicle($id, $this->user()));

        return $this->success(new WebsiteVehicleResource($vehicle->fresh(['agency', 'media'])), 'Véhicule retiré du site');
    }

    /**
     * @OA\Post(path="/website/vehicles/{id}/copy-from/{sourceId}", summary="Copier la fiche web d'un véhicule identique", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Parameter(name="sourceId", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\RequestBody(@OA\JsonContent(@OA\Property(property="with_photos", type="boolean"))),
     *   @OA\Response(response=200, description="Copied")
     * )
     */
    public function copyVehicle(Request $request, string $id, string $sourceId): JsonResponse
    {
        $data   = $request->validate(['with_photos' => 'nullable|boolean']);
        $target = $this->service->findVehicle($id, $this->user());
        $source = $this->service->findVehicle($sourceId, $this->user());

        if ($target->is($source)) {
            return $this->error('Choisissez un autre véhicule comme source.', 422);
        }

        return $this->success(
            new WebsiteVehicleResource($this->service->copyVehicleSheet($target, $source, (bool) ($data['with_photos'] ?? true))),
            'Fiche copiée'
        );
    }

    // ─── Agencies ───────────────────────────────────────────────────────────

    public function agencies(): JsonResponse
    {
        return $this->success(WebsiteAgencyResource::collection($this->service->agencies($this->user())));
    }

    public function agency(string $id): JsonResponse
    {
        return $this->success(new WebsiteAgencyResource($this->service->findAgency($id, $this->user())));
    }

    /**
     * @OA\Patch(path="/website/agencies/{id}", summary="Modifier la présentation web d'une agence", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function updateAgency(Request $request, string $id): JsonResponse
    {
        $agency = $this->service->findAgency($id, $this->user());

        $data = $request->validate([
            'slug'                  => ['sometimes', 'required', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('agencies', 'slug')->ignore($agency->id)],
            'website_description'   => self::TEXT,
            'website_description.*' => 'nullable|string|max:3000',
            'latitude'              => 'nullable|numeric|between:-90,90',
            'longitude'             => 'nullable|numeric|between:-180,180',
            'google_maps_url'       => 'nullable|url|max:500',
            'whatsapp'              => 'nullable|string|max:30',
            'opening_hours'         => ['nullable', 'array:' . implode(',', self::DAYS)],
            'opening_hours.*'       => 'array|max:3',
            'opening_hours.*.*.open'  => 'required|date_format:H:i',
            'opening_hours.*.*.close' => 'required|date_format:H:i',
            'services'              => 'nullable|array',
            'services.*'            => 'string|max:50',
            'website_sort_order'    => 'nullable|integer|min:0|max:100000',
        ]);

        return $this->success(new WebsiteAgencyResource($this->service->updateAgency($agency, $data)), 'Présentation enregistrée');
    }

    public function publishAgency(string $id): JsonResponse
    {
        $agency = $this->service->publishAgency($this->service->findAgency($id, $this->user()));

        return $this->success(new WebsiteAgencyResource($agency->fresh(['media', 'pickupPoints'])), 'Agence publiée sur le site');
    }

    public function unpublishAgency(string $id): JsonResponse
    {
        $agency = $this->service->unpublishAgency($this->service->findAgency($id, $this->user()));

        return $this->success(new WebsiteAgencyResource($agency->fresh(['media', 'pickupPoints'])), 'Agence retirée du site (ses véhicules ne sont plus visibles)');
    }

    public function storePickupPoint(Request $request, string $id): JsonResponse
    {
        $agency = $this->service->findAgency($id, $this->user());
        $point  = $this->service->savePickupPoint($agency, $this->pickupPointData($request));

        return $this->created($point, 'Point de livraison ajouté');
    }

    public function updatePickupPoint(Request $request, string $id, string $pointId): JsonResponse
    {
        $agency = $this->service->findAgency($id, $this->user());
        $point  = AgencyPickupPoint::where('agency_id', $agency->id)->findOrFail($pointId);

        return $this->success($this->service->savePickupPoint($agency, $this->pickupPointData($request, true), $point), 'Point de livraison modifié');
    }

    public function destroyPickupPoint(string $id, string $pointId): JsonResponse
    {
        $agency = $this->service->findAgency($id, $this->user());
        $this->service->deletePickupPoint($agency, AgencyPickupPoint::where('agency_id', $agency->id)->findOrFail($pointId));

        return $this->success(null, 'Point de livraison supprimé');
    }

    private function pickupPointData(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'name'       => "{$required}|array:fr,ar,en",
            'name.fr'    => "{$required}|string|max:150",
            'name.ar'    => 'nullable|string|max:150',
            'name.en'    => 'nullable|string|max:150',
            'type'       => ['sometimes', Rule::in(AgencyPickupPoint::TYPES)],
            'address'    => 'nullable|string|max:255',
            'latitude'   => 'nullable|numeric|between:-90,90',
            'longitude'  => 'nullable|numeric|between:-180,180',
            'is_active'  => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);
    }

    // ─── Photos ─────────────────────────────────────────────────────────────

    /**
     * @OA\Post(path="/website/{type}/{id}/photos", summary="Ajouter des photos (≥ 1200 px de large)", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="type", in="path", required=true, @OA\Schema(type="string", enum={"vehicles","agencies"})),
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Uploaded")
     * )
     */
    public function uploadPhotos(Request $request, string $type, string $id): JsonResponse
    {
        $request->validate(['photos' => 'required|array|max:15', 'photos.*' => 'image|mimes:jpeg,png,webp|max:8192']);

        $model = $this->photoOwner($type, $id);
        $this->service->uploadPhotos($model, $request->file('photos'));

        return $this->photosResponse($model, 'Photos ajoutées');
    }

    public function reorderPhotos(Request $request, string $type, string $id): JsonResponse
    {
        $data  = $request->validate(['media_ids' => 'required|array|min:1', 'media_ids.*' => 'integer|distinct']);
        $model = $this->photoOwner($type, $id);
        $this->service->reorderPhotos($model, $data['media_ids']);

        return $this->photosResponse($model, 'Ordre des photos enregistré');
    }

    public function updatePhoto(Request $request, string $type, string $id, int $mediaId): JsonResponse
    {
        $data  = $request->validate(['alt' => 'nullable|string|max:150', 'is_cover' => 'nullable|boolean']);
        $model = $this->photoOwner($type, $id);
        $this->service->updatePhoto($model, $mediaId, $data);

        return $this->photosResponse($model, 'Photo modifiée');
    }

    public function deletePhoto(string $type, string $id, int $mediaId): JsonResponse
    {
        $model = $this->photoOwner($type, $id);
        $this->service->deletePhoto($model, $mediaId);

        return $this->photosResponse($model, 'Photo supprimée');
    }

    private function photoOwner(string $type, string $id)
    {
        return $type === 'vehicles'
            ? $this->service->findVehicle($id, $this->user())
            : $this->service->findAgency($id, $this->user());
    }

    private function photosResponse($model, string $message): JsonResponse
    {
        $model = $model->fresh(['media']);
        $photos = ($model instanceof Vehicle ? $model->websitePhotos() : $model->getMedia('photos')->sortBy('order_column')->values())
            ->map(fn ($media) => WebsiteVehicleResource::photo($media))->values();

        return $this->success($photos, $message);
    }

    private function user(): User
    {
        return auth('api')->user();
    }
}
