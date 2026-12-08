<?php

use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\User;

it('rejects Unicode emojis in form submissions', function () {
    $campus = Campus::factory()->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $response = $this->actingAs($officeUser)
        ->withSession(['active_affiliation_id' => $officeAffiliation->id])
        ->post(route('courses.store'), [
            'name' => 'Curso Teste 😀',
            'coordination_email' => 'coord@example.edu.br',
        ]);

    $response->assertSessionHasErrors([
        'name' => 'Não é permitido utilizar emojis neste campo.',
    ]);
});

it('allows Portuguese accented characters and punctuation in form submissions', function () {
    $campus = Campus::factory()->create();
    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $response = $this->actingAs($officeUser)
        ->withSession(['active_affiliation_id' => $officeAffiliation->id])
        ->post(route('courses.store'), [
            'name' => 'Técnico em Informática — Campus Santo Augusto (1º Semestre)',
            'coordination_email' => 'coord@example.edu.br',
        ]);

    $response->assertSessionDoesntHaveErrors(['name']);
});
