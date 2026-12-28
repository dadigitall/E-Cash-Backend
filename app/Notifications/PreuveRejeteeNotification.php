<?php

namespace App\Notifications;

use App\Models\Demande;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PreuveRejeteeNotification extends Notification
{
    use Queueable;

    public function __construct(protected Demande $demande, protected ?string $raison = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Votre justificatif a été refusé')
            ->greeting('Bonjour ' . $notifiable->name)
            ->line('Le justificatif de votre demande "' . $this->demande->motif . '" a été refusé.')
            ->lineIf((bool) $this->raison, 'Raison : ' . $this->raison)
            ->action('Envoyer un nouveau justificatif', rtrim(config('app.frontend_url'), '/') . '/dashboard');
    }
}
