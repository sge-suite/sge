<?php

use App\Actions\CopyAddress;
use App\Actions\UpdateOwnPersonalData;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\City;
use App\Models\Course;
use App\Models\DocumentTemplate;
use App\Models\Internship;
use App\Models\User;
use App\Support\GeneratedDocumentSnapshot;

it('stores optional address complement, trims blanks to null, and copies it in historical snapshots', function () {
    $city = City::factory()->create();

    $withoutComplement = Address::factory()->create([
        'city_id' => $city->id,
        'street' => 'Rua das Flores',
        'number' => '123',
        'complement' => '   ',
        'neighborhood' => 'Centro',
        'zip_code' => '98801000',
    ]);

    expect($withoutComplement->complement)->toBeNull()
        ->and($withoutComplement->streetLine())->toBe('Rua das Flores, 123');

    $withComplement = Address::factory()->create([
        'city_id' => $city->id,
        'street' => 'Av. Brasil',
        'number' => '450',
        'complement' => 'Sala 302',
        'neighborhood' => 'Centro',
        'zip_code' => '98801000',
    ]);

    expect($withComplement->complement)->toBe('Sala 302')
        ->and($withComplement->streetLine())->toBe('Av. Brasil, 450, Sala 302');

    $copy = app(CopyAddress::class)->handle($withComplement);

    expect($copy->id)->not->toBe($withComplement->id)
        ->and($copy->complement)->toBe('Sala 302');
});

it('saves student personal data address both with and without complement', function () {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $city = City::factory()->create();
    $user = User::factory()->create();
    $affiliation = Affiliation::factory()->for($user)->for($campus)->for($course)->student()->create();

    $this->actingAs($user);
    session(['active_affiliation_id' => $affiliation->id]);

    $updated = app(UpdateOwnPersonalData::class)->handle($user, $affiliation->id, [
        'address' => [
            'city_id' => $city->id,
            'street' => 'Rua Sete de Setembro',
            'number' => '100',
            'complement' => 'Apto 4B',
            'neighborhood' => 'Centro',
            'zip_code' => '98801-000',
        ],
    ]);

    expect($updated->address->complement)->toBe('Apto 4B');

    $cleared = app(UpdateOwnPersonalData::class)->handle($user, $affiliation->id, [
        'address' => [
            'city_id' => $city->id,
            'street' => 'Rua Sete de Setembro',
            'number' => '100',
            'complement' => '',
            'neighborhood' => 'Centro',
            'zip_code' => '98801-000',
        ],
    ]);

    expect($cleared->address->complement)->toBeNull();
});

it('includes complement in generated document address variables when present and allows it to be empty', function () {
    $studentAddress = Address::factory()->create([
        'street' => 'Rua A',
        'number' => '10',
        'complement' => 'Bloco B',
        'neighborhood' => 'Centro',
    ]);
    $workplaceAddress = Address::factory()->create([
        'street' => 'Rua B',
        'number' => '20',
        'complement' => null,
        'neighborhood' => 'Industrial',
    ]);

    $internship = Internship::factory()->create([
        'student_address_id' => $studentAddress->id,
        'workplace_address_id' => $workplaceAddress->id,
    ]);

    $actor = Affiliation::factory()->for($internship->course->campus)->server()->create();
    $template = DocumentTemplate::factory()->for($internship->course->campus)->create();

    $snapshot = app(GeneratedDocumentSnapshot::class)->build(
        $internship,
        $template,
        $actor,
        [
            'DISCENTE_ENDERECO',
            'DISCENTE_COMPLEMENTO',
            'CONCEDENTE_ENDERECO',
            'CONCEDENTE_COMPLEMENTO',
        ],
        now(),
        coordinator: false,
    );

    expect($snapshot['values']['DISCENTE_ENDERECO'])->toContain('Rua A, 10, Bloco B')
        ->and($snapshot['values']['DISCENTE_COMPLEMENTO'])->toBe('Bloco B')
        ->and($snapshot['values']['CONCEDENTE_ENDERECO'])->toContain('Rua B, 20 ·')
        ->and($snapshot['values']['CONCEDENTE_COMPLEMENTO'])->toBe('');
});
