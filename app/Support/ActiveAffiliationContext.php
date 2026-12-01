<?php

namespace App\Support;

use App\Models\Affiliation;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Activitylog\Support\CauserResolver;

class ActiveAffiliationContext
{
    private const SESSION_KEY = 'active_affiliation_id';

    private const NEEDS_CHOICE_KEY = 'active_affiliation_needs_choice';

    /** @var array<int, Collection<int, Affiliation>> */
    private array $availableCache = [];

    /** @var array<int, Affiliation|null> */
    private array $resolvedCache = [];

    public function __construct(private CauserResolver $causerResolver) {}

    /** @return Collection<int, Affiliation> */
    public function availableFor(User $user): Collection
    {
        return $this->availableCache[$user->id] ??= $user->affiliations()
            ->active()
            ->with(['campus', 'course'])
            ->orderByLastUsedAt()
            ->get();
    }

    public function resolve(User $user, Session $session): ?Affiliation
    {
        if (array_key_exists($user->id, $this->resolvedCache)) {
            return $this->resolvedCache[$user->id];
        }

        $selectedId = $session->get(self::SESSION_KEY);

        if ($session->get(self::NEEDS_CHOICE_KEY) === true) {
            return $this->resolvedCache[$user->id] = null;
        }

        if ($selectedId !== null) {
            $affiliation = (is_int($selectedId) || (is_string($selectedId) && ctype_digit($selectedId)))
                ? $this->availableFor($user)->firstWhere('id', (int) $selectedId)
                : null;

            if ($affiliation !== null) {
                return $this->resolvedCache[$user->id] = $affiliation;
            }

            $session->forget(self::SESSION_KEY);
            $session->put(self::NEEDS_CHOICE_KEY, true);

            return $this->resolvedCache[$user->id] = null;
        }

        $available = $this->availableFor($user);
        $mostRecent = $available->first();
        $nextMostRecent = $available->get(1);
        $hasUniqueMostRecent = $mostRecent?->last_used_at !== null
            && ($nextMostRecent?->last_used_at === null
                || ! $mostRecent->last_used_at->equalTo($nextMostRecent->last_used_at));

        if ($available->count() === 1 || $hasUniqueMostRecent) {
            $affiliation = $mostRecent;
            $session->put(self::SESSION_KEY, $affiliation->id);

            return $this->resolvedCache[$user->id] = $affiliation;
        }

        return $this->resolvedCache[$user->id] = null;
    }

    public function currentFor(User $user, Session $session): ?Affiliation
    {
        return $this->resolve($user, $session);
    }

    public function switchToOther(User $user, Session $session): ?Affiliation
    {
        $current = $this->currentFor($user, $session);
        $available = $this->availableFor($user);
        if ($current === null || $available->count() !== 2) {
            return null;
        }
        $other = $available->first(fn (Affiliation $affiliation): bool => $affiliation->id !== $current->id);

        return $other === null ? null : $this->select($user, $session, $other->id);
    }

    public function select(User $user, Session $session, int $affiliationId): ?Affiliation
    {
        unset($this->availableCache[$user->id], $this->resolvedCache[$user->id]);

        $affiliation = $user->affiliations()->active()->with(['campus', 'course'])->find($affiliationId);

        if ($affiliation === null) {
            return null;
        }

        if (! $this->causerResolver->withCauser($affiliation, fn (): bool => $affiliation->markAsUsed())) {
            return null;
        }

        $session->put(self::SESSION_KEY, $affiliation->id);
        $session->forget(self::NEEDS_CHOICE_KEY);

        return $this->resolvedCache[$user->id] = $affiliation;
    }
}
