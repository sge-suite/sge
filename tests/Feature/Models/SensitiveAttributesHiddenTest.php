<?php

use App\Models\GeneratedDocument;
use App\Models\Internship;
use App\Models\SupervisorRegistrationRequest;
use App\Models\UserPersonalData;

test('Internship hides sensitive snapshots from array serialization', function () {
    $internship = new Internship([
        'student_snapshot' => ['name' => 'Ana', 'cpf' => '52998224725'],
        'supervisor_snapshot' => ['name' => 'Carlos', 'cpf' => '11144477735'],
        'activities' => 'Desenvolvimento de sistemas',
    ]);

    expect($internship->toArray())
        ->not->toHaveKeys(['student_snapshot', 'supervisor_snapshot'])
        ->toHaveKey('activities', 'Desenvolvimento de sistemas');
});

test('GeneratedDocument hides snapshot and generation_token from array serialization', function () {
    $document = new GeneratedDocument([
        'snapshot' => ['values' => ['DISCENTE_CPF' => '529.982.247-25']],
        'generation_token' => '00000000-0000-4000-8000-000000000001',
        'protocol_number' => 'PROT-2026-001',
    ]);

    expect($document->toArray())
        ->not->toHaveKeys(['snapshot', 'generation_token'])
        ->toHaveKey('protocol_number', 'PROT-2026-001');
});

test('UserPersonalData hides personal identifiers from array serialization', function () {
    $personalData = new UserPersonalData([
        'rg' => '123456789',
        'rg_issuer' => 'SSP/RS',
        'rg_issue_date' => '2015-01-10',
        'birth_date' => '2000-05-20',
        'phone' => '(55) 99999-8888',
        'job_role' => 'Analista',
    ]);

    expect($personalData->toArray())
        ->not->toHaveKeys(['rg', 'rg_issuer', 'rg_issue_date', 'birth_date', 'phone'])
        ->toHaveKey('job_role', 'Analista');
});

test('SupervisorRegistrationRequest hides cpf and phone from array serialization', function () {
    $request = new SupervisorRegistrationRequest([
        'name' => 'Supervisor Teste',
        'cpf' => '52998224725',
        'phone' => '(55) 99999-7777',
        'job_role' => 'Coordenador Técnico',
    ]);

    expect($request->toArray())
        ->not->toHaveKeys(['cpf', 'phone'])
        ->toHaveKeys(['name', 'job_role']);
});

test('media library restricts uploads to an explicit extension allowlist', function () {
    expect(config('media-library.allowed_extensions'))
        ->toBe(['pdf', 'docx', 'png', 'jpg', 'jpeg']);
});
