<?php

namespace App\Enums;

enum GeneratedDocumentOrigin: string
{
    case SGE = 'sge';
    case GrantingParty = 'granting_party';

    /**
     * Obter o rótulo da origem do documento gerado em português.
     */
    public function label(): string
    {
        return match ($this) {
            self::SGE => 'SGE',
            self::GrantingParty => 'Parte concedente',
        };
    }
}
