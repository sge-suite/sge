<?php

use App\Concerns\InternshipTypeValidationRules;
use App\Enums\EvaluationConcept;
use App\Enums\EvaluationStatus;
use App\Models\Course;
use App\Models\Internship;
use App\Models\InternshipType;
use App\Models\SupervisorEvaluation;
use App\Support\InternshipGradeCalculator;
use Illuminate\Support\Facades\Validator;

it('allows zero weight for report, presentation, or supervisor evaluation when weights sum to 10', function () {
    $course = Course::factory()->create();

    $helper = new class
    {
        use InternshipTypeValidationRules;

        /** @param array<string, mixed> $input */
        public function validateAll(array $input): Illuminate\Validation\Validator
        {
            $validator = Validator::make($input, $this->internshipTypeRules(false), $this->internshipTypeValidationMessages(), $this->internshipTypeValidationAttributes());
            $validator->after(fn (Illuminate\Validation\Validator $v) => $this->validateInternshipTypeValues($v, $input));

            return $validator;
        }
    };

    $base = [
        'course_id' => $course->id,
        'name' => 'Estágio Obrigatório',
        'allowed_academic_periods' => ['3º ano'],
        'required_hours' => 160,
        'max_daily_hours' => 6,
        'max_weekly_hours' => 30,
        'safety_margin_days' => 7,
    ];

    $zeroPresentation = $helper->validateAll($base + [
        'supervisor_evaluation_weight' => 4,
        'report_weight' => 6,
        'presentation_weight' => 0,
        'very_good_value' => 3.0,
        'good_value' => 2.0,
        'satisfactory_value' => 1.0,
        'unsatisfactory_value' => 0.0,
    ]);

    expect($zeroPresentation->fails())->toBeFalse();

    $zeroSupervisor = $helper->validateAll($base + [
        'supervisor_evaluation_weight' => 0,
        'report_weight' => 6,
        'presentation_weight' => 4,
        'very_good_value' => 0.0,
        'good_value' => 0.0,
        'satisfactory_value' => 0.0,
        'unsatisfactory_value' => 0.0,
    ]);

    expect($zeroSupervisor->fails())->toBeFalse();

    $invalidZeroSupervisorConcepts = $helper->validateAll($base + [
        'supervisor_evaluation_weight' => 0,
        'report_weight' => 6,
        'presentation_weight' => 4,
        'very_good_value' => 1.0,
        'good_value' => 0.0,
        'satisfactory_value' => 0.0,
        'unsatisfactory_value' => 0.0,
    ]);

    expect($invalidZeroSupervisorConcepts->fails())->toBeTrue()
        ->and($invalidZeroSupervisorConcepts->errors()->has('very_good_value'))->toBeTrue();
});

it('calculates the consolidated grade using only non-zero weighted items when one item has weight zero', function () {
    $course = Course::factory()->create();
    $internshipType = InternshipType::factory()->create([
        'course_id' => $course->id,
        'supervisor_evaluation_weight' => 4,
        'report_weight' => 6,
        'presentation_weight' => 0,
        'very_good_value' => 3.0,
        'good_value' => 2.0,
        'satisfactory_value' => 1.0,
        'unsatisfactory_value' => 0.0,
    ]);

    $internship = Internship::factory()->create([
        'course_id' => $course->id,
        'internship_type_id' => $internshipType->id,
        'internship_type_snapshot' => [
            'id' => $internshipType->id,
            'name' => $internshipType->name,
            'rules' => [
                'required_hours' => 300,
                'max_daily_hours' => 6,
                'max_weekly_hours' => 30,
                'supervisor_evaluation_weight' => 4,
                'report_weight' => 6,
                'presentation_weight' => 0,
                'very_good_value' => 3.0,
                'good_value' => 2.0,
                'satisfactory_value' => 1.0,
                'unsatisfactory_value' => 0.0,
            ],
        ],
    ]);

    $evaluation = SupervisorEvaluation::factory()->submitted()->create([
        'internship_id' => $internship->id,
        'status' => EvaluationStatus::Approved,
        'reviewed_at' => now(),
        'hours_requirement_met' => true,
        'performance' => EvaluationConcept::Excellent->value,
        'comprehension' => EvaluationConcept::Excellent->value,
        'technical_knowledge' => EvaluationConcept::VeryGood->value,
        'organization' => EvaluationConcept::VeryGood->value,
        'initiative' => EvaluationConcept::VeryGood->value,
        'attendance' => EvaluationConcept::VeryGood->value,
        'discipline' => EvaluationConcept::Good->value,
        'sociability' => EvaluationConcept::Good->value,
        'cooperation' => EvaluationConcept::Good->value,
        'responsibility' => EvaluationConcept::Good->value,
    ]);

    $internship->update(['current_supervisor_evaluation_id' => $evaluation->id]);
    $internship->setRelation('currentSupervisorEvaluation', $evaluation);

    $calculator = app(InternshipGradeCalculator::class);
    $result = $calculator->calculate($internship, reportGrade: 5.5, presentationGrade: null);

    // Supervisor: (4*2 + 3*4 + 2*4) / 10 = (8 + 12 + 8) / 10 = 2.8
    // Report: 5.5, Presentation (weight 0): 0.0 => Consolidated: 8.3
    expect($result['supervisor_grade'])->toBe(2.8)
        ->and($result['consolidated_grade'])->toBe(8.3);
});

it('calculates the consolidated grade without division error when supervisor weight is zero', function () {
    $internship = Internship::factory()->create([
        'internship_type_snapshot' => [
            'rules' => [
                'required_hours' => 300,
                'max_daily_hours' => 6,
                'max_weekly_hours' => 30,
                'supervisor_evaluation_weight' => 0,
                'report_weight' => 6,
                'presentation_weight' => 4,
                'very_good_value' => 0.0,
                'good_value' => 0.0,
                'satisfactory_value' => 0.0,
                'unsatisfactory_value' => 0.0,
            ],
        ],
    ]);

    $result = app(InternshipGradeCalculator::class)->calculate($internship, reportGrade: 5.0, presentationGrade: 3.5);

    expect($result['supervisor_grade'])->toBe(0.0)
        ->and($result['consolidated_grade'])->toBe(8.5);
});
