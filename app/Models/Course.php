<?php

namespace App\Models;

use App\Enums\AffiliationType;
use Database\Factories\CourseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Scout\Searchable;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $campus_id
 * @property string $name
 * @property string $coordination_email
 * @property int|null $primary_coordinator_affiliation_id
 * @property int|null $secondary_coordinator_affiliation_id
 * @property Carbon|null $deactivated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['campus_id', 'name', 'coordination_email', 'primary_coordinator_affiliation_id', 'secondary_coordinator_affiliation_id', 'deactivated_at'])]
class Course extends Model
{
    /** @use HasFactory<CourseFactory> */
    use HasFactory;

    use LogsActivity;
    use Searchable;

    /** @return array{id: int, name: string, campus_id: int, is_active: int} */
    public function toSearchableArray(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'campus_id' => (int) $this->campus_id,
            'is_active' => (int) ($this->deactivated_at === null),
        ];
    }

    protected function casts(): array
    {
        return [
            'campus_id' => 'integer',
            'coordination_email' => 'string',
            'primary_coordinator_affiliation_id' => 'integer',
            'secondary_coordinator_affiliation_id' => 'integer',
            'deactivated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campus, $this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function primaryCoordinator(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'primary_coordinator_affiliation_id');
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function secondaryCoordinator(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'secondary_coordinator_affiliation_id');
    }

    /** @return HasMany<Affiliation, $this> */
    public function studentAffiliations(): HasMany
    {
        return $this->hasMany(Affiliation::class);
    }

    /** @return HasMany<InternshipType, $this> */
    public function internshipTypes(): HasMany
    {
        return $this->hasMany(InternshipType::class);
    }

    /** @return HasMany<Internship, $this> */
    public function internships(): HasMany
    {
        return $this->hasMany(Internship::class);
    }

    /** @return HasMany<InternshipRequest, $this> */
    public function internshipRequests(): HasMany
    {
        return $this->hasMany(InternshipRequest::class);
    }

    public function hasLinkedRecords(): bool
    {
        $hasStudents = array_key_exists('student_affiliations_exists', $this->attributes)
            ? (bool) $this->attributes['student_affiliations_exists']
            : $this->studentAffiliations()->exists();

        if ($hasStudents) {
            return true;
        }

        $hasTypes = array_key_exists('internship_types_exists', $this->attributes)
            ? (bool) $this->attributes['internship_types_exists']
            : $this->internshipTypes()->exists();

        if ($hasTypes) {
            return true;
        }

        $hasRequests = array_key_exists('internship_requests_exists', $this->attributes)
            ? (bool) $this->attributes['internship_requests_exists']
            : $this->internshipRequests()->exists();

        if ($hasRequests) {
            return true;
        }

        return array_key_exists('internships_exists', $this->attributes)
            ? (bool) $this->attributes['internships_exists']
            : $this->internships()->exists();
    }

    /**
     * @param  Builder<Course>  $query
     * @return Builder<Course>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('deactivated_at');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty();
    }

    /** @return array<string, array<int, mixed>> */
    public function validationRules(): array
    {
        $attributes = $this->getAttributes();
        $campusId = $attributes['campus_id'] ?? null;
        $requiresActiveCampus = ! $this->exists
            || (int) $campusId !== (int) $this->getOriginal('campus_id')
            || ($this->getOriginal('deactivated_at') !== null && ($attributes['deactivated_at'] ?? null) === null);
        $campusExists = $requiresActiveCampus
            ? Rule::exists('campuses', 'id')->whereNull('deactivated_at')
            : Rule::exists('campuses', 'id');

        $coordinatorRules = function (string $attribute) use ($campusId): array {
            $needsActiveCoordinator = ! $this->exists || $this->isDirty($attribute);
            $exists = Rule::exists('affiliations', 'id')
                ->where('type', AffiliationType::Coordinator->value)
                ->where('campus_id', $campusId);

            if ($needsActiveCoordinator) {
                $exists->whereNull('deactivated_at');
            }

            return ['bail', 'nullable', 'integer', $exists];
        };

        return [
            'campus_id' => ['bail', 'required', 'integer', $campusExists],
            'name' => ['required', 'string', 'max:150'],
            'coordination_email' => ['required', 'string', 'email', 'max:254'],
            'primary_coordinator_affiliation_id' => $coordinatorRules('primary_coordinator_affiliation_id'),
            'secondary_coordinator_affiliation_id' => [
                ...$coordinatorRules('secondary_coordinator_affiliation_id'),
                'different:primary_coordinator_affiliation_id',
            ],
            'deactivated_at' => ['nullable', 'date'],
        ];
    }

    protected static function booted(): void
    {
        static::updated(function (self $course): void {
            if ($course->wasChanged('campus_id')) {
                $courseId = $course->id;
                DB::afterCommit(function () use ($courseId): void {
                    InternshipType::query()->where('course_id', $courseId)->chunkById(200, function (Collection $chunk): void {
                        (new InternshipType)->queueMakeSearchable($chunk);
                    });
                    Internship::query()->where('course_id', $courseId)->chunkById(200, function (Collection $chunk): void {
                        (new Internship)->queueMakeSearchable($chunk);
                    });
                });
            }
        });

        static::saving(function (self $course): void {
            $email = $course->getAttributes()['coordination_email'] ?? null;

            if (is_string($email)) {
                $course->coordination_email = mb_strtolower(trim($email));
            }

            foreach (['primary_coordinator_affiliation_id', 'secondary_coordinator_affiliation_id', 'deactivated_at'] as $attribute) {
                if (blank($course->getAttributes()[$attribute] ?? null)) {
                    $course->{$attribute} = null;
                }
            }

            Validator::make($course->getAttributes(), $course->validationRules())->validate();
        });
    }
}
