<?php

use App\Jobs\RunSystemBackup;
use App\Models\Affiliation;
use App\Models\User;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;

it('registers RequirePassword as persistent Livewire middleware and requires confirmation for backups page', function () {
    $admin = User::factory()->create();
    $adminAffiliation = Affiliation::factory()->for($admin)->global()->create();

    $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();

    expect($persistent)->toContain(RequirePassword::class);

    $this->actingAs($admin)
        ->withSession(['active_affiliation_id' => $adminAffiliation->id])
        ->get(route('backups.index'))
        ->assertRedirect(route('password.confirm'));
});

it('prevents tampering with the locked deletingFilename property', function () {
    $admin = User::factory()->create();
    $adminAffiliation = Affiliation::factory()->for($admin)->global()->create();

    $this->actingAs($admin);
    session([
        'active_affiliation_id' => $adminAffiliation->id,
        'auth.password_confirmed_at' => time(),
    ]);

    expect(fn () => Livewire::test('pages::backups.index')
        ->set('deletingFilename', 'tampered-backup.zip'))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('refuses to enqueue a backup in production when archive encryption is not configured', function () {
    Queue::fake([RunSystemBackup::class]);

    $originalEnv = app()->environment();
    $admin = User::factory()->create();
    $adminAffiliation = Affiliation::factory()->for($admin)->global()->create();

    config([
        'backup.backup.password' => null,
        'backup.backup.encryption' => 'default',
    ]);
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        $this->actingAs($admin);
        session([
            'active_affiliation_id' => $adminAffiliation->id,
            'auth.password_confirmed_at' => time(),
        ]);

        Livewire::test('pages::backups.index')
            ->call('triggerBackup');

        Queue::assertNotPushed(RunSystemBackup::class);
    } finally {
        app()->detectEnvironment(static fn () => $originalEnv);
    }
});
