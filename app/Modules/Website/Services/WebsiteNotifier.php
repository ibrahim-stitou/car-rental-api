<?php

namespace App\Modules\Website\Services;

use App\Models\User;
use App\Models\WebReservation;
use App\Modules\Notification\Enums\NotificationType;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\Website\Notifications\WebReservationClientNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Notifications of the website request workflow. A failing mail server must
 * never break the workflow itself: errors are logged, not thrown.
 */
class WebsiteNotifier
{
    public const STAFF_PERMISSION = 'view-website-requests';

    public function __construct(protected NotificationService $notifications) {}

    /**
     * New request: users of the pickup agency who can see website requests
     * (in-app + e-mail). Falls back to the admins when nobody of the agency
     * holds the permission, so a request is never left unseen.
     */
    public function requestCreated(WebReservation $request): void
    {
        $request->loadMissing(['vehicle', 'agency']);

        $payload = [
            'title'       => "Nouvelle demande {$request->reference}",
            'body'        => "{$request->full_name} ({$request->phone}) demande {$request->vehicle?->full_name} du "
                . $request->pickup_date->format('d/m/Y H:i') . ' au ' . $request->return_date->format('d/m/Y H:i') . '. À contacter sous 2 h ouvrées.',
            'entity_type' => 'web_reservation',
            'entity_id'   => $request->id,
            'action_url'  => "/website/requests/{$request->id}",
            'action_label'=> 'Traiter la demande',
            'force_mail'  => true,
        ];

        $this->safely(function () use ($request, $payload) {
            $recipients = $this->agencyStaff($request->agency_id);

            if ($recipients->isEmpty()) {
                $this->notifications->sendToAdmins(NotificationType::WEBSITE_REQUEST_CREATED, $payload);
            } else {
                $this->notifications->sendToUsers($recipients, NotificationType::WEBSITE_REQUEST_CREATED, $payload);
            }
        }, $request, 'staff_new_request');
    }

    public function requestCancelledByClient(WebReservation $request): void
    {
        $payload = [
            'title'       => "Demande {$request->reference} annulée par le client",
            'body'        => "{$request->full_name} a annulé sa demande depuis le site.",
            'entity_type' => 'web_reservation',
            'entity_id'   => $request->id,
            'action_url'  => "/website/requests/{$request->id}",
        ];

        $this->safely(function () use ($request, $payload) {
            $recipients = $request->assignee ? collect([$request->assignee]) : $this->agencyStaff($request->agency_id);
            $this->notifications->sendToUsers($recipients, NotificationType::WEBSITE_REQUEST_CANCELLED, $payload, ['database']);
        }, $request, 'staff_cancelled');
    }

    public function client(WebReservation $request, string $event, ?string $reason = null): void
    {
        $this->safely(
            fn () => Notification::route('mail', $request->email)->notify(new WebReservationClientNotification($request, $event, $reason)),
            $request,
            "client_{$event}"
        );
    }

    private function agencyStaff(?string $agencyId)
    {
        if (! $agencyId) {
            return collect();
        }

        return User::where('is_active', true)
            ->whereHas('agencies', fn ($q) => $q->where('agencies.id', $agencyId))
            ->where(fn ($q) => $q
                ->whereHas('permissions', fn ($p) => $p->where('guard_name', 'api')->where('name', self::STAFF_PERMISSION))
                ->orWhereHas('roles.permissions', fn ($p) => $p->where('guard_name', 'api')->where('name', self::STAFF_PERMISSION)))
            ->get();
    }

    private function safely(callable $send, WebReservation $request, string $kind): void
    {
        try {
            $send();
            $request->events()->create(['type' => 'notification_sent', 'outcome' => $kind]);
        } catch (\Throwable $e) {
            Log::warning("Notification {$kind} de la demande {$request->reference} non envoyée : {$e->getMessage()}");
            $request->events()->create(['type' => 'notification_sent', 'outcome' => "{$kind}_failed", 'body' => $e->getMessage()]);
        }
    }
}
