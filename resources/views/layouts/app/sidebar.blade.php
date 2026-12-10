<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="app-shell">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-zinc-50 dark:bg-zinc-800">
        @php
            $isInternshipOffice = $activeNavigationAffiliation?->type === \App\Enums\AffiliationType::InternshipOffice;
        @endphp
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-100/80 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate.hover />
                <div class="ms-auto flex items-center gap-1.5">
                    <x-theme-toggle />
                    <flux:sidebar.collapse class="lg:hidden" />
                </div>
            </flux:sidebar.header>

            @if ($isInternshipOffice)
                <button
                    type="button"
                    x-data="{ isMac: Boolean(window.__sgeIsMac) }"
                    x-on:click="$dispatch('sge:open-command-palette')"
                    class="hidden w-full items-center justify-between gap-2 rounded-lg border border-zinc-200 bg-white p-1.5 ps-2.5 text-xs text-zinc-500 shadow-2xs hover:border-zinc-300 hover:text-zinc-700 lg:flex dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-400 dark:hover:border-zinc-600 dark:hover:text-zinc-200"
                >
                    <span class="flex items-center gap-2">
                        <flux:icon.magnifying-glass variant="micro" />
                        <span>Busca rápida…</span>
                    </span>
                    <kbd class="rounded border border-zinc-200 bg-zinc-50 px-1.5 py-0.5 font-mono text-[10px] text-zinc-500 dark:border-zinc-600 dark:bg-zinc-700 dark:text-zinc-300" x-text="isMac ? '⌘ K' : 'Ctrl K'">Ctrl K</kbd>
                </button>
            @endif

            <flux:sidebar.nav>
                <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate.hover>
                    Painel
                </flux:sidebar.item>

                @if ($activeNavigationAffiliation !== null)
                    @can('viewNotifications', $activeNavigationAffiliation)
                        <livewire:notifications.navigation :key="'notifications-sidebar-'.$activeNavigationAffiliation->id" />
                    @endcan
                @endif

                @can('viewAny', \App\Models\InternshipRequest::class)
                    <flux:sidebar.item icon="clipboard-document-list" :href="route('internship-requests.index')" :current="request()->routeIs('internship-requests.*')" wire:navigate.hover>Minhas solicitações</flux:sidebar.item>
                @endcan

                @can('viewOwnAny', \App\Models\Internship::class)
                    <flux:sidebar.item icon="briefcase" :href="route('student-internships.index')" :current="request()->routeIs('student-internships.*', 'internships.show')" wire:navigate.hover>Meus estágios</flux:sidebar.item>
                @endcan

                @can('viewStudentLocations', \App\Models\GrantingParty::class)
                    <flux:sidebar.item icon="map-pin" :href="route('internship-locations.index')" :current="request()->routeIs('internship-locations.*')" wire:navigate.hover>Locais de estágio</flux:sidebar.item>
                @endcan

                @can('viewReviewList', \App\Models\InternshipRequest::class)
                    <flux:sidebar.item icon="clipboard-document-check" :href="route('internship-review.index')" :current="request()->routeIs('internship-review.*')" wire:navigate.hover>Solicitações de estágio</flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Internship::class)
                    <flux:sidebar.item icon="briefcase" :href="route('internships.index')" :current="request()->routeIs('internships.*')" wire:navigate.hover>Estágios</flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\SupervisorEvaluation::class)
                    <flux:sidebar.item icon="clipboard-document-check" :href="route('supervisor-evaluations.index')" :current="request()->routeIs('supervisor-evaluations.*')" wire:navigate.hover>Avaliações do supervisor</flux:sidebar.item>
                @endcan

                @can('viewIndicators', \App\Models\Internship::class)
                    <flux:sidebar.item icon="chart-bar" :href="route('internship-indicators.index')" :current="request()->routeIs('internship-indicators.*')" wire:navigate.hover>Indicadores</flux:sidebar.item>
                @endcan

                @php
                    $navUser = auth()->user();
                    $canViewCampuses = $navUser->can('viewAdministration', \App\Models\Campus::class);
                    $canViewOwnCampus = $navUser->can('viewOwn', \App\Models\Campus::class);
                    $canViewUsers = $navUser->can('viewAny', \App\Models\User::class);
                    $canViewCourses = $navUser->can('viewAny', \App\Models\Course::class);
                    $canViewInternshipTypes = $navUser->can('viewAny', \App\Models\InternshipType::class);
                    $canViewGrantingParties = $navUser->can('viewAny', \App\Models\GrantingParty::class);
                    $canViewDocumentTemplates = $navUser->can('viewAny', \App\Models\DocumentTemplate::class);
                    $canViewHolidays = $navUser->can('viewAny', \App\Models\Holiday::class);
                    $canManageBackups = $navUser->can('manage-backups');
                    $canViewAudit = $navUser->can('viewAny', \Spatie\Activitylog\Models\Activity::class);
                    $canViewEmailLogs = $navUser->can('viewAny', \App\Models\EmailDeliveryAttempt::class);
                @endphp

                @if ($canViewCampuses || $canViewOwnCampus || $canViewUsers || $canViewCourses || $canViewInternshipTypes || $canViewGrantingParties || $canViewDocumentTemplates || $canViewHolidays || $canManageBackups)
                    <flux:sidebar.group heading="Configurações">
                        @if ($canViewCampuses)
                            <flux:sidebar.item icon="building-office-2" :href="route('campuses.index')" :current="request()->routeIs('campuses.*')" wire:navigate.hover>
                                Campi
                            </flux:sidebar.item>
                        @endif
                        @if ($canViewOwnCampus)
                            <flux:sidebar.item icon="building-office-2" :href="route('campuses.own')" :current="request()->routeIs('campuses.own*')" wire:navigate.hover>Meu campus</flux:sidebar.item>
                        @endif
                        @if ($canViewUsers)
                            <flux:sidebar.item icon="users" :href="route('users.index')" :current="request()->routeIs('users.*')" wire:navigate.hover>Usuários</flux:sidebar.item>
                        @endif
                        @if ($canViewCourses)
                            <flux:sidebar.item icon="academic-cap" :href="route('courses.index')" :current="request()->routeIs('courses.*')" wire:navigate.hover>Cursos</flux:sidebar.item>
                        @endif
                        @if ($canViewInternshipTypes)
                            <flux:sidebar.item icon="briefcase" :href="route('internship-types.index')" :current="request()->routeIs('internship-types.*')" wire:navigate.hover>Tipos de estágio</flux:sidebar.item>
                        @endif
                        @if ($canViewGrantingParties)
                            <flux:sidebar.item icon="building-office" :href="route('granting-parties.index')" :current="request()->routeIs('granting-parties.*')" wire:navigate.hover>Partes concedentes</flux:sidebar.item>
                        @endif
                        @if ($canViewDocumentTemplates)
                            <flux:sidebar.item icon="document-text" :href="route('document-templates.index')" :current="request()->routeIs('document-templates.*')" wire:navigate.hover>Templates DOCX</flux:sidebar.item>
                        @endif
                        @if ($canViewHolidays)
                            <flux:sidebar.item icon="tent-tree" :href="route('holidays.index')" :current="request()->routeIs('holidays.*', 'holiday-recurrences.*', 'holiday-imports.*')" wire:navigate.hover>Feriados</flux:sidebar.item>
                            <flux:sidebar.item icon="calendar-days" :href="route('holiday-requests.index')" :current="request()->routeIs('holiday-requests.*')" wire:navigate.hover>Solicitações de feriado</flux:sidebar.item>
                        @endif
                        @if ($canManageBackups)
                            <flux:sidebar.item icon="archive-box" :href="route('backups.index')" :current="request()->routeIs('backups.*')" wire:navigate.hover>Backups</flux:sidebar.item>
                        @endif
                    </flux:sidebar.group>
                @endif

                @if ($canViewAudit || $canViewEmailLogs)
                    <flux:sidebar.group heading="Logs">
                        @if ($canViewAudit)
                            <flux:sidebar.item icon="clipboard-document-list" :href="route('audit.index')" :current="request()->routeIs('audit.*')" wire:navigate.hover>Auditoria</flux:sidebar.item>
                        @endif
                        @if ($canViewEmailLogs)
                            <flux:sidebar.item icon="envelope" :href="route('email-logs.index')" :current="request()->routeIs('email-logs.*')" wire:navigate.hover>E-mails</flux:sidebar.item>
                        @endif
                    </flux:sidebar.group>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" :affiliations="$navigationAffiliations" :current-affiliation="$activeNavigationAffiliation" />
        </flux:sidebar>

        <flux:header class="h-auto! min-h-16 gap-3 border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <div class="ms-auto flex shrink-0 items-center gap-2 lg:hidden">
                <x-theme-toggle />
                <flux:dropdown position="top" align="end">
                    <flux:profile
                        :initials="auth()->user()->initials()"
                        icon-trailing="chevron-down"
                    />

                    <flux:menu class="w-80 max-w-[calc(100vw-2rem)]">
                        <flux:menu.radio.group>
                            <div class="p-0 text-sm font-normal">
                                <div class="flex min-w-0 items-center gap-2 px-1 py-1.5 text-start text-sm">
                                    <flux:avatar
                                        :name="auth()->user()->name"
                                        :initials="auth()->user()->initials()"
                                    />

                                    <div class="grid min-w-0 flex-1 text-start text-sm leading-tight">
                                        <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                        <flux:text class="wrap-anywhere">E-mail de acesso: {{ auth()->user()->email }}</flux:text>
                                    </div>
                                </div>
                            </div>
                        </flux:menu.radio.group>

                        <flux:menu.separator />

                        <div class="px-3 py-2">
                            <flux:text size="sm" class="font-medium text-zinc-500 dark:text-zinc-400">Contexto atual</flux:text>
                            <x-affiliations.active-context :affiliation="$activeNavigationAffiliation" />
                        </div>

                        <flux:menu.separator />

                        <flux:menu.radio.group>
                            <x-affiliations.switcher :affiliations="$navigationAffiliations" :current-affiliation="$activeNavigationAffiliation" />
                            <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                                Configurações
                            </flux:menu.item>
                        </flux:menu.radio.group>

                        <flux:menu.separator />

                        <form method="POST" action="{{ route('logout') }}" class="w-full">
                            @csrf
                            <flux:menu.item
                                as="button"
                                type="submit"
                                icon="arrow-right-start-on-rectangle"
                                variant="danger"
                                class="w-full cursor-pointer text-red-500! dark:text-red-300! data-active:text-red-600! dark:data-active:text-red-400! **:data-flux-menu-item-icon:text-red-400! dark:**:data-flux-menu-item-icon:text-red-300! [&[data-active]_[data-flux-menu-item-icon]]:text-red-600! dark:[&[data-active]_[data-flux-menu-item-icon]]:text-red-400!"
                                data-test="logout-button"
                            >
                                Sair
                            </flux:menu.item>
                        </form>
                    </flux:menu>
                </flux:dropdown>
            </div>
        </flux:header>

        {{ $slot }}

        @if ($isInternshipOffice)
            @persist('sector-command-palette-'.$activeNavigationAffiliation->id)
                <livewire:sector.command-palette :key="'sector-command-palette-'.$activeNavigationAffiliation->id" />
            @endpersist
        @endif

        <x-keyboard-shortcuts-modal :show-command-palette="$isInternshipOffice" />

        @if (session('affiliation_switched'))
            <div hidden x-data x-init="$nextTick(() => $flux.toast(@js(session('affiliation_switched')), { variant: 'success' }))"></div>
        @endif

        @persist('toast')
            <flux:toast.group position="top end">
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
