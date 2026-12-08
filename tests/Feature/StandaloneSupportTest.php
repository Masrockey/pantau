<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Providers\NativeAppServiceProvider;
use App\Services\SyncReviewServerService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

test('sync review server service uses configured php cli binary and prefix args when set', function (): void {
    Config::set('services.php_cli.binary', '../bin/frankenphp/frankenphp.exe');
    Config::set('services.php_cli.prefix_args', 'php-cli');

    $service = app(SyncReviewServerService::class);
    $parts = $service->resolvePhpCliCommandParts();

    expect($parts['binary'])->toBe(base_path('../bin/frankenphp/frankenphp.exe'));
    expect($parts['prefixArgs'])->toBe(['php-cli']);

    $winCommand = $service->buildBackgroundSyncCommand('all', 100, 'newest', true, true);
    expect($winCommand)
        ->toContain('start /B ""')
        ->toContain('frankenphp.exe')
        ->toContain('php-cli')
        ->toContain('reviews:sync-server')
        ->toContain('--limit=100')
        ->toContain('--proxy');

    $unixCommand = $service->buildBackgroundSyncCommand('12', 50, 'highest', false, false);
    expect($unixCommand)
        ->toContain('nohup')
        ->toContain('frankenphp.exe')
        ->toContain('php-cli')
        ->toContain('--limit=50')
        ->toContain('--no-proxy');
});

test('sync review server service falls back to system php when php cli binary is not configured', function (): void {
    Config::set('services.php_cli.binary', null);
    Config::set('services.php_cli.prefix_args', '');

    $service = app(SyncReviewServerService::class);
    $parts = $service->resolvePhpCliCommandParts();

    expect($parts['binary'])->toBe(PHP_BINARY);
    expect($parts['prefixArgs'])->toBe([]);
});

test('nativephp configuration and provider are properly set up for standalone desktop', function (): void {
    expect(config('nativephp.app_id'))->toBe('com.pantau.app');
    expect(config('nativephp.provider'))->toBe(NativeAppServiceProvider::class);

    $provider = app(NativeAppServiceProvider::class);
    $ini = $provider->phpIni();

    expect($ini)
        ->toHaveKey('memory_limit', '512M')
        ->toHaveKey('date.timezone');
});

test('nativephp application menu registers take screenshot actions alongside standard menus', function (): void {
    config([
        'nativephp-internal.api_url' => 'http://127.0.0.1:4000/api',
        'nativephp-internal.secret' => 'test-secret',
    ]);

    /** @var array<string, mixed>|null $capturedPayload */
    $capturedPayload = null;

    Http::fake([
        'http://127.0.0.1:4000/api/*' => function (Request $request) use (&$capturedPayload) {
            if (str_ends_with($request->url(), '/menu')) {
                $capturedPayload = $request->data();
            }

            return Http::response([], 200);
        },
    ]);

    app(NativeAppServiceProvider::class)->registerApplicationMenu();

    expect($capturedPayload)->toBeArray()->toHaveKey('items');

    $items = collect($capturedPayload['items']);

    $fileMenu = $items->firstWhere('label', 'File');
    $screenshotMenu = $items->firstWhere('label', 'Take Screenshot');

    expect($items->pluck('role')->filter()->values()->all())
        ->toContain('appMenu', 'editMenu', 'viewMenu', 'windowMenu')
        ->and($fileMenu)->toBeArray()
        ->and($screenshotMenu)->toBeArray();

    $fileSubmenu = collect($fileMenu['submenu'] ?? []);
    expect($fileSubmenu->pluck('id')->filter()->values()->all())
        ->toContain('pantau-screenshot-full-page', 'pantau-screenshot-viewport');

    $screenshotSubmenu = collect($screenshotMenu['submenu'] ?? []);
    $fullPageItem = $screenshotSubmenu->firstWhere('id', 'pantau-screenshot-full-page');
    $viewportItem = $screenshotSubmenu->firstWhere('id', 'pantau-screenshot-viewport');

    expect($fullPageItem)
        ->toBeArray()
        ->toMatchArray([
            'id' => 'pantau-screenshot-full-page',
            'label' => 'Full Page Screenshot',
            'accelerator' => 'CmdOrCtrl+Shift+S',
        ])
        ->and($viewportItem)
        ->toBeArray()
        ->toMatchArray([
            'id' => 'pantau-screenshot-viewport',
            'label' => 'Layar Aktif Screenshot',
            'accelerator' => 'CmdOrCtrl+Shift+V',
        ]);
});

test('init-standalone creates initial super admin once and does not overwrite existing users', function (): void {
    expect(User::query()->count())->toBe(0);

    $this->artisan('pantau:init-standalone', [
        '--email' => 'standalone@pantau.test',
        '--password' => 'SecretPass123!',
        '--name' => 'Standalone Admin',
    ])->assertSuccessful();

    expect(User::query()->count())->toBe(1);
    $admin = User::query()->first();
    expect($admin)->not->toBeNull();
    expect($admin?->email)->toBe('standalone@pantau.test');
    expect($admin?->role)->toBe(UserRole::SuperAdmin);

    // Running again must not create another user or overwrite existing email/name
    $this->artisan('pantau:init-standalone', [
        '--email' => 'other@pantau.test',
        '--password' => 'OtherPass123!',
        '--name' => 'Other Admin',
    ])->assertSuccessful();

    expect(User::query()->count())->toBe(1);
    expect(User::query()->where('email', 'other@pantau.test')->exists())->toBeFalse();
});
