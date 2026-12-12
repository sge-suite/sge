<?php

use App\Actions\ManageInternship;
use App\Actions\UpdateInternshipData;
use App\Enums\AffiliationType;
use App\Enums\InternshipStatus;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\GrantingParty;
use App\Models\HolidayImportRun;
use App\Models\Internship;
use App\Models\InternshipType;
use App\Models\SupervisorQualification;
use App\Models\User;
use App\Support\InternshipCalculationHistory;
use Spatie\Activitylog\Models\Activity;

function makeEditableInternshipContext(): array
{
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $type = InternshipType::factory()->for($course)->create([
        'allowed_academic_periods' => ['3º ano'],
        'required_hours' => 40,
        'max_daily_hours' => 6,
        'max_weekly_hours' => 30,
        'safety_margin_days' => 0,
    ]);

    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();
    $studentAffiliation = Affiliation::factory()->for($campus)->for($course)->student()->create();
    $advisorAffiliation = Affiliation::factory()->for($campus)->state(['type' => AffiliationType::Advisor])->create();
    $supervisorUser = User::factory()->create();
    $supervisorAffiliation = Affiliation::factory()->for($supervisorUser)->for($campus)->supervisor()->create();
    $qualification = SupervisorQualification::factory()->for($supervisorUser)->create();
    $party = GrantingParty::factory()->for($campus)->create();
    $workplaceAddress = Address::factory()->create();

    $state = $workplaceAddress->city->state->value;
    foreach ([2026, 2027] as $year) {
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => 'national'], ['status' => 'completed', 'completed_at' => now()]);
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => $state], ['status' => 'completed', 'completed_at' => now()]);
    }

    $weeklyHours = [
        'sunday' => 0, 'monday' => 4, 'tuesday' => 4, 'wednesday' => 4,
        'thursday' => 4, 'friday' => 4, 'saturday' => 0,
    ];

    $internship = Internship::factory()->create([
        'course_id' => $course->id,
        'student_affiliation_id' => $studentAffiliation->id,
        'advisor_affiliation_id' => $advisorAffiliation->id,
        'supervisor_affiliation_id' => $supervisorAffiliation->id,
        'granting_party_id' => $party->id,
        'internship_type_id' => $type->id,
        'workplace_address_id' => $workplaceAddress->id,
        'student_snapshot' => [
            'name' => $studentAffiliation->user->name,
            'student_year_semester' => '3º ano',
            'birth_date' => '2000-01-10',
        ],
        'internship_type_snapshot' => [
            'id' => $type->id,
            'name' => $type->name,
            'rules' => [
                'allowed_academic_periods' => ['3º ano'],
                'required_hours' => 40,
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
        'supervisor_snapshot' => ['name' => $supervisorUser->name, 'job_role' => 'Analista', 'source_qualification_id' => $qualification->id],
        'weekly_hours' => $weeklyHours,
        'planned_start_date' => '2026-08-03', // Monday
        'projected_end_date' => '2026-08-14', // 40h at 20h/week => 10 working days (Aug 3..7, Aug 10..14)
        'status' => InternshipStatus::PendingFormalization,
    ]);

    return [$officeUser, $officeAffiliation, $internship, $type, $advisorAffiliation, $supervisorAffiliation, $qualification, $party, $workplaceAddress];
}

function buildUpdatePayload(Internship $internship, InternshipType $type, Affiliation $advisor, Affiliation $supervisor, SupervisorQualification $qualification, GrantingParty $party, Address $address, array $overrides = []): array
{
    return array_replace([
        'internship_type_id' => $type->id,
        'advisor_affiliation_id' => $advisor->id,
        'supervisor_affiliation_id' => $supervisor->id,
        'supervisor_qualification_id' => $qualification->id,
        'granting_party_id' => $party->id,
        'student_year_semester' => '3º ano',
        'activities' => $internship->activities,
        'internship_sector' => 'Tecnologia',
        'observations' => null,
        'planned_start_date' => $internship->planned_start_date->toDateString(),
        'weekly_hours' => $internship->weekly_hours,
        'is_remunerated' => false,
        'grant_value' => null,
        'transportation_allowance' => null,
        'address' => [
            'city_id' => $address->city_id,
            'street' => $address->street,
            'number' => $address->number,
            'complement' => $address->complement,
            'neighborhood' => $address->neighborhood,
            'zip_code' => $address->zip_code,
        ],
        'party' => [
            'name' => $party->name,
            'phone' => null,
            'email' => null,
            'representative_name' => null,
            'representative_role' => null,
            'field_of_activity' => null,
            'professional_council' => null,
            'council_registration_number' => null,
            'credentialing_process_number' => null,
        ],
        'supervisor' => [
            'job_role' => 'Analista',
            'phone' => null,
            'email' => null,
        ],
        'change_reason' => null,
        'planned_pauses' => [],
    ], $overrides);
}

it('recalculates projected end date when weekly hours change', function () {
    [$officeUser, $officeAffiliation, $internship, $type, $advisor, $supervisor, $qualification, $party, $address] = makeEditableInternshipContext();

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    // Reduce from 20h/week (4h/day) to 10h/week (2h/day) => needs 20 working days (4 weeks) => Aug 28
    $updated = app(UpdateInternshipData::class)->handle(
        $officeUser,
        $internship,
        $officeAffiliation->id,
        $internship->getRawOriginal('updated_at'),
        buildUpdatePayload($internship, $type, $advisor, $supervisor, $qualification, $party, $address, [
            'weekly_hours' => [
                'sunday' => 0, 'monday' => 2, 'tuesday' => 2, 'wednesday' => 2,
                'thursday' => 2, 'friday' => 2, 'saturday' => 0,
            ],
        ]),
    );

    expect($updated->projected_end_date->toDateString())->toBe('2026-08-28');
});

it('recalculates projected end date when planned start date changes', function () {
    [$officeUser, $officeAffiliation, $internship, $type, $advisor, $supervisor, $qualification, $party, $address] = makeEditableInternshipContext();

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    // Move start date forward by 1 week (Aug 10) => end date moves forward by 1 week (Aug 21)
    $updated = app(UpdateInternshipData::class)->handle(
        $officeUser,
        $internship,
        $officeAffiliation->id,
        $internship->getRawOriginal('updated_at'),
        buildUpdatePayload($internship, $type, $advisor, $supervisor, $qualification, $party, $address, [
            'planned_start_date' => '2026-08-10',
        ]),
    );

    expect($updated->projected_end_date->toDateString())->toBe('2026-08-21');
});

it('recalculates projected end date when adding and removing a pause', function () {
    [$officeUser, $officeAffiliation, $internship] = makeEditableInternshipContext();

    $internship->update([
        'status' => InternshipStatus::InProgress,
        'released_at' => now(),
        'released_by_affiliation_id' => $officeAffiliation->id,
    ]);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    // Add a 1-week pause (Aug 10..14) => end date shifts from Aug 14 to Aug 21
    $withPause = app(ManageInternship::class)->handle(
        $officeUser,
        $internship,
        $officeAffiliation->id,
        'save_pause',
        [
            'starts_at' => '2026-08-10',
            'ends_at' => '2026-08-14',
            'reason' => 'Recesso da concedente',
        ],
    );

    expect($withPause->projected_end_date->toDateString())->toBe('2026-08-21');

    $pauseId = $withPause->pauses()->firstOrFail()->id;

    // Remove pause => end date returns to Aug 14
    $withoutPause = app(ManageInternship::class)->handle(
        $officeUser,
        $withPause,
        $officeAffiliation->id,
        'remove_pause',
        [],
        $pauseId,
    );

    expect($withoutPause->projected_end_date->toDateString())->toBe('2026-08-14');
});

it('recalculates projected end date from remaining hours and a new period start date', function () {
    [$officeUser, $officeAffiliation, $internship] = makeEditableInternshipContext();

    $internship->update([
        'status' => InternshipStatus::InProgress,
        'released_at' => now(),
        'released_by_affiliation_id' => $officeAffiliation->id,
    ]);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    // 16h remaining starting Monday 2026-09-07 at 4h/day (Mon-Fri): Mon 7 is holiday (Independencia), Tue 8 (4h), Wed 9 (8h), Thu 10 (12h), Fri 11 (16h) => 2026-09-11
    $recalculated = app(ManageInternship::class)->handle(
        $officeUser,
        $internship,
        $officeAffiliation->id,
        'recalculate_remaining',
        [
            'calc_start_date' => '2026-09-08',
            'remaining_hours' => 16,
        ],
    );

    expect($recalculated->projected_end_date->toDateString())->toBe('2026-09-11');

    $calculation = Activity::forSubject($recalculated)->where('event', 'end_date_calculated')->latest('id')->first();
    expect($calculation)->not->toBeNull();

    $replayed = app(InternshipCalculationHistory::class)->replay($calculation);
    expect($replayed['projected_end_date'])->toBe('2026-09-11')
        ->and($replayed['credited_hours'])->toBe(16)
        ->and($replayed['calendar'])->not->toBeEmpty();
});
