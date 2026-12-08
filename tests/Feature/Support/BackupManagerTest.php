<?php

use App\Support\BackupManager;

it('allows unencrypted backups outside production', function () {
    config([
        'backup.backup.password' => null,
        'backup.backup.encryption' => 'default',
    ]);

    app(BackupManager::class)->assertProductionEncryptionConfigured();

    expect(app(BackupManager::class)->isEncrypted())->toBeFalse();
});

it('rejects unencrypted backups in production', function (?string $password, string $encryption) {
    $originalEnv = app()->environment();
    config([
        'backup.backup.password' => $password,
        'backup.backup.encryption' => $encryption,
    ]);
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        expect(fn () => app(BackupManager::class)->assertProductionEncryptionConfigured())
            ->toThrow(RuntimeException::class, 'A criptografia de backup (BACKUP_ARCHIVE_PASSWORD) é obrigatória em produção.');
    } finally {
        app()->detectEnvironment(static fn () => $originalEnv);
    }
})->with([
    'null password' => [null, 'default'],
    'empty password' => ['', 'default'],
    'encryption disabled' => ['strong-secret', 'none'],
]);

it('accepts encrypted backups in production', function () {
    $originalEnv = app()->environment();
    config([
        'backup.backup.password' => 'strong-backup-passphrase',
        'backup.backup.encryption' => 'default',
    ]);
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        app(BackupManager::class)->assertProductionEncryptionConfigured();

        expect(app(BackupManager::class)->isEncrypted())->toBeTrue();
    } finally {
        app()->detectEnvironment(static fn () => $originalEnv);
    }
});
