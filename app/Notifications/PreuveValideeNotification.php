<?php

namespace App\Notifications;

use App\Models\Demande;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PreuveValideeNotification extends Notification
{
    use Queueable;

    public function __construct(protected Demande $demande) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Votre justificatif a été validé')
            ->greeting('Bonjour ' . $notifiable->name)
            ->line('Le justificatif de votre demande "' . $this->demande->motif . '" a été validé.')
            ->line('La dépense est clôturée, vous n\'avez plus rien à faire.');
    }
}
