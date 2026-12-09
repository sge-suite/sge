<?php

namespace App\Enums;

enum InternshipCancellationRequestStatus: string
{
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';

    /**
     * Obter o rótulo do status da solicitação de cancelamento de estágio em português.
     */
    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Enviada',
            self::UnderReview => 'Em análise',
            self::Approved => 'Aprovada',
            self::Rejected => 'Recusada',
            self::Withdrawn => 'Retirada pelo discente',
        };
    }
}
