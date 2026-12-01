<?php

namespace App\Policies;

use App\Enums\AffiliationType;
use App\Models\Affiliation;
use App\Models\User;
use App\Support\ActiveAffiliationContext;

class AffiliationPolicy
{
    public function __construct(private ActiveAffiliationContext $context) {}

    public function create(User $user, ?User $target = null): bool
    {
        return $user->can('viewAdministration', User::class)
            || ($user->can('createOnCampus', User::class) && ($target === null || $user->can('view', $target)));
    }

    public function view(User $user, Affiliation $affiliation): bool
    {
        return $user->can('viewAdministration', User::class) && in_array($affiliation->type, [AffiliationType::SystemAdministrator, AffiliationType::InternshipOffice], true);
    }

    public function update(User $user, Affiliation $affiliation): bool
    {
        $current = $this->context->currentFor($user, app('session.store'));
        $canEditOnCampus = $user->can('createOnCampus', User::class)
            && $affiliation->type !== AffiliationType::SystemAdministrator
            && $current?->campus_id !== null
            && $affiliation->campus_id === $current->campus_id;

        $campusActive = $affiliation->campus_id === null
            || ($affiliation->relationLoaded('campus')
                ? ($affiliation->campus !== null && $affiliation->campus->deactivated_at === null)
                : $affiliation->campus()->whereNull('deactivated_at')->exists());

        return ($this->view($user, $affiliation) || $canEditOnCampus) && $campusActive;
    }

    public function deactivate(User $user, Affiliation $affiliation): bool
    {
        return $this->canRemoveAffiliation($user, $affiliation) && $affiliation->deactivated_at === null;
    }

    public function delete(User $user, Affiliation $affiliation): bool
    {
        return $this->canRemoveAffiliation($user, $affiliation);
    }

    public function reactivate(User $user, Affiliation $affiliation): bool
    {
        return ($user->can('viewAdministration', User::class) || $affiliation->user_id === $user->id)
            && $this->update($user, $affiliation) && $affiliation->deactivated_at !== null;
    }

    public function viewNotifications(User $user, Affiliation $affiliation): bool
    {
        $activeAffiliation = $this->context->currentFor($user, app('session.store'));

        return $activeAffiliation?->type === AffiliationType::InternshipOffice && $activeAffiliation->is($affiliation);
    }

    private function canRemoveAffiliation(User $user, Affiliation $affiliation): bool
    {
        if ($this->context->currentFor($user, app('session.store'))?->is($affiliation) === true) {
            return false;
        }

        return $this->update($user, $affiliation);
    }
}
