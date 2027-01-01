<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

/** The personal link of an invitation, in English and Khmer. */
class InvitationLink extends Notification
{
    public function __construct(
        private string $business,
        private string $role,
        private string $token,
        private CarbonInterface $expiresAt,
        private ?string $messageId = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('app.frontend_url'), '/').'/#/invitation?token='.urlencode($this->token);
        $until = $this->expiresAt->copy()->setTimezone(config('sbs.timezone'))->format('d/m/Y H:i');

        return (new MailMessage)
            ->subject("Invitation to {$this->business}")
            ->greeting('Hello / សួស្តី!')
            ->line("{$this->business} invites you to join as {$this->role}. Open the link, then continue with Google or create a password.")
            ->line("{$this->business} អញ្ជើញអ្នកចូលរួមក្នុងតួនាទី {$this->role}។ សូមបើកតំណ រួចបន្តជាមួយ Google ឬបង្កើតពាក្យសម្ងាត់។")
            ->action('Join / ចូលរួម', $url)
            ->line("The link works once, until {$until}. Do not give it to anybody else.")
            ->line('If you do not know this business, ignore this email.')
            ->salutation($this->business)
            ->withSymfonyMessage(fn (Email $email) => $this->messageId === null ? null : $email->getHeaders()->addIdHeader('Message-ID', $this->messageId.'@'.$this->domain()));
    }

    private function domain(): string
    {
        return Str::after((string) config('mail.from.address'), '@') ?: 'localhost';
    }
}
