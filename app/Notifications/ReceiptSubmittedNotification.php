<?php

namespace App\Notifications;

use App\Models\PaymentReceipt;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReceiptSubmittedNotification extends Notification
{
    use Queueable;

    public function __construct(private PaymentReceipt $receipt, private bool $forManager = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $period = sprintf('%02d/%04d', $this->receipt->period_month, $this->receipt->period_year);

        if ($this->forManager) {
            return (new MailMessage)
                ->subject('Nouveau reçu de loyer à vérifier')
                ->greeting('Bonjour '.$notifiable->name.',')
                ->line($this->receipt->user?->name.' a soumis un reçu de loyer pour '.$period.'.')
                ->line('Marché : '.($this->receipt->market?->name ?? 'Akaguriro'))
                ->line('Numéro de place : '.($this->receipt->place?->number ?? '—'))
                ->line('Montant : '.number_format((float) $this->receipt->amount, 0, ',', ' ').' BIF')
                ->line('Connectez-vous à Akaguriro pour le vérifier.');
        }

        return (new MailMessage)
            ->subject('Votre reçu de loyer a été transmis')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Votre reçu de loyer pour '.$period.' a bien été transmis et attend sa vérification.')
            ->line('Montant : '.number_format((float) $this->receipt->amount, 0, ',', ' ').' BIF');
    }
}
