<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\EmailRecipientIdentity;
use DateTimeInterface;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Middleware\RateLimited;
use LogicException;

class QueuedPasswordReset extends ResetPassword implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [15, 60, 180];

    /** @var array{name: string, role: string, context: list<string>}|null */
    public ?array $recipientIdentity = null;

    /** @param array{name: string, role: string, context: list<string>}|null $recipientIdentity */
    public function __construct(#[\SensitiveParameter] string $token, ?array $recipientIdentity = null)
    {
        parent::__construct($token);
        $this->recipientIdentity = $recipientIdentity;
    }

    /** @return array<string, string> */
    public function viaQueues(): array
    {
        $queue = trim((string) config('mail.delivery.queue', 'mail'));

        return [
            'mail' => $queue !== '' ? $queue : 'mail',
        ];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new RateLimited('smtp-mail')];
    }

    public function retryUntil(): DateTimeInterface
    {
        $expireMinutes = max(15, (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60));

        return now()->addMinutes($expireMinutes);
    }

    public function toMail($notifiable): MailMessage
    {
        if (! $notifiable instanceof User) {
            throw new LogicException('A recuperação de senha exige uma conta de usuário.');
        }

        return (new MailMessage)->subject('Defina uma nova senha para sua conta no SGE')
            ->markdown('emails.password-reset', [
                'recipientIdentity' => $this->recipientIdentity ?? app(EmailRecipientIdentity::class)->forAccount($notifiable),
                'resetUrl' => $this->resetUrl($notifiable),
                'expiresInMinutes' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
            ]);
    }
}
