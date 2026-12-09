<?php

use App\Actions\ManageHolidayRegistrationRequest;
use App\Actions\PreviewInternshipCalendar;
use App\Actions\ReviewInternshipRequest;
use App\Concerns\InternshipTypeValidationRules;
use App\Enums\AffiliationType;
use App\Enums\InternshipRequestStatus;
use App\Enums\InternshipStatus;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\City;
use App\Models\Course;
use App\Models\HolidayImportRun;
use App\Models\Internship;
use App\Models\InternshipRequest;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

it('rejects past dates when submitting a municipal holiday registration request', function () {
    $campus = Campus::factory()->create();
    $city = City::factory()->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    expect(fn () => app(ManageHolidayRegistrationRequest::class)->submit($officeUser, $officeAffiliation->id, [
        'kind' => 'holiday',
        'name' => 'Feriado Passado',
        'city_id' => $city->id,
        'date' => '2020-12-25',
    ]))->toThrow(function (ValidationException $exception): bool {
        return $exception->validator->errors()->first('date') === 'A data do feriado não pode estar no passado.';
    });
});

it('reports internship type weight sum and concept order errors in a single validation pass even when other fields fail', function () {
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

    $validator = $helper->validateAll([
        'course_id' => null,
        'name' => '',
        'allowed_academic_periods' => [],
        'required_hours' => 160,
        'supervisor_evaluation_weight' => 4,
        'report_weight' => 4,
        'presentation_weight' => 4,
        'very_good_value' => 2.0,
        'good_value' => 3.0,
        'satisfactory_value' => 1.0,
        'unsatisfactory_value' => 0.0,
        'max_daily_hours' => 6,
        'max_weekly_hours' => 30,
        'safety_margin_days' => 7,
    ]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('name'))->toBeTrue()
        ->and($validator->errors()->first('supervisor_evaluation_weight'))->toBe('A soma dos pesos deve ser exatamente 10.')
        ->and($validator->errors()->has('good_value'))->toBeTrue();
});

it('enforces a 255-character maximum length on course names', function () {
    $campus = Campus::factory()->create();
    $course = new Course(['campus_id' => $campus->id]);

    $tooLong = Validator::make(
        ['campus_id' => $campus->id, 'name' => str_repeat('A', 256), 'coordination_email' => 'coord@example.edu.br'],
        $course->validationRules(),
    );
    $atLimit = Validator::make(
        ['campus_id' => $campus->id, 'name' => str_repeat('A', 255), 'coordination_email' => 'coord@example.edu.br'],
        $course->validationRules(),
    );

    expect($tooLong->fails())->toBeTrue()
        ->and($tooLong->errors()->has('name'))->toBeTrue()
        ->and($atLimit->passes())->toBeTrue();
});

it('uses friendly pt-BR validation messages without leaking internal field or enum names on user creation', function () {
    $campus = Campus::factory()->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $response = $this->actingAs($officeUser)
        ->withSession(['active_affiliation_id' => $officeAffiliation->id])
        ->post(route('users.store'), [
            'cpf' => '52998224725',
            'type' => 'student',
        ]);

    $response->assertSessionHasErrors(['consulted_cpf', 'course_id', 'registration_number']);

    $errors = implode(' ', session('errors')->all());

    expect($errors)
        ->not->toContain('consulted cpf')
        ->not->toContain('student')
        ->not->toContain('supervisor')
        ->toContain('Consulte o CPF antes de salvar o cadastro.');
});

it('renders the internship detail page without fatal errors', function () {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();
    $internship = Internship::factory()->create(['course_id' => $course->id]);

    $this->actingAs($officeUser)
        ->withSession(['active_affiliation_id' => $officeAffiliation->id])
        ->get(route('internships.show', $internship))
        ->assertOk()
        ->assertSee('Ver calendário do estágio');
});

it('renders the internship indicators page and shows the coordinator warning when no courses are assigned', function () {
    $campus = Campus::factory()->create();
    $coordinator = User::factory()->create();
    $coordinatorAffiliation = Affiliation::factory()->for($coordinator)->for($campus)->create([
        'type' => AffiliationType::Coordinator,
    ]);

    $this->actingAs($coordinator)
        ->withSession(['active_affiliation_id' => $coordinatorAffiliation->id])
        ->get(route('internship-indicators.index'))
        ->assertOk()
        ->assertSee('Nenhum curso associado ao seu vínculo de coordenação')
        ->assertDontSee('Ajuste o período ou os filtros selecionados para visualizar resultados.');
});

it('allows starting review on a submitted request even when student birth date is missing', function () {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();
    $studentAffiliation = Affiliation::factory()->for($campus)->student()->create(['course_id' => $course->id]);

    $request = InternshipRequest::factory()->create([
        'affiliation_id' => $studentAffiliation->id,
        'course_id' => $course->id,
        'status' => InternshipRequestStatus::Draft,
    ]);
    $request->forceFill([
        'status' => InternshipRequestStatus::Submitted,
        'terms_accepted_at' => now(),
        'student_snapshot' => ['name' => $studentAffiliation->user->name],
    ])->saveQuietly();

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    $updated = app(ReviewInternshipRequest::class)->handle($officeUser, $request, 'begin');

    expect($updated->status)->toBe(InternshipRequestStatus::UnderReview);
});

it('previews the internship calendar even when the snapshot omits the rules key completely', function () {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();
    $internship = Internship::factory()->create([
        'course_id' => $course->id,
        'planned_start_date' => '2026-03-02',
        'projected_end_date' => '2026-06-30',
    ]);

    $internship->forceFill(['internship_type_snapshot' => ['name' => 'Estágio Obrigatório']])->saveQuietly();

    $state = $internship->workplaceAddress->city->state->value;
    foreach ([2026, 2027] as $year) {
        HolidayImportRun::query()->create(['year' => $year, 'territory' => 'national', 'status' => 'completed', 'completed_at' => now()]);
        HolidayImportRun::query()->create(['year' => $year, 'territory' => $state, 'status' => 'completed', 'completed_at' => now()]);
    }

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    $preview = app(PreviewInternshipCalendar::class)->handle($officeUser, $internship);

    expect($preview['calendar'])->not->toBeEmpty()
        ->and($preview['margin_days'])->toBe($internship->internshipType->safety_margin_days);
});

it('allows the internship office to update completed internships but not cancel them or update cancelled ones', function () {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $completed = Internship::factory()->create(['course_id' => $course->id, 'status' => InternshipStatus::Completed]);
    $cancelled = Internship::factory()->create(['course_id' => $course->id, 'status' => InternshipStatus::Cancelled]);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    expect($officeUser->can('update', $completed))->toBeTrue()
        ->and($officeUser->can('cancel', $completed))->toBeFalse()
        ->and($officeUser->can('update', $cancelled))->toBeFalse();
});
