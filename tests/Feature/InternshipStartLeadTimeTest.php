<?php

use App\Actions\ManageStudentInternshipRequest;
use App\Enums\AffiliationType;
use App\Enums\InternshipRequestStatus;
use App\Enums\LegalCapacityDeclaration;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\GrantingParty;
use App\Models\HolidayImportRun;
use App\Models\InternshipRequest;
use App\Models\InternshipType;
use App\Models\User;
use App\Models\UserPersonalData;
use App\Support\InternshipStartLeadTime;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

function makeLeadTimeStudentRequest(CarbonImmutable $plannedStartDate): array
{
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $type = InternshipType::factory()->for($course)->create([
        'allowed_academic_periods' => ['3º ano'],
    ]);

    $studentUser = User::factory()->create();
    $studentAddress = Address::factory()->create();
    UserPersonalData::factory()->for($studentUser)->create([
        'birth_date' => '2000-01-15',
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
        'legal_capacity_declaration' => LegalCapacityDeclaration::Adult,
        'status' => InternshipRequestStatus::Draft,
    ]);

    return [$studentUser, $studentAffiliation, $request];
}

it('rejects a planned start date earlier than the configured lead time and states the earliest accepted date', function () {
    config(['internships.min_start_lead_days' => 15]);

    $earliest = app(InternshipStartLeadTime::class)->earliestStartDate();
    $tooEarly = $earliest->subDay();

    [$studentUser, $studentAffiliation, $request] = makeLeadTimeStudentRequest($tooEarly);

    $this->actingAs($studentUser);
    session(['active_affiliation_id' => $studentAffiliation->id]);

    expect(fn () => app(ManageStudentInternshipRequest::class)->handle(
        $studentUser,
        $studentAffiliation->id,
        $request,
        'submit',
        [],
        termsAccepted: true,
    ))->toThrow(function (ValidationException $exception) use ($earliest): bool {
        $message = $exception->validator->errors()->first('planned_start_date');

        return str_contains($message, '15 dias corridos')
            && str_contains($message, $earliest->format('d/m/Y'));
    });
});

it('accepts a planned start date on or after the configured minimum lead time', function () {
    config(['internships.min_start_lead_days' => 10]);

    $validStart = app(InternshipStartLeadTime::class)->earliestStartDate()->next(CarbonImmutable::MONDAY);

    [$studentUser, $studentAffiliation, $request] = makeLeadTimeStudentRequest($validStart);

    $this->actingAs($studentUser);
    session(['active_affiliation_id' => $studentAffiliation->id]);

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

it('uses the campus-specific min_start_lead_days when configured', function () {
    $earliestForCampus = CarbonImmutable::today(config('app.timezone'))->addDays(21);
    $tooEarly = $earliestForCampus->subDay();

    [$studentUser, $studentAffiliation, $request] = makeLeadTimeStudentRequest($tooEarly);
    $studentAffiliation->campus->update(['min_start_lead_days' => 21]);

    $this->actingAs($studentUser);
    session(['active_affiliation_id' => $studentAffiliation->id]);

    expect(fn () => app(ManageStudentInternshipRequest::class)->handle(
        $studentUser,
        $studentAffiliation->id,
        $request,
        'submit',
        [],
        termsAccepted: true,
    ))->toThrow(function (ValidationException $exception) use ($earliestForCampus): bool {
        $message = $exception->validator->errors()->first('planned_start_date');

        return str_contains($message, '21 dias corridos')
            && str_contains($message, $earliestForCampus->format('d/m/Y'));
    });
});
