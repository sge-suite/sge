<?php

namespace App\Providers;

use App\Enums\AffiliationType;
use App\Models\Affiliation;
use App\Models\Campus;
use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Policies\CampusPolicy;
use App\Support\ActiveAffiliationContext;
use App\Support\AuditInfrastructureModel;
use App\Support\BackupManager;
use App\Support\MeilisearchHttpClient;
use App\Support\ProtectTemplateMedia;
use App\Support\SearchQuery;
use App\Support\SectorCommandPaletteItems;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Number;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;
use Laravel\Scout\Scout;
use Livewire\Blaze\Blaze;
use Livewire\Livewire;
use Meilisearch\Client;
use RuntimeException;
use Spatie\Activitylog\Actions\LogActivityAction;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\Models\Activity;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ActiveAffiliationContext::class);
        $this->app->scoped(SearchQuery::class);
        $this->app->scoped(SectorCommandPaletteItems::class);
        $this->app->singleton(Client::class, fn (): Client => new Client(
            config('scout.meilisearch.host'),
            config('scout.meilisearch.key'),
            httpClient: new MeilisearchHttpClient,
            clientAgents: [sprintf('Meilisearch Laravel Scout (v%s)', Scout::VERSION)],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Blaze::optimize()->in(resource_path('views/components'));
        Livewire::addPersistentMiddleware([
            RequirePassword::class,
        ]);
        $this->requirePostgreSqlForMigrations();
        $this->configureMailRateLimiting();
        View::composer('*::app.sidebar', function (BladeView $view): void {
            $request = request();
            $user = $request->user();
            $context = app(ActiveAffiliationContext::class);
            $available = $user === null ? collect() : $context->availableFor($user);
            $current = $user === null ? null : $context->resolve($user, $request->session());

            $view->with([
                'navigationAffiliations' => $available,
                'activeNavigationAffiliation' => $current === null ? null : $available->firstWhere('id', $current->id),
            ]);
        });
        Gate::policy(Activity::class, ActivityPolicy::class);
        Gate::policy(Campus::class, CampusPolicy::class);
        Gate::define('manage-backups', function (User $user): bool {
            return app(ActiveAffiliationContext::class)->currentFor($user, app('session.store'))?->type === AffiliationType::SystemAdministrator;
        });
        DatabaseNotification::observe(AuditInfrastructureModel::class);
        Media::observe(AuditInfrastructureModel::class);
        Media::observe(ProtectTemplateMedia::class);
        LogActivityAction::beforeLogging(function (ActivityContract $activity): void {
            if (! $activity instanceof Activity) {
                return;
            }
            $causer = $activity->causer;
            $actor = Context::get('audit_actor') ?? match (true) {
                $causer instanceof Affiliation => 'affiliation',
                $causer instanceof User => 'account',
                default => 'system',
            };

            $activity->properties = ($activity->properties ?? collect())
                ->put('actor', $actor)
                ->put('user_id', $causer instanceof Affiliation ? $causer->user_id : ($causer instanceof User ? $causer->id : null))
                ->put('affiliation_id', $causer instanceof Affiliation ? $causer->id : null);
        });
        Activity::updating(static function (): never {
            throw new RuntimeException('O histórico de atividades não pode ser alterado.');
        });
        Activity::deleting(static function (): never {
            throw new RuntimeException('O histórico de atividades não pode ser excluído.');
        });

        // Previne N+1 Queries em desenvolvimento
        Model::preventLazyLoading(! app()->isProduction());

        // Configuração de Locales e Moeda
        setlocale(LC_ALL, config('app.locale').'.UTF-8');
        date_default_timezone_set(config('app.timezone'));
        Number::useCurrency(config('app.currency'));
        Number::useLocale(config('app.locale'));
    }

    /**
     * Block migration commands when the configured connection is not PostgreSQL.
     */
    private function requirePostgreSqlForMigrations(): void
    {
        if (! app()->runningInConsole()) {
            return;
        }

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'activitylog:clean') {
                throw new RuntimeException('A limpeza do histórico de atividades está desabilitada.');
            }

            if ($event->command === 'backup:run') {
                app(BackupManager::class)->assertProductionEncryptionConfigured();
            }

            if (! in_array($event->command, [
                'migrate',
                'migrate:fresh',
                'migrate:install',
                'migrate:refresh',
                'migrate:reset',
                'migrate:rollback',
            ], true)) {
                return;
            }

            if (DB::getDriverName() !== 'pgsql') {
                throw new RuntimeException('As migrations requerem PostgreSQL.');
            }
        });
    }

    /**
     * Configure outbound SMTP rate limits for queued email jobs and notifications.
     */
    private function configureMailRateLimiting(): void
    {
        RateLimiter::for('smtp-mail', function (): array|Limit {
            $limits = [];

            $perDay = (int) config('mail.delivery.rate_limit_per_day', 0);
            if ($perDay > 0) {
                $limits[] = Limit::perDay($perDay)->by('smtp-mail:day');
            }

            $perHour = (int) config('mail.delivery.rate_limit_per_hour', 0);
            if ($perHour > 0) {
                $limits[] = Limit::perHour($perHour)->by('smtp-mail:hour');
            }

            $perMinute = (int) config('mail.delivery.rate_limit_per_minute', 15);
            if ($perMinute > 0) {
                $limits[] = Limit::perMinute($perMinute)->by('smtp-mail:minute');
            }

            return $limits === [] ? Limit::none() : $limits;
        });
    }
}
