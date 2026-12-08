<?php

namespace App\Providers;

use App\Models\Dealer;
use App\Models\SocialMediaProfile;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Facades\ChildProcess;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\Window;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    /**
     * Executed once the native application has been booted.
     * Use this method to open windows, register global shortcuts, etc.
     */
    public function boot(): void
    {
        $scraperStorageDir = storage_path('app/scraper-storage');
        File::ensureDirectoryExists($scraperStorageDir);

        $cookiesTargetPath = storage_path('app/cookies.json');
        $this->seedCookiesIfMissing($cookiesTargetPath);

        if (Dealer::query()->count() === 0 && SocialMediaProfile::query()->count() === 0) {
            $seedDatabasePath = $this->resolveSeedDatabasePath();
            if ($seedDatabasePath !== null) {
                Artisan::call('pantau:import-sqlite', [
                    'source' => $seedDatabasePath,
                    '--replace-users' => true,
                ]);
            }
        }

        if (User::query()->count() === 0) {
            Artisan::call('pantau:init-standalone');
        }

        $this->startScraperSidecar($scraperStorageDir, $cookiesTargetPath);

        $this->registerApplicationMenu();

        Window::open()
            ->title('Pantau - GBP Reputation Monitor')
            ->width(1280)
            ->height(800)
            ->minWidth(1024)
            ->minHeight(680)
            ->rememberState();
    }

    /**
     * Register the desktop application menu including Take Screenshot actions.
     */
    public function registerApplicationMenu(): void
    {
        Menu::create(
            Menu::app(),
            Menu::make(
                Menu::label('Take Screenshot (Full Page)')->id('pantau-screenshot-full-page'),
                Menu::label('Take Screenshot (Layar Aktif)')->id('pantau-screenshot-viewport'),
                Menu::separator(),
                Menu::close(),
            )->label('File'),
            Menu::edit(),
            Menu::view(),
            Menu::window(),
            Menu::make(
                Menu::label('Full Page Screenshot')->hotkey('CmdOrCtrl+Shift+S')->id('pantau-screenshot-full-page'),
                Menu::label('Layar Aktif Screenshot')->hotkey('CmdOrCtrl+Shift+V')->id('pantau-screenshot-viewport'),
            )->label('Take Screenshot'),
        );
    }

    /**
     * Return an array of php.ini directives to be set.
     *
     * @return array<string, string>
     */
    public function phpIni(): array
    {
        return [
            'memory_limit' => '512M',
            'upload_max_filesize' => '64M',
            'post_max_size' => '64M',
            'max_execution_time' => '300',
            'date.timezone' => (string) config('app.timezone', 'Asia/Makassar'),
        ];
    }

    /**
     * Copy bundled cookies.json into writable app storage on first run if present.
     */
    protected function seedCookiesIfMissing(string $targetPath): void
    {
        if (File::exists($targetPath)) {
            return;
        }

        $extrasDir = $this->resolveExtrasDirectory();
        $candidates = array_values(array_filter([
            $extrasDir !== '' ? $extrasDir.DIRECTORY_SEPARATOR.'cookies.json' : null,
            base_path('extras/cookies.json'),
            base_path('gbpscrap/cookies.json'),
        ]));

        foreach ($candidates as $candidate) {
            if (File::exists($candidate)) {
                File::ensureDirectoryExists(dirname($targetPath));
                File::copy($candidate, $targetPath);
                break;
            }
        }
    }

    /**
     * Resolve and start the bundled gbpscrap Node microservice via Electron's Node runtime.
     */
    protected function startScraperSidecar(string $scraperStorageDir, string $cookiesPath): void
    {
        $scriptPath = $this->resolveScraperEntryPath();
        if ($scriptPath === null) {
            return;
        }

        $scraperUrl = (string) config('services.google_review_scraper.url', 'http://127.0.0.1:3016');
        $port = (int) (parse_url($scraperUrl, PHP_URL_PORT) ?: 3016);

        ChildProcess::node(
            cmd: $scriptPath,
            alias: 'gbpscrap',
            env: [
                'NODE_ENV' => 'production',
                'HOST' => '127.0.0.1',
                'PORT' => (string) $port,
                'PLAYWRIGHT_AUTO_SYSTEM_BROWSER' => 'true',
                'CRAWLEE_STORAGE_DIR' => $scraperStorageDir,
                'GOOGLE_COOKIES_PATH' => $cookiesPath,
            ],
            persistent: true,
        );
    }

    /**
     * Locate the compiled gbpscrap entrypoint in extras (packaged) or project workspace (dev).
     */
    protected function resolveScraperEntryPath(): ?string
    {
        $extrasDir = $this->resolveExtrasDirectory();
        $candidates = array_values(array_filter([
            $extrasDir !== '' ? $extrasDir.DIRECTORY_SEPARATOR.'gbpscrap'.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'index.js' : null,
            base_path('extras/gbpscrap/dist/index.js'),
            base_path('gbpscrap/dist/index.js'),
        ]));

        foreach ($candidates as $candidate) {
            if (File::exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Locate the pre-seeded SQLite database in extras (packaged or workspace).
     */
    protected function resolveSeedDatabasePath(): ?string
    {
        $extrasDir = $this->resolveExtrasDirectory();
        $candidates = array_values(array_filter([
            $extrasDir !== '' ? $extrasDir.DIRECTORY_SEPARATOR.'seed-database.sqlite' : null,
            base_path('extras/seed-database.sqlite'),
        ]));

        foreach ($candidates as $candidate) {
            if (File::exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolve the NativePHP extras directory from runtime disk config or server environment.
     */
    protected function resolveExtrasDirectory(): string
    {
        $diskRoot = trim((string) config('filesystems.disks.extras.root', ''));
        if ($diskRoot !== '') {
            return $diskRoot;
        }

        $serverEnv = $_SERVER['NATIVEPHP_EXTRAS_PATH'] ?? '';

        return is_string($serverEnv) ? trim($serverEnv) : '';
    }
}
