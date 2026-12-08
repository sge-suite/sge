<?php

use App\Models\User;
use App\Rules\ThrottledCurrentPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

it('accepts the authenticated users current password and clears prior failed attempts', function () {
    $user = User::factory()->make([
        'id' => 910001,
        'password' => Hash::make('Secret#123'),
    ]);
    Auth::setUser($user);
    RateLimiter::clear('current-password:910001|127.0.0.1');

    $failedValidator = Validator::make(
        ['current_password' => 'wrong-password'],
        ['current_password' => ['required', 'string', new ThrottledCurrentPassword(maxAttempts: 2)]],
    );
    $passedValidator = Validator::make(
        ['current_password' => 'Secret#123'],
        ['current_password' => ['required', 'string', new ThrottledCurrentPassword(maxAttempts: 2)]],
    );

    expect($failedValidator->fails())->toBeTrue()
        ->and($passedValidator->passes())->toBeTrue()
        ->and(RateLimiter::attempts('current-password:910001|127.0.0.1'))->toBe(0);
});

it('rejects an incorrect password with the expected message', function () {
    $user = User::factory()->make([
        'id' => 910002,
        'password' => Hash::make('Secret#123'),
    ]);
    Auth::setUser($user);
    RateLimiter::clear('current-password:910002|127.0.0.1');

    $validator = Validator::make(
        ['current_password' => 'wrong-password'],
        ['current_password' => ['required', 'string', new ThrottledCurrentPassword(maxAttempts: 5)]],
    );

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('current_password'))->toBe('A senha informada está incorreta.');
});

it('throttles further checks after exceeding max failed attempts and recovers after decay', function () {
    $this->freezeTime();
    $user = User::factory()->make([
        'id' => 910003,
        'password' => Hash::make('Secret#123'),
    ]);
    Auth::setUser($user);
    RateLimiter::clear('current-password:910003|127.0.0.1');
    $rule = new ThrottledCurrentPassword(maxAttempts: 2, decaySeconds: 60);

    Validator::make(['current_password' => 'wrong-1'], ['current_password' => [$rule]])->fails();
    Validator::make(['current_password' => 'wrong-2'], ['current_password' => [$rule]])->fails();

    $throttledValidator = Validator::make(['current_password' => 'Secret#123'], ['current_password' => [$rule]]);

    expect($throttledValidator->fails())->toBeTrue()
        ->and($throttledValidator->errors()->first('current_password'))->toContain('Muitas tentativas de confirmação de senha.');

    $this->travel(61)->seconds();

    $recoveredValidator = Validator::make(['current_password' => 'Secret#123'], ['current_password' => [$rule]]);

    expect($recoveredValidator->passes())->toBeTrue();
});
