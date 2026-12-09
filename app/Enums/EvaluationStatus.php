<?php

namespace App\Enums;

enum EvaluationStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Returned = 'returned';
    case Approved = 'approved';
    case Cancelled = 'cancelled';

    /**
     * Obter o rótulo do status da avaliação em português.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Rascunho',
            self::Submitted => 'Enviada',
            self::Returned => 'Devolvida',
            self::Approved => 'Aprovada',
            self::Cancelled => 'Cancelada',
        };
    }
}
