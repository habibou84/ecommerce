<?php

namespace App\Notifications;

use App\Notifications\Channels\PushChannel;
use App\Support\MailText;
use App\Support\Tenancy;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Des fonctions offertes à des boutiques se terminent bientôt : e-mail et notification sur les téléphones de l'équipe
 * de la console, pour prolonger ou laisser finir.
 */
class FeatureOfferEnding extends Notification
{
    /**
     * @param  list<string>  $lines  « Fonction · boutique · jusqu'au … »
     */
    public function __construct(
        private readonly array $lines,
        private readonly bool $mail = false,
        private readonly ?string $mailer = null,
        private readonly ?string $from = null,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->mail ? ['mail'] : [PushChannel::class];
    }

    /** @return array{title: string, body: string, url: string, kind: string} */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => count($this->lines) === 1 ? 'Une fonction offerte se termine bientôt' : count($this->lines).' fonctions offertes se terminent bientôt',
            'body' => implode("\n", array_slice($this->lines, 0, 4)),
            'url' => Tenancy::consoleUrl('/console/fonctions'),
            'kind' => 'feature_offer_ending',
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Fonctions offertes bientôt terminées')
            ->greeting('Des fonctions offertes se terminent bientôt')
            ->line('À leur date de fin, ces boutiques reviennent à la règle générale (leur offre). Prolongez depuis la fiche de la boutique si besoin.');
        foreach ($this->lines as $line) {
            $message->line('• '.MailText::plain($line));
        }
        $message->action('Ouvrir les fonctions', Tenancy::consoleUrl('/console/fonctions'));
        if ($this->mailer !== null) {
            $message->mailer($this->mailer);
        }
        if ($this->from !== null) {
            $message->from($this->from, 'Jibiat Marchand');
        }

        return $message;
    }
}
