<?php

namespace App\Notifications;

use App\Models\Demande;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PreuveSoumiseNotification extends Notification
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
            ->subject('Un justificatif est à vérifier')
            ->greeting('Bonjour ' . $notifiable->name)
            ->line($this->demande->user->name . ' a envoyé un justificatif pour la demande "' . $this->demande->motif . '".')
            ->action('Le vérifier', rtrim(config('app.frontend_url'), '/') . '/dashboard');
    }
}
