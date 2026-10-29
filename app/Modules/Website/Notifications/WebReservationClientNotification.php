<?php

namespace App\Modules\Website\Notifications;

use App\Models\Setting;
use App\Models\WebReservation;
use App\Modules\Website\Support\Translations;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mails sent to the visitor about their website request, in the language
 * they used on the website (fr, ar, en).
 */
class WebReservationClientNotification extends Notification
{
    use Queueable;

    public const RECEIVED = 'received';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    private const TEXTS = [
        'fr' => [
            'greeting'   => 'Bonjour :name,',
            'received'   => ['subject' => 'Votre demande :reference a bien été reçue', 'line' => 'Nous avons bien reçu votre demande de réservation pour :vehicle du :pickup au :return.', 'next' => 'Un conseiller vous contacte sous 2 h ouvrées pour la confirmer.'],
            'accepted'   => ['subject' => 'Votre réservation :reference est confirmée', 'line' => 'Bonne nouvelle : votre réservation pour :vehicle du :pickup au :return est confirmée.', 'next' => 'Présentez-vous à l\'agence :agency avec votre permis de conduire et votre pièce d\'identité.'],
            'rejected'   => ['subject' => 'Votre demande :reference', 'line' => 'Nous sommes désolés, nous ne pouvons pas donner suite à votre demande pour :vehicle du :pickup au :return.', 'next' => 'N\'hésitez pas à consulter nos autres véhicules disponibles ou à nous contacter.'],
            'reason'     => 'Motif : :reason',
            'track'      => 'Suivre ma demande',
            'signature'  => 'L\'équipe Itiban Rent Car',
        ],
        'ar' => [
            'greeting'   => 'مرحبًا :name،',
            'received'   => ['subject' => 'تم استلام طلبك :reference', 'line' => 'لقد استلمنا طلب الحجز الخاص بك لسيارة :vehicle من :pickup إلى :return.', 'next' => 'سيتصل بك أحد مستشارينا خلال ساعتين من أوقات العمل لتأكيده.'],
            'accepted'   => ['subject' => 'تم تأكيد حجزك :reference', 'line' => 'خبر سار: تم تأكيد حجزك لسيارة :vehicle من :pickup إلى :return.', 'next' => 'يرجى الحضور إلى وكالة :agency مع رخصة السياقة وبطاقة التعريف.'],
            'rejected'   => ['subject' => 'طلبك :reference', 'line' => 'نأسف، لا يمكننا تلبية طلبك لسيارة :vehicle من :pickup إلى :return.', 'next' => 'لا تترددوا في الاطلاع على سياراتنا الأخرى المتاحة أو التواصل معنا.'],
            'reason'     => 'السبب: :reason',
            'track'      => 'تتبع طلبي',
            'signature'  => 'فريق إيتيبان لكراء السيارات',
        ],
        'en' => [
            'greeting'   => 'Hello :name,',
            'received'   => ['subject' => 'We have received your request :reference', 'line' => 'We have received your booking request for :vehicle from :pickup to :return.', 'next' => 'An advisor will contact you within 2 business hours to confirm it.'],
            'accepted'   => ['subject' => 'Your booking :reference is confirmed', 'line' => 'Good news: your booking for :vehicle from :pickup to :return is confirmed.', 'next' => 'Please come to the :agency agency with your driving licence and ID.'],
            'rejected'   => ['subject' => 'Your request :reference', 'line' => 'We are sorry, we cannot accept your request for :vehicle from :pickup to :return.', 'next' => 'Feel free to browse our other available cars or to contact us.'],
            'reason'     => 'Reason: :reason',
            'track'      => 'Track my request',
            'signature'  => 'The Itiban Rent Car team',
        ],
    ];

    public function __construct(
        protected WebReservation $request,
        protected string $event,
        protected ?string $reason = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $texts  = self::TEXTS[$this->request->locale] ?? self::TEXTS['fr'];
        $vars   = $this->variables();
        $t      = fn (string $text) => strtr($text, $vars);
        $event  = $texts[$this->event];

        $mail = (new MailMessage)
            ->subject($t($event['subject']))
            ->greeting($t($texts['greeting']))
            ->line($t($event['line']));

        if ($this->event === self::REJECTED && filled($this->reason)) {
            $mail->line($t(str_replace(':reason', $this->reason, $texts['reason'])));
        }

        $next = $this->event === self::RECEIVED
            ? (Translations::pick(Setting::get('website', 'response_time_text'), $this->request->locale) ?: $event['next'])
            : $event['next'];

        return $mail
            ->line($t($next))
            ->action($texts['track'], rtrim(config('website.url'), '/') . "/{$this->request->locale}/suivi/{$this->request->tracking_token}")
            ->salutation($texts['signature']);
    }

    private function variables(): array
    {
        $request = $this->request->loadMissing(['vehicle', 'agency']);
        $vehicle = $request->vehicle?->translate('website_title', $request->locale) ?: $request->vehicle?->full_name;

        return [
            ':name'      => $request->first_name,
            ':reference' => $request->reference,
            ':vehicle'   => (string) $vehicle,
            ':pickup'    => $request->pickup_date->format('d/m/Y H:i'),
            ':return'    => $request->return_date->format('d/m/Y H:i'),
            ':agency'    => (string) $request->agency?->name,
        ];
    }
}
