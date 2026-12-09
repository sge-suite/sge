<?php

use App\Models\User;

it('redirects guests from home to login', function () {
    $this->get(route('home'))
        ->assertRedirect(route('login'));
});

it('redirects authenticated users from home to dashboard', function () {
    $user = User::factory()->make();

    $this->actingAs($user)
        ->get(route('home'))
        ->assertRedirect(route('dashboard'));
});
