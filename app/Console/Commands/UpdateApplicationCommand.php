<?php

namespace App\Console\Commands;

use App\Support\DeploymentRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[Signature('sge:update
    {--release= : Tag de release específica para aplicar (ex.: v1.2.0). Padrão: última release estável}
    {--branch= : Atualiza acompanhando uma branch em vez de release (ex.: master, para homologação)}
    {--remote=origin : Nome do remote Git}
    {--force : Executa build, migrations e otimizações mesmo já estando na versão alvo}
    {--with-backup : Executa backup do banco (backup:run --only-db) antes da atualização}
    {--skip-build : Pula npm ci e npm run build}
    {--skip-checks : Ignora falhas de conectividade com Meilisearch}
    {--no-reload-fpm : Não tenta recarregar o serviço PHP-FPM ao final}
    {--secret= : Segredo de bypass para o modo de manutenção (down --secret=...)}')]
#[Description('Atualiza a aplicação SGE por release (padrão) ou branch, com manutenção segura, migrations, Meilisearch, cache e workers.')]
class UpdateApplicationCommand extends Command
{
    public function handle(DeploymentRunner $runner): int
    {
        if ($runner->isRunningAsRoot()) {
            error('Não execute este comando como root. Use o usuário da aplicação (ex.: sudo -u www-data php artisan sge:update).');

            return self::FAILURE;
        }

        $lock = $runner->acquireDeployLock();
        if ($lock === null) {
            error('Outro processo de deploy ou atualização já está em andamento.');

            return self::FAILURE;
        }

        try {
            return $this->executeUpdate($runner);
        } finally {
            $runner->releaseDeployLock($lock);
        }
    }

    private function executeUpdate(DeploymentRunner $runner): int
    {
        $interactive = $this->input->isInteractive();
        $remote = trim((string) $this->option('remote'));
        $force = (bool) $this->option('force');
        $withBackup = (bool) $this->option('with-backup');
        $skipBuild = (bool) $this->option('skip-build');
        $skipChecks = (bool) $this->option('skip-checks');
        $noReloadFpm = (bool) $this->option('no-reload-fpm');
        $secretOption = $this->option('secret');
        $secret = is_string($secretOption) && trim($secretOption) !== '' ? trim($secretOption) : null;

        info('Iniciando processo de atualização do SGE...');

        $preflight = $this->runPreflight($runner, $remote, $skipBuild, $skipChecks);
        if ($preflight === null) {
            return self::FAILURE;
        }

        $mode = $preflight['mode'];
        $target = $preflight['target'];
        $hasUpdates = $preflight['has_updates'];
        $previousLabel = $runner->currentExactReleaseTag() ?? ($runner->currentGitShortHash() ?? 'desconhecido');

        if ($hasUpdates) {
            if ($mode === 'release') {
                info("Atualização disponível: {$previousLabel} → release {$target}.");
            } else {
                info("Encontrados {$preflight['behind']} novo(s) commit(s) em {$remote}/{$target}.");
            }
        } else {
            $alreadyMessage = $mode === 'release'
                ? "O servidor já está na release {$target}."
                : "O repositório local já está sincronizado com {$remote}/{$target}.";
            warning($alreadyMessage);

            $shouldContinue = $force || ($interactive && confirm(
                label: 'Deseja executar a rotina de atualização (build, migrations, caches e workers) mesmo assim?',
                default: false,
            ));

            if (! $shouldContinue) {
                info('Atualização encerrada — nenhuma alteração aplicada.');

                return self::SUCCESS;
            }
        }

        if ($withBackup) {
            try {
                spin(
                    function () use ($runner): void {
                        $result = $runner->runArtisanSubprocess(['backup:run', '--only-db'], 600);
                        if ($result->failed()) {
                            throw new RuntimeException('Falha ao gerar backup pré-atualização: '.$runner->formatProcessError($result));
                        }
                    },
                    'Gerando backup de segurança do banco de dados...',
                );
            } catch (Throwable $exception) {
                error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $inMaintenance = false;
        $codeOrSchemaModified = false;
        $failed = false;

        try {
            $downArgs = ['down', '--refresh=15'];
            if ($secret !== null) {
                $downArgs[] = '--secret='.$secret;
            }

            $downResult = $runner->runArtisanSubprocess($downArgs, 60);
            if ($downResult->failed()) {
                throw new RuntimeException('Não foi possível ativar o modo de manutenção: '.$runner->formatProcessError($downResult));
            }
            $inMaintenance = true;
            info('Aplicação em modo de manutenção.');

            if ($hasUpdates) {
                $codeOrSchemaModified = true;

                if ($mode === 'release') {
                    spin(
                        function () use ($runner, $target): void {
                            $checkout = $runner->checkoutReleaseTag($target);
                            if ($checkout->failed()) {
                                throw new RuntimeException("Falha ao aplicar release {$target}: ".$runner->formatProcessError($checkout));
                            }
                        },
                        "Aplicando release {$target}...",
                    );
                } else {
                    spin(
                        function () use ($runner, $remote, $target): void {
                            $pull = $runner->pullFastForward($remote, $target);
                            if ($pull->failed()) {
                                throw new RuntimeException('Falha no git pull --ff-only: '.$runner->formatProcessError($pull));
                            }
                        },
                        "Atualizando código fonte ({$remote}/{$target})...",
                    );
                }
            }

            $codeOrSchemaModified = true;
            spin(
                function () use ($runner): void {
                    $result = $runner->runComposerInstall();
                    if ($result->failed()) {
                        throw new RuntimeException('Falha no Composer: '.$runner->formatProcessError($result));
                    }
                },
                'Atualizando dependências PHP (Composer)...',
            );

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

            $permissionWarnings = $runner->ensureStorageDirectories();
            foreach ($permissionWarnings as $permissionWarning) {
                warning($permissionWarning);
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

            spin(
                function () use ($runner): void {
                    $optimize = $runner->runArtisanSubprocess(['optimize'], 120);
                    if ($optimize->failed()) {
                        throw new RuntimeException('Falha ao gerar caches de otimização: '.$runner->formatProcessError($optimize));
                    }
                },
                'Otimizando caches do Laravel (config, routes, views, events)...',
            );

            spin(
                function () use ($runner): void {
                    $result = $runner->runArtisanSubprocess(['queue:restart'], 60);
                    if ($result->failed()) {
                        throw new RuntimeException('Falha ao sinalizar reinício dos workers: '.$runner->formatProcessError($result));
                    }
                },
                'Reiniciando workers de fila de forma graciosa (queue:restart)...',
            );

            if (! $noReloadFpm) {
                $fpm = $runner->reloadPhpFpm();

                if ($fpm['status'] === 'reloaded' && $fpm['service'] !== null) {
                    info("PHP-FPM recarregado ({$fpm['service']}).");
                } elseif ($fpm['status'] === 'manual_required' && $fpm['service'] !== null) {
                    warning("Não foi possível recarregar {$fpm['service']} automaticamente (requer sudo sem senha).");
                    warning("Execute manualmente para limpar o OPcache: sudo systemctl reload {$fpm['service']}");
                }
            }
        } catch (Throwable $exception) {
            $failed = true;
            error('Erro durante a atualização: '.$exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($inMaintenance) {
                if ($failed && $codeOrSchemaModified) {
                    error('A aplicação foi MANTIDA em modo de manutenção para evitar operação em estado inconsistente.');
                    warning('Corrija o problema acima e reative a aplicação manualmente com: php artisan up');
                } else {
                    $upResult = $runner->runArtisanSubprocess(['up'], 60);
                    if ($upResult->successful()) {
                        info('Aplicação ativa novamente.');
                    } else {
                        error('ATENÇÃO: Falha ao desativar o modo de manutenção. Execute manualmente: php artisan up');
                    }
                }
            }
        }

        $currentLabel = $runner->currentExactReleaseTag() ?? ($runner->currentGitShortHash() ?? $target);
        if ($previousLabel !== $currentLabel) {
            info("Atualização concluída com sucesso ({$previousLabel} → {$currentLabel}).");
        } else {
            info("Atualização concluída com sucesso ({$currentLabel}).");
        }

        return self::SUCCESS;
    }

    /**
     * Valida ambiente, serviços e estado do repositório Git antes de entrar em manutenção.
     *
     * @return array{mode: 'release'|'branch', target: string, has_updates: bool, behind: int}|null
     */
    private function runPreflight(DeploymentRunner $runner, string $remote, bool $skipBuild, bool $skipChecks): ?array
    {
        $releaseOption = $this->option('release');
        $branchOption = $this->option('branch');
        $requestedRelease = is_string($releaseOption) && trim($releaseOption) !== '' ? trim($releaseOption) : null;
        $requestedBranch = is_string($branchOption) && trim($branchOption) !== '' ? trim($branchOption) : null;

        if ($requestedRelease !== null && $requestedBranch !== null) {
            error('Informe apenas --release ou --branch, não ambos.');

            return null;
        }

        if (! $runner->isValidGitRemote($remote)) {
            error("Nome de remote Git inválido: '{$remote}'.");

            return null;
        }

        $requiredBinaries = ['git', 'php', 'composer'];
        if (! $skipBuild) {
            $requiredBinaries[] = 'npm';
        }

        foreach ($requiredBinaries as $binary) {
            if (! $runner->hasBinary($binary)) {
                error("Binário obrigatório não encontrado no PATH: {$binary}.");

                return null;
            }
        }

        if (! $runner->isGitRepository()) {
            error('Este diretório não é um repositório Git.');

            return null;
        }

        $workingTree = $runner->checkGitWorkingTree();
        if (! $workingTree['ok']) {
            error('Não foi possível verificar o estado do repositório Git: '.$workingTree['error']);

            return null;
        }

        if ($workingTree['dirty']) {
            error('Existem alterações locais não commitadas no repositório. Faça commit, stash ou descarte antes de atualizar.');

            return null;
        }

        $databaseCheck = $runner->checkDatabaseConnection();
        if (! $databaseCheck['ok']) {
            error($databaseCheck['message']);

            return null;
        }

        $meiliCheck = $runner->checkMeilisearch();
        if (! $meiliCheck['ok']) {
            if ($skipChecks) {
                warning($meiliCheck['message'].' (ignorado via --skip-checks)');
            } else {
                error($meiliCheck['message']);

                return null;
            }
        }

        if ($requestedBranch !== null) {
            return $this->resolveBranchTarget($runner, $remote, $requestedBranch);
        }

        return $this->resolveReleaseTarget($runner, $remote, $requestedRelease);
    }

    /**
     * Resolve e valida a tag de release alvo (padrão de produção).
     *
     * @return array{mode: 'release', target: string, has_updates: bool, behind: int}|null
     */
    private function resolveReleaseTarget(DeploymentRunner $runner, string $remote, ?string $requestedRelease): ?array
    {
        if ($requestedRelease !== null && ! $runner->isValidGitReleaseTag($requestedRelease)) {
            error("Tag de release inválida: '{$requestedRelease}'. Use formato SemVer (ex.: v1.2.0).");

            return null;
        }

        $fetch = $runner->fetchReleaseTags($remote);
        if (! $fetch['ok']) {
            error("Falha ao buscar tags de release em {$remote}: {$fetch['error']}");

            return null;
        }

        $targetTag = $requestedRelease ?? $runner->latestStableReleaseTag();
        if ($targetTag === null) {
            error("Nenhuma tag de release estável (vX.Y.Z) encontrada em {$remote}. Crie uma release ou use --branch=master para homologação.");

            return null;
        }

        $targetCommit = $runner->resolveTagCommit($targetTag);
        if ($targetCommit === null) {
            error("Release '{$targetTag}' não encontrada no repositório.");

            return null;
        }

        $currentCommit = $runner->currentGitCommitHash();

        return [
            'mode' => 'release',
            'target' => $targetTag,
            'has_updates' => $currentCommit !== $targetCommit,
            'behind' => $currentCommit === $targetCommit ? 0 : 1,
        ];
    }

    /**
     * Resolve e valida atualização acompanhando uma branch (homologação).
     *
     * @return array{mode: 'branch', target: string, has_updates: bool, behind: int}|null
     */
    private function resolveBranchTarget(DeploymentRunner $runner, string $remote, string $branch): ?array
    {
        if (! $runner->isValidGitBranch($branch)) {
            error("Nome de branch Git inválido: '{$branch}'.");

            return null;
        }

        $currentBranch = $runner->currentGitBranch();
        if ($currentBranch !== $branch) {
            error("O repositório está atualmente em '".($currentBranch ?? 'HEAD destacado')."'. Faça checkout para '{$branch}' antes de usar --branch={$branch}.");

            return null;
        }

        $comparison = $runner->fetchAndCompareGit($remote, $branch);
        if (! $comparison['ok']) {
            error("Falha ao consultar {$remote}/{$branch}: {$comparison['error']}");

            return null;
        }

        if ($comparison['ahead'] > 0) {
            error("A branch local está {$comparison['ahead']} commit(s) à frente de {$remote}/{$branch}. Resolva antes de rodar git pull --ff-only.");

            return null;
        }

        return [
            'mode' => 'branch',
            'target' => $branch,
            'has_updates' => $comparison['behind'] > 0,
            'behind' => $comparison['behind'],
        ];
    }
}
