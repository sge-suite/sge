<?php

namespace App\Enums;

enum GeneratedDocumentStatus: string
{
    case Generated = 'generated';
    case AwaitingSignature = 'awaiting_signature';
    case Signed = 'signed';
    case Cancelled = 'cancelled';

    /**
     * Obter o rótulo do status do documento gerado em português.
     */
    public function label(): string
    {
        return match ($this) {
            self::Generated => 'Gerado',
            self::AwaitingSignature => 'Aguardando assinatura',
            self::Signed => 'Assinado',
            self::Cancelled => 'Cancelado',
        };
    }
}
