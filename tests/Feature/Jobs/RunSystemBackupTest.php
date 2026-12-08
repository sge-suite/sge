<?php

use App\Jobs\RunSystemBackup;
use App\Models\Affiliation;
use App\Support\BackupManager;
use Spatie\Activitylog\Models\Activity;

it('aborts, records a failure audit, and clears running state when production backup encryption is missing', function () {
    $originalEnv = app()->environment();
    $adminAffiliation = Affiliation::factory()->global()->create();
    config([
        'backup.backup.password' => null,
        'backup.backup.encryption' => 'default',
    ]);
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        expect(fn () => (new RunSystemBackup($adminAffiliation->id))->handle(app(BackupManager::class)))
            ->toThrow(RuntimeException::class, 'A criptografia de backup (BACKUP_ARCHIVE_PASSWORD) é obrigatória em produção.');

        expect(app(BackupManager::class)->isRunning())->toBeFalse();

        $this->assertDatabaseHas((new Activity)->getTable(), [
            'log_name' => BackupManager::LOG_NAME,
            'event' => 'backup_failed',
            'causer_id' => $adminAffiliation->id,
        ]);
    } finally {
        app()->detectEnvironment(static fn () => $originalEnv);
    }
});
