<?php

namespace App\Enums;

enum InternshipRequestCorrectionStatus: string
{
    case Open = 'open';
    case Responded = 'responded';
    case Resolved = 'resolved';
    case Cancelled = 'cancelled';

    /**
     * Obter o rótulo do status da correção da solicitação de estágio em português.
     */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'Aberta',
            self::Responded => 'Respondida',
            self::Resolved => 'Resolvida',
            self::Cancelled => 'Cancelada',
        };
    }
}
