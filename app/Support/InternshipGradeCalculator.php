<?php

namespace App\Support;

use App\Enums\EvaluationConcept;
use App\Enums\EvaluationStatus;
use App\Models\Internship;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class InternshipGradeCalculator
{
    /**
     * @param  array<string, mixed>  $rules
     * @return array{supervisor_evaluation_weight: int, report_weight: int, presentation_weight: int}
     */
    public function weights(array $rules): array
    {
        $weights = Validator::make($rules, [
            'supervisor_evaluation_weight' => ['required', 'integer', 'min:0', 'max:10'],
            'report_weight' => ['required', 'integer', 'min:0', 'max:10'],
            'presentation_weight' => ['required', 'integer', 'min:0', 'max:10'],
        ]);
        if ($weights->fails() || array_sum($weights->validated()) !== 10) {
            throw ValidationException::withMessages(['grade_weights' => 'Os pesos registrados no estágio devem estar configurados e somar 10. Solicite a conferência ao Setor de Estágios.']);
        }

        $values = $weights->validated();

        return [
            'supervisor_evaluation_weight' => (int) $values['supervisor_evaluation_weight'],
            'report_weight' => (int) $values['report_weight'],
            'presentation_weight' => (int) $values['presentation_weight'],
        ];
    }

    /** @var list<string> */
    public const CRITERIA = [
        'performance', 'comprehension', 'technical_knowledge', 'organization', 'initiative',
        'attendance', 'discipline', 'sociability', 'cooperation', 'responsibility',
    ];

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, float>
     */
    private function resolveConceptValues(array $rules, int $supervisorWeight, bool $strict): array
    {
        $values = [];
        foreach (EvaluationConcept::cases() as $concept) {
            $value = match ($concept) {
                EvaluationConcept::Excellent => $supervisorWeight,
                default => $rules[$concept->internshipTypeValueAttribute()] ?? null,
            };
            if (! is_numeric($value) || $value < 0 || $value > $supervisorWeight
                || ($values !== [] && $value >= end($values)) || round((float) $value, 1) !== (float) $value) {
                if ($strict) {
                    throw ValidationException::withMessages(['grade_weights' => 'A escala de conceitos registrada no estágio é inválida. Solicite a conferência ao Setor de Estágios.']);
                }

                return [];
            }
            $values[$concept->value] = (float) $value;
        }

        return $values;
    }

    /**
     * Calcula a prévia da nota do supervisor usando a mesma regra do cálculo final gravado no servidor.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $criteriaValues
     * @return array{grade: ?float, max_weight: int, answered_count: int, total_count: int, is_complete: bool, is_zero_weight: bool}
     */
    public function previewSupervisorGrade(array $rules, array $criteriaValues): array
    {
        $totalCount = count(self::CRITERIA);
        $rawWeight = $rules['supervisor_evaluation_weight'] ?? null;
        $maxWeight = is_numeric($rawWeight) ? max(0, (int) $rawWeight) : 0;

        if ($maxWeight === 0) {
            $answered = 0;
            foreach (self::CRITERIA as $criterion) {
                if (is_string($criteriaValues[$criterion] ?? null) && EvaluationConcept::tryFrom($criteriaValues[$criterion]) !== null) {
                    $answered++;
                }
            }

            return [
                'grade' => 0.0,
                'max_weight' => 0,
                'answered_count' => $answered,
                'total_count' => $totalCount,
                'is_complete' => $answered === $totalCount,
                'is_zero_weight' => true,
            ];
        }

        $conceptValues = $this->resolveConceptValues($rules, $maxWeight, strict: false);
        if ($conceptValues === []) {
            return [
                'grade' => null,
                'max_weight' => $maxWeight,
                'answered_count' => 0,
                'total_count' => $totalCount,
                'is_complete' => false,
                'is_zero_weight' => false,
            ];
        }

        $total = 0.0;
        $answered = 0;
        foreach (self::CRITERIA as $criterion) {
            $concept = $criteriaValues[$criterion] ?? null;
            if (is_string($concept) && array_key_exists($concept, $conceptValues)) {
                $total += $conceptValues[$concept];
                $answered++;
            }
        }

        return [
            'grade' => $answered > 0 ? round($total / $answered, 1) : null,
            'max_weight' => $maxWeight,
            'answered_count' => $answered,
            'total_count' => $totalCount,
            'is_complete' => $answered === $totalCount,
            'is_zero_weight' => false,
        ];
    }

    /** @return array{supervisor_grade: ?float, consolidated_grade: ?float} */
    public function calculate(Internship $internship, ?float $reportGrade, ?float $presentationGrade): array
    {
        $rules = $internship->internship_type_snapshot['rules'] ?? [];
        $weights = $this->weights($rules);
        Validator::make(['report_grade' => $reportGrade, 'presentation_grade' => $presentationGrade], [
            'report_grade' => ['nullable', 'numeric', 'decimal:0,1', 'min:0', 'max:'.$weights['report_weight']],
            'presentation_grade' => ['nullable', 'numeric', 'decimal:0,1', 'min:0', 'max:'.$weights['presentation_weight']],
        ])->validate();
        $supervisorGrade = $weights['supervisor_evaluation_weight'] === 0 ? 0.0 : null;
        $evaluation = $internship->currentSupervisorEvaluation;
        if ($evaluation !== null && $weights['supervisor_evaluation_weight'] > 0) {
            if ($evaluation->status !== EvaluationStatus::Approved || $evaluation->internship_id !== $internship->id) {
                throw ValidationException::withMessages(['supervisor_evaluation' => 'A avaliação vigente precisa estar aprovada e pertencer ao estágio.']);
            }
            $values = $this->resolveConceptValues($rules, $weights['supervisor_evaluation_weight'], strict: true);
            $total = 0.0;
            foreach (self::CRITERIA as $criterion) {
                $concept = $evaluation->{$criterion};
                if (! is_string($concept) || ! array_key_exists($concept, $values)) {
                    throw ValidationException::withMessages(['supervisor_evaluation' => 'A avaliação vigente deve conter os dez conceitos válidos.']);
                }
                $total += $values[$concept];
            }
            $supervisorGrade = round($total / count(self::CRITERIA), 1);
        }
        $reportGrade = $weights['report_weight'] === 0 ? 0.0 : $reportGrade;
        $presentationGrade = $weights['presentation_weight'] === 0 ? 0.0 : $presentationGrade;

        return [
            'supervisor_grade' => $supervisorGrade,
            'consolidated_grade' => $supervisorGrade === null || $reportGrade === null || $presentationGrade === null
                ? null : round($supervisorGrade + $reportGrade + $presentationGrade, 1),
        ];
    }
}
