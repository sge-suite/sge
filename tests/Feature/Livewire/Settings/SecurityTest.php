<?php

use App\Models\Affiliation;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

it('regenerates the session id and updates the password hash when changing password', function () {
    Http::preventStrayRequests();
    Http::fake(['https://api.pwnedpasswords.com/range/*' => Http::response('', 200)]);

    $user = User::factory()->create([
        'password' => Hash::make('OldSecret#123'),
    ]);
    $affiliation = Affiliation::factory()->for($user)->global()->create();

    $this->actingAs($user);
    session([
        'active_affiliation_id' => $affiliation->id,
        'auth.password_confirmed_at' => time(),
    ]);
    RateLimiter::clear('current-password:'.$user->id.'|127.0.0.1');

    $previousSessionId = session()->getId();

    Livewire::test('pages::settings.security')
        ->set('current_password', 'OldSecret#123')
        ->set('password', 'N3w!Str0ng#Pass987')
        ->set('password_confirmation', 'N3w!Str0ng#Pass987')
        ->call('updatePassword')
        ->assertHasNoErrors();

    expect(session()->getId())->not->toBe($previousSessionId)
        ->and(Hash::check('N3w!Str0ng#Pass987', $user->fresh()->password))->toBeTrue();
});

it('throttles repeated wrong current password attempts when updating password', function () {
    Http::preventStrayRequests();
    Http::fake(['https://api.pwnedpasswords.com/range/*' => Http::response('', 200)]);

    $user = User::factory()->create([
        'password' => Hash::make('OldSecret#123'),
    ]);
    $affiliation = Affiliation::factory()->for($user)->global()->create();

    $this->actingAs($user);
    session([
        'active_affiliation_id' => $affiliation->id,
        'auth.password_confirmed_at' => time(),
    ]);
    RateLimiter::clear('current-password:'.$user->id.'|127.0.0.1');

    $component = Livewire::test('pages::settings.security');

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $component
            ->set('current_password', 'WrongPass#'.$attempt)
            ->set('password', 'N3w!Str0ng#Pass987')
            ->set('password_confirmation', 'N3w!Str0ng#Pass987')
            ->call('updatePassword')
            ->assertHasErrors(['current_password']);
    }

    $component
        ->set('current_password', 'OldSecret#123')
        ->set('password', 'N3w!Str0ng#Pass987')
        ->set('password_confirmation', 'N3w!Str0ng#Pass987')
        ->call('updatePassword')
        ->assertHasErrors(['current_password']);

    expect(Hash::check('OldSecret#123', $user->fresh()->password))->toBeTrue();
});
