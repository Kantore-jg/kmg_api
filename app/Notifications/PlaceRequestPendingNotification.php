<?php

namespace App\Notifications;

use App\Models\PlaceRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PlaceRequestPendingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private PlaceRequest $placeRequest) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Demande de place reçue — en attente')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Votre demande d’emplacement a bien été reçue et est en attente de traitement.')
            ->line('Marché : '.$this->placeRequest->market?->name)
            ->line('Nous vous informerons dès qu’une décision sera prise.');
    }
}
