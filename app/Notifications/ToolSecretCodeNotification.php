<?php

namespace App\Notifications;

use App\Notifications\Messages\BrandedMailMessage;
use App\Support\Legal\PublicOperator;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * The code that opens a secret link limited to one email address (Tools, v1.56.0). Mail only, outside the
 * catalog (the recipient needs no account), and on purpose NOT queued: a queued job would write the code
 * into the jobs table. Send it with notifyNow() (App\Support\Tools\ToolSecrets::sendCode).
 */
class ToolSecretCodeNotification extends Notification
{
    public function __construct(#[SensitiveParameter] private readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $minutes = (int) config('tools.secrets.code_minutes');
        $platform = PublicOperator::platformName();

        return BrandedMailMessage::guest($notifiable, "You get this email because someone shared a secret with this address through {$platform}, and its link was just opened.")
            ->subject("Your code to open a shared secret — {$platform}")
            ->headline('Your code: '.$this->code)
            ->preheader("It works for {$minutes} minutes.")
            ->line('Enter this code on the page where you opened the link:')
            ->line($this->code)
            ->line("It works for {$minutes} minutes and only for this one link. The secret itself is not in this email, and {$platform} cannot read it.")
            ->line('If you did not open such a link, ignore this email: without the link and the code nobody can open the secret.')
            ->line("{$platform} uses your email address only to send this code. Privacy policy: ".route('privacy'));
    }
}
