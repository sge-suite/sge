<?php

namespace App\Policies;

use App\Models\User;
use App\Support\ActivityAccess;
use Spatie\Activitylog\Models\Activity;

class ActivityPolicy
{
    public function __construct(
        private ActivityAccess $access,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->access->hasAccess($user, app('session.store'));
    }

    public function view(User $user, Activity $activity): bool
    {
        $subjectTypes = is_string($activity->subject_type) && $activity->subject_type !== ''
            ? [$activity->subject_type]
            : null;

        $query = $this->access->forCurrentContext($user, app('session.store'), $subjectTypes);

        return $query?->whereKey($activity->getKey())->exists() === true;
    }
}
