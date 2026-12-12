<?php

use App\Enums\BrazilianState;
use App\Models\City;
use App\Models\Course;
use App\Models\Affiliation;
use App\Models\GrantingParty;
use App\Support\ActiveAffiliationContext;
use App\Support\PageSize;
use App\Support\SelectOptionSource;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Partes concedentes')] class extends Component
{
    use \App\Concerns\HandlesSearchFailures;
    use \App\Concerns\SearchesSelectOptions;
    use WithPagination;

    #[Locked]
    public int $affiliationId;

    #[Url(except: 'all')]
    public string $status = 'all';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $state = 'all';

    #[Url(except: '', as: 'city')]
    public string $cityId = '';

    #[Url(except: '', as: 'course')]
    public string $courseId = '';

    public string $citySearch = '';

    /** @return SelectOptionSource<Course> */
    protected function selectSearchSource(string $source): SelectOptionSource
    {
        abort_unless($source === 'courses', 404);
        Gate::authorize('viewAny', GrantingParty::class);
        $campusId = $this->activeAffiliation()->campus_id;

        return new SelectOptionSource(
            Course::query()->where('campus_id', $campusId)->orderBy('name')->orderBy('id'),
            'campus_id = '.(int) $campusId,
            fn (Course $course): string => $course->name,
        );
    }

    /** @return array<int|string, string> */
    #[Computed]
    public function courseOptions(): array
    {
        return ['' => 'Todos os cursos'] + $this->selectedSelectOptions('courses', $this->courseId);
    }

    protected function searchRetryProperties(): array
    {
        return ['grantingParties' => ['grantingParties'], 'cities' => ['cities']];
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedState(): void
    {
        if ($this->state !== 'all' && BrazilianState::tryFrom($this->state) === null) {
            $this->state = 'all';
        }

        $this->cityId = '';
        $this->citySearch = '';
        $this->resetPage();
    }

    public function updatedCityId(): void
    {
        if ($this->cityId !== '' && $this->selectedCity === null) {
            $this->cityId = '';
        }

        $this->citySearch = '';
        $this->resetPage();
    }

    public function updatedCitySearch(): void
    {
        $this->citySearch = mb_substr(trim($this->citySearch), 0, 255);
    }

    public function boot(): void
    {
        Gate::authorize('viewAny', GrantingParty::class);
    }

    public function mount(): void
    {
        $this->affiliationId = $this->activeAffiliation()->id;

        if (! in_array($this->status, ['all', 'active', 'inactive'], true)) {
            $this->status = 'all';
        }

        if ($this->state !== 'all' && BrazilianState::tryFrom($this->state) === null) {
            $this->state = 'all';
        }

        if ($this->selectedCity === null) {
            $this->cityId = '';
        }

        $this->normalizeCourse();
    }

    public function hydrate(): void
    {
        abort_unless($this->activeAffiliation()->id === $this->affiliationId, 403);
    }

    private function activeAffiliation(): Affiliation
    {
        return app(ActiveAffiliationContext::class)->currentFor(auth()->user(), app('session.store'));
    }

    public function updatedCourseId(): void
    {
        $this->normalizeCourse();
        $this->resetPage();
    }

    private function normalizeCourse(): void
    {
        if ($this->courseId !== '' && $this->selectedSelectOptions('courses', $this->courseId) === []) {
            $this->courseId = '';
        }
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('status', 'search', 'state', 'cityId', 'citySearch', 'courseId');
        $this->resetPage();
    }

    #[Computed]
    public function csvUrl(): ?string
    {
        if ($this->searchFailed('grantingParties')) {
            return null;
        }

        return route('granting-parties.export', array_filter([
            'affiliation' => $this->affiliationId,
            'search' => mb_substr(trim($this->search), 0, 255),
            'status' => $this->status === 'all' ? '' : $this->status,
            'state' => $this->state === 'all' ? '' : $this->state,
            'city' => $this->cityId,
            'course' => $this->courseId,
        ], fn (string|int $value): bool => $value !== ''));
    }

    #[Computed]
    public function selectedCity(): ?City
    {
        $key = filter_var($this->cityId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $state = BrazilianState::tryFrom($this->state);

        if ($key === false) {
            return null;
        }

        return City::query()->when($state !== null, fn (Builder $query) => $query->forState($state))->find($key);
    }

    /** @return Collection<int, City> */
    #[Computed]
    public function cities(): Collection
    {
        $state = BrazilianState::tryFrom($this->state);
        $search = mb_substr(trim($this->citySearch), 0, 255);

        if (mb_strlen($search) < 2) {
            return new Collection;
        }

        $query = City::search($search);

        if ($state !== null) {
            $query->where('state', $state->value);
        }

        return $this->searchWithRecovery('cities', fn () => $query->take(20)->get(), fn () => new Collection);
    }

    #[Computed]
    public function grantingParties(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', GrantingParty::class);
        $affiliation = $this->activeAffiliation();
        $state = $this->state === 'all' ? null : BrazilianState::tryFrom($this->state);
        $selectedCity = $this->selectedCity;

        $search = mb_substr(trim($this->search), 0, 255);
        $query = GrantingParty::query()->where('campus_id', $affiliation->campus_id)
            ->with('address.city')
            ->when($this->courseId !== '', fn (Builder $query) => $query->withStartedInternshipsForCourse((int) $this->courseId))
            ->when($this->status === 'active', fn (Builder $query) => $query->whereNull('deactivated_at'))
            ->when($this->status === 'inactive', fn (Builder $query) => $query->whereNotNull('deactivated_at'))
            ->when($state !== null || $selectedCity !== null, function (Builder $query) use ($state, $selectedCity): void {
                $query->whereHas('address.city', function (Builder $query) use ($state, $selectedCity): void {
                    if ($state !== null) {
                        $query->where('state', $state->value);
                    }

                    if ($selectedCity !== null) {
                        $query->whereKey($selectedCity->getKey());
                    }
                });
            });

        if ($search !== '') {
            $coursePartyIds = $this->courseId === '' ? null : (clone $query)->pluck('id')->all();
            if ($coursePartyIds === []) {
                return $query->orderBy('name')->orderBy('id')->paginate(PageSize::PER_PAGE);
            }

            return $this->searchWithRecovery('grantingParties', fn () => GrantingParty::search($search)->where('campus_id', (int) $affiliation->campus_id)
                ->options(['attributesToSearchOn' => ['name', 'document_number', 'normalized_document_number']])
                ->when($coursePartyIds !== null, fn ($searchQuery) => $searchQuery->whereIn('id', $coursePartyIds))
                ->when($this->status !== 'all', fn ($searchQuery) => $searchQuery->where('is_active', (int) ($this->status === 'active')))
                ->when($state !== null, fn ($searchQuery) => $searchQuery->where('state', $state->value))
                ->when($selectedCity !== null, fn ($searchQuery) => $searchQuery->where('city_id', (int) $selectedCity->id))
                ->query(fn (Builder $builder) => $builder->mergeConstraintsFrom($query)->with('address.city'))
                ->orderBy('name')->orderBy('id')->paginate(PageSize::PER_PAGE, 'page', $this->getPage()),
                fn () => $this->unavailableSearchPage());
        }

        return $query->orderBy('name')->orderBy('id')->paginate(PageSize::PER_PAGE);
    }
}; ?>

<div class="w-full space-y-8">
    @if (session('status'))
        <div hidden x-data x-init="$nextTick(() => $flux.toast(@js(session('status')), { variant: 'success' }))"></div>
    @endif
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Partes concedentes</flux:heading>
            <flux:text class="mt-2">Gerencie as partes concedentes do seu campus.</flux:text>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            @if ($this->csvUrl !== null)
                <flux:button icon="arrow-down-tray" variant="outline" :href="$this->csvUrl" wire:loading.remove wire:target="search,state,cityId,courseId,status,clearFilters">Exportar CSV</flux:button>
            @endif
            @can('create', \App\Models\GrantingParty::class)
                <flux:button icon="arrow-up-tray" variant="outline" :href="route('granting-parties.import')" wire:navigate>Importar CSV</flux:button>
                <flux:button variant="primary" icon="plus" :href="route('granting-parties.create')" wire:navigate>Cadastrar parte concedente</flux:button>
            @else
                <flux:badge>Campus somente para leitura</flux:badge>
            @endcan
        </div>
    </div>
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 xl:items-end">
        <div class="min-w-0 sm:col-span-2 xl:col-span-2">
            <flux:input wire:model.live.debounce.300ms="search" label="Buscar por nome ou CPF/CNPJ completo" icon="magnifying-glass" maxlength="255" type="search" />
        </div>
        <div class="min-w-0">
            <x-select search-source="courses" wire:model.live="courseId" label="Curso com estágio iniciado" :value="$courseId" :options="$this->courseOptions" searchable />
        </div>
        <div class="min-w-0">
            <x-select wire:model.live="state" label="UF" :value="$state" :options="['all' => 'Todas as UFs'] + collect(BrazilianState::options())->map(fn ($label, $value) => $label.' ('.$value.')')->all()" searchable />
        </div>
        <div class="min-w-0">
            <x-select wire:model.live="cityId" label="Cidade" icon="map-pin" placeholder="Todas as cidades"
                :value="$cityId" :selected-label="$this->selectedCity ? $this->selectedCity->name.' / '.$this->selectedCity->state->value : ''" :options="($cityId !== '' ? ['' => 'Todas as cidades'] : []) + $this->cities->mapWithKeys(fn ($city) => [$city->id => $city->name.' / '.$city->state->value])->all()"
                :search-unavailable="$this->searchFailed('cities')" search-retry="retrySearch('cities')" search-target="citySearch,retrySearch"
                :empty="mb_strlen(trim($citySearch)) < 2 ? 'Digite pelo menos 2 caracteres para buscar.' : 'Nenhuma cidade encontrada.'"
                searchable wire:key="granting-party-city-select-{{ $state }}" wire:loading.attr="disabled" wire:target="state,cityId,citySearch">
                <x-slot:search>
                    <flux:input name="" wire:model.live.debounce.500ms="citySearch" wire:ignore.self placeholder="Buscar cidade…" aria-label="Buscar cidade" icon="magnifying-glass" size="sm" maxlength="255"
                        role="combobox" aria-autocomplete="list" x-bind:aria-expanded="open" x-bind:aria-controls="$refs.list?.id" x-bind:aria-activedescendant="activeId()" />
                    <span wire:loading wire:target="citySearch" class="block px-2 py-1 text-xs text-zinc-500" role="status">Buscando cidades…</span>
                </x-slot:search>
            </x-select>
        </div>
        <div class="min-w-0">
            <x-select wire:model.live="status" label="Situação" :value="$status" :options="['all' => 'Todos', 'active' => 'Ativos', 'inactive' => 'Desativados']" />
        </div>
    </div>
    @if ($search !== '' || $status !== 'all' || $state !== 'all' || $cityId !== '' || $courseId !== '')
        <flux:button variant="outline" wire:click="clearFilters">Limpar filtros</flux:button>
    @endif
    @php($grantingParties = $this->grantingParties)
    <x-loading-overlay target="retrySearch,search,state,cityId,courseId,status,clearFilters,gotoPage,nextPage,previousPage,resetPage" label="Atualizando lista…" :dim-while-loading="true">
        @if ($this->searchFailed('grantingParties'))
            <x-search-unavailable retry="retrySearch('grantingParties')" />
        @elseif ($grantingParties->isNotEmpty())
            <flux:table :paginate="$grantingParties">
                <flux:table.columns>
                    <flux:table.column>Parte concedente</flux:table.column>
                    <flux:table.column>Documento</flux:table.column>
                    <flux:table.column class="hidden md:table-cell">Cidade / UF</flux:table.column>
                    <flux:table.column>Situação</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($grantingParties as $grantingParty)
                        <flux:table.row :key="$grantingParty->id" class="group cursor-pointer transition-colors hover:bg-zinc-100 dark:hover:bg-zinc-700" x-on:click="if (! $event.target.closest('a, button')) $el.querySelector('[data-grantingParty-link]').click()">
                            <flux:table.cell class="whitespace-normal"><a data-grantingParty-link href="{{ route('granting-parties.show', $grantingParty) }}" wire:navigate class="font-medium text-zinc-900 underline-offset-4 group-hover:underline dark:text-white">{{ $grantingParty->name }}</a><flux:text size="sm" class="md:hidden">{{ $grantingParty->address->city->name }} / {{ $grantingParty->address->city->state->value }}</flux:text></flux:table.cell>
                            <flux:table.cell>{{ $grantingParty->document_type->label() }} · {{ \App\Helpers\BrazilianDocumentHelper::formatCpfCnpj($grantingParty->document_number) }}</flux:table.cell>
                            <flux:table.cell class="hidden md:table-cell">{{ $grantingParty->address->city->name }} / {{ $grantingParty->address->city->state->value }}</flux:table.cell>
                            <flux:table.cell><flux:badge size="sm" :color="$grantingParty->deactivated_at === null ? 'green' : 'zinc'">{{ $grantingParty->deactivated_at === null ? 'Ativo' : 'Desativado' }}</flux:badge></flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @else
            <div class="rounded-xl border border-dashed border-zinc-300 bg-white px-6 py-14 text-center dark:border-zinc-700 dark:bg-zinc-900">
                <flux:icon.building-office class="mx-auto mb-4 size-8 text-zinc-400" />
                @if ($grantingParties->total() > 0)
                    <flux:heading size="lg">Nenhuma parte concedente nesta página</flux:heading>
                    <flux:button class="mt-5" variant="ghost" wire:click="resetPage">Ir para a primeira página</flux:button>
                @elseif ($status !== 'all' || $search !== '' || $state !== 'all' || $cityId !== '' || $courseId !== '')
                    <flux:heading size="lg">Nenhuma parte concedente encontrada</flux:heading>
                    <flux:text class="mt-2">Ajuste a busca ou os filtros para encontrar uma parte concedente.</flux:text>
                    <flux:button class="mt-5" variant="ghost" wire:click="clearFilters">Limpar filtros</flux:button>
                @else
                    <flux:heading size="lg">Nenhuma parte concedente cadastrada</flux:heading>
                    <flux:text class="mt-2">As partes concedentes do seu campus aparecerão aqui.</flux:text>
                    @can('create', \App\Models\GrantingParty::class)
                        <flux:button class="mt-5" :href="route('granting-parties.create')" wire:navigate>Cadastrar parte concedente</flux:button>
                    @endcan
                @endif
            </div>
        @endif
    </x-loading-overlay>
</div>
