<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

#[Signature('pantau:init-standalone {--email=superadmin@pantau.com} {--password=SuperAdmin123@} {--name=Super Admin}')]
#[Description('Inisialisasi database SQLite, migrasi skema, dan akun awal Super Admin untuk mode standalone')]
class InitStandaloneCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (config('database.default') === 'sqlite') {
            $dbPath = (string) config('database.connections.sqlite.database', '');

            if ($dbPath !== '' && $dbPath !== ':memory:' && ! File::exists($dbPath)) {
                File::ensureDirectoryExists(dirname($dbPath));

                if (! touch($dbPath)) {
                    $this->error("Gagal membuat file database SQLite di [{$dbPath}].");

                    return self::FAILURE;
                }

                $this->info("File database SQLite dibuat: {$dbPath}");
            }
        }

        $migrateExitCode = Artisan::call('migrate', [
            '--force' => true,
        ]);

        if ($migrateExitCode !== 0) {
            $this->error('Gagal menjalankan migrasi database.');

            return self::FAILURE;
        }

        if (User::query()->count() === 0) {
            $email = trim((string) ($this->option('email') ?? 'superadmin@pantau.com'));
            $password = (string) ($this->option('password') ?? 'SuperAdmin123@');
            $name = trim((string) ($this->option('name') ?? 'Super Admin'));

            User::query()->create([
                'name' => $name !== '' ? $name : 'Super Admin',
                'username' => 'superadmin',
                'email' => $email !== '' ? $email : 'superadmin@pantau.com',
                'password' => Hash::make($password),
                'role' => UserRole::SuperAdmin,
                'dealer_id' => null,
                'email_verified_at' => now(),
            ]);

            $this->info("Akun awal Super Admin berhasil dibuat ({$email}).");
        } else {
            $this->info('Database sudah memiliki user. Melewati pembuatan akun awal.');
        }

        return self::SUCCESS;
    }
}
