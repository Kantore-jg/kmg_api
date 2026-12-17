<?php

namespace App\Notifications;

use App\Models\Place;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PlaceAssignedNotification extends Notification
{
    use Queueable;

    public function __construct(private Place $place) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Un emplacement vous a été attribué')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Un emplacement vous a été attribué sur le marché '.($this->place->market?->name ?? 'Akaguriro').'.')
            ->line('Numéro de l’emplacement : '.$this->place->number)
            ->line('Bloc : '.($this->place->block?->name ?? '—'))
            ->line('Connectez-vous à Akaguriro pour consulter les détails de votre emplacement.');
    }
}
