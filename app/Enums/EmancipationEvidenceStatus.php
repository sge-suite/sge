<?php

namespace App\Enums;

enum EmancipationEvidenceStatus: string
{
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /**
     * Obter o rótulo do status da evidência de emancipação em português.
     */
    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Enviada',
            self::Approved => 'Aprovada',
            self::Returned => 'Devolvida',
            self::Cancelled => 'Cancelada',
        };
    }
}
