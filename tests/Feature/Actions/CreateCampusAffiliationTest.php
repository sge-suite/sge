<?php

use App\Actions\CreateCampusAffiliation;
use App\Enums\AffiliationType;
use App\Enums\EducationLevel;
use App\Enums\SupervisorQualificationType;
use App\Jobs\SendEmailDelivery;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\SupervisorQualification;
use App\Models\User;
use App\Models\UserPersonalData;
use Illuminate\Support\Facades\Queue;

it('preserves existing personal data and qualifications when adding a supervisor affiliation to a user from another campus', function () {
    Queue::fake([SendEmailDelivery::class]);

    $campusA = Campus::factory()->create();
    $campusB = Campus::factory()->create();

    $actor = User::factory()->create();
    $actorAffiliation = Affiliation::factory()->for($actor)->for($campusA)->server()->create();

    $existingUser = User::factory()->create();
    Affiliation::factory()->for($existingUser)->for($campusB)->supervisor()->create();
    UserPersonalData::factory()->for($existingUser)->create([
        'phone' => '(55) 99999-1111',
        'job_role' => 'Engenheiro Sênior',
    ]);
    $existingQualification = SupervisorQualification::factory()->for($existingUser)->create([
        'type' => SupervisorQualificationType::Academic,
        'training_course' => 'Engenharia de Computação',
        'education_level' => EducationLevel::Undergraduate,
    ]);

    $this->actingAs($actor);
    session(['active_affiliation_id' => $actorAffiliation->id]);

    $newAffiliation = app(CreateCampusAffiliation::class)->handle($actor, [
        'cpf' => $existingUser->cpf,
        'email' => 'supervisor.campusa@example.edu.br',
        'type' => AffiliationType::Supervisor->value,
        'phone' => '(11) 98888-2222',
        'job_role' => 'Cargo Sobrescrito',
        'qualifications' => [
            [
                'type' => SupervisorQualificationType::Professional->value,
                'experience_area' => 'Gestão de Projetos',
                'experience_time' => '4 anos',
            ],
        ],
    ]);

    $existingUser->refresh();

    expect($newAffiliation->campus_id)->toBe($campusA->id)
        ->and($newAffiliation->type)->toBe(AffiliationType::Supervisor)
        ->and($existingUser->personalData->phone)->toBe('55999991111')
        ->and($existingUser->personalData->job_role)->toBe('Engenheiro Sênior')
        ->and($existingUser->supervisorQualifications()->count())->toBe(2);

    $this->assertModelExists($existingQualification);
    Queue::assertPushed(SendEmailDelivery::class);
});

it('protects system administrator personal data and qualifications from internship office overwrites', function () {
    Queue::fake([SendEmailDelivery::class]);

    $campusA = Campus::factory()->create();

    $actor = User::factory()->create();
    $actorAffiliation = Affiliation::factory()->for($actor)->for($campusA)->server()->create();

    $admin = User::factory()->create();
    Affiliation::factory()->for($admin)->global()->create();
    UserPersonalData::factory()->for($admin)->create([
        'phone' => '(51) 99999-0000',
        'job_role' => 'Administrador Geral',
    ]);
    $adminQualification = SupervisorQualification::factory()->for($admin)->professional()->create();

    $this->actingAs($actor);
    session(['active_affiliation_id' => $actorAffiliation->id]);

    app(CreateCampusAffiliation::class)->handle($actor, [
        'cpf' => $admin->cpf,
        'email' => 'admin.supervisor@example.edu.br',
        'type' => AffiliationType::Supervisor->value,
        'phone' => '(11) 97777-3333',
        'job_role' => 'Outro Cargo',
        'qualifications' => [],
    ]);

    $admin->refresh();

    expect($admin->personalData->phone)->toBe('51999990000')
        ->and($admin->personalData->job_role)->toBe('Administrador Geral')
        ->and($admin->supervisorQualifications()->count())->toBe(1);

    $this->assertModelExists($adminQualification);
    Queue::assertPushed(SendEmailDelivery::class);
});

it('updates personal data and syncs qualifications when actor is authorized to update the user', function () {
    Queue::fake([SendEmailDelivery::class]);

    $campusA = Campus::factory()->create();

    $actor = User::factory()->create();
    $actorAffiliation = Affiliation::factory()->for($actor)->for($campusA)->server()->create();

    $localUser = User::factory()->create();
    Affiliation::factory()->for($localUser)->for($campusA)->create([
        'type' => AffiliationType::Advisor,
    ]);
    UserPersonalData::factory()->for($localUser)->create([
        'phone' => '(55) 99999-1111',
        'job_role' => 'Cargo Antigo',
    ]);
    $oldQualification = SupervisorQualification::factory()->for($localUser)->create();

    $this->actingAs($actor);
    session(['active_affiliation_id' => $actorAffiliation->id]);

    app(CreateCampusAffiliation::class)->handle($actor, [
        'cpf' => $localUser->cpf,
        'email' => 'local.supervisor@example.edu.br',
        'type' => AffiliationType::Supervisor->value,
        'phone' => '(55) 98888-4444',
        'job_role' => 'Cargo Atualizado',
        'qualifications' => [
            [
                'type' => SupervisorQualificationType::Professional->value,
                'experience_area' => 'Qualidade',
                'experience_time' => '6 anos',
            ],
        ],
    ]);

    $localUser->refresh();

    expect($localUser->personalData->phone)->toBe('55988884444')
        ->and($localUser->personalData->job_role)->toBe('Cargo Atualizado')
        ->and($localUser->supervisorQualifications()->count())->toBe(1);

    $this->assertModelMissing($oldQualification);
    Queue::assertPushed(SendEmailDelivery::class);
});
