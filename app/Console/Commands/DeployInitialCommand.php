<?php

namespace App\Console\Commands;

use App\Enums\AffiliationType;
use App\Models\Affiliation;
use App\Support\DeploymentRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[Signature('sge:deploy
    {--skip-composer : Pula o composer install (útil quando executado logo após scripts/bootstrap.sh)}
    {--skip-build : Pula npm ci e npm run build (útil quando os assets já vêm compilados)}
    {--skip-seed : Pula a execução de db:seed --force (cidades e feriados)}
    {--skip-admin : Pula a etapa de criação do primeiro Administrador do Sistema}
    {--skip-checks : Ignora falhas de conectividade com Meilisearch e Gotenberg}
    {--force-key : Regenera a APP_KEY mesmo que já exista uma chave definida}')]
#[Description('Executa o deploy inicial da aplicação SGE (validações, build, migrations, Meilisearch, seeds e admin).')]
class DeployInitialCommand extends Command
{
    public function handle(DeploymentRunner $runner): int
    {
        if ($runner->isRunningAsRoot()) {
            error('Não execute este comando como root. Use o usuário da aplicação (ex.: sudo -u www-data php artisan sge:deploy).');

            return self::FAILURE;
        }

        $lock = $runner->acquireDeployLock();
        if ($lock === null) {
            error('Outro processo de deploy ou atualização já está em andamento.');

            return self::FAILURE;
        }

        try {
            return $this->executeDeploy($runner);
        } finally {
            $runner->releaseDeployLock($lock);
        }
    }

    private function executeDeploy(DeploymentRunner $runner): int
    {
        $interactive = $this->input->isInteractive();
        $skipComposer = (bool) $this->option('skip-composer');
        $skipBuild = (bool) $this->option('skip-build');
        $skipSeed = (bool) $this->option('skip-seed');
        $skipAdmin = (bool) $this->option('skip-admin');
        $skipChecks = (bool) $this->option('skip-checks');
        $forceKey = (bool) $this->option('force-key');

        info('Iniciando deploy inicial do SGE...');

        if (! $this->runPreflight($runner, $skipComposer, $skipBuild, $skipChecks)) {
            return self::FAILURE;
        }

        $currentKey = (string) config('app.key', '');
        if ($forceKey && $currentKey !== '') {
            if (! $interactive) {
                error('Recusado --force-key em modo não interativo porque já existe uma APP_KEY definida (regenerar invalida sessões e dados criptografados).');

                return self::FAILURE;
            }

            if (! confirm('Já existe uma APP_KEY definida. Regenerá-la invalidará sessões e dados criptografados existentes. Deseja continuar?', default: false)) {
                info('Deploy cancelado pelo usuário.');

                return self::FAILURE;
            }
        }

        try {
            $permissionWarnings = $runner->ensureStorageDirectories();
            foreach ($permissionWarnings as $permissionWarning) {
                warning($permissionWarning);
            }

            if (! $skipComposer) {
                spin(
                    function () use ($runner): void {
                        $result = $runner->runComposerInstall();
                        if ($result->failed()) {
                            throw new RuntimeException('Falha no Composer: '.$runner->formatProcessError($result));
                        }
                    },
                    'Instalando dependências PHP (Composer)...',
                );
            }

            if (! $skipBuild) {
                spin(
                    function () use ($runner): void {
                        $build = $runner->runFrontendBuild();
                        if (! $build['ok']) {
                            throw new RuntimeException("Falha em {$build['step']}: {$build['error']}");
                        }
                    },
                    'Instalando dependências e compilando assets (NPM / Vite)...',
                );
            }

            spin(
                function () use ($runner): void {
                    $clear = $runner->runArtisanSubprocess(['optimize:clear'], 120);
                    if ($clear->failed()) {
                        throw new RuntimeException('Falha ao limpar caches: '.$runner->formatProcessError($clear));
                    }
                },
                'Limpando caches anteriores do Laravel...',
            );

            if ($currentKey === '' || $forceKey) {
                spin(
                    function () use ($runner): void {
                        $result = $runner->runArtisanSubprocess(['key:generate', '--force'], 60);
                        if ($result->failed()) {
                            throw new RuntimeException('Falha ao gerar APP_KEY: '.$runner->formatProcessError($result));
                        }
                    },
                    'Gerando chave da aplicação (APP_KEY)...',
                );
            } else {
                info('APP_KEY já definida — mantendo chave existente.');
            }

            if (! is_link(public_path('storage'))) {
                spin(
                    function () use ($runner): void {
                        $result = $runner->runArtisanSubprocess(['storage:link'], 60);
                        if ($result->failed()) {
                            throw new RuntimeException('Falha ao criar link do storage: '.$runner->formatProcessError($result));
                        }
                    },
                    'Criando link simbólico do storage...',
                );
            }

            spin(
                function () use ($runner): void {
                    $result = $runner->runArtisanSubprocess(['migrate', '--force'], 300);
                    if ($result->failed()) {
                        throw new RuntimeException('Falha nas migrations: '.$runner->formatProcessError($result));
                    }
                },
                'Executando migrações do banco de dados...',
            );

            if (config('scout.driver') === 'meilisearch') {
                spin(
                    function () use ($runner): void {
                        $result = $runner->runArtisanSubprocess(['scout:sync-index-settings', '--no-interaction'], 180);
                        if ($result->failed()) {
                            throw new RuntimeException('Falha ao sincronizar índices do Meilisearch: '.$runner->formatProcessError($result));
                        }
                    },
                    'Sincronizando configurações de índices no Meilisearch...',
                );
            }

            if (! $skipSeed) {
                spin(
                    function () use ($runner): void {
                        $result = $runner->runArtisanSubprocess(['db:seed', '--force'], 600);
                        if ($result->failed()) {
                            throw new RuntimeException('Falha ao popular o banco de dados: '.$runner->formatProcessError($result));
                        }
                    },
                    'Populando catálogo de cidades (IBGE) e feriados...',
                );
            }

            spin(
                function () use ($runner): void {
                    $optimize = $runner->runArtisanSubprocess(['optimize'], 120);
                    if ($optimize->failed()) {
                        throw new RuntimeException('Falha ao gerar caches de otimização: '.$runner->formatProcessError($optimize));
                    }
                },
                'Otimizando caches do Laravel (config, routes, views, events)...',
            );
        } catch (Throwable $exception) {
            error('Erro durante o deploy inicial: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! $skipAdmin) {
            $this->handleInitialAdminCreation($interactive);
        }

        info('Deploy inicial concluído com sucesso.');

        note(implode(PHP_EOL, [
            'Lembretes de infraestrutura (caso ainda não estejam configurados):',
            '- Supervisor: workers sge-worker-default, sge-worker-mail (--queue=mail,mail-bulk, numprocs=1) e sge-worker-backups.',
            '- Cron (www-data): * * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1',
            '- Nginx + PHP-FPM 8.5 + HTTPS (TLS) apontando para '.public_path().'.',
        ]));

        return self::SUCCESS;
    }

    private function runPreflight(DeploymentRunner $runner, bool $skipComposer, bool $skipBuild, bool $skipChecks): bool
    {
        if (! is_file(base_path('.env'))) {
            error('Arquivo .env não encontrado. Copie .env.example para .env e configure o ambiente antes de continuar.');

            return false;
        }

        $requiredBinaries = ['php'];
        if (! $skipComposer) {
            $requiredBinaries[] = 'composer';
        }
        if (! $skipBuild) {
            $requiredBinaries[] = 'npm';
        }

        foreach ($requiredBinaries as $binary) {
            if (! $runner->hasBinary($binary)) {
                error("Binário obrigatório não encontrado no PATH: {$binary}.");

                return false;
            }
        }

        if (! $runner->hasBinary('pg_dump')) {
            warning('Binário pg_dump não encontrado no PATH. Os backups automáticos (spatie/laravel-backup) exigem postgresql-client.');
        }

        $missingExtensions = $runner->missingPhpExtensions();
        if ($missingExtensions !== []) {
            error('Extensões PHP obrigatórias ausentes: '.implode(', ', $missingExtensions).'.');

            return false;
        }

        foreach ($runner->productionEnvironmentWarnings() as $envWarning) {
            warning($envWarning);
        }

        $databaseCheck = $runner->checkDatabaseConnection();
        if (! $databaseCheck['ok']) {
            error($databaseCheck['message']);

            return false;
        }
        info($databaseCheck['message']);

        $meiliCheck = $runner->checkMeilisearch();
        if (! $meiliCheck['ok']) {
            if ($skipChecks) {
                warning($meiliCheck['message'].' (ignorado via --skip-checks)');
            } else {
                error($meiliCheck['message']);

                return false;
            }
        } elseif (! $meiliCheck['skipped']) {
            info($meiliCheck['message']);
        }

        $gotenbergCheck = $runner->checkGotenberg();
        if (! $gotenbergCheck['ok']) {
            warning($gotenbergCheck['message'].' A geração de PDFs depende do Gotenberg ativo.');
        } else {
            info($gotenbergCheck['message']);
        }

        return true;
    }

    private function handleInitialAdminCreation(bool $interactive): void
    {
        $hasAdmin = Affiliation::query()
            ->where('type', AffiliationType::SystemAdministrator->value)
            ->whereNull('deactivated_at')
            ->exists();

        if (! $interactive) {
            if (! $hasAdmin) {
                warning('Nenhum Administrador do Sistema encontrado. Execute "php artisan admin:create" em um terminal interativo.');
            }

            return;
        }

        $label = $hasAdmin
            ? 'Já existe um Administrador do Sistema ativo. Deseja cadastrar outro agora?'
            : 'Nenhum Administrador do Sistema ativo encontrado. Deseja criar o primeiro administrador agora?';

        if (confirm(label: $label, default: ! $hasAdmin)) {
            $this->call('admin:create');
        }
    }
}
