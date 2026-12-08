<?php

use App\Actions\SyncSupervisorQualifications;
use App\Enums\EducationLevel;
use App\Enums\SupervisorQualificationType;
use App\Models\SupervisorQualification;
use App\Models\User;

it('replaces existing qualifications when destructive sync is allowed', function () {
    $user = User::factory()->create();
    $oldQualification = SupervisorQualification::factory()->for($user)->create([
        'type' => SupervisorQualificationType::Academic,
        'training_course' => 'Sistemas de Informação',
        'education_level' => EducationLevel::Undergraduate,
    ]);

    app(SyncSupervisorQualifications::class)->handle($user, [
        [
            'type' => SupervisorQualificationType::Professional->value,
            'experience_area' => 'Engenharia de Software',
            'experience_time' => '3 anos',
        ],
    ], allowDestructiveSync: true);

    $this->assertModelMissing($oldQualification);
    expect($user->supervisorQualifications()->count())->toBe(1);
    $this->assertDatabaseHas('supervisor_qualifications', [
        'user_id' => $user->id,
        'type' => SupervisorQualificationType::Professional->value,
        'experience_area' => 'Engenharia de Software',
    ]);
});

it('appends new qualifications without modifying or deleting existing ones when destructive sync is disabled', function () {
    $user = User::factory()->create();
    $existing = SupervisorQualification::factory()->for($user)->create([
        'type' => SupervisorQualificationType::Academic,
        'training_course' => 'Ciência da Computação',
        'education_level' => EducationLevel::Undergraduate,
    ]);

    app(SyncSupervisorQualifications::class)->handle($user, [
        [
            'id' => $existing->id,
            'type' => SupervisorQualificationType::Academic->value,
            'training_course' => 'Tentativa de Alteração',
            'education_level' => EducationLevel::Masters->value,
        ],
        [
            'type' => SupervisorQualificationType::Academic->value,
            'training_course' => 'Ciência da Computação',
            'education_level' => EducationLevel::Undergraduate->value,
        ],
        [
            'type' => SupervisorQualificationType::Professional->value,
            'experience_area' => 'Segurança da Informação',
            'experience_time' => '5 anos',
        ],
    ], allowDestructiveSync: false);

    $existing->refresh();

    expect($existing->training_course)->toBe('Ciência da Computação')
        ->and($existing->education_level)->toBe(EducationLevel::Undergraduate)
        ->and($user->supervisorQualifications()->count())->toBe(2);
});
