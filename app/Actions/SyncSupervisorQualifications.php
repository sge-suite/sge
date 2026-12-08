<?php

namespace App\Actions;

use App\Concerns\SupervisorProfessionalDataValidationRules;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SyncSupervisorQualifications
{
    use SupervisorProfessionalDataValidationRules;

    /** @param array<array-key, array<string, mixed>> $qualifications */
    public function handle(User $user, array $qualifications, bool $allowDestructiveSync = true): void
    {
        $normalized = $this->normalizeSupervisorProfessionalReference(['qualifications' => $qualifications]);
        $data = Validator::make($normalized, $this->supervisorProfileQualificationRules(), attributes: $this->supervisorQualificationAttributes())->validate();
        DB::transaction(function () use ($user, $data, $allowDestructiveSync): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $user->supervisorQualifications()->lockForUpdate()->get()->keyBy('id');
            $retained = [];
            foreach ($data['qualifications'] as $key => $input) {
                $id = $input['id'] ?? null;
                if ($id !== null && ! $existing->has($id)) {
                    throw ValidationException::withMessages(['qualifications.'.$key.'.id' => 'Esta qualificação não pertence ao supervisor.']);
                }
                if (! $allowDestructiveSync) {
                    if ($id !== null) {
                        continue;
                    }
                    $attributes = Arr::except($input, ['id']);
                    $alreadyExists = $existing->contains(fn ($row): bool => $row->type->value === ($attributes['type'] ?? null)
                        && $row->training_course === ($attributes['training_course'] ?? null)
                        && $row->education_level?->value === ($attributes['education_level'] ?? null)
                        && $row->experience_area === ($attributes['experience_area'] ?? null)
                        && $row->experience_time === ($attributes['experience_time'] ?? null));
                    if ($alreadyExists) {
                        continue;
                    }
                    $qualification = $user->supervisorQualifications()->make();
                    $qualification->fill($attributes);
                    $qualification->save();

                    continue;
                }
                $qualification = $id === null ? $user->supervisorQualifications()->make() : $existing->get($id);
                $qualification->fill(Arr::except($input, ['id']));
                $qualification->save();
                $retained[] = $qualification->id;
            }
            if ($allowDestructiveSync) {
                foreach ($existing->except($retained) as $qualification) {
                    $qualification->delete();
                }
            }
        });
    }
}
