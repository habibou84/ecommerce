<?php

namespace App\Notifications;

use App\Support\MailText;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail au validateur : le téléphone des paiements (application Passerelle) a un problème, ou est de retour.
 */
class PaymentPhoneAlert extends Notification
{
    /**
     * @param  array{problems: list<string>, recovered: bool, console_url: string}  $details
     */
    public function __construct(private readonly array $details, private readonly ?string $mailer = null, private readonly ?string $from = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = new MailMessage;
        if ($this->mailer !== null) {
            $message->mailer($this->mailer);
        }
        if ($this->from !== null) {
            $message->from($this->from, 'Jibiat Marchand');
        }
        if ($this->details['recovered']) {
            return $message->subject('Téléphone des paiements de nouveau en ligne · Jibiat Marchand')
                ->greeting('Le téléphone des paiements est de nouveau en ligne.')
                ->line('Les paiements Wave annoncés se valident de nouveau seuls.')
                ->action('Ouvrir la console', $this->details['console_url']);
        }
        $message->subject('Téléphone des paiements à vérifier · Jibiat Marchand')
            ->greeting('Le téléphone des paiements a besoin de vous.');
        foreach ($this->details['problems'] as $problem) {
            $message->line(MailText::plain($problem));
        }

        return $message->line('Tant que ce n\'est pas réglé, les paiements Wave ne se valident plus seuls : ils attendent dans la console.')
            ->action('Ouvrir la console', $this->details['console_url']);
    }

    /**
     * @param  array{problems: list<string>, recovered: bool}  $details
     */
    public static function text(array $details): string
    {
        return 'Jibiat Marchand · '.($details['recovered'] ? 'Le téléphone des paiements est de nouveau en ligne.'
            : 'Téléphone des paiements à vérifier : '.implode(' ', $details['problems']));
    }
}
