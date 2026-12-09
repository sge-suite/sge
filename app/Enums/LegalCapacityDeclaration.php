<?php

namespace App\Enums;

enum LegalCapacityDeclaration: string
{
    case Adult = 'adult';
    case Minor = 'minor';
    case EmancipatedMinor = 'emancipated_minor';

    /**
     * Obter o rótulo da declaração de capacidade civil em português.
     */
    public function label(): string
    {
        return match ($this) {
            self::Adult => 'Maior de idade',
            self::Minor => 'Menor de idade',
            self::EmancipatedMinor => 'Menor emancipado',
        };
    }
}
