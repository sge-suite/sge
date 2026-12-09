<?php

namespace App\Support;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Throwable;

class DeploymentRunner
{
    /**
     * Extensões PHP obrigatórias para o funcionamento do SGE.
     *
     * @var list<string>
     */
    private const array REQUIRED_PHP_EXTENSIONS = [
        'bcmath',
        'ctype',
        'curl',
        'dom',
        'fileinfo',
        'filter',
        'hash',
        'intl',
        'mbstring',
        'openssl',
        'pcntl',
        'pcre',
        'pdo',
        'pdo_pgsql',
        'pgsql',
        'posix',
        'session',
        'tokenizer',
        'xml',
        'zip',
    ];

    /**
     * Verifica se o processo atual está rodando como root (UID 0).
     */
    public function isRunningAsRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    /**
     * Adquire um lock exclusivo em arquivo para impedir deploys simultâneos.
     *
     * @return resource|null
     */
    public function acquireDeployLock()
    {
        $lockDir = storage_path('framework');
        File::ensureDirectoryExists($lockDir);

        $handle = @fopen($lockDir.'/sge-deploy.lock', 'c');

        if ($handle === false) {
            return null;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Libera o lock de deploy previamente adquirido.
     *
     * @param  resource|null  $handle
     */
    public function releaseDeployLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Verifica se um binário está disponível no PATH (POSIX command -v).
     */
    public function hasBinary(string $binary): bool
    {
        if (preg_match('/^[A-Za-z0-9._-]+$/', $binary) !== 1) {
            return false;
        }

        return Process::run(['sh', '-c', 'command -v "$1" >/dev/null 2>&1', '_', $binary])->successful();
    }

    /**
     * Valida nome de remote Git para prevenir argument injection.
     */
    public function isValidGitRemote(string $remote): bool
    {
        return $remote !== ''
            && ! str_starts_with($remote, '-')
            && preg_match('/^[A-Za-z0-9._\/-]+$/', $remote) === 1
            && ! str_contains($remote, '..');
    }

    /**
     * Valida nome de branch Git usando regras estritas e git check-ref-format.
     */
    public function isValidGitBranch(string $branch): bool
    {
        if ($branch === '' || str_starts_with($branch, '-') || preg_match('/[\x00-\x1F\x7F\s~^:?*\[\\\\]/', $branch) === 1) {
            return false;
        }

        return $this->runCommand(['git', 'check-ref-format', '--branch', $branch], 15)->successful();
    }

    /**
     * Valida tag de release SemVer (ex.: v1.2.0 ou 1.2.0, sem caracteres perigosos).
     */
    public function isValidGitReleaseTag(string $tag): bool
    {
        if (preg_match('/^v?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z.-]+)?$/', $tag) !== 1) {
            return false;
        }

        return $this->runCommand(['git', 'check-ref-format', "refs/tags/{$tag}"], 15)->successful();
    }

    /**
     * Verifica se a tag representa uma release SemVer estável (sem sufixo pre-release).
     */
    private function isStableSemverTag(string $tag): bool
    {
        return preg_match('/^v?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $tag) === 1;
    }

    /**
     * Retorna as extensões PHP obrigatórias ausentes.
     *
     * @return list<string>
     */
    public function missingPhpExtensions(): array
    {
        $missing = [];

        foreach (self::REQUIRED_PHP_EXTENSIONS as $extension) {
            if (! extension_loaded($extension)) {
                $missing[] = $extension;
            }
        }

        if (! extension_loaded('gd') && ! extension_loaded('imagick')) {
            $missing[] = 'gd (ou imagick)';
        }

        return $missing;
    }

    /**
     * Valida se o banco configurado é PostgreSQL e está acessível.
     *
     * @return array{ok: bool, message: string}
     */
    public function checkDatabaseConnection(): array
    {
        $connection = (string) config('database.default', 'pgsql');
        $driver = config("database.connections.{$connection}.driver");

        if ($driver !== 'pgsql') {
            return [
                'ok' => false,
                'message' => "Driver de banco inválido ('{$driver}'). O SGE exige PostgreSQL (pgsql).",
            ];
        }

        try {
            DB::connection($connection)->getPdo();

            return [
                'ok' => true,
                'message' => 'Conexão com PostgreSQL estabelecida.',
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'message' => 'Não foi possível conectar ao PostgreSQL: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * Verifica se o Meilisearch está respondendo no endpoint /health.
     *
     * @return array{ok: bool, skipped: bool, message: string}
     */
    public function checkMeilisearch(): array
    {
        if (config('scout.driver') !== 'meilisearch') {
            return [
                'ok' => true,
                'skipped' => true,
                'message' => 'Driver Scout não é meilisearch (checagem ignorada).',
            ];
        }

        $host = rtrim((string) config('scout.meilisearch.host', ''), '/');

        if ($host === '') {
            return [
                'ok' => false,
                'skipped' => false,
                'message' => 'MEILISEARCH_HOST não está configurado.',
            ];
        }

        try {
            $response = Http::timeout(5)->get("{$host}/health");

            if ($response->successful()) {
                return [
                    'ok' => true,
                    'skipped' => false,
                    'message' => "Meilisearch acessível em {$host}.",
                ];
            }

            return [
                'ok' => false,
                'skipped' => false,
                'message' => "Meilisearch respondeu HTTP {$response->status()} em {$host}/health.",
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'skipped' => false,
                'message' => "Meilisearch inacessível em {$host}: ".$exception->getMessage(),
            ];
        }
    }

    /**
     * Verifica se o conversor Gotenberg está respondendo no endpoint /health.
     *
     * @return array{ok: bool, message: string}
     */
    public function checkGotenberg(): array
    {
        $url = rtrim((string) config('documents.pdf_converter_url', ''), '/');

        if ($url === '') {
            return [
                'ok' => false,
                'message' => 'DOCUMENT_PDF_CONVERTER_URL não está configurado.',
            ];
        }

        try {
            $response = Http::timeout(5)->get("{$url}/health");

            if ($response->successful()) {
                return [
                    'ok' => true,
                    'message' => "Gotenberg acessível em {$url}.",
                ];
            }

            return [
                'ok' => false,
                'message' => "Gotenberg respondeu HTTP {$response->status()} em {$url}/health.",
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'message' => "Gotenberg inacessível em {$url}: ".$exception->getMessage(),
            ];
        }
    }

    /**
     * Retorna avisos de configuração recomendados para ambiente de produção.
     *
     * @return list<string>
     */
    public function productionEnvironmentWarnings(): array
    {
        if (! app()->isProduction()) {
            return [];
        }

        $warnings = [];

        if (config('app.debug') === true) {
            $warnings[] = 'APP_DEBUG está ativado (true) em produção. Defina APP_DEBUG=false.';
        }

        $appUrl = (string) config('app.url', '');
        if (! str_starts_with($appUrl, 'https://')) {
            $warnings[] = "APP_URL ('{$appUrl}') não utiliza HTTPS.";
        }

        if (config('session.secure') !== true) {
            $warnings[] = 'SESSION_SECURE_COOKIE não está ativado (true) para produção com HTTPS.';
        }

        if (config('session.encrypt') !== true) {
            $warnings[] = 'SESSION_ENCRYPT não está ativado (true).';
        }

        if (config('scout.driver') === 'meilisearch' && empty(config('scout.meilisearch.key'))) {
            $warnings[] = 'MEILISEARCH_KEY não está definido em produção.';
        }

        if (! app(BackupManager::class)->isEncrypted()) {
            $warnings[] = 'BACKUP_ARCHIVE_PASSWORD não está configurado em produção. Os backups exigem criptografia AES-256 ativa.';
        }

        $envPath = base_path('.env');
        if (is_file($envPath)) {
            $perms = @fileperms($envPath);
            if ($perms !== false && ($perms & 0004) !== 0) {
                $warnings[] = 'O arquivo .env está legível por outros usuários (world-readable). Recomenda-se chmod 600 .env.';
            }
        }

        return $warnings;
    }

    /**
     * Garante a existência e as permissões dos diretórios internos graváveis do SGE.
     *
     * @return list<string> Avisos caso alguma permissão não possa ser aplicada
     */
    public function ensureStorageDirectories(): array
    {
        $warnings = [];

        $directories = [
            storage_path('app/private/generated-documents-tmp') => 0700,
            storage_path('app/backups') => 0750,
        ];

        foreach ($directories as $path => $mode) {
            File::ensureDirectoryExists($path, $mode, true);

            if (! @chmod($path, $mode)) {
                $octal = sprintf('%04o', $mode);
                $warnings[] = "Não foi possível aplicar chmod {$octal} em {$path}. Ajuste manualmente.";
            }
        }

        foreach ([storage_path(), base_path('bootstrap/cache')] as $writablePath) {
            if (! is_writable($writablePath)) {
                $warnings[] = "O diretório {$writablePath} não tem permissão de escrita para o usuário atual.";
            }
        }

        return $warnings;
    }

    /**
     * Executa um comando externo na raiz do projeto.
     *
     * @param  list<string>  $command
     */
    private function runCommand(array $command, int $timeout = 600): ProcessResult
    {
        return Process::path(base_path())
            ->timeout($timeout)
            ->run($command);
    }

    /**
     * Executa um comando Artisan em um novo subprocesso PHP (evita código antigo em memória).
     *
     * @param  list<string>  $arguments
     */
    public function runArtisanSubprocess(array $arguments, int $timeout = 600): ProcessResult
    {
        return $this->runCommand([PHP_BINARY, 'artisan', ...$arguments], $timeout);
    }

    /**
     * Executa composer install com as flags adequadas ao ambiente.
     */
    public function runComposerInstall(): ProcessResult
    {
        $command = ['composer', 'install', '--no-interaction', '--optimize-autoloader'];

        if (app()->isProduction()) {
            $command[] = '--no-dev';
        }

        return $this->runCommand($command, 600);
    }

    /**
     * Executa npm ci e npm run build.
     *
     * @return array{ok: bool, step: string, error: string}
     */
    public function runFrontendBuild(): array
    {
        $install = $this->runCommand(['npm', 'ci'], 600);

        if ($install->failed()) {
            return [
                'ok' => false,
                'step' => 'npm ci',
                'error' => $this->formatProcessError($install),
            ];
        }

        $build = $this->runCommand(['npm', 'run', 'build'], 600);

        if ($build->failed()) {
            return [
                'ok' => false,
                'step' => 'npm run build',
                'error' => $this->formatProcessError($build),
            ];
        }

        return [
            'ok' => true,
            'step' => 'npm run build',
            'error' => '',
        ];
    }

    /**
     * Verifica se o diretório atual é um repositório Git.
     */
    public function isGitRepository(): bool
    {
        return is_dir(base_path('.git'));
    }

    /**
     * Retorna o nome da branch atual do Git.
     */
    public function currentGitBranch(): ?string
    {
        $result = $this->runCommand(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], 30);

        if ($result->failed()) {
            return null;
        }

        $branch = trim($result->output());

        return $branch === '' || $branch === 'HEAD' ? null : $branch;
    }

    /**
     * Retorna o hash completo do commit atual.
     */
    public function currentGitCommitHash(): ?string
    {
        $result = $this->runCommand(['git', 'rev-parse', 'HEAD'], 30);

        if ($result->failed()) {
            return null;
        }

        $hash = trim($result->output());

        return $hash === '' ? null : $hash;
    }

    /**
     * Retorna o hash curto do commit atual.
     */
    public function currentGitShortHash(): ?string
    {
        $result = $this->runCommand(['git', 'rev-parse', '--short', 'HEAD'], 30);

        if ($result->failed()) {
            return null;
        }

        $hash = trim($result->output());

        return $hash === '' ? null : $hash;
    }

    /**
     * Retorna a tag exata apontando para HEAD, se houver.
     */
    public function currentExactReleaseTag(): ?string
    {
        $result = $this->runCommand(['git', 'describe', '--tags', '--exact-match', 'HEAD'], 15);

        if ($result->failed()) {
            return null;
        }

        $tag = trim($result->output());

        return $tag === '' ? null : $tag;
    }

    /**
     * Atualiza as tags do repositório remoto.
     *
     * @return array{ok: bool, error: string}
     */
    public function fetchReleaseTags(string $remote): array
    {
        $fetch = $this->runCommand(['git', 'fetch', '--tags', '--prune', '--prune-tags', '--', $remote], 120);

        if ($fetch->failed()) {
            return [
                'ok' => false,
                'error' => $this->formatProcessError($fetch),
            ];
        }

        return [
            'ok' => true,
            'error' => '',
        ];
    }

    /**
     * Retorna a maior tag SemVer estável disponível localmente após o fetch.
     */
    public function latestStableReleaseTag(): ?string
    {
        $result = $this->runCommand(['git', 'tag', '--list', '--sort=-v:refname'], 30);

        if ($result->failed()) {
            return null;
        }

        $lines = preg_split('/\r?\n/', trim($result->output()));
        if (! is_array($lines)) {
            return null;
        }

        foreach ($lines as $line) {
            $tag = trim($line);
            if ($tag !== '' && $this->isStableSemverTag($tag)) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * Resolve o hash completo do commit apontado por uma tag.
     */
    public function resolveTagCommit(string $tag): ?string
    {
        $result = $this->runCommand(['git', 'rev-list', '-n', '1', '--', "refs/tags/{$tag}"], 30);

        if ($result->failed()) {
            return null;
        }

        $hash = trim($result->output());

        return $hash === '' ? null : $hash;
    }

    /**
     * Faz checkout em detached HEAD para uma tag de release específica.
     */
    public function checkoutReleaseTag(string $tag): ProcessResult
    {
        return $this->runCommand(['git', 'checkout', '--detach', '--', "refs/tags/{$tag}"], 60);
    }

    /**
     * Verifica o estado do working tree do Git (fail-closed em caso de erro).
     *
     * @return array{ok: bool, dirty: bool, error: string}
     */
    public function checkGitWorkingTree(): array
    {
        $result = $this->runCommand(['git', 'status', '--porcelain'], 30);

        if ($result->failed()) {
            return [
                'ok' => false,
                'dirty' => true,
                'error' => $this->formatProcessError($result),
            ];
        }

        return [
            'ok' => true,
            'dirty' => trim($result->output()) !== '',
            'error' => '',
        ];
    }

    /**
     * Faz fetch do remoto e compara commits locais vs remotos.
     *
     * @return array{ok: bool, behind: int, ahead: int, error: string}
     */
    public function fetchAndCompareGit(string $remote, string $branch): array
    {
        $fetch = $this->runCommand(['git', 'fetch', '--prune', '--', $remote, $branch], 120);

        if ($fetch->failed()) {
            return [
                'ok' => false,
                'behind' => 0,
                'ahead' => 0,
                'error' => $this->formatProcessError($fetch),
            ];
        }

        $counts = $this->runCommand(['git', 'rev-list', '--left-right', '--count', "HEAD...refs/remotes/{$remote}/{$branch}"], 30);

        if ($counts->failed()) {
            return [
                'ok' => false,
                'behind' => 0,
                'ahead' => 0,
                'error' => $this->formatProcessError($counts),
            ];
        }

        $parts = preg_split('/\s+/', trim($counts->output()));
        $ahead = isset($parts[0]) ? (int) $parts[0] : 0;
        $behind = isset($parts[1]) ? (int) $parts[1] : 0;

        return [
            'ok' => true,
            'behind' => $behind,
            'ahead' => $ahead,
            'error' => '',
        ];
    }

    /**
     * Executa git pull --ff-only no remoto e branch informados.
     */
    public function pullFastForward(string $remote, string $branch): ProcessResult
    {
        return $this->runCommand(['git', 'pull', '--ff-only', '--', $remote, $branch], 120);
    }

    /**
     * Tenta recarregar o PHP-FPM de forma não-interativa para limpar o OPcache.
     *
     * @return array{status: 'reloaded'|'manual_required'|'not_applicable', service: ?string}
     */
    public function reloadPhpFpm(): array
    {
        if (! $this->hasBinary('systemctl')) {
            return ['status' => 'not_applicable', 'service' => null];
        }

        $candidates = [
            'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'-fpm',
            'php-fpm',
        ];

        $activeService = null;

        foreach ($candidates as $service) {
            if ($this->runCommand(['systemctl', 'is-active', '--quiet', $service], 15)->successful()) {
                $activeService = $service;
                break;
            }
        }

        if ($activeService === null) {
            return ['status' => 'not_applicable', 'service' => null];
        }

        $reload = $this->runCommand(['sudo', '-n', 'systemctl', 'reload', $activeService], 30);

        if ($reload->successful()) {
            return ['status' => 'reloaded', 'service' => $activeService];
        }

        return ['status' => 'manual_required', 'service' => $activeService];
    }

    /**
     * Formata a saída de erro de um processo falho.
     */
    public function formatProcessError(ProcessResult $result): string
    {
        $error = trim($result->errorOutput());

        if ($error !== '') {
            return $error;
        }

        $output = trim($result->output());

        return $output !== '' ? $output : 'Código de saída '.$result->exitCode();
    }
}
