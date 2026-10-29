<?php

namespace App\Modules\Website\Controllers;

use App\Core\Http\Controllers\BaseController;
use App\Modules\Website\Requests\StoreWebReservationRequest;
use App\Modules\Website\Resources\PublicAgencyResource;
use App\Modules\Website\Resources\PublicExtraResource;
use App\Modules\Website\Resources\PublicReservationRequestResource;
use App\Modules\Website\Resources\PublicVehicleDetailResource;
use App\Modules\Website\Resources\PublicVehicleResource;
use App\Modules\Website\Services\PublicCatalogService;
use App\Modules\Website\Services\ReservationRequestService;
use App\Modules\Website\Support\Translations;
use App\Modules\Website\Support\WebsiteClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public website API (no authentication). Every route is rate limited per
 * visitor IP; texts are returned in the locale asked with ?locale=fr|ar|en.
 */
class PublicWebsiteController extends BaseController
{
    public function __construct(
        protected PublicCatalogService $catalog,
        protected ReservationRequestService $requests,
    ) {}

    /**
     * @OA\Get(path="/public/site", summary="Société, contenu du site et conditions de location", tags={"Public"},
     *   @OA\Parameter(name="locale", in="query", @OA\Schema(type="string", enum={"fr","ar","en"})),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function site(Request $request): JsonResponse
    {
        return $this->success($this->catalog->siteSettings(WebsiteClient::locale($request)));
    }

    /**
     * @OA\Get(path="/public/vehicles", summary="Recherche de véhicules publiés", tags={"Public"},
     *   @OA\Parameter(name="agency", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="pickup_at", in="query", @OA\Schema(type="string", format="date-time")),
     *   @OA\Parameter(name="return_at", in="query", @OA\Schema(type="string", format="date-time")),
     *   @OA\Parameter(name="available_only", in="query", @OA\Schema(type="boolean")),
     *   @OA\Parameter(name="category", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="transmission", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="fuel_type", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="seats", in="query", @OA\Schema(type="integer")),
     *   @OA\Parameter(name="price_min", in="query", @OA\Schema(type="number")),
     *   @OA\Parameter(name="price_max", in="query", @OA\Schema(type="number")),
     *   @OA\Parameter(name="featured", in="query", @OA\Schema(type="boolean")),
     *   @OA\Parameter(name="sort", in="query", @OA\Schema(type="string", enum={"recommended","price_asc","price_desc","newest"})),
     *   @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer", default=12)),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function vehicles(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'agency'         => 'nullable|string|max:255',
            'pickup_at'      => 'nullable|required_with:return_at|date',
            'return_at'      => 'nullable|required_with:pickup_at|date|after:pickup_at',
            'available_only' => 'nullable|boolean',
            'category'       => 'nullable',
            'category.*'     => 'string|max:30',
            'transmission'   => 'nullable|in:manual,automatic',
            'fuel_type'      => 'nullable',
            'fuel_type.*'    => 'string|max:30',
            'seats'          => 'nullable|integer|min:1|max:20',
            'price_min'      => 'nullable|numeric|min:0',
            'price_max'      => 'nullable|numeric|min:0',
            'featured'       => 'nullable|boolean',
            'sort'           => 'nullable|in:' . implode(',', PublicCatalogService::SORTS),
            'per_page'       => 'nullable|integer|min:1|max:48',
        ]);

        $page = $this->catalog->searchVehicles($filters, (int) ($filters['per_page'] ?? 12));

        return $this->success([
            'data' => PublicVehicleResource::collection($page->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    /**
     * @OA\Get(path="/public/vehicles/{slug}", summary="Fiche d'un véhicule", tags={"Public"},
     *   @OA\Parameter(name="slug", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success"),
     *   @OA\Response(response=404, description="Not found")
     * )
     */
    public function vehicle(Request $request, string $slug): JsonResponse
    {
        $vehicle = $this->catalog->findVehicle($slug);

        return $this->success([
            ...(new PublicVehicleDetailResource($vehicle))->resolve($request),
            'similar' => PublicVehicleResource::collection($this->catalog->similarVehicles($vehicle))->resolve($request),
        ]);
    }

    /**
     * @OA\Get(path="/public/vehicles/{slug}/quote", summary="Disponibilité et prix estimé sur une période", tags={"Public"},
     *   @OA\Parameter(name="slug", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Parameter(name="pickup_at", in="query", required=true, @OA\Schema(type="string", format="date-time")),
     *   @OA\Parameter(name="return_at", in="query", required=true, @OA\Schema(type="string", format="date-time")),
     *   @OA\Parameter(name="return_agency", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="delivery", in="query", @OA\Schema(type="boolean")),
     *   @OA\Parameter(name="extras[code]", in="query", @OA\Schema(type="integer")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function quote(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'pickup_at'     => 'required|date',
            'return_at'     => 'required|date|after:pickup_at',
            'return_agency' => 'nullable|string|max:255',
            'delivery'      => 'nullable|boolean',
            'extras'        => 'nullable|array|max:20',
            'extras.*'      => 'integer|min:1|max:10',
        ]);

        $vehicle = $this->catalog->findVehicle($slug);
        $oneWay  = filled($data['return_agency'] ?? null) && $data['return_agency'] !== $vehicle->agency->slug;

        $quote = $this->catalog->quote(
            $vehicle,
            $data['pickup_at'],
            $data['return_at'],
            $data['extras'] ?? [],
            WebsiteClient::locale($request),
            (bool) ($data['delivery'] ?? false),
            $oneWay,
        );

        return $this->success([
            'available' => $this->catalog->isAvailable($vehicle, $data['pickup_at'], $data['return_at']),
            ...$this->catalog->forDisplay($quote),
        ]);
    }

    /**
     * @OA\Get(path="/public/agencies", summary="Agences publiées", tags={"Public"},
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function agencies(Request $request): JsonResponse
    {
        return $this->success(PublicAgencyResource::collection($this->catalog->agencies())->resolve($request));
    }

    /**
     * @OA\Get(path="/public/agencies/{slug}", summary="Fiche d'une agence", tags={"Public"},
     *   @OA\Parameter(name="slug", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success"),
     *   @OA\Response(response=404, description="Not found")
     * )
     */
    public function agency(Request $request, string $slug): JsonResponse
    {
        return $this->success((new PublicAgencyResource($this->catalog->findAgency($slug)))->resolve($request));
    }

    /**
     * @OA\Get(path="/public/extras", summary="Options proposées à la location", tags={"Public"},
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function extras(Request $request): JsonResponse
    {
        return $this->success(PublicExtraResource::collection($this->catalog->extras())->resolve($request));
    }

    /**
     * @OA\Post(path="/public/reservation-requests", summary="Envoyer une demande de réservation", tags={"Public"},
     *   @OA\RequestBody(required=true, @OA\JsonContent(
     *     required={"vehicle","pickup_at","return_at","first_name","last_name","email","phone","driver_age","consent"},
     *     @OA\Property(property="vehicle", type="string", description="Slug du véhicule"),
     *     @OA\Property(property="return_agency", type="string", description="Slug de l'agence de retour (aller simple)"),
     *     @OA\Property(property="pickup_point_id", type="string", format="uuid"),
     *     @OA\Property(property="delivery_requested", type="boolean"),
     *     @OA\Property(property="delivery_address", type="string"),
     *     @OA\Property(property="pickup_at", type="string", format="date-time"),
     *     @OA\Property(property="return_at", type="string", format="date-time"),
     *     @OA\Property(property="first_name", type="string"),
     *     @OA\Property(property="last_name", type="string"),
     *     @OA\Property(property="email", type="string", format="email"),
     *     @OA\Property(property="phone", type="string"),
     *     @OA\Property(property="driver_age", type="integer"),
     *     @OA\Property(property="flight_number", type="string"),
     *     @OA\Property(property="message", type="string"),
     *     @OA\Property(property="extras", type="array", @OA\Items(type="object",
     *       @OA\Property(property="code", type="string"), @OA\Property(property="quantity", type="integer"))),
     *     @OA\Property(property="locale", type="string", enum={"fr","ar","en"}),
     *     @OA\Property(property="consent", type="boolean"),
     *     @OA\Property(property="turnstile_token", type="string")
     *   )),
     *   @OA\Response(response=201, description="Request submitted"),
     *   @OA\Response(response=422, description="Validation error (business codes: vehicle_unavailable, pickup_too_soon, ...)"),
     *   @OA\Response(response=429, description="Too many requests")
     * )
     */
    public function submit(StoreWebReservationRequest $request): JsonResponse
    {
        $webReservation = $this->requests->submit($request->validated(), WebsiteClient::ip($request));
        $webReservation->load(['vehicle.media', 'agency', 'returnAgency', 'pickupPoint']);

        $responseTime = $this->catalog->siteSettings(WebsiteClient::locale($request))['website']['response_time_text'] ?? null;

        return $this->created(
            (new PublicReservationRequestResource($webReservation))->resolve($request),
            Translations::pick($responseTime, WebsiteClient::locale($request)) ?? 'Votre demande a bien été envoyée.'
        );
    }

    /**
     * @OA\Get(path="/public/reservation-requests/{token}", summary="Suivi d'une demande par son lien secret", tags={"Public"},
     *   @OA\Parameter(name="token", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success"),
     *   @OA\Response(response=404, description="Not found")
     * )
     */
    public function track(Request $request, string $token): JsonResponse
    {
        return $this->success((new PublicReservationRequestResource($this->requests->findByToken($token)))->resolve($request));
    }

    /**
     * @OA\Post(path="/public/reservation-requests/{token}/cancel", summary="Annulation d'une demande par le client", tags={"Public"},
     *   @OA\Parameter(name="token", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Cancelled"),
     *   @OA\Response(response=422, description="Not cancellable")
     * )
     */
    public function cancel(Request $request, string $token): JsonResponse
    {
        return $this->success(
            (new PublicReservationRequestResource($this->requests->cancelByToken($token)))->resolve($request),
            'Demande annulée.'
        );
    }
}
