<?php

use App\Models\Address;
use App\Models\Affiliation;
use App\Models\GrantingParty;
use App\Models\InternshipType;
use App\Models\Campus;
use App\Models\Course;
use App\Models\User;
use App\Support\PageSize;
use App\Support\AdministrativeActivityPresenter;
use App\Support\ActivityAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Activitylog\Models\Activity;

new #[Title('Auditoria')] class extends Component
{
    use WithPagination;

    #[Url(except: 'all')]
    public string $entity = 'all';

    #[Url(except: 'all')]
    public string $event = 'all';

    public function boot(): void
    {
        Gate::authorize('viewAny', Activity::class);
    }

    public function mount(): void
    {
        $this->normalizeFilters();
    }

    public function updatedEntity(): void
    {
        $this->normalizeFilters();
        $this->resetPage();
    }

    public function updatedEvent(): void
    {
        $this->normalizeFilters();
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->entity = 'all';
        $this->event = 'all';
        $this->resetPage();
    }

    private function normalizeFilters(): void
    {
        if (! array_key_exists($this->entity, $this->entityOptions)) {
            $this->entity = 'all';
        }

        if ($this->event !== 'all' && ! array_key_exists($this->event, AdministrativeActivityPresenter::eventOptions())) {
            $this->event = 'all';
        }
    }

    /** @return array<string, string> */
    #[Computed]
    public function entityOptions(): array
    {
        return app(ActivityAccess::class)->entityOptionsForCurrentContext(auth()->user(), app('session.store'));
    }

    #[Computed]
    public function activities(): LengthAwarePaginator
    {
        $types = ['campus' => new Campus, 'course' => new Course, 'internship_type' => new InternshipType, 'granting_party' => new GrantingParty, 'address' => new Address, 'user' => new User, 'affiliation' => new Affiliation];
        $types += ['internship_request' => new \App\Models\InternshipRequest, 'internship_request_correction' => new \App\Models\InternshipRequestCorrection,
            'supervisor_registration_request' => new \App\Models\SupervisorRegistrationRequest, 'granting_party_registration_request' => new \App\Models\GrantingPartyRegistrationRequest,
            'emancipation_evidence' => new \App\Models\EmancipationEvidence];
        $types += ['holiday' => new \App\Models\Holiday, 'holiday_recurrence' => new \App\Models\HolidayRecurrence];
        $types += ['document_template' => new \App\Models\DocumentTemplate, 'template_version' => new \App\Models\TemplateVersion,
            'generated_document' => new \App\Models\GeneratedDocument];
        $types += ['internship' => new \App\Models\Internship, 'internship_pause' => new \App\Models\InternshipPause,
            'supervisor_evaluation' => new \App\Models\SupervisorEvaluation,
            'internship_cancellation_request' => new \App\Models\InternshipCancellationRequest,
            'internship_calendar_override' => new \App\Models\InternshipCalendarOverride];

        $selectedType = isset($types[$this->entity], $this->entityOptions[$this->entity])
            ? $types[$this->entity]->getMorphClass()
            : null;

        $query = app(ActivityAccess::class)->forCurrentContext(
            auth()->user(),
            app('session.store'),
            $selectedType !== null ? [$selectedType] : null,
        );
        abort_if($query === null, 403);

        if ($selectedType !== null) {
            $query->where('subject_type', $selectedType);
        }

        if (array_key_exists($this->event, AdministrativeActivityPresenter::eventOptions())) {
            $query->where('event', $this->event);
        }

        $activities = $query->with([
            'subject' => fn (MorphTo $relation) => $relation
                ->morphWith([Affiliation::class => ['user']]),
            'causer' => fn (MorphTo $relation) => $relation->morphWith([Affiliation::class => ['user']]),
        ])->orderByDesc('created_at')->orderByDesc('id')->paginate(PageSize::PER_PAGE);
        $presenter = app(AdministrativeActivityPresenter::class);
        $presenter->prepare($activities->getCollection());

        return $activities->through(fn (Activity $activity): array => [
            'id' => $activity->id,
            ...$presenter->summary($activity),
        ]);
    }
}; ?>

<div class="w-full space-y-8">
    <div>
        <flux:heading size="xl" level="1">Auditoria</flux:heading>
        <flux:text>Histórico de alterações dos registros dentro do seu escopo de atuação.</flux:text>
    </div>

    <div class="flex flex-wrap items-end gap-4">
        <div class="w-full sm:max-w-xs">
            <x-select wire:model.live="entity" label="Registro" :value="$entity" :options="['all' => 'Todos os registros', ...$this->entityOptions]" />
        </div>
        <div class="w-full sm:max-w-xs">
            <x-select wire:model.live="event" label="Ação" :value="$event" :options="[
                'all' => 'Todas as ações',
                ...AdministrativeActivityPresenter::eventOptions(),
            ]" />
        </div>
        @if ($entity !== 'all' || $event !== 'all')
            <flux:button wire:click="clearFilters">Limpar filtros</flux:button>
        @endif
    </div>

    @php($activities = $this->activities)
    <x-loading-overlay target="entity,event,clearFilters,gotoPage,nextPage,previousPage" label="Atualizando histórico…">
        <x-audit.activity-table :activities="$activities" :return-to="route('audit.index', ['entity' => $entity === 'all' ? null : $entity, 'event' => $event === 'all' ? null : $event, 'page' => $this->getPage() > 1 ? $this->getPage() : null])" />
        @if ($activities->isEmpty())
            <flux:text>Nenhum registro de auditoria encontrado nesta página.</flux:text>
        @endif
    </x-loading-overlay>
</div>
