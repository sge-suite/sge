<?php

use App\Enums\AffiliationType;
use App\Enums\InternshipRequestStatus;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\Course;
use App\Models\InternshipRequest;
use App\Models\User;
use App\Models\UserPersonalData;
use App\Support\SectorCommandPaletteSearch;
use Meilisearch\Client;
use Meilisearch\Contracts\SearchQuery as MeilisearchQuery;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\mock;

it('forbids users without an active internship office affiliation', function (AffiliationType $type) {
    $campus = Campus::factory()->create();
    $user = User::factory()->create();
    $affiliation = Affiliation::factory()->for($user)->create([
        'type' => $type,
        'campus_id' => $type === AffiliationType::SystemAdministrator ? null : $campus->id,
        'course_id' => $type === AffiliationType::Student ? Course::factory()->for($campus)->create()->id : null,
        'registration_number' => $type === AffiliationType::Supervisor ? null : 'REG-12345',
    ]);
    $this->actingAs($user);
    session(['active_affiliation_id' => $affiliation->id]);

    expect(fn () => app(SectorCommandPaletteSearch::class)->search($user, 'estagio'))
        ->toThrow(fn (HttpException $exception) => $exception->getStatusCode() === 403);
})->with([
    'system administrator' => [AffiliationType::SystemAdministrator],
    'student' => [AffiliationType::Student],
    'advisor' => [AffiliationType::Advisor],
    'supervisor' => [AffiliationType::Supervisor],
    'coordinator' => [AffiliationType::Coordinator],
    'teaching direction' => [AffiliationType::TeachingDirection],
]);

it('determines whether internship requests should be indexed by status', function (InternshipRequestStatus $status, bool $expected) {
    $request = new InternshipRequest(['status' => $status]);

    expect($request->shouldBeSearchable())->toBe($expected);
})->with([
    'draft is excluded' => [InternshipRequestStatus::Draft, false],
    'withdrawn is excluded' => [InternshipRequestStatus::Withdrawn, false],
    'submitted is indexed' => [InternshipRequestStatus::Submitted, true],
    'under review is indexed' => [InternshipRequestStatus::UnderReview, true],
    'pending correction is indexed' => [InternshipRequestStatus::PendingCorrection, true],
    'accepted is indexed' => [InternshipRequestStatus::Accepted, true],
    'rejected is indexed' => [InternshipRequestStatus::Rejected, true],
]);

it('excludes draft, withdrawn, and cross-campus records even when Meilisearch returns stale ids', function () {
    $campusA = Campus::factory()->create();
    $campusB = Campus::factory()->create();

    $officeUser = User::factory()->create();
    $officeAffiliation = Affiliation::factory()->for($officeUser)->for($campusA)->server()->create();

    $courseA = Course::factory()->for($campusA)->create(['name' => 'Engenharia Campus A']);
    $courseB = Course::factory()->for($campusB)->create(['name' => 'Engenharia Campus B']);

    $studentA = Affiliation::factory()->for($campusA)->student()->create(['course_id' => $courseA->id]);
    UserPersonalData::factory()->for($studentA->user)->create(['birth_date' => now()->subYears(17)->toDateString()]);
    $studentB = Affiliation::factory()->for($campusB)->student()->create(['course_id' => $courseB->id]);
    UserPersonalData::factory()->for($studentB->user)->create(['birth_date' => now()->subYears(17)->toDateString()]);

    $submittedA = InternshipRequest::factory()->submitted()->create([
        'affiliation_id' => $studentA->id,
        'course_id' => $courseA->id,
    ]);
    $draftA = InternshipRequest::factory()->create([
        'affiliation_id' => $studentA->id,
        'status' => InternshipRequestStatus::Draft,
    ]);
    $withdrawnA = InternshipRequest::factory()->submitted()->create([
        'affiliation_id' => $studentA->id,
        'course_id' => $courseA->id,
    ]);
    $withdrawnA->forceFill(['status' => InternshipRequestStatus::Withdrawn])->saveQuietly();
    $submittedB = InternshipRequest::factory()->submitted()->create([
        'affiliation_id' => $studentB->id,
        'course_id' => $courseB->id,
    ]);

    $adminUser = User::factory()->create(['name' => 'Admin Global']);
    Affiliation::factory()->for($adminUser)->global()->create();

    $campusAUser = User::factory()->create(['name' => 'Usuario Campus A']);
    Affiliation::factory()->for($campusAUser)->for($campusA)->supervisor()->create();

    $meilisearch = mock(Client::class);
    $meilisearch->shouldReceive('multiSearch')
        ->once()
        ->withArgs(function (array $queries) use ($campusA): bool {
            $requestQuery = collect($queries)->first(
                fn (MeilisearchQuery $query): bool => $query->toArray()['indexUid'] === (new InternshipRequest)->searchableAs(),
            );

            if (! $requestQuery instanceof MeilisearchQuery) {
                return false;
            }

            $filter = $requestQuery->toArray()['filter'] ?? [];

            return in_array('campus_id = '.$campusA->id, $filter, true)
                && in_array('status NOT IN ["draft", "withdrawn"]', $filter, true);
        })
        ->andReturn([
            'results' => [
                ['hits' => []],
                ['hits' => [
                    ['id' => $submittedA->id],
                    ['id' => $draftA->id],
                    ['id' => $withdrawnA->id],
                    ['id' => $submittedB->id],
                ]],
                ['hits' => [
                    ['id' => $campusAUser->id],
                    ['id' => $adminUser->id],
                ]],
                ['hits' => []],
                ['hits' => [
                    ['id' => $courseA->id],
                    ['id' => $courseB->id],
                ]],
                ['hits' => []],
                ['hits' => []],
            ],
        ]);

    $this->actingAs($officeUser);
    session(['active_affiliation_id' => $officeAffiliation->id]);

    $result = app(SectorCommandPaletteSearch::class)->search($officeUser, 'Engenharia');

    $groups = collect($result['groups'])->keyBy('key');

    expect($result['unavailable'])->toBeFalse()
        ->and(collect($groups->get('requests')['items'] ?? [])->pluck('id')->all())
        ->toBe(['request-'.$submittedA->id])
        ->and(collect($groups->get('users')['items'] ?? [])->pluck('id')->all())
        ->toBe(['user-'.$campusAUser->id])
        ->and(collect($groups->get('courses')['items'] ?? [])->pluck('id')->all())
        ->toBe(['course-'.$courseA->id]);
});
