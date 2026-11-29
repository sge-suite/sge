<?php

namespace App\Jobs;

use App\Enums\EmailDeliveryAttemptStatus;
use App\Mail\DeliveryMail;
use App\Models\EmailDeliveryAttempt;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class SendEmailDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 60;

    public function __construct(public int $attemptId)
    {
        $this->maxExceptions = max(1, (int) config('mail.delivery.max_exceptions', 3));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new RateLimited('smtp-mail')];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(max(1, (int) config('mail.delivery.retry_until_hours', 6)));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        $configured = config('mail.delivery.backoff', [30, 120, 300]);

        if (! is_array($configured) || $configured === []) {
            return [30, 120, 300];
        }

        return array_values(array_map(static fn (mixed $seconds): int => max(1, (int) $seconds), $configured));
    }

    public function handle(): void
    {
        $attempt = DB::transaction(function (): ?EmailDeliveryAttempt {
            $locked = EmailDeliveryAttempt::query()->with('emailMessage')->lockForUpdate()->findOrFail($this->attemptId);

            return $locked->status === EmailDeliveryAttemptStatus::Queued ? $locked : null;
        });

        if ($attempt === null) {
            return;
        }

        try {
            $sent = Mail::to($attempt->recipient_email)->send(new DeliveryMail($attempt));

            DB::transaction(function () use ($sent): void {
                $locked = EmailDeliveryAttempt::query()->lockForUpdate()->findOrFail($this->attemptId);
                if ($locked->status !== EmailDeliveryAttemptStatus::Queued) {
                    return;
                }

                $locked->update([
                    'status' => EmailDeliveryAttemptStatus::Sent,
                    'provider' => config('mail.default'),
                    'provider_message_id' => $sent?->getMessageId(),
                    'sent_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($this->isTransientFailure($exception)) {
                Log::warning('Email delivery failed transiently; scheduling retry.', [
                    'attempt_id' => $this->attemptId,
                    'exception_class' => $exception::class,
                    'code' => $exception->getCode(),
                    'error' => $exception->getMessage(),
                ]);

                throw $exception;
            }

            Log::error('Email delivery failed.', [
                'attempt_id' => $this->attemptId,
                'exception_class' => $exception::class,
                'code' => $exception->getCode(),
                'error' => $exception->getMessage(),
            ]);

            $this->markFailed('transport_failed');
        }
    }

    public function failed(?Throwable $exception): void
    {
        $reason = $exception instanceof TransportExceptionInterface ? 'transport_failed' : 'worker_failed';

        $this->markFailed($reason);
    }

    private function isTransientFailure(Throwable $exception): bool
    {
        if (! $exception instanceof TransportExceptionInterface) {
            return false;
        }

        $code = (int) $exception->getCode();

        if ($code >= 500 && $code < 600) {
            return false;
        }

        if ($code >= 400 && $code < 500) {
            return true;
        }

        return preg_match('/\b5\d{2}\b/', $exception->getMessage()) !== 1;
    }

    private function markFailed(string $reason): void
    {
        DB::transaction(function () use ($reason): void {
            $locked = EmailDeliveryAttempt::query()->lockForUpdate()->find($this->attemptId);

            if ($locked?->status !== EmailDeliveryAttemptStatus::Queued) {
                return;
            }

            $locked->update([
                'status' => EmailDeliveryAttemptStatus::Failed,
                'provider' => config('mail.default'),
                'failed_at' => now(),
                'failure_reason' => $reason,
            ]);
        });
    }
}
