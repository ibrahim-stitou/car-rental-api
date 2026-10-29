<?php

namespace App\Modules\Website\Controllers;

use App\Core\Http\Controllers\BaseController;
use App\Models\User;
use App\Modules\Reservation\Resources\ReservationResource;
use App\Modules\Website\Requests\ConvertWebReservationRequest;
use App\Modules\Website\Resources\WebReservationResource;
use App\Modules\Website\Services\WebReservationService;
use App\Modules\Website\Support\WebsiteAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Website reservation requests in the back-office. Users only see the
 * requests of their agencies (see WebsiteAccess).
 */
class WebReservationController extends BaseController
{
    public function __construct(protected WebReservationService $service) {}

    /**
     * @OA\Get(path="/website/requests", summary="Demandes de réservation du site", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="status", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="open", in="query", @OA\Schema(type="boolean")),
     *   @OA\Parameter(name="agency_id", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="assigned_to", in="query", description="uuid ou 'none'", @OA\Schema(type="string")),
     *   @OA\Parameter(name="search", in="query", @OA\Schema(type="string")),
     *   @OA\Parameter(name="date_from", in="query", @OA\Schema(type="string", format="date")),
     *   @OA\Parameter(name="date_to", in="query", @OA\Schema(type="string", format="date")),
     *   @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status'      => 'nullable',
            'status.*'    => 'string',
            'open'        => 'nullable|boolean',
            'agency_id'   => 'nullable|uuid',
            'vehicle_id'  => 'nullable|uuid',
            'assigned_to' => 'nullable|string',
            'search'      => 'nullable|string|max:100',
            'date_from'   => 'nullable|date',
            'date_to'     => 'nullable|date',
            'per_page'    => 'nullable|integer|min:1|max:100',
        ]);

        return $this->paginated(
            $this->service->list($filters, $this->user(), (int) ($filters['per_page'] ?? 15)),
            WebReservationResource::class
        );
    }

    /**
     * @OA\Get(path="/website/requests/stats", summary="Indicateurs des demandes du site", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function stats(): JsonResponse
    {
        return $this->success($this->service->stats($this->user()));
    }

    /**
     * @OA\Get(path="/website/requests/{id}", summary="Détail d'une demande (avec historique)", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function show(string $id): JsonResponse
    {
        $webReservation = $this->service->find($id, $this->user());

        return $this->success([
            ...(new WebReservationResource($webReservation))->resolve(),
            'conversion_defaults' => $this->service->conversionDefaults($webReservation),
        ]);
    }

    /**
     * @OA\Post(path="/website/requests/{id}/assign", summary="Prendre en charge / assigner une demande", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\RequestBody(@OA\JsonContent(@OA\Property(property="user_id", type="string", nullable=true, description="Vide = moi-même"))),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function assign(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'user_id'   => 'nullable|uuid|exists:users,id',
            'unassign'  => 'nullable|boolean',
        ]);

        $webReservation = $this->service->find($id, $this->user());
        $userId = ! empty($data['unassign']) ? null : ($data['user_id'] ?? $this->user()->id);

        if ($userId && ! WebsiteAccess::canAccessAgency(User::find($userId), $webReservation->agency_id)) {
            return $this->error("Cet utilisateur n'a pas accès à l'agence de la demande.", 422);
        }

        $this->service->assign($webReservation, $userId, $this->user());

        return $this->success(new WebReservationResource($this->service->find($id, $this->user())), 'Demande assignée');
    }

    /**
     * @OA\Post(path="/website/requests/{id}/events", summary="Journaliser un échange (appel, WhatsApp, e-mail, note)", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\RequestBody(required=true, @OA\JsonContent(required={"type"},
     *     @OA\Property(property="type", type="string", enum={"call","whatsapp","email","note"}),
     *     @OA\Property(property="outcome", type="string", example="reached / unreachable / callback"),
     *     @OA\Property(property="body", type="string")
     *   )),
     *   @OA\Response(response=201, description="Created")
     * )
     */
    public function addEvent(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'type'    => ['required', Rule::in(WebReservationService::EVENT_TYPES)],
            'outcome' => 'nullable|string|max:50',
            'body'    => 'nullable|string|max:2000',
        ]);

        $webReservation = $this->service->find($id, $this->user());
        $this->service->addEvent($webReservation, $data, $this->user());

        return $this->created(new WebReservationResource($this->service->find($id, $this->user())), 'Échange enregistré');
    }

    /**
     * @OA\Get(path="/website/requests/{id}/availability", summary="Disponibilité du véhicule demandé et alternatives", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Parameter(name="vehicle_id", in="query", @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function availability(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['vehicle_id' => 'nullable|uuid|exists:vehicles,id']);

        return $this->success($this->service->availability($this->service->find($id, $this->user()), $data['vehicle_id'] ?? null));
    }

    /**
     * @OA\Get(path="/website/requests/{id}/client-matches", summary="Clients existants correspondant (e-mail / téléphone)", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function clientMatches(string $id): JsonResponse
    {
        return $this->success($this->service->clientMatches($this->service->find($id, $this->user()))
            ->map(fn ($client) => [...$client->toArray(), 'full_name' => $client->full_name]));
    }

    /**
     * @OA\Post(path="/website/requests/{id}/convert", summary="Accepter : convertir la demande en réservation", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\RequestBody(required=true, description="Mêmes champs que POST /reservations ; les champs absents sont repris de la demande. client_id obligatoire.",
     *     @OA\JsonContent(required={"client_id"}, @OA\Property(property="client_id", type="string"), @OA\Property(property="vehicle_id", type="string"))),
     *   @OA\Response(response=201, description="Reservation created"),
     *   @OA\Response(response=422, description="Conflit ou demande déjà traitée")
     * )
     */
    public function convert(ConvertWebReservationRequest $request, string $id): JsonResponse
    {
        $webReservation = $this->service->find($id, $this->user());

        if (! WebsiteAccess::canAccessAgency($this->user(), $request->validated('agency_id'))) {
            return $this->forbidden("Vous n'avez pas accès à cette agence.");
        }

        $converted = $this->service->convert($webReservation, $request->validated(), $this->user());
        $converted->load('reservation.agency', 'reservation.vehicle', 'reservation.client');

        return $this->created([
            'request'     => (new WebReservationResource($this->service->find($id, $this->user())))->resolve(),
            'reservation' => (new ReservationResource($converted->reservation))->resolve(),
        ], 'Demande convertie en réservation');
    }

    /**
     * @OA\Post(path="/website/requests/{id}/reject", summary="Refuser une demande", tags={"Website"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\RequestBody(required=true, @OA\JsonContent(required={"rejection_code"},
     *     @OA\Property(property="rejection_code", type="string", enum={"vehicle_unavailable","incomplete_file","client_unreachable","client_declined","duplicate","other"}),
     *     @OA\Property(property="reason", type="string"),
     *     @OA\Property(property="notify_client", type="boolean")
     *   )),
     *   @OA\Response(response=200, description="Rejected")
     * )
     */
    public function reject(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'rejection_code' => ['required', Rule::in(WebReservationService::REJECTION_CODES)],
            'reason'         => 'nullable|required_if:rejection_code,other|string|max:1000',
            'notify_client'  => 'nullable|boolean',
        ]);

        $webReservation = $this->service->find($id, $this->user());
        $this->service->reject($webReservation, $data['rejection_code'], $data['reason'] ?? null, (bool) ($data['notify_client'] ?? true), $this->user());

        return $this->success(new WebReservationResource($this->service->find($id, $this->user())), 'Demande refusée');
    }

    private function user(): User
    {
        return auth('api')->user();
    }
}
