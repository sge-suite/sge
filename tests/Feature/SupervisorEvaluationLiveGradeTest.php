<?php

use App\Enums\EducationLevel;
use App\Enums\EvaluationConcept;
use App\Enums\EvaluationStatus;
use App\Enums\InternshipStatus;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\Internship;
use App\Models\InternshipType;
use App\Models\SupervisorEvaluation;
use App\Models\User;
use App\Support\InternshipGradeCalculator;
use Livewire\Livewire;

it('matches the server grade calculation exactly in previewSupervisorGrade and handles weight zero', function () {
    $rules = [
        'required_hours' => 160,
        'max_daily_hours' => 6,
        'max_weekly_hours' => 30,
        'supervisor_evaluation_weight' => 4,
        'report_weight' => 3,
        'presentation_weight' => 3,
        'very_good_value' => 3.0,
        'good_value' => 2.0,
        'satisfactory_value' => 1.0,
        'unsatisfactory_value' => 0.0,
    ];

    $criteria = [
        'performance' => EvaluationConcept::Excellent->value,
        'comprehension' => EvaluationConcept::Excellent->value,
        'technical_knowledge' => EvaluationConcept::VeryGood->value,
        'organization' => EvaluationConcept::VeryGood->value,
        'initiative' => EvaluationConcept::VeryGood->value,
        'attendance' => EvaluationConcept::Good->value,
        'discipline' => EvaluationConcept::Good->value,
        'sociability' => EvaluationConcept::Good->value,
        'cooperation' => EvaluationConcept::Satisfactory->value,
        'responsibility' => EvaluationConcept::Unsatisfactory->value,
    ];

    $calculator = app(InternshipGradeCalculator::class);
    $preview = $calculator->previewSupervisorGrade($rules, $criteria);

    $internship = Internship::factory()->create([
        'internship_type_snapshot' => ['rules' => $rules],
    ]);
    $evaluation = SupervisorEvaluation::factory()->submitted()->create([
        'internship_id' => $internship->id,
        'status' => EvaluationStatus::Approved,
        'reviewed_at' => now(),
        ...$criteria,
    ]);
    $internship->update(['current_supervisor_evaluation_id' => $evaluation->id]);
    $internship->setRelation('currentSupervisorEvaluation', $evaluation);

    $server = $calculator->calculate($internship, reportGrade: 2.5, presentationGrade: 2.5);

    expect($preview['is_complete'])->toBeTrue()
        ->and($preview['grade'])->toBe($server['supervisor_grade'])
        ->and($preview['grade'])->toBe(2.4);

    $zeroPreview = $calculator->previewSupervisorGrade(
        array_replace($rules, [
            'supervisor_evaluation_weight' => 0,
            'report_weight' => 6,
            'presentation_weight' => 4,
            'very_good_value' => 0.0,
            'good_value' => 0.0,
            'satisfactory_value' => 0.0,
            'unsatisfactory_value' => 0.0,
        ]),
        $criteria,
    );

    expect($zeroPreview['is_zero_weight'])->toBeTrue()
        ->and($zeroPreview['grade'])->toBe(0.0);
});

it('updates the live supervisor average in the evaluation form as criteria change', function () {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $type = InternshipType::factory()->for($course)->create([
        'supervisor_evaluation_weight' => 4,
        'report_weight' => 3,
        'presentation_weight' => 3,
        'very_good_value' => 3.0,
        'good_value' => 2.0,
        'satisfactory_value' => 1.0,
        'unsatisfactory_value' => 0.0,
    ]);

    $supervisorUser = User::factory()->create();
    $supervisorAffiliation = Affiliation::factory()->for($supervisorUser)->for($campus)->supervisor()->create();

    $internship = Internship::factory()->released()->create([
        'course_id' => $course->id,
        'internship_type_id' => $type->id,
        'supervisor_affiliation_id' => $supervisorAffiliation->id,
        'status' => InternshipStatus::InProgress,
        'evaluation_released_at' => now(),
        'internship_type_snapshot' => [
            'id' => $type->id,
            'name' => $type->name,
            'rules' => [
                'required_hours' => 160,
                'max_daily_hours' => 6,
                'max_weekly_hours' => 30,
                'supervisor_evaluation_weight' => 4,
                'report_weight' => 3,
                'presentation_weight' => 3,
                'very_good_value' => 3.0,
                'good_value' => 2.0,
                'satisfactory_value' => 1.0,
                'unsatisfactory_value' => 0.0,
            ],
        ],
    ]);

    $evaluation = SupervisorEvaluation::factory()->create([
        'internship_id' => $internship->id,
        'supervisor_affiliation_id' => $supervisorAffiliation->id,
        'status' => EvaluationStatus::Draft,
        'hours_requirement_met' => true,
        'has_academic_background' => true,
        'training_course' => 'Sistemas de Informação',
        'education_level' => EducationLevel::Undergraduate,
        'job_role' => 'Analista',
    ]);

    $this->actingAs($supervisorUser);
    session(['active_affiliation_id' => $supervisorAffiliation->id]);

    Livewire::test('pages::supervisor-evaluations.show', ['supervisorEvaluation' => $evaluation])
        ->assertSet('step', 2)
        ->assertSee('— / 4,0')
        ->set('values.performance', EvaluationConcept::Excellent->value)
        ->assertSee('4,0 / 4,0')
        ->set('values.comprehension', EvaluationConcept::Good->value)
        ->assertSee('3,0 / 4,0');
});
