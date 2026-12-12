<?php

use App\Actions\ReviewEmancipationEvidence;
use App\Actions\ReviewInternshipRegistration;
use App\Actions\ReviewInternshipRequest;
use App\Enums\AffiliationType;
use App\Enums\EmancipationEvidenceStatus;
use App\Enums\InternshipRequestCorrectionStatus;
use App\Enums\InternshipRequestStatus;
use App\Enums\InternshipStatus;
use App\Enums\LegalCapacityDeclaration;
use App\Models\Affiliation;
use App\Models\GrantingParty;
use App\Models\InternshipRequest;
use App\Support\ActivityAccess;
use App\Support\ActivityHistory;
use App\Support\StudentInternshipContext;
use App\Support\SelectOptionSource;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Análise da solicitação de estágio')] class extends Component
{
    use WithPagination;
    use \App\Concerns\SearchesSelectOptions;

    protected function selectSearchSource(string $source): SelectOptionSource
    {
        $campusId = app(StudentInternshipContext::class)->selected(Auth::user())->campus_id;
        if ($source === 'parties') {
            return new SelectOptionSource(GrantingParty::query()->active()->where('campus_id', $campusId)
                ->with('address.city')->orderBy('name')->orderBy('id'),
                'campus_id = '.(int) $campusId.' AND is_active = 1',
                fn (GrantingParty $party): string => $party->selectionLabel(),
                attributes: ['name', 'document_number', 'normalized_document_number', 'selection_label']);
        }
        $type = match ($source) {
            'advisors' => AffiliationType::Advisor,
            'supervisors' => AffiliationType::Supervisor,
            default => abort(404),
        };

        return new SelectOptionSource(Affiliation::query()->active()->where('campus_id', $campusId)
            ->where('type', $type)->with('user')->orderBy('id'),
            'campus_id = '.(int) $campusId.' AND type = "'.$type->value.'" AND is_active = 1',
            fn (Affiliation $affiliation): string => $affiliation->user->name.' - '.$affiliation->email,
            ['id' => 'asc']);
    }

    #[Locked] public int $requestId;
    #[Locked] public int $affiliationId;
    public string $message = '';
    public array $sections = [];
    public array $sectionMessages = [];
    public ?int $advisorId = null;
    public ?int $partyId = null;
    public ?int $supervisorId = null;
    public ?int $supervisorQualificationId = null;
    public string $evidenceReason = '';
    #[Locked] public bool $acceptanceAttempted = false;

    public function mount(InternshipRequest $internshipRequest, StudentInternshipContext $context): void
    {
        Gate::authorize('review', $internshipRequest);
        $this->requestId = $internshipRequest->id;
        $this->advisorId = $internshipRequest->internship()->first()?->advisor_affiliation_id ?? $internshipRequest->advisor_affiliation_id;
        $this->partyId = $internshipRequest->granting_party_id;
        $this->supervisorId = $internshipRequest->supervisor_affiliation_id;
        $openCorrection = $internshipRequest->corrections()->where('status', 'open')->first();
        $this->sections = $openCorrection?->affected_sections ?? [];
        $this->sectionMessages = $openCorrection?->section_messages ?? [];
        $this->message = $openCorrection?->general_message ?? '';
        $this->affiliationId = $context->selected(Auth::user())->id;
        $this->synchronizeSupervisorQualification();
    }

    public function hydrate(StudentInternshipContext $context): void
    {
        abort_unless($context->selected(Auth::user())?->id === $this->affiliationId, 403);
        Gate::authorize('review', $this->record);
    }

    #[Computed]
    public function record(): InternshipRequest
    {
        $request = InternshipRequest::query()->with(['internship', 'advisorAffiliation.user', 'course', 'internshipType', 'studentAddress.city', 'workplaceAddress.city',
            'grantingPartyRegistrationRequest', 'supervisorRegistrationRequest', 'emancipationEvidences' => fn ($query) => $query->latest('id'),
            'emancipationEvidences.media', 'affiliation', 'grantingParty', 'supervisorAffiliation',
            'corrections' => fn ($query) => $query->latest('id')])->findOrFail($this->requestId);
        Gate::authorize('review', $request);
        if ($request->grantingPartyRegistrationRequest === null && isset($request->granting_party_snapshot['source_registration_request_id'])) {
            $request->setRelation('grantingPartyRegistrationRequest', \App\Models\GrantingPartyRegistrationRequest::query()->whereKey($request->granting_party_snapshot['source_registration_request_id'])->first());
        }
        if ($request->supervisorRegistrationRequest === null && isset($request->supervisor_snapshot['source_registration_request_id'])) {
            $request->setRelation('supervisorRegistrationRequest', \App\Models\SupervisorRegistrationRequest::query()->whereKey($request->supervisor_snapshot['source_registration_request_id'])->first());
        }
        return $request;
    }

    /** @return LengthAwarePaginator<int, array{id: int, actor: string, subject: string, event: string, occurred_at: string}>|null */
    #[Computed]
    public function activityHistory(): ?LengthAwarePaginator
    {
        Gate::authorize('review', $this->record);
        $query = app(ActivityAccess::class)->forSubject(Auth::user(), app('session.store'), $this->record);

        return $query === null ? null : app(ActivityHistory::class)->forSubject($this->record, $query);
    }

    #[Computed]
    public function choices(): array
    {
        return ['qualifications' => \App\Models\SupervisorQualification::query()->where('user_id', $this->record->supervisorAffiliation?->user_id)->get(),
            'parties' => $this->selectedSelectOptions('parties', $this->partyId),
            'supervisors' => $this->selectedSelectOptions('supervisors', $this->supervisorId),
            'advisors' => $this->selectedSelectOptions('advisors', $this->advisorId),
            'selectedParty' => $this->selectSearchSource('parties')->query->find($this->partyId ?? 0)];
    }

    #[Computed]
    public function canDecide(): bool
    {
        return $this->reviewIsWritable() && $this->record->status === InternshipRequestStatus::UnderReview;
    }

    #[Computed]
    public function canStartReview(): bool
    {
        return $this->reviewIsWritable() && ($this->record->status === InternshipRequestStatus::Submitted
            || ($this->record->status === InternshipRequestStatus::Accepted && $this->record->internship !== null));
    }

    private function reviewIsWritable(): bool
    {
        $campus = app(StudentInternshipContext::class)->selected(Auth::user())?->campus;
        $internship = $this->record->internship;

        return $campus !== null && $campus->deactivated_at === null
            && ($internship === null || ($internship->released_at === null
                && in_array($internship->status, [InternshipStatus::PendingFormalization, InternshipStatus::AwaitingSignatures, InternshipStatus::PendingCorrection], true)));
    }

    /** @return list<array{label: string, met: bool, description: string, href: string, action: string}> */
    #[Computed]
    public function acceptanceRequirements(): array
    {
        Gate::authorize('review', $this->record);
        $request = $this->record;
        $owner = $request->affiliation;
        $party = $request->grantingParty;
        $supervisor = $request->supervisorAffiliation;
        $needsQualification = $request->internship === null || $request->corrections
            ->where('status', InternshipRequestCorrectionStatus::Responded)->contains(fn ($correction) => in_array('supervisor', $correction->affected_sections, true));
        $advisorId = $this->advisorId ?? $request->internship?->advisor_affiliation_id ?? $request->advisor_affiliation_id;
        $items = [
            ['label' => 'Vínculo discente', 'met' => $owner?->type === AffiliationType::Student && $owner->deactivated_at === null && $owner->course_id === $request->course_id,
                'description' => 'O vínculo discente precisa estar ativo e associado ao curso da solicitação.', 'href' => '#request-data', 'action' => 'Revisar dados da solicitação'],
            ['label' => 'Tipo de estágio', 'met' => $request->internshipType !== null && $request->internshipType->deactivated_at === null && $request->internshipType->course_id === $owner?->course_id,
                'description' => 'O tipo precisa estar ativo e pertencer ao curso do vínculo discente.', 'href' => '#request-data', 'action' => 'Revisar tipo de estágio'],
            ['label' => 'Concedente associada', 'met' => $request->granting_party_registration_request_id === null && $party !== null && $party->deactivated_at === null && $party->campus_id === $owner?->campus_id,
                'description' => 'Aprove e associe o pedido de concedente, quando houver, a um cadastro ativo do campus.', 'href' => $request->grantingPartyRegistrationRequest === null ? '#review-party' : '#registration-granting_party', 'action' => 'Conferir concedente'],
            ['label' => 'Supervisor associado', 'met' => $request->supervisor_registration_request_id === null && $supervisor?->type === AffiliationType::Supervisor && $supervisor->deactivated_at === null && $supervisor->campus_id === $owner?->campus_id,
                'description' => 'Aprove e associe o pedido de supervisor, quando houver, a um vínculo ativo desse papel no campus.', 'href' => $request->supervisorRegistrationRequest === null ? '#review-supervisor' : '#registration-supervisor', 'action' => 'Conferir supervisor'],
            ['label' => 'Orientador', 'met' => $this->selectSearchSource('advisors')->query->whereKey($advisorId ?? 0)->exists(),
                'description' => 'Selecione um vínculo ativo de orientador do campus para este estágio.', 'href' => '#review-advisor', 'action' => 'Escolher orientador'],
            ['label' => 'Qualificação do supervisor', 'met' => ! $needsQualification || $this->choices['qualifications']->contains('id', $this->supervisorQualificationId),
                'description' => $needsQualification ? 'Escolha a formação ou experiência cadastrada do supervisor que será congelada no estágio.' : 'A qualificação histórica será preservada porque a seção de supervisor não foi corrigida.', 'href' => $supervisor === null ? ($request->supervisorRegistrationRequest === null ? '#review-supervisor' : '#registration-supervisor') : '#review-qualification', 'action' => 'Conferir qualificação'],
        ];
        if ($request->legal_capacity_declaration === LegalCapacityDeclaration::EmancipatedMinor) {
            $evidence = $request->emancipationEvidences->first();
            $items[] = ['label' => 'Comprovante de emancipação', 'met' => $evidence?->status === EmancipationEvidenceStatus::Approved && $evidence->hasMedia('emancipation_evidence'),
                'description' => 'O comprovante mais recente precisa estar anexado e aprovado antes do aceite.', 'href' => $evidence === null ? '#review-legal-capacity' : '#review-evidence-'.$evidence->id, 'action' => 'Conferir comprovante'];
        }

        return $items;
    }

    public function decide(string $operation, ReviewInternshipRequest $action): void
    {
        if ($operation === 'accept') {
            $this->acceptanceAttempted = true;
            $this->resetValidation();
            $this->refreshAcceptanceData();

            try {
                Gate::authorize('review', $this->record);
                $this->record->assertUnderReview();
                if (! $this->reviewIsWritable()) {
                    throw ValidationException::withMessages(['status' => 'O campus ou o estágio não permite mais registrar esta decisão. Atualize a análise antes de continuar.']);
                }
                if (collect($this->acceptanceRequirements)->contains(fn (array $item): bool => ! $item['met'])) {
                    $this->dispatch('acceptance-blocked', target: 'acceptance-requirements');

                    return;
                }
                $result = $action->handle(Auth::user(), $this->record, $operation, $this->message, $this->sections, $this->advisorId, $this->supervisorQualificationId, $this->sectionMessages);
            } catch (ValidationException $exception) {
                $this->setErrorBag($exception->errors());
                $this->refreshAcceptanceData();
                $this->dispatch('acceptance-blocked', target: 'review-errors');

                return;
            }
        } else {
            try {
                $result = $action->handle(Auth::user(), $this->record, $operation, $this->message, $this->sections, $this->advisorId, $this->supervisorQualificationId, $this->sectionMessages);
            } catch (ValidationException $exception) {
                $this->setErrorBag($exception->errors());
                $this->refreshAcceptanceData();
                \Flux\Flux::toast($exception->validator->errors()->first() ?: 'Não foi possível concluir a ação. Revise os avisos.', variant: 'danger');
                $this->dispatch('acceptance-blocked', target: 'review-errors');

                return;
            }
        }
        unset($this->record, $this->choices, $this->activityHistory, $this->canDecide, $this->canStartReview, $this->acceptanceRequirements);
        $this->resetValidation();
        if ($operation !== 'begin') {
            $this->dispatch('form-saved', scope: 'request-review', savedAt: formatDateTime(now()));
        }
        if ($operation === 'accept') {
            session()->flash('status', 'Solicitação aceita. Estágio nº '.$result->internship_id.' em formalização.');
            $this->redirectRoute('internships.show', ['internship' => $result->internship_id], navigate: true);

            return;
        }
        \Flux\Flux::toast($operation === 'begin'
            ? 'Solicitação em análise. As ações de decisão estão disponíveis.'
            : 'Decisão registrada.', variant: 'success');
    }

    public function refreshChoices(): void
    {
        $this->refreshAcceptanceData();
        $this->synchronizeSupervisorQualification();
    }

    private function refreshAcceptanceData(): void
    {
        unset($this->record, $this->choices, $this->canDecide, $this->canStartReview, $this->acceptanceRequirements);
    }

    public function updatedAdvisorId(): void
    {
        $this->resetValidation(['advisorId', 'advisor_affiliation_id']);
        unset($this->acceptanceRequirements);
    }

    public function updatedSupervisorQualificationId(): void
    {
        $this->resetValidation('supervisorQualificationId');
        unset($this->acceptanceRequirements);
    }

    private function synchronizeSupervisorQualification(): void
    {
        $qualifications = $this->choices['qualifications'];

        if ($qualifications->count() === 1) {
            $this->supervisorQualificationId = $qualifications->first()->id;

            return;
        }

        if ($this->supervisorQualificationId !== null && ! $qualifications->contains('id', $this->supervisorQualificationId)) {
            $this->supervisorQualificationId = null;
        }
    }

    public function updatedSections(): void
    {
        $this->sections = array_values(array_filter($this->sections, fn (mixed $section): bool => is_string($section)));
        $this->sectionMessages = array_intersect_key($this->sectionMessages, array_flip($this->sections));
        $this->resetValidation('sectionMessages');
    }

    public function registration(string $kind, bool $approve, ReviewInternshipRegistration $action): void
    {
        $id = $kind === 'granting_party' ? $this->partyId : $this->supervisorId;
        if ($approve && $id === null) {
            $this->addError('registration', 'Selecione o cadastro que será associado.');
            return;
        }
        $action->handle(Auth::user(), $this->record, $kind, $approve ? $id : null, $this->message ?: null);
        $this->resetValidation(['registration', $kind.'_mode', $kind.'_registration_request_id', $kind === 'granting_party' ? 'granting_party_id' : 'supervisor_affiliation_id']);
        $this->refreshAcceptanceData();
        unset($this->activityHistory);
        \Flux\Flux::toast('Análise do cadastro registrada. Os dados propostos foram preservados.', variant: 'success');
        $this->dispatch('form-saved', scope: 'registration-'.$kind, savedAt: formatDateTime(now()));
    }

    public function evidence(int $id, bool $approve, ReviewEmancipationEvidence $action): void
    {
        $evidence = $this->record->emancipationEvidences->firstWhere('id', $id);
        abort_if($evidence === null, 404);
        $action->handle(Auth::user(), $evidence, $approve, $this->evidenceReason ?: null);
        $this->resetValidation('legal_capacity_declaration');
        $this->refreshAcceptanceData();
        unset($this->activityHistory);
        \Flux\Flux::toast('Análise do comprovante registrada.', variant: 'success');
        $this->dispatch('form-saved', scope: 'evidence-review-'.$id, savedAt: formatDateTime(now()));
    }
}; ?>
@php
    $request = $this->record;
    $values = $request->only(['student_year_semester', 'co_advisor_name', 'internship_sector', 'activities', 'observations', 'weekly_hours', 'planned_pauses', 'is_remunerated', 'grant_value', 'transportation_allowance', 'legal_guardian_name', 'legal_guardian_cpf', 'legal_guardian_kinship', 'legal_guardian_email', 'internship_type_id', 'advisor_affiliation_id']);
    $values['legal_capacity_declaration'] = $request->legal_capacity_declaration?->value;
    $values['planned_start_date'] = $request->planned_start_date?->toDateString();
    $pendingParty = $request->granting_party_registration_request_id !== null;
    $pendingSupervisor = $request->supervisor_registration_request_id !== null;
    $personal = [];
    $choices = [];
@endphp
<div class="w-full max-w-none space-y-6" x-data x-on:focus.window="$wire.refreshChoices()"
    x-on:acceptance-blocked.window="$nextTick(() => requestAnimationFrame(() => { const summary = document.getElementById($event.detail.target); summary?.focus({ preventScroll: true }); summary?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' }); }))">
    <flux:breadcrumbs><flux:breadcrumbs.item :href="route('internship-review.index')" wire:navigate>Analisar solicitações</flux:breadcrumbs.item><flux:breadcrumbs.item>Nº {{ $request->id }}</flux:breadcrumbs.item></flux:breadcrumbs>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <flux:heading level="1" size="xl">Solicitação nº {{ $request->id }} · {{ $request->status->label() }}</flux:heading>
        <div class="flex flex-wrap items-center gap-3">
            @if ($this->canStartReview)
                <flux:button variant="primary" wire:click="decide('begin')" wire:loading.attr="disabled">{{ $request->status === InternshipRequestStatus::Accepted ? 'Retomar análise' : 'Iniciar análise' }}</flux:button>
            @elseif ($this->canDecide)
                <flux:button href="#review-decision" variant="outline">Revisar decisão</flux:button>
                <flux:button variant="primary" wire:click="decide('accept')" wire:loading.attr="disabled">Aceitar e formalizar</flux:button>
            @endif
            @if ($request->internship !== null)
                @can('view', $request->internship)
                    <flux:button icon="briefcase" :href="route('internships.show', $request->internship)" wire:navigate>Ver estágio nº {{ $request->internship->id }}</flux:button>
                @endcan
            @endif
        </div>
    </div>
    @if ($errors->any())<flux:callout id="review-errors" tabindex="-1" class="scroll-mt-6" variant="danger" heading="Confira a decisão" role="alert"><ul>@foreach($errors->all() as $index => $error)<li wire:key="review-error-{{ $index }}">{{ $error }}</li>@endforeach</ul></flux:callout>@endif
    @if ($this->canDecide)
        <x-operation-requirements :items="$this->acceptanceRequirements" title="Antes de aceitar e formalizar" id="acceptance-requirements" :attempted="$acceptanceAttempted" />
    @endif
    <div id="request-data" class="space-y-6 rounded-xl border border-zinc-200 bg-white p-6 text-base dark:border-zinc-700 dark:bg-zinc-900">@include('pages.internship-requests.partials.review')</div>
    @foreach (['granting_party' => $request->grantingPartyRegistrationRequest, 'supervisor' => $request->supervisorRegistrationRequest] as $kind => $proposal)
        @if ($proposal)
            <section id="registration-{{ $kind }}" wire:key="registration-{{ $kind }}" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" data-unsaved-changes="registration-{{ $kind }}" data-unsaved-models='@json([$kind === "granting_party" ? "partyId" : "supervisorId"])' data-unsaved-actions='["registration"]' data-unsaved-enabled="{{ $this->canDecide && ($kind === 'granting_party' ? $pendingParty : $pendingSupervisor) && in_array($proposal->status->value, ['submitted', 'under_review'], true) ? 'true' : 'false' }}">
                <flux:heading level="2">Pedido de cadastro: {{ $kind === 'granting_party' ? 'concedente' : 'supervisor' }} · {{ $proposal->status->label() }}</flux:heading>
                <flux:text size="lg">Revise a proposta acima. Se necessário, crie o cadastro pela gestão existente e depois associe-o aqui. A associação exige um cadastro ativo do mesmo campus.</flux:text>
                @if ($kind === 'granting_party')
                    @if ($this->canDecide && $pendingParty && in_array($proposal->status->value, ['submitted', 'under_review'], true))
                        <flux:button :href="route('granting-parties.create', ['internship_request' => $request->id])" icon="building-office" target="_blank" rel="noopener">Cadastrar concedente com os dados do pedido</flux:button>
                        <flux:text>Ao voltar para esta tela, a lista será atualizada automaticamente. Selecione o cadastro criado e aprove a associação.</flux:text>
                    @endif
                    <x-select search-source="parties" wire:model.live="partyId" :value="$partyId ?? ''" label="Concedente a associar" placeholder="Busque por nome, documento, cidade ou endereço" :options="$this->choices['parties']" :invalid="$errors->has('partyId')" :error="$errors->first('partyId')" :disabled="! $this->canDecide || ! $pendingParty || ! in_array($proposal->status->value, ['submitted', 'under_review'], true)" searchable />
                    <flux:text size="sm">Confira a unidade pelo documento e endereço. Selecionar apenas prepara a associação; a aprovação acontece no botão abaixo.</flux:text>
                    @php
                        $selectedParty = $this->choices['selectedParty'];
                    @endphp
                    @if ($selectedParty !== null)
                        <div wire:key="review-selected-party-{{ $selectedParty->id }}" role="status" class="space-y-3 rounded-xl border border-brand/30 bg-brand/5 p-4">
                            <flux:heading level="3">Confira a unidade selecionada · nº {{ $selectedParty->id }}</flux:heading>
                            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                                @foreach (['Concedente' => $selectedParty->name, 'CPF/CNPJ' => \App\Helpers\BrazilianDocumentHelper::formatCpfCnpj($selectedParty->document_number), 'Cidade/UF' => $selectedParty->address?->city?->name.($selectedParty->address?->city ? '/'.$selectedParty->address->city->state->value : ''), 'Endereço' => $selectedParty->address?->streetLine().' · '.$selectedParty->address?->neighborhood] as $label => $value)
                                    <div wire:key="review-party-detail-{{ $loop->index }}"><dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt><dd class="mt-1 wrap-anywhere text-zinc-900 dark:text-white">{{ filled($value) ? $value : 'Não informado' }}</dd></div>
                                @endforeach
                            </dl>
                        </div>
                    @elseif ($partyId !== null)
                        <flux:callout variant="warning">O cadastro selecionado não está mais disponível entre as concedentes ativas deste campus. Atualize a lista e escolha uma unidade disponível.</flux:callout>
                    @endif
                    @if ($pendingParty && $this->canDecide && in_array($proposal->status->value, ['submitted', 'under_review'], true))
                        <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="refreshChoices">Atualizar lista de concedentes</flux:button>
                    @endif
                @else
                    <flux:text>CPF proposto: {{ \App\Helpers\BrazilianDocumentHelper::formatCpf($proposal->cpf) }}</flux:text>
                    @if ($this->canDecide && $pendingSupervisor && in_array($proposal->status->value, ['submitted', 'under_review'], true))
                        <flux:button :href="route('users.create', ['internship_request' => $request->id])" icon="user-plus" target="_blank" rel="noopener">Cadastrar supervisor com os dados do pedido</flux:button>
                        <flux:text>O CPF será consultado e os dados do pedido preencherão o cadastro para revisão. Ao voltar para esta tela, a lista será atualizada automaticamente; selecione o vínculo criado e aprove a associação.</flux:text>
                    @endif
                    <x-select search-source="supervisors" wire:model="supervisorId" :value="$supervisorId ?? ''" label="Vínculo de supervisor aprovado" placeholder="Selecione" :options="$this->choices['supervisors']" :invalid="$errors->has('supervisorId')" :error="$errors->first('supervisorId')" :disabled="! $this->canDecide || ! $pendingSupervisor || ! in_array($proposal->status->value, ['submitted', 'under_review'], true)" searchable />
                    @if ($pendingSupervisor && $this->canDecide && in_array($proposal->status->value, ['submitted', 'under_review'], true))
                        <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="refreshChoices">Atualizar lista de supervisores</flux:button>
                    @endif
                @endif
                @if ($this->canDecide && in_array($proposal->status->value, ['submitted', 'under_review'], true))
                    <div class="flex flex-wrap gap-3"><flux:button wire:click="registration('{{ $kind }}', true)" wire:loading.attr="disabled" :disabled="$kind === 'granting_party' && $this->choices['selectedParty'] === null">Aprovar e associar cadastro</flux:button><flux:button variant="danger" wire:click="registration('{{ $kind }}', false)" wire:loading.attr="disabled">Recusar pedido com o motivo abaixo</flux:button></div>
                @endif
                @if($proposal->decision_reason)<flux:text>{{ $proposal->decision_reason }}</flux:text>@endif
            </section>
        @endif
    @endforeach
    @foreach ($request->emancipationEvidences as $evidence)
        <section id="review-evidence-{{ $evidence->id }}" wire:key="review-evidence-{{ $evidence->id }}" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" data-unsaved-changes="evidence-review-{{ $evidence->id }}" data-unsaved-models='["evidenceReason"]' data-unsaved-actions='["evidence"]' data-unsaved-enabled="{{ $loop->first && $this->canDecide && $evidence->status->value === 'submitted' ? 'true' : 'false' }}">
            <flux:heading level="2">Comprovante de emancipação · {{ $evidence->status->label() }}</flux:heading>
            <flux:button :href="route('internship-requests.evidence', $evidence)" target="_blank" rel="noopener">Abrir comprovante privado</flux:button>
            @if ($this->canDecide && $loop->first && $evidence->status->value === 'submitted')
                <flux:textarea wire:model="evidenceReason" label="O que precisa ser corrigido no comprovante?" rows="3" maxlength="5000" />
                <div class="flex gap-3"><flux:button wire:click="evidence({{ $evidence->id }}, true)" wire:loading.attr="disabled">Aprovar comprovante</flux:button><flux:button variant="danger" wire:click="evidence({{ $evidence->id }}, false)" wire:loading.attr="disabled">Devolver comprovante</flux:button></div>
            @endif
        </section>
    @endforeach
    @if ($this->canDecide)
    <section id="review-decision" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" data-unsaved-changes="request-review" data-unsaved-models='["message", "sections", "sectionMessages", "advisorId", "supervisorQualificationId"]' data-unsaved-actions='["decide"]' data-unsaved-enabled="true">
        <flux:heading level="2">Decisão do Setor de Estágio</flux:heading>
        <flux:text>Confira o orientador e a qualificação do supervisor antes de aceitar e formalizar.</flux:text>
        <x-select id="review-advisor" search-source="advisors" wire:model.live="advisorId" :value="$advisorId ?? ''" label="Orientador" placeholder="Selecione" :options="$this->choices['advisors']" :invalid="$errors->has('advisorId') || $errors->has('advisor_affiliation_id')" :error="$errors->first('advisorId') ?: $errors->first('advisor_affiliation_id')" searchable />
        @if ($request->internship !== null)
            @php
                $historicalQualification = $request->internship->supervisor_snapshot ?? [];
            @endphp
            <flux:callout heading="Qualificação registrada no estágio">
                <flux:callout.text>{{ (bool) ($historicalQualification['has_academic_background'] ?? false)
                    ? (\App\Enums\EducationLevel::tryFrom($historicalQualification['education_level'] ?? '')?->label().' · '.($historicalQualification['training_course'] ?? ''))
                    : (($historicalQualification['experience_area'] ?? '').' · '.($historicalQualification['experience_time'] ?? '')) }}</flux:callout.text>
            </flux:callout>
        @endif
        @if ($request->supervisor_affiliation_id !== null)
            <x-select id="review-qualification" wire:model.live="supervisorQualificationId" :value="$supervisorQualificationId ?? ''" label="Qualificação do supervisor para este estágio" placeholder="Selecione a formação ou experiência adequada" :options="$this->choices['qualifications']->mapWithKeys(fn ($qualification) => [$qualification->id => $qualification->label()])->all()" :error="$errors->first('supervisorQualificationId')" />
            <flux:text size="sm">A escolha será copiada para o histórico do estágio ao aceitar a solicitação.</flux:text>
            @if ($this->choices['qualifications']->isEmpty())
                <flux:callout variant="warning">O supervisor ainda não possui formações ou experiências cadastradas. Atualize o cadastro antes de formalizar o estágio.</flux:callout>
                <flux:button :href="route('users.show', $request->supervisorAffiliation->user_id)" target="_blank" rel="noopener">Abrir cadastro do supervisor</flux:button>
            @endif
        @endif
        <div class="flex flex-wrap items-center gap-3">
            <flux:button variant="primary" wire:click="decide('accept')" wire:loading.attr="disabled">Aceitar e formalizar</flux:button>
            @if (collect($this->acceptanceRequirements)->contains(fn ($item) => ! $item['met']))
                <flux:link href="#acceptance-requirements">Conferir pendências para o aceite</flux:link>
            @endif
        </div>
        <flux:separator />
        <flux:heading level="3">Devolução ou recusa</flux:heading>
        <flux:callout variant="info" icon="information-circle" heading="Devolva com orientações específicas">
            <flux:callout.text>Marque cada etapa que o discente deve corrigir e escreva uma mensagem própria para cada uma. Essas mensagens aparecerão separadas na solicitação e no e-mail de aviso.</flux:callout.text>
        </flux:callout>
        <flux:textarea wire:model="message" label="Motivo geral da decisão" description="Obrigatório ao recusar. Na devolução para correção, as mensagens por etapa são obrigatórias; este comentário geral é opcional." rows="3" maxlength="5000" />
        <flux:checkbox.group wire:model.live="sections" label="Etapas que precisam de correção">
            @foreach (['personal_data' => 'Dados pessoais', 'internship' => 'Tipo, ano/semestre e orientador', 'granting_party' => 'Concedente', 'supervisor' => 'Supervisor', 'activities' => 'Atividades e setor', 'schedule' => 'Jornada e pausas previstas', 'planned_start_date' => 'Data de início', 'legal_capacity' => 'Capacidade civil e comprovante', 'remuneration' => 'Remuneração'] as $value => $label)<flux:checkbox :value="$value" :label="$label" wire:key="correction-section-{{ $value }}" />@endforeach
        </flux:checkbox.group>
        @foreach ($sections as $section)
            <div wire:key="correction-message-{{ $section }}" class="rounded-xl border border-amber-300 bg-amber-50/70 p-4 dark:border-amber-800 dark:bg-amber-950/30">
                <flux:textarea wire:model="sectionMessages.{{ $section }}" :label="'O que o discente precisa corrigir em '.\App\Models\InternshipRequestCorrection::sectionLabel($section).'?'" rows="3" maxlength="5000" required error:name="sectionMessages.{{ $section }}" />
            </div>
        @endforeach
        <div class="flex flex-wrap items-center gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
            <flux:button variant="outline" wire:click="decide('return')" wire:loading.attr="disabled">Devolver para correção</flux:button>
            @if ($request->internship_id === null)<flux:button variant="danger" wire:click="decide('reject')" wire:loading.attr="disabled">Recusar com motivo</flux:button>@endif
        </div>
    </section>
    @else
        <flux:callout>
            @if ($this->canStartReview)
                {{ $request->status === InternshipRequestStatus::Accepted ? 'Retome a análise no topo da página para registrar uma nova decisão antes da liberação do estágio.' : 'Inicie a análise no topo da página para associar cadastros, analisar comprovantes e registrar a decisão.' }}
            @elseif ($request->status === InternshipRequestStatus::PendingCorrection)
                Aguardando o reenvio do discente. Após o reenvio, inicie uma nova análise para registrar a decisão.
            @else
                A solicitação está disponível somente para consulta.
            @endif
        </flux:callout>
    @endif
    <x-audit.activity-history :activities="$this->activityHistory" description="Alterações na solicitação, correções, pedidos de cadastro e decisões sobre emancipação. Selecione um evento para conferir os valores registrados." />
</div>
