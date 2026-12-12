<?php

use App\Actions\ManageStudentInternshipRequest;
use App\Actions\UpdateInternshipData;
use App\Enums\AffiliationType;
use App\Enums\InternshipRequestStatus;
use App\Enums\LegalCapacityDeclaration;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\GrantingParty;
use App\Models\HolidayImportRun;
use App\Models\Internship;
use App\Models\InternshipRequest;
use App\Models\InternshipType;
use App\Models\SupervisorQualification;
use App\Models\User;
use App\Models\UserPersonalData;
use App\Support\InternshipMinimumAge;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

function makeReadyStudentRequest(CarbonImmutable $birthDate, CarbonImmutable $plannedStartDate): array
{
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $type = InternshipType::factory()->for($course)->create([
        'allowed_academic_periods' => ['3º ano'],
    ]);

    $studentUser = User::factory()->create();
    $studentAddress = Address::factory()->create();
    UserPersonalData::factory()->for($studentUser)->create([
        'birth_date' => $birthDate->toDateString(),
        'address_id' => $studentAddress->id,
    ]);
    $studentAffiliation = Affiliation::factory()->for($studentUser)->for($campus)->for($course)->student()->create();

    $advisorUser = User::factory()->create();
    $advisorAffiliation = Affiliation::factory()->for($advisorUser)->for($campus)->state(['type' => AffiliationType::Advisor])->create();

    $supervisorUser = User::factory()->create();
    UserPersonalData::factory()->for($supervisorUser)->create();
    $supervisorAffiliation = Affiliation::factory()->for($supervisorUser)->for($campus)->supervisor()->create();

    $party = GrantingParty::factory()->for($campus)->create([
        'phone' => '(55) 99999-9999',
        'email' => 'concedente@example.com',
    ]);

    $state = $party->address->city->state->value;
    foreach ([$plannedStartDate->year, $plannedStartDate->year + 1] as $year) {
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => 'national'], ['status' => 'completed', 'completed_at' => now()]);
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => $state], ['status' => 'completed', 'completed_at' => now()]);
    }

    $request = InternshipRequest::factory()->create([
        'affiliation_id' => $studentAffiliation->id,
        'course_id' => $course->id,
        'internship_type_id' => $type->id,
        'student_year_semester' => '3º ano',
        'advisor_affiliation_id' => $advisorAffiliation->id,
        'granting_party_id' => $party->id,
        'supervisor_affiliation_id' => $supervisorAffiliation->id,
        'supervisor_snapshot' => ['job_role' => 'Analista'],
        'activities' => 'Acompanhar rotinas técnicas do setor.',
        'internship_sector' => 'Tecnologia',
        'planned_start_date' => $plannedStartDate->toDateString(),
        'weekly_hours' => [
            'sunday' => 0, 'monday' => 4, 'tuesday' => 4, 'wednesday' => 4,
            'thursday' => 4, 'friday' => 4, 'saturday' => 0,
        ],
        'is_remunerated' => false,
        'legal_capacity_declaration' => LegalCapacityDeclaration::Minor,
        'legal_guardian_name' => 'Responsável Legal',
        'legal_guardian_cpf' => '11144477735',
        'legal_guardian_kinship' => 'Mãe',
        'legal_guardian_email' => 'responsavel@example.com',
        'status' => InternshipRequestStatus::Draft,
    ]);

    return [$studentUser, $studentAffiliation, $request];
}

it('blocks starting an internship before turning 16 with a message stating the earliest eligible date', function () {
    $today = CarbonImmutable::today(config('app.timezone'));
    $turns16On = $today->addDays(30)->next(CarbonImmutable::MONDAY);
    $birthDate = $turns16On->subYears(16);
    $tooEarlyStart = $turns16On->subDays(7);

    [$studentUser, $studentAffiliation, $request] = makeReadyStudentRequest($birthDate, $tooEarlyStart);

    $this->actingAs($studentUser);
    session(['active_affiliation_id' => $studentAffiliation->id]);

    expect(app(InternshipMinimumAge::class)->isUnderMinimumAgeToday($birthDate->toDateString()))->toBeTrue();

    expect(fn () => app(ManageStudentInternshipRequest::class)->handle(
        $studentUser,
        $studentAffiliation->id,
        $request,
        'submit',
        [],
        termsAccepted: true,
    ))->toThrow(function (ValidationException $exception) use ($turns16On): bool {
        $message = $exception->validator->errors()->first('planned_start_date');

        return str_contains($message, '16 anos')
            && str_contains($message, $turns16On->format('d/m/Y'));
    });
});

it('allows a 15-year-old student to submit a request when the start date is on or after their 16th birthday', function () {
    $today = CarbonImmutable::today(config('app.timezone'));
    $turns16On = $today->addDays(20)->next(CarbonImmutable::MONDAY);
    $birthDate = $turns16On->subYears(16);

    [$studentUser, $studentAffiliation, $request] = makeReadyStudentRequest($birthDate, $turns16On);

    $this->actingAs($studentUser);
    session(['active_affiliation_id' => $studentAffiliation->id]);

    expect(app(InternshipMinimumAge::class)->isUnderMinimumAgeToday($birthDate->toDateString()))->toBeTrue();

    $submitted = app(ManageStudentInternshipRequest::class)->handle(
        $studentUser,
        $studentAffiliation->id,
        $request,
        'submit',
        [],
        termsAccepted: true,
    );

    expect($submitted->status)->toBe(InternshipRequestStatus::Submitted);
});

it('blocks changing an internship start date to before the student turns 16 via sector edit', function () {
    $today = CarbonImmutable::today(config('app.timezone'));
    $turns16On = $today->addDays(30)->next(CarbonImmutable::MONDAY);
    $birthDate = $turns16On->subYears(16);

    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $type = InternshipType::factory()->for($course)->create(['allowed_academic_periods' => ['3º ano']]);
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();
    $studentAffiliation = Affiliation::factory()->for($campus)->for($course)->student()->create();
    $advisorAffiliation = Affiliation::factory()->for($campus)->state(['type' => AffiliationType::Advisor])->create();
    $supervisorUser = User::factory()->create();
    $supervisorAffiliation = Affiliation::factory()->for($supervisorUser)->for($campus)->supervisor()->create();
    $qualification = SupervisorQualification::factory()->for($supervisorUser)->create();
    $party = GrantingParty::factory()->for($campus)->create([
        'phone' => '(55) 99999-9999',
        'email' => 'concedente@example.com',
    ]);

    $state = $party->address->city->state->value;
    foreach ([$turns16On->year, $turns16On->year + 1] as $year) {
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => 'national'], ['status' => 'completed', 'completed_at' => now()]);
        HolidayImportRun::query()->firstOrCreate(['year' => $year, 'territory' => $state], ['status' => 'completed', 'completed_at' => now()]);
    }
    $workplaceAddress = Address::factory()->create();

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
            'birth_date' => $birthDate->toDateString(),
        ],
        'internship_type_snapshot' => [
            'id' => $type->id,
            'name' => $type->name,
            'rules' => [
                'allowed_academic_periods' => ['3º ano'],
                'required_hours' => 160,
                'max_daily_hours' => 6,
                'max_weekly_hours' => 30,
                'safety_margin_days' => 7,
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
        'planned_start_date' => $turns16On->toDateString(),
        'projected_end_date' => $turns16On->addMonths(3)->toDateString(),
    ]);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    expect(fn () => app(UpdateInternshipData::class)->handle(
        $officeUser,
        $internship,
        $officeAffiliation->id,
        $internship->getRawOriginal('updated_at'),
        [
            'internship_type_id' => $type->id,
            'advisor_affiliation_id' => $advisorAffiliation->id,
            'supervisor_affiliation_id' => $supervisorAffiliation->id,
            'supervisor_qualification_id' => $qualification->id,
            'granting_party_id' => $party->id,
            'student_year_semester' => '3º ano',
            'activities' => $internship->activities,
            'internship_sector' => 'Tecnologia',
            'observations' => null,
            'planned_start_date' => $turns16On->subDays(7)->toDateString(),
            'weekly_hours' => $internship->weekly_hours,
            'is_remunerated' => false,
            'grant_value' => null,
            'transportation_allowance' => null,
            'address' => [
                'city_id' => $workplaceAddress->city_id,
                'street' => $workplaceAddress->street,
                'number' => $workplaceAddress->number,
                'neighborhood' => $workplaceAddress->neighborhood,
                'zip_code' => $workplaceAddress->zip_code,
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
        ],
    ))->toThrow(function (ValidationException $exception) use ($turns16On): bool {
        $message = $exception->validator->errors()->first('planned_start_date');

        return str_contains($message, '16 anos')
            && str_contains($message, $turns16On->format('d/m/Y'));
    });
});
