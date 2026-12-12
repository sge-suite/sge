<?php

namespace App\Support;

use App\Helpers\DateHelper;
use App\Models\Campus;
use Carbon\CarbonImmutable;

class InternshipStartLeadTime
{
    public function days(?Campus $campus = null): int
    {
        if ($campus !== null && is_numeric($campus->min_start_lead_days)) {
            return max(0, (int) $campus->min_start_lead_days);
        }

        return max(0, (int) config('internships.min_start_lead_days', 7));
    }

    public function earliestStartDate(?CarbonImmutable $from = null, ?Campus $campus = null): CarbonImmutable
    {
        $base = ($from ?? CarbonImmutable::today(config('app.timezone')))->startOfDay();

        return $base->addDays($this->days($campus));
    }

    public function validationMessage(?CarbonImmutable $from = null, ?Campus $campus = null): string
    {
        $days = $this->days($campus);
        $earliest = DateHelper::formatShort($this->earliestStartDate($from, $campus));
        $unit = $days === 1 ? 'dia corrido' : 'dias corridos';

        return "A data de início deve respeitar o prazo mínimo de {$days} {$unit} de antecedência. A data mínima aceita é {$earliest}.";
    }

    public function helperText(?CarbonImmutable $from = null, ?Campus $campus = null): string
    {
        $days = $this->days($campus);
        $earliest = DateHelper::formatShort($this->earliestStartDate($from, $campus));
        $unit = $days === 1 ? 'dia corrido' : 'dias corridos';

        return "Escolha um dia com horas na jornada, sem feriado ou pausa, com pelo menos {$days} {$unit} após o envio (a partir de {$earliest}). O início depende da liberação pelo Setor após a documentação.";
    }
}
