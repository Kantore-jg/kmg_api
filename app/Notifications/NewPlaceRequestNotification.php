<?php

namespace App\Notifications;

use App\Models\PlaceRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewPlaceRequestNotification extends Notification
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
            ->subject('Nouvelle demande d’emplacement à traiter')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Une nouvelle demande d’emplacement attend votre traitement.')
            ->line('Demandeur : '.$this->placeRequest->merchant_name)
            ->line('Marché : '.($this->placeRequest->market?->name ?? 'Akaguriro'))
            ->line('Connectez-vous à Akaguriro pour examiner la demande.');
    }
}
