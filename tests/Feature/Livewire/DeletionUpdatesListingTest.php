<?php

use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\GrantingParty;
use App\Models\InternshipType;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

it('deletes a course with password confirmation using a full redirect and immediately updates the course listing', function () {
    $campus = Campus::factory()->create();
    $officeUser = User::factory()->create(['password' => Hash::make('Secret#123')]);
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $keptCourse = Course::factory()->for($campus)->create(['name' => 'Teste QA Curso Mantido']);
    $deletedCourse = Course::factory()->for($campus)->create(['name' => 'Teste QA Curso Excluido']);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);
    RateLimiter::clear('current-password:'.$officeUser->id.'|127.0.0.1');

    $this->get(route('courses.index'))
        ->assertOk()
        ->assertSee('Teste QA Curso Mantido')
        ->assertSee('Teste QA Curso Excluido');

    $component = Livewire::test('pages::courses.show', ['course' => $deletedCourse])
        ->set('deletionPassword', 'Secret#123')
        ->call('deleteCourse')
        ->assertHasNoErrors()
        ->assertRedirect(route('courses.index'));

    expect($component->effects['redirectUsingNavigate'] ?? false)->toBeFalse();
    $this->assertModelMissing($deletedCourse);
    $this->assertModelExists($keptCourse);

    $this->get(route('courses.index'))
        ->assertOk()
        ->assertSee('Teste QA Curso Mantido')
        ->assertDontSee('Teste QA Curso Excluido');
});

it('deletes an internship type with password confirmation using a full redirect and immediately updates the listing', function () {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create(['name' => 'Teste QA Curso Base']);
    $officeUser = User::factory()->create(['password' => Hash::make('Secret#123')]);
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $keptType = InternshipType::factory()->for($course)->create(['name' => 'Teste QA Tipo Mantido']);
    $deletedType = InternshipType::factory()->for($course)->create(['name' => 'Teste QA Tipo Excluido']);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);
    RateLimiter::clear('current-password:'.$officeUser->id.'|127.0.0.1');

    $this->get(route('internship-types.index'))
        ->assertOk()
        ->assertSee('Teste QA Tipo Mantido')
        ->assertSee('Teste QA Tipo Excluido');

    $component = Livewire::test('pages::internship-types.show', ['internshipType' => $deletedType])
        ->set('deletionPassword', 'Secret#123')
        ->call('deleteInternshipType')
        ->assertHasNoErrors()
        ->assertRedirect(route('internship-types.index'));

    expect($component->effects['redirectUsingNavigate'] ?? false)->toBeFalse();
    $this->assertModelMissing($deletedType);
    $this->assertModelExists($keptType);

    $this->get(route('internship-types.index'))
        ->assertOk()
        ->assertSee('Teste QA Tipo Mantido')
        ->assertDontSee('Teste QA Tipo Excluido');
});

it('deletes a granting party with password confirmation using a full redirect and immediately updates the listing', function () {
    $campus = Campus::factory()->create();
    $officeUser = User::factory()->create(['password' => Hash::make('Secret#123')]);
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campus)->server()->create();

    $keptParty = GrantingParty::factory()->for($campus)->create(['name' => 'Teste QA Concedente Mantida']);
    $deletedParty = GrantingParty::factory()->for($campus)->create(['name' => 'Teste QA Concedente Excluida']);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);
    RateLimiter::clear('current-password:'.$officeUser->id.'|127.0.0.1');

    $this->get(route('granting-parties.index'))
        ->assertOk()
        ->assertSee('Teste QA Concedente Mantida')
        ->assertSee('Teste QA Concedente Excluida');

    $component = Livewire::test('pages::granting-parties.show', ['grantingParty' => $deletedParty])
        ->set('deletionPassword', 'Secret#123')
        ->call('deleteGrantingParty')
        ->assertHasNoErrors()
        ->assertRedirect(route('granting-parties.index'));

    expect($component->effects['redirectUsingNavigate'] ?? false)->toBeFalse();
    $this->assertModelMissing($deletedParty);
    $this->assertModelExists($keptParty);

    $this->get(route('granting-parties.index'))
        ->assertOk()
        ->assertSee('Teste QA Concedente Mantida')
        ->assertDontSee('Teste QA Concedente Excluida');
});
