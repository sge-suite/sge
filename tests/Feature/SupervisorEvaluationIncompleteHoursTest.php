<?php

use App\Actions\ManageSupervisorEvaluation;
use App\Enums\EvaluationStatus;
use App\Enums\HolidayScope;
use App\Enums\InternshipStatus;
use App\Jobs\DeliverSupervisorEvaluationNotice;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\Holiday;
use App\Models\HolidayImportRun;
use App\Models\Internship;
use App\Models\InternshipType;
use App\Models\SupervisorEvaluation;
use App\Models\User;
use App\Support\InternshipCalculationHistory;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;

function makeIncompleteHoursEvaluationContext(int $remainingHours = 20): array
{
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $type = InternshipType::factory()->for($course)->create([
        'required_hours' => 160,
        'max_daily_hours' => 6,
        'max_weekly_hours' => 30,
        'safety_margin_days' => 0,
    ]);

    $officeUser = User::factory()->create(['name' => 'Servidora Setor']);
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();
    $supervisorAffiliation = Affiliation::factory()->for($campus)->supervisor()->create();
    $workplaceAddress = Address::factory()->create();

    $state = $workplaceAddress->city->state->value;
    foreach ([2026, 2027] as $year) {
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => 'national'], ['status' => 'completed', 'completed_at' => now()]);
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => $state], ['status' => 'completed', 'completed_at' => now()]);
    }

    $internship = Internship::factory()->released()->create([
        'course_id' => $course->id,
        'internship_type_id' => $type->id,
        'supervisor_affiliation_id' => $supervisorAffiliation->id,
        'workplace_address_id' => $workplaceAddress->id,
        'status' => InternshipStatus::InProgress,
        'evaluation_released_at' => now(),
        'weekly_hours' => [
            'sunday' => 0, 'monday' => 4, 'tuesday' => 4, 'wednesday' => 4,
            'thursday' => 4, 'friday' => 4, 'saturday' => 0,
        ],
        'planned_start_date' => '2026-08-03',
        'projected_end_date' => '2026-08-14', // Friday
        'internship_type_snapshot' => [
            'id' => $type->id,
            'name' => $type->name,
            'rules' => [
                'required_hours' => 160,
                'max_daily_hours' => 6,
                'max_weekly_hours' => 30,
                'safety_margin_days' => 0,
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
        'status' => EvaluationStatus::Submitted,
        'hours_requirement_met' => false,
        'estimated_hours_remaining' => $remainingHours,
        'submitted_at' => now(),
    ]);

    return [$officeUser, $officeAffiliation, $internship, $evaluation, $workplaceAddress];
}

it('accepts an evaluation with incomplete hours, extends the projected end date by the exact balance respecting holidays, and records audit metadata', function () {
    [$officeUser, $officeAffiliation, $internship, $evaluation, $workplaceAddress] = makeIncompleteHoursEvaluationContext(remainingHours: 20);

    // Add a municipal holiday on Wednesday 2026-08-19
    // Starting from 2026-08-15 (Sat): Mon 17 (4h), Tue 18 (8h), Wed 19 (holiday), Thu 20 (12h), Fri 21 (16h), Mon 24 (20h) => 2026-08-24
    Holiday::query()->create([
        'name' => 'Feriado Municipal de Teste',
        'date' => '2026-08-19',
        'scope' => HolidayScope::Municipal,
        'city_id' => $workplaceAddress->city_id,
    ]);

    Queue::fake([DeliverSupervisorEvaluationNotice::class]);
    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    $approved = app(ManageSupervisorEvaluation::class)->handle(
        $officeUser,
        $internship,
        $officeAffiliation->id,
        'approve',
        ['review_notes' => 'Aceito para prorrogação pelo saldo faltante.'],
        $evaluation->id,
    );

    $internship->refresh();

    expect($approved->status)->toBe(EvaluationStatus::Approved)
        ->and($approved->reviewed_by_affiliation_id)->toBe($officeAffiliation->id)
        ->and($approved->reviewed_at)->not->toBeNull()
        ->and($approved->extended_from_end_date->toDateString())->toBe('2026-08-14')
        ->and($approved->extended_to_end_date->toDateString())->toBe('2026-08-24')
        ->and($internship->projected_end_date->toDateString())->toBe('2026-08-24')
        ->and($internship->status)->toBe(InternshipStatus::InProgress)
        ->and($internship->current_supervisor_evaluation_id)->toBeNull();

    $audit = Activity::query()
        ->where('subject_type', $approved->getMorphClass())
        ->where('subject_id', $approved->id)
        ->where('event', 'incomplete_hours_accepted')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->properties->get('accepted_by_affiliation_id'))->toBe($officeAffiliation->id)
        ->and($audit->properties->get('accepted_by_name'))->toBe('Servidora Setor')
        ->and($audit->properties->get('remaining_hours'))->toBe(20)
        ->and($audit->properties->get('previous_projected_end_date'))->toBe('2026-08-14')
        ->and($audit->properties->get('new_projected_end_date'))->toBe('2026-08-24');

    $calculation = Activity::forSubject($internship)->where('event', 'end_date_calculated')->latest('id')->first();
    expect($calculation)->not->toBeNull();

    $replayed = app(InternshipCalculationHistory::class)->replay($calculation);
    expect($replayed['projected_end_date'])->toBe('2026-08-24')
        ->and($replayed['credited_hours'])->toBe(20)
        ->and($replayed['calendar'])->not->toBeEmpty();
});

it('does not change the projected end date when returning an evaluation with incomplete hours', function () {
    [$officeUser, $officeAffiliation, $internship, $evaluation] = makeIncompleteHoursEvaluationContext(remainingHours: 20);

    Queue::fake([DeliverSupervisorEvaluationNotice::class]);
    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    $returned = app(ManageSupervisorEvaluation::class)->handle(
        $officeUser,
        $internship,
        $officeAffiliation->id,
        'return',
        ['review_notes' => 'Confirme o saldo exato com o discente antes de reenviar.'],
        $evaluation->id,
    );

    $internship->refresh();

    expect($returned->status)->toBe(EvaluationStatus::Returned)
        ->and($returned->reviewed_by_affiliation_id)->toBe($officeAffiliation->id)
        ->and($returned->extended_to_end_date)->toBeNull()
        ->and($internship->projected_end_date->toDateString())->toBe('2026-08-14');
});
