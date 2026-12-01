<?php

namespace App\Support;

use App\Enums\AffiliationType;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\DocumentTemplate;
use App\Models\EmancipationEvidence;
use App\Models\GeneratedDocument;
use App\Models\GrantingParty;
use App\Models\GrantingPartyRegistrationRequest;
use App\Models\Internship;
use App\Models\InternshipCalendarOverride;
use App\Models\InternshipCancellationRequest;
use App\Models\InternshipPause;
use App\Models\InternshipRequest;
use App\Models\InternshipRequestCorrection;
use App\Models\InternshipWorkSchedule;
use App\Models\SupervisorEvaluation;
use App\Models\SupervisorRegistrationRequest;
use App\Models\TemplateVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Session\Store;
use Spatie\Activitylog\Models\Activity;

class ActivityAccess
{
    public function __construct(
        private ActiveAffiliationContext $context,
        private AdministrativeActivityScope $administrativeScope,
        private CampusActivityScope $campusScope,
    ) {}

    public function hasAccess(User $user, Store $session): bool
    {
        $affiliation = $this->context->currentFor($user, $session);

        if ($affiliation === null) {
            return false;
        }

        return match ($affiliation->type) {
            AffiliationType::SystemAdministrator => true,
            AffiliationType::InternshipOffice => $affiliation->campus_id !== null && $affiliation->campus !== null,
            default => false,
        };
    }

    /**
     * Return the activity query permitted by the currently selected affiliation.
     * Add future affiliation-specific visibility rules here, without bypassing policies.
     *
     * @param  list<string>|null  $subjectTypes
     * @return Builder<Activity>|null
     */
    public function forCurrentContext(User $user, Store $session, ?array $subjectTypes = null): ?Builder
    {
        $affiliation = $this->context->currentFor($user, $session);

        if ($affiliation === null) {
            return null;
        }

        $query = Activity::query();

        return match ($affiliation->type) {
            AffiliationType::SystemAdministrator => $this->administrativeScope->apply($query, $subjectTypes),
            AffiliationType::InternshipOffice => $affiliation->campus_id !== null && $affiliation->campus !== null
                ? $this->campusScope->apply($query, $affiliation->campus_id, $user, $subjectTypes)
                : null,
            default => null,
        };
    }

    /**
     * Return the activity query scoped only to the subject types relevant for a specific record.
     *
     * @return Builder<Activity>|null
     */
    public function forSubject(User $user, Store $session, Model $subject): ?Builder
    {
        $subjectTypes = match (true) {
            $subject instanceof DocumentTemplate => [
                (new DocumentTemplate)->getMorphClass(),
                (new TemplateVersion)->getMorphClass(),
            ],
            $subject instanceof Internship => [
                (new Internship)->getMorphClass(),
                (new InternshipPause)->getMorphClass(),
                (new InternshipCalendarOverride)->getMorphClass(),
                (new InternshipWorkSchedule)->getMorphClass(),
                (new GeneratedDocument)->getMorphClass(),
                (new SupervisorEvaluation)->getMorphClass(),
                (new InternshipCancellationRequest)->getMorphClass(),
            ],
            $subject instanceof InternshipRequest => [
                (new InternshipRequest)->getMorphClass(),
                (new InternshipRequestCorrection)->getMorphClass(),
                (new EmancipationEvidence)->getMorphClass(),
                (new GrantingPartyRegistrationRequest)->getMorphClass(),
                (new SupervisorRegistrationRequest)->getMorphClass(),
            ],
            $subject instanceof User => [
                (new User)->getMorphClass(),
                (new Affiliation)->getMorphClass(),
            ],
            $subject instanceof Campus, $subject instanceof GrantingParty => [
                $subject->getMorphClass(),
                (new Address)->getMorphClass(),
            ],
            default => [$subject->getMorphClass()],
        };

        return $this->forCurrentContext($user, $session, $subjectTypes);
    }

    /** @return array<string, string> */
    public function entityOptionsForCurrentContext(User $user, Store $session): array
    {
        return match ($this->context->currentFor($user, $session)?->type) {
            AffiliationType::SystemAdministrator => ['campus' => 'Campi', 'address' => 'Endereços de campi', 'user' => 'Contas de usuários', 'affiliation' => 'Vínculos administrativos', 'holiday' => 'Feriados', 'holiday_recurrence' => 'Recorrências municipais'],
            AffiliationType::InternshipOffice => ['internship_cancellation_request' => 'Pedidos de cancelamento', 'supervisor_evaluation' => 'Avaliações do supervisor', 'generated_document' => 'Documentos dos estágios', 'document_template' => 'Templates DOCX', 'template_version' => 'Versões de template', 'internship' => 'Estágios', 'internship_pause' => 'Pausas de estágio', 'internship_calendar_override' => 'Exceções do calendário de estágio', 'internship_request' => 'Solicitações de estágio', 'internship_request_correction' => 'Correções de solicitações', 'supervisor_registration_request' => 'Pedidos de supervisor', 'granting_party_registration_request' => 'Pedidos de concedente', 'emancipation_evidence' => 'Análises de emancipação', 'campus' => 'Meu campus', 'course' => 'Cursos', 'internship_type' => 'Tipos de estágio', 'granting_party' => 'Partes concedentes', 'address' => 'Endereços de cadastros', 'user' => 'Contas de usuários', 'affiliation' => 'Vínculos no campus'],
            default => [],
        };
    }
}
