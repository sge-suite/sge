<?php

use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\User;
use Illuminate\Support\Facades\Route;

it('throttles csv export requests after 15 requests per minute', function () {
    $campus = Campus::factory()->create();
    $user = User::factory()->create();
    $affiliation = Affiliation::factory()->for($user)->for($campus)->server()->create();

    $session = ['active_affiliation_id' => $affiliation->id];

    for ($attempt = 0; $attempt < 15; $attempt++) {
        $this->actingAs($user)
            ->withSession($session)
            ->get(route('internships.export'))
            ->assertOk();
    }

    $this->actingAs($user)
        ->withSession($session)
        ->get(route('internships.export'))
        ->assertTooManyRequests();
});

it('attaches expected throttle middleware to resource-intensive download and export routes', function (string $routeName, string $expectedThrottle) {
    $route = Route::getRoutes()->getByName($routeName);

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain($expectedThrottle);
})->with([
    'internships csv export' => ['internships.export', 'throttle:15,1'],
    'internship indicators csv export' => ['internship-indicators.export', 'throttle:15,1'],
    'granting parties csv export' => ['granting-parties.export', 'throttle:15,1'],
    'generated document download' => ['internships.documents.download', 'throttle:20,1'],
    'backup download' => ['backups.download', 'throttle:10,1'],
]);
