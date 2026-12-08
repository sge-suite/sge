<?php

use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\User;

it('forbids students from accessing administrative and internship office routes directly by url', function (string $routeName) {
    $campus = Campus::factory()->create();
    $course = Course::factory()->for($campus)->create();
    $student = User::factory()->create();
    $affiliation = Affiliation::factory()->for($student)->for($campus)->student()->create([
        'course_id' => $course->id,
    ]);

    $this->actingAs($student)
        ->withSession(['active_affiliation_id' => $affiliation->id])
        ->get(route($routeName))
        ->assertForbidden();
})->with([
    'users index' => ['users.index'],
    'campuses index' => ['campuses.index'],
    'own campus' => ['campuses.own'],
    'courses index' => ['courses.index'],
    'granting parties index' => ['granting-parties.index'],
    'internship types index' => ['internship-types.index'],
    'document templates index' => ['document-templates.index'],
    'holidays index' => ['holidays.index'],
    'holiday requests index' => ['holiday-requests.index'],
    'internship review index' => ['internship-review.index'],
    'internships index' => ['internships.index'],
    'internship indicators' => ['internship-indicators.index'],
    'audit index' => ['audit.index'],
    'email logs index' => ['email-logs.index'],
    'backups index' => ['backups.index'],
]);
