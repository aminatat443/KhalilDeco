<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

class VerifyEmailNotification extends VerifyEmail
{
    public function __construct(private readonly bool $frontend = false)
    {
    }

    protected function verificationUrl($notifiable): string
    {
        if (! $this->frontend || static::$createUrlCallback) {
            return parent::verificationUrl($notifiable);
        }

        return URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes(config('auth.verification.expire', 60)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
                'frontend' => 1,
            ],
        );
    }

    /**
     * Version française et adaptée au parcours Khalil Déco (le compte n'est pas encore
     * connecté à ce stade ; les liens Laravel traditionnels se connectent après vérification).
     */
    protected function buildMailMessage($url): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirmez votre adresse email — Khalil Déco')
            ->greeting('Bienvenue chez Khalil Déco !')
            ->line('Merci de confirmer votre adresse email pour activer votre compte.')
            ->action('Vérifier mon adresse email', $url)
            ->line('Ce lien expire dans 60 minutes.')
            ->line("Si vous n'êtes pas à l'origine de cette inscription, ignorez simplement cet email.");
    }
}
