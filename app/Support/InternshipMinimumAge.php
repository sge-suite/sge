<?php

namespace App\Support;

use App\Helpers\DateHelper;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

class InternshipMinimumAge
{
    public const MINIMUM_AGE = 16;

    public function eligibleFrom(?string $birthDate): ?CarbonImmutable
    {
        return DateHelper::minimumAgeDate($birthDate, self::MINIMUM_AGE);
    }

    public function isUnderMinimumAgeToday(?string $birthDate): bool
    {
        return DateHelper::hasMinimumAgeOn($birthDate, CarbonImmutable::today(config('app.timezone')), self::MINIMUM_AGE) === false;
    }

    public function validate(?string $birthDate, string|DateTimeInterface|null $startDate, string $field = 'planned_start_date'): void
    {
        $eligibleFrom = $this->eligibleFrom($birthDate);

        if ($eligibleFrom === null || blank($startDate)) {
            return;
        }

        if (DateHelper::hasMinimumAgeOn($birthDate, $startDate, self::MINIMUM_AGE) === false) {
            throw ValidationException::withMessages([
                $field => 'Discentes com menos de '.self::MINIMUM_AGE.' anos não podem iniciar estágio. O início só é permitido a partir de '.DateHelper::formatShort($eligibleFrom).', quando completa '.self::MINIMUM_AGE.' anos.',
            ]);
        }
    }
}
