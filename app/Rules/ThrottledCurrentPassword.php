<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Translation\PotentiallyTranslatedString;

class ThrottledCurrentPassword implements ValidationRule
{
    public function __construct(
        private int $maxAttempts = 5,
        private int $decaySeconds = 60,
    ) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $user = Auth::user();
        $throttleKey = 'current-password:'.($user?->getAuthIdentifier() ?? 'guest').'|'.request()->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, $this->maxAttempts)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $fail("Muitas tentativas de confirmação de senha. Tente novamente em {$seconds} segundos.");

            return;
        }

        if (! is_string($value) || $user === null || ! Hash::check($value, (string) $user->getAuthPassword())) {
            RateLimiter::hit($throttleKey, $this->decaySeconds);
            $fail('A senha informada está incorreta.');

            return;
        }

        RateLimiter::clear($throttleKey);
    }
}
