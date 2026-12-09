<?php

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

it('attaches baseline security headers to web responses', function () {
    $response = $this->get('/login');

    $response
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'self'; object-src 'none'")
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('adds strict transport security on secure production requests', function () {
    $originalEnv = app()->environment();
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        $request = Request::create('https://estagios.example.edu.br/');

        $response = (new SecurityHeaders)->handle($request, static fn (): Response => new Response('ok'));

        expect($response->headers->get('Strict-Transport-Security'))
            ->toBe('max-age=31536000; includeSubDomains');
    } finally {
        app()->detectEnvironment(static fn () => $originalEnv);
    }
});

it('preserves stricter security headers already set by a route response', function () {
    $request = Request::create('/');

    $response = (new SecurityHeaders)->handle(
        $request,
        static fn (): Response => (new Response('ok'))
            ->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'"),
    );

    expect($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; frame-ancestors 'none'");
});
