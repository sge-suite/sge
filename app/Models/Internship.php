<?php

namespace App\Models;

use App\Concerns\HasOwnedAddresses;
use App\Enums\AffiliationType;
use App\Enums\InternshipCancellationRequestStatus;
use App\Enums\InternshipStatus;
use App\Support\InternshipCalculationHistory;
use App\Support\InternshipPlannedPauses;
use Carbon\CarbonImmutable;
use Database\Factories\InternshipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as LaravelValidator;
use Laravel\Scout\Builder as SearchBuilder;
use Laravel\Scout\Searchable;
use Meilisearch\Endpoints\Indexes;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $student_affiliation_id
 * @property string|null $co_advisor_name
 * @property int $workplace_address_id
 * @property InternshipStatus $status
 * @property Carbon $planned_start_date
 * @property-read Carbon $projected_end_date
 * @property-write \DateTimeInterface|string $projected_end_date
 * @property array<string, mixed> $student_snapshot
 * @property array<string, mixed> $supervisor_snapshot
 * @property array<string, mixed> $granting_party_snapshot
 * @property array<string, mixed> $internship_type_snapshot
 * @property array<string, int> $weekly_hours
 * @property array<string|int, array{starts_at: string, ends_at: string, reason: string}>|null $planned_pauses
 * @property-read int|null $search_pending_cancellations_count
 */
#[Fillable([
    'student_affiliation_id', 'advisor_affiliation_id', 'co_advisor_name', 'supervisor_affiliation_id',
    'student_address_id', 'course_id', 'internship_type_id', 'granting_party_id',
    'workplace_address_id', 'student_snapshot', 'internship_type_snapshot',
    'granting_party_snapshot', 'supervisor_snapshot', 'weekly_hours', 'planned_pauses', 'activities',
    'internship_sector', 'planned_start_date', 'projected_end_date', 'released_at',
    'released_by_affiliation_id', 'is_remunerated', 'grant_value',
    'transportation_allowance', 'observations', 'supervisor_grade',
    'report_grade', 'presentation_grade', 'report_graded_by_affiliation_id',
    'presentation_graded_by_affiliation_id', 'report_graded_at',
    'presentation_graded_at', 'consolidated_grade', 'status',
    'evaluation_released_at', 'evaluation_released_by_affiliation_id',
    'current_supervisor_evaluation_id',
])]
#[Hidden(['student_snapshot', 'supervisor_snapshot'])]
class Internship extends Model
{
    /** @use HasFactory<InternshipFactory> */
    use HasFactory;

    use HasOwnedAddresses;
    use LogsActivity;
    use Searchable;

    /** @return array{id: int, student_name: string, registration_number: string, protocol_numbers: list<string>, campus_id: int, course_id: int, granting_party_id: int, advisor_affiliation_id: int, advisor_user_id: int, advisor_campus_id: int, student_affiliation_id: int, status: string, updated_at: int, has_pending_cancellation: int} */
    public function toSearchableArray(): array
    {
        $this->loadMissing(['course', 'advisorAffiliation', 'generatedDocuments']);
        $pending = $this->search_pending_cancellations_count ?? $this->cancellationRequests()
            ->whereIn('status', [InternshipCancellationRequestStatus::Submitted, InternshipCancellationRequestStatus::UnderReview])->count();

        return [
            'id' => (int) $this->id,
            'student_name' => (string) ($this->student_snapshot['name'] ?? ''),
            'registration_number' => (string) ($this->student_snapshot['registration_number'] ?? ''),
            'protocol_numbers' => array_values(array_filter($this->generatedDocuments->pluck('protocol_number')->all(),
                fn (mixed $protocol): bool => is_string($protocol) && $protocol !== '')),
            'campus_id' => (int) $this->course->campus_id,
            'course_id' => (int) $this->course_id,
            'granting_party_id' => (int) $this->granting_party_id,
            'advisor_affiliation_id' => (int) $this->advisor_affiliation_id,
            'advisor_user_id' => (int) $this->advisorAffiliation?->user_id,
            'advisor_campus_id' => (int) $this->advisorAffiliation?->campus_id,
            'student_affiliation_id' => (int) $this->student_affiliation_id,
            'status' => $this->status->value,
            'updated_at' => (int) $this->updated_at?->getTimestamp(),
            'has_pending_cancellation' => (int) ($pending > 0),
        ];
    }

    /**
     * @param  Collection<int, self>  $models
     * @return Collection<int, self>
     */
    public function makeSearchableUsing(Collection $models): Collection
    {
        return $models->load(['course', 'advisorAffiliation', 'generatedDocuments'])
            ->loadCount(['cancellationRequests as search_pending_cancellations_count' => fn ($query) => $query
                ->whereIn('status', [InternshipCancellationRequestStatus::Submitted, InternshipCancellationRequestStatus::UnderReview])]);
    }

    /** @return SearchBuilder<static> */
    public static function searchVisibleToAffiliation(string $term, Affiliation $affiliation): SearchBuilder
    {
        $coordinatorFilter = null;
        if ($affiliation->type === AffiliationType::Coordinator) {
            $courses = Course::query()->where('campus_id', $affiliation->campus_id)
                ->where(fn (Builder $query) => $query->where('primary_coordinator_affiliation_id', $affiliation->id)
                    ->orWhere('secondary_coordinator_affiliation_id', $affiliation->id))->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $coordinatorFilter = '(advisor_user_id = '.(int) $affiliation->user_id.' AND advisor_campus_id = '.(int) $affiliation->campus_id.')';
            if ($courses !== []) {
                $coordinatorFilter = '(course_id IN ['.implode(',', $courses).'] OR '.$coordinatorFilter.')';
            }
        }

        $query = static::search($term, function (Indexes $index, string $query, array $options) use ($coordinatorFilter): array {
            if ($coordinatorFilter !== null) {
                $options['filter'] = array_values(array_filter([$options['filter'] ?? null, $coordinatorFilter]));
            }

            return $index->rawSearch($query, $options);
        })->where('campus_id', (int) $affiliation->campus_id);

        if ($affiliation->type === AffiliationType::Advisor) {
            $query->where('advisor_affiliation_id', $affiliation->id);
        } elseif ($affiliation->type === AffiliationType::Student) {
            $query->where('student_affiliation_id', $affiliation->id);
        } elseif (! in_array($affiliation->type, [AffiliationType::InternshipOffice, AffiliationType::TeachingDirection, AffiliationType::Coordinator], true)) {
            $query->where('id', 0);
        }

        if ($affiliation->type !== AffiliationType::InternshipOffice) {
            $query->options(['attributesToSearchOn' => ['id', 'student_name', 'registration_number']]);
        }

        return $query;
    }

    public ?string $managementChangeReason = null;

    /** @var array<string, mixed>|null */
    public ?array $calculationSnapshot = null;

    public ?int $calculationActivityId = null;

    /** @var array{starts_on: string, weekly_hours: array<string, int>, previous_schedule_id: ?int, projected_end_date: string}|null */
    public ?array $proposedWorkSchedule = null;

    /**
     * @param  Builder<Internship>  $query
     * @return Builder<Internship>
     */
    public function scopeVisibleToAffiliation(Builder $query, Affiliation $affiliation): Builder
    {
        $query->whereHas('course', fn (Builder $course) => $course->where('campus_id', $affiliation->campus_id));

        if ($affiliation->type === AffiliationType::Advisor) {
            $query->where('advisor_affiliation_id', $affiliation->id);
        } elseif ($affiliation->type === AffiliationType::Coordinator) {
            $query->where(fn (Builder $visible) => $visible
                ->inCoordinatedCourses($affiliation)
                ->orWhereHas('advisorAffiliation', fn (Builder $advisor) => $advisor
                    ->where('user_id', $affiliation->user_id)->where('campus_id', $affiliation->campus_id)));
        } elseif ($affiliation->type === AffiliationType::Student) {
            $query->where('student_affiliation_id', $affiliation->id);
        } elseif (! in_array($affiliation->type, [AffiliationType::InternshipOffice, AffiliationType::TeachingDirection], true)) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * @param  Builder<Internship>  $query
     * @return Builder<Internship>
     */
    public function scopeInCoordinatedCourses(Builder $query, Affiliation $affiliation): Builder
    {
        return $query->whereHas('course', fn (Builder $course) => $course->where('campus_id', $affiliation->campus_id)
            ->where(fn (Builder $coordinated) => $coordinated->where('primary_coordinator_affiliation_id', $affiliation->id)
                ->orWhere('secondary_coordinator_affiliation_id', $affiliation->id)));
    }

    /** @return list<InternshipStatus> */
    public static function startedStatuses(): array
    {
        return [
            InternshipStatus::InProgress,
            InternshipStatus::Paused,
            InternshipStatus::Completed,
        ];
    }

    /**
     * @param  Builder<Internship>  $query
     * @return Builder<Internship>
     */
    public function scopeStarted(Builder $query): Builder
    {
        return $query->whereIn('status', self::startedStatuses());
    }

    /**
     * @param  Builder<Internship>  $query
     * @return Builder<Internship>
     */
    public function scopePendingAdvisorGrades(Builder $query): Builder
    {
        $weights = [];
        foreach (['supervisor_evaluation', 'report', 'presentation'] as $component) {
            $path = "internship_type_snapshot->'rules'->>'{$component}_weight'";
            $weights[] = "CASE WHEN {$path} ~ '^(0|[1-9]|10)$' THEN ({$path})::integer END";
        }

        return $query->whereRaw('('.implode(' + ', $weights).') = 10')
            ->where(fn (Builder $missing) => $missing
                ->where(fn (Builder $report) => $report->whereNull('report_grade')
                    ->where('internship_type_snapshot->rules->report_weight', '>', 0))
                ->orWhere(fn (Builder $presentation) => $presentation->whereNull('presentation_grade')
                    ->where('internship_type_snapshot->rules->presentation_weight', '>', 0)));
    }

    /** @var array{completion_date: CarbonImmutable, projected_end_date: CarbonImmutable, credited_hours: int, calendar: list<array{date: string, scheduled_hours: int, credited_hours: int, accumulated_hours: int, kind: string, reason?: string}>}|null */
    public ?array $endDateCalculation = null;

    protected $attributes = [
        'is_remunerated' => false,
        'status' => 'pending_formalization',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'student_affiliation_id' => 'integer',
            'advisor_affiliation_id' => 'integer',
            'supervisor_affiliation_id' => 'integer',
            'student_address_id' => 'integer',
            'course_id' => 'integer',
            'internship_type_id' => 'integer',
            'granting_party_id' => 'integer',
            'workplace_address_id' => 'integer',
            'student_snapshot' => 'array',
            'internship_type_snapshot' => 'array',
            'granting_party_snapshot' => 'array',
            'supervisor_snapshot' => 'array',
            'weekly_hours' => 'array',
            'planned_pauses' => 'array',
            'planned_start_date' => 'date',
            'projected_end_date' => 'date',
            'released_at' => 'datetime',
            'released_by_affiliation_id' => 'integer',
            'is_remunerated' => 'boolean',
            'grant_value' => 'decimal:2',
            'transportation_allowance' => 'decimal:2',
            'supervisor_grade' => 'decimal:1',
            'report_grade' => 'decimal:1',
            'presentation_grade' => 'decimal:1',
            'report_graded_by_affiliation_id' => 'integer',
            'presentation_graded_by_affiliation_id' => 'integer',
            'report_graded_at' => 'datetime',
            'presentation_graded_at' => 'datetime',
            'consolidated_grade' => 'decimal:1',
            'status' => InternshipStatus::class,
            'evaluation_released_at' => 'datetime',
            'evaluation_released_by_affiliation_id' => 'integer',
            'current_supervisor_evaluation_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function studentAffiliation(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'student_affiliation_id');
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function advisorAffiliation(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'advisor_affiliation_id');
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function supervisorAffiliation(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'supervisor_affiliation_id');
    }

    /** @return HasMany<SupervisorEvaluation, $this> */
    public function supervisorEvaluations(): HasMany
    {
        return $this->hasMany(SupervisorEvaluation::class);
    }

    /** @return HasMany<GeneratedDocument, $this> */
    public function generatedDocuments(): HasMany
    {
        return $this->hasMany(GeneratedDocument::class);
    }

    /** @return HasMany<InternshipPause, $this> */
    public function pauses(): HasMany
    {
        return $this->hasMany(InternshipPause::class);
    }

    /** @return HasMany<InternshipCancellationRequest, $this> */
    public function cancellationRequests(): HasMany
    {
        return $this->hasMany(InternshipCancellationRequest::class);
    }

    /** @return HasMany<InternshipCalendarOverride, $this> */
    public function calendarOverrides(): HasMany
    {
        return $this->hasMany(InternshipCalendarOverride::class);
    }

    /** @return HasMany<InternshipWorkSchedule, $this> */
    public function workSchedules(): HasMany
    {
        return $this->hasMany(InternshipWorkSchedule::class);
    }

    /** @return HasOne<InternshipRequest, $this> */
    public function internshipRequest(): HasOne
    {
        return $this->hasOne(InternshipRequest::class);
    }

    /** @return BelongsTo<SupervisorEvaluation, $this> */
    public function currentSupervisorEvaluation(): BelongsTo
    {
        return $this->belongsTo(SupervisorEvaluation::class, 'current_supervisor_evaluation_id');
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function evaluationReleasedByAffiliation(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'evaluation_released_by_affiliation_id');
    }

    /** @return BelongsTo<Address, $this> */
    public function studentAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'student_address_id');
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<InternshipType, $this> */
    public function internshipType(): BelongsTo
    {
        return $this->belongsTo(InternshipType::class);
    }

    /** @return BelongsTo<GrantingParty, $this> */
    public function grantingParty(): BelongsTo
    {
        return $this->belongsTo(GrantingParty::class);
    }

    /** @return BelongsTo<Address, $this> */
    public function workplaceAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'workplace_address_id');
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function releasedByAffiliation(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'released_by_affiliation_id');
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function reportGradedByAffiliation(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'report_graded_by_affiliation_id');
    }

    /** @return BelongsTo<Affiliation, $this> */
    public function presentationGradedByAffiliation(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'presentation_graded_by_affiliation_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logExcept(['student_snapshot', 'supervisor_snapshot'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function beforeActivityLogged(Activity $activity, string $eventName): void
    {
        if ($this->managementChangeReason !== null) {
            $activity->properties = ($activity->properties ?? collect())->put('management_change_reason', $this->managementChangeReason);
        }
    }

    protected static function booted(): void
    {
        static::saved(function (self $internship): void {
            app(InternshipCalculationHistory::class)->record($internship);
        });
        static::saving(function (self $internship): void {
            $attributes = $internship->getAttributes();
            $partyExists = Rule::exists(GrantingParty::class, 'id');
            if (! $internship->exists || $internship->isDirty('granting_party_id')) {
                $partyExists->whereNull('deactivated_at');
            }
            $assignsStudent = ! $internship->exists || $internship->isDirty(['student_affiliation_id', 'course_id']);
            $assignsType = ! $internship->exists || $internship->isDirty(['internship_type_id', 'course_id']);
            $studentExists = Rule::exists(Affiliation::class, 'id');
            $typeExists = Rule::exists(InternshipType::class, 'id');

            if ($assignsStudent) {
                $studentExists->where('type', AffiliationType::Student->value)
                    ->where('course_id', $attributes['course_id'] ?? null);
            }

            if ($assignsType) {
                $typeExists->where('course_id', $attributes['course_id'] ?? null);
            }

            $plannedStart = $internship->getAttributes()['planned_start_date'] ?? null;
            app(InternshipPlannedPauses::class)->validate($internship->planned_pauses, $plannedStart !== null ? $internship->planned_start_date->toDateString() : null, complete: true);
            $data = [
                ...$attributes,
                'student_snapshot' => $internship->student_snapshot,
                'internship_type_snapshot' => $internship->internship_type_snapshot,
                'granting_party_snapshot' => $internship->granting_party_snapshot,
                'supervisor_snapshot' => $internship->supervisor_snapshot,
                'weekly_hours' => $internship->weekly_hours,
            ];

            $validator = Validator::make($data, [
                'student_affiliation_id' => ['required', 'integer', $studentExists],
                'advisor_affiliation_id' => ['required', 'integer', Rule::exists(Affiliation::class, 'id')->where('type', AffiliationType::Advisor->value)],
                'co_advisor_name' => ['nullable', 'string', 'max:255'],
                'supervisor_affiliation_id' => ['required', 'integer', Rule::exists(Affiliation::class, 'id')->where('type', AffiliationType::Supervisor->value)],
                'student_address_id' => ['nullable', 'integer', Rule::exists(Address::class, 'id')],
                'course_id' => ['required', 'integer', Rule::exists(Course::class, 'id')],
                'internship_type_id' => ['required', 'integer', $typeExists],
                'granting_party_id' => ['required', 'integer', $partyExists],
                'workplace_address_id' => ['required', 'integer', Rule::exists(Address::class, 'id')],
                'student_snapshot' => ['required', 'array'],
                'internship_type_snapshot' => ['required', 'array'],
                'internship_type_snapshot.rules.required_hours' => ['required', 'integer', 'min:1'],
                'internship_type_snapshot.rules.max_daily_hours' => ['required', 'integer', 'min:6'],
                'internship_type_snapshot.rules.max_weekly_hours' => ['required', 'integer', 'min:30'],
                'granting_party_snapshot' => ['required', 'array'],
                'supervisor_snapshot' => ['required', 'array'],
                'weekly_hours' => ['required', 'array'],
                'activities' => ['required', 'string'],
                'internship_sector' => ['nullable', 'string', 'max:255'],
                'planned_start_date' => ['required', 'date'],
                'projected_end_date' => ['required', 'date', 'after_or_equal:planned_start_date'],
                'released_at' => ['nullable', 'date', 'required_with:released_by_affiliation_id'],
                'released_by_affiliation_id' => ['nullable', 'integer', Rule::exists(Affiliation::class, 'id')->whereIn('type', AffiliationType::InternshipOffice->databaseValues()), 'required_with:released_at'],
                'is_remunerated' => ['required', 'boolean'],
                'grant_value' => [Rule::requiredIf($internship->is_remunerated), 'nullable', 'numeric', 'gt:0'],
                'transportation_allowance' => ['nullable', 'numeric', 'min:0'],
                'observations' => ['nullable', 'string'],
                'supervisor_grade' => ['nullable', 'numeric', 'min:0'],
                'report_grade' => ['nullable', 'numeric', 'min:0'],
                'presentation_grade' => ['nullable', 'numeric', 'min:0'],
                'report_graded_by_affiliation_id' => ['nullable', 'integer', Rule::exists(Affiliation::class, 'id')->where('type', AffiliationType::Advisor->value)],
                'presentation_graded_by_affiliation_id' => ['nullable', 'integer', Rule::exists(Affiliation::class, 'id')->where('type', AffiliationType::Advisor->value)],
                'report_graded_at' => ['nullable', 'date'],
                'presentation_graded_at' => ['nullable', 'date'],
                'consolidated_grade' => ['nullable', 'numeric', 'min:0'],
                'status' => ['required', Rule::enum(InternshipStatus::class)],
                'evaluation_released_at' => ['nullable', 'date'],
                'evaluation_released_by_affiliation_id' => ['nullable', 'integer', Rule::exists(Affiliation::class, 'id')->whereIn('type', AffiliationType::InternshipOffice->databaseValues())],
                'current_supervisor_evaluation_id' => ['nullable', 'integer', Rule::exists(SupervisorEvaluation::class, 'id')->where('internship_id', $internship->id)->where('status', 'approved')],
            ]);

            $validator->after(function (LaravelValidator $validator) use ($internship): void {
                $course = Course::find($internship->course_id);
                $grantingParty = GrantingParty::find($internship->granting_party_id);

                if ($course && $grantingParty && $grantingParty->campus_id !== $course->campus_id) {
                    $validator->errors()->add('granting_party_id', 'A parte concedente deve pertencer ao campus do estágio.');
                }

                $hours = $internship->getAttribute('weekly_hours');
                $days = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

                if (! is_array($hours) || array_diff(array_keys($hours), $days) !== [] || array_diff($days, array_keys($hours)) !== []) {
                    $validator->errors()->add('weekly_hours', 'A jornada deve informar os sete dias da semana.');

                    return;
                }

                $rules = $internship->getAttribute('internship_type_snapshot')['rules'] ?? null;
                if (! is_array($rules) || ! is_int($rules['max_daily_hours'] ?? null) || ! is_int($rules['max_weekly_hours'] ?? null)) {
                    return;
                }

                $total = 0;
                foreach ($hours as $hoursInDay) {
                    if (! is_int($hoursInDay) || $hoursInDay < 0 || $hoursInDay > $rules['max_daily_hours']) {
                        $validator->errors()->add('weekly_hours', 'A jornada diária deve ser inteira e respeitar o limite do tipo de estágio.');

                        return;
                    }

                    $total += $hoursInDay;
                }

                if ($total === 0 || $total > $rules['max_weekly_hours']) {
                    $validator->errors()->add('weekly_hours', 'A carga semanal deve ser positiva e respeitar o limite do tipo de estágio.');
                }
            });

            $validator->validate();
        });
    }
}
