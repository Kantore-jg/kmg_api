<?php

namespace App\Notifications;

use App\Models\PlaceRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PlaceRequestReviewedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private PlaceRequest $placeRequest,
        private string $decision,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $status = $this->decision === 'approved' ? 'approuvée' : 'rejetée';
        $message = (new MailMessage)
            ->subject('Demande de place '.$status)
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line("Votre demande de place a été {$status}.")
            ->line('Marché : '.$this->placeRequest->market?->name);

        if ($this->decision === 'approved' && $this->placeRequest->place) {
            $message->line('Emplacement attribué : '.$this->placeRequest->place->number);
        }

        if ($this->decision === 'rejected' && $this->placeRequest->rejection_reason) {
            $message->line('Motif : '.$this->placeRequest->rejection_reason);
        }

        return $message->line('Merci d’utiliser Akaguriro.');
    }
}
