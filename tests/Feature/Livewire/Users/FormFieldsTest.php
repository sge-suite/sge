<?php

use App\Enums\AffiliationType;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\SupervisorQualification;
use App\Models\User;
use App\Models\UserPersonalData;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

it('hides personal and login details when looking up a cpf belonging to another campus', function () {
    $campusA = Campus::factory()->create();
    $campusB = Campus::factory()->create();

    $actor = User::factory()->create();
    $actorAffiliation = Affiliation::factory()->for($actor)->for($campusA)->server()->create();

    $otherCampusUser = User::factory()->create([
        'name' => 'Sigiloso Outro Campus',
        'email' => 'sigiloso.campusb@example.edu.br',
    ]);
    Affiliation::factory()->for($otherCampusUser)->for($campusB)->supervisor()->create();
    UserPersonalData::factory()->for($otherCampusUser)->create([
        'phone' => '(55) 99999-1234',
        'job_role' => 'Cargo Sigiloso',
    ]);
    SupervisorQualification::factory()->for($otherCampusUser)->create();

    $this->actingAs($actor);
    session(['active_affiliation_id' => $actorAffiliation->id]);
    RateLimiter::clear('cpf-lookup:'.$actor->id.':'.$actorAffiliation->id);

    Livewire::test('users.form-fields')
        ->set('cpf', $otherCampusUser->cpf)
        ->call('lookupCpf')
        ->assertSet('consultedCpf', $otherCampusUser->cpf)
        ->assertSet('email', '')
        ->assertSet('phone', '')
        ->assertSet('jobRole', '')
        ->assertSet('qualifications', [])
        ->assertDontSee('Sigiloso Outro Campus')
        ->assertDontSee('sigiloso.campusb@example.edu.br')
        ->assertSee('Conta já existente para o CPF informado.');
});

it('reveals account details when looking up a cpf belonging to the same campus', function () {
    $campusA = Campus::factory()->create();

    $actor = User::factory()->create();
    $actorAffiliation = Affiliation::factory()->for($actor)->for($campusA)->server()->create();

    $sameCampusUser = User::factory()->create([
        'name' => 'Pessoa Mesmo Campus',
        'email' => 'pessoa.campusa@example.edu.br',
    ]);
    Affiliation::factory()->for($sameCampusUser)->for($campusA)->supervisor()->create();

    $this->actingAs($actor);
    session(['active_affiliation_id' => $actorAffiliation->id]);
    RateLimiter::clear('cpf-lookup:'.$actor->id.':'.$actorAffiliation->id);

    Livewire::test('users.form-fields')
        ->set('type', AffiliationType::Supervisor->value)
        ->set('cpf', $sameCampusUser->cpf)
        ->call('lookupCpf')
        ->assertSet('consultedCpf', $sameCampusUser->cpf)
        ->assertSet('email', 'pessoa.campusa@example.edu.br')
        ->assertSee('Pessoa Mesmo Campus')
        ->assertSee('pessoa.campusa@example.edu.br');
});

it('throttles cpf lookups after 20 attempts per minute and recovers after decay', function () {
    $this->freezeTime();

    $campus = Campus::factory()->create();
    $actor = User::factory()->create();
    $actorAffiliation = Affiliation::factory()->for($actor)->for($campus)->server()->create();

    $this->actingAs($actor);
    session(['active_affiliation_id' => $actorAffiliation->id]);
    RateLimiter::clear('cpf-lookup:'.$actor->id.':'.$actorAffiliation->id);

    $component = Livewire::test('users.form-fields')
        ->set('cpf', '52998224725');

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $component->call('lookupCpf')->assertHasNoErrors('cpf');
    }

    $component->call('lookupCpf')->assertHasErrors(['cpf']);

    $this->travel(61)->seconds();

    $component->call('lookupCpf')->assertHasNoErrors('cpf');
});
