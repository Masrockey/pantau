<?php

use App\Models\Dealer;
use App\Models\Review;
use App\Models\ScrapingSchedule;
use App\Models\SocialMediaPosting;
use App\Models\SocialMediaProfile;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

function cleanupSqliteExportFiles(string $path): void
{
    DB::disconnect('sqlite_verify');
    DB::purge('sqlite_verify');

    foreach ([$path, "{$path}-wal", "{$path}-shm"] as $file) {
        if (File::exists($file)) {
            File::delete($file);
        }
    }
}

test('export-sqlite copies tables from source connection to target sqlite file with exact row counts', function (): void {
    $dealerA = Dealer::factory()->create([
        'kode_dealer' => 'EXP001',
        'nama_dealer' => 'Dealer Export A',
        'type_dealer' => 'H123',
        'star_rate' => 4.9,
    ]);
    $dealerB = Dealer::factory()->create([
        'kode_dealer' => 'EXP002',
        'nama_dealer' => 'Dealer Export B',
        'type_dealer' => 'H23',
        'star_rate' => 4.6,
    ]);

    User::factory()->superAdmin()->create(['email' => 'admin-export@pantau.test']);
    User::factory()->dealer()->create([
        'email' => 'dealer-export@pantau.test',
        'dealer_id' => $dealerA->id,
    ]);

    Review::factory()->count(2)->create(['dealer_id' => $dealerA->id, 'star_rate' => 5]);
    Review::factory()->create(['dealer_id' => $dealerB->id, 'star_rate' => 4]);

    ScrapingSchedule::factory()->create(['dealer_id' => $dealerA->id]);

    $profile = SocialMediaProfile::factory()->create(['nama_lengkap' => 'Creator Export']);
    SocialMediaPosting::factory()->count(2)->create(['social_media_profile_id' => $profile->id]);

    $tempDir = storage_path('framework/testing');
    File::ensureDirectoryExists($tempDir);
    $outputPath = $tempDir.DIRECTORY_SEPARATOR.'export_test_'.uniqid().'.sqlite';

    try {
        $this->artisan('pantau:export-sqlite', [
            '--source' => 'sqlite',
            '--output' => $outputPath,
        ])->assertSuccessful();

        expect(File::exists($outputPath))->toBeTrue();

        Config::set('database.connections.sqlite_verify', [
            'driver' => 'sqlite',
            'database' => $outputPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite_verify');

        $verifyDb = DB::connection('sqlite_verify');
        expect($verifyDb->table('dealers')->count())->toBe(2);
        expect($verifyDb->table('users')->count())->toBe(2);
        expect($verifyDb->table('reviews')->count())->toBe(3);
        expect($verifyDb->table('scraping_schedules')->count())->toBe(1);
        expect($verifyDb->table('social_media_profiles')->count())->toBe(1);
        expect($verifyDb->table('social_media_postings')->count())->toBe(2);
        expect($verifyDb->table('dealers')->where('kode_dealer', 'EXP001')->value('type_dealer'))->toBe('H123');
        expect($verifyDb->select('PRAGMA foreign_key_check'))->toBe([]);
    } finally {
        cleanupSqliteExportFiles($outputPath);
    }
});

test('export-sqlite refuses to overwrite existing file without force and overwrites with force', function (): void {
    $dealer = Dealer::factory()->create(['kode_dealer' => 'FRC001', 'nama_dealer' => 'Dealer Force']);

    $tempDir = storage_path('framework/testing');
    File::ensureDirectoryExists($tempDir);
    $outputPath = $tempDir.DIRECTORY_SEPARATOR.'export_force_'.uniqid().'.sqlite';
    touch($outputPath);

    try {
        $this->artisan('pantau:export-sqlite', [
            '--source' => 'sqlite',
            '--output' => $outputPath,
        ])->assertFailed();

        $this->artisan('pantau:export-sqlite', [
            '--source' => 'sqlite',
            '--output' => $outputPath,
            '--force' => true,
        ])->assertSuccessful();

        Config::set('database.connections.sqlite_verify', [
            'driver' => 'sqlite',
            'database' => $outputPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite_verify');

        expect(DB::connection('sqlite_verify')->table('dealers')->where('id', $dealer->id)->value('nama_dealer'))
            ->toBe('Dealer Force');
    } finally {
        cleanupSqliteExportFiles($outputPath);
    }
});

test('import-sqlite copies seeded tables and replaces placeholder users when requested', function (): void {
    $dealerA = Dealer::factory()->create([
        'kode_dealer' => 'IMP001',
        'nama_dealer' => 'Dealer Seed Import',
        'type_dealer' => 'H123',
        'star_rate' => 4.8,
    ]);
    User::factory()->superAdmin()->create([
        'email' => 'superadmin@pantau.com',
        'name' => 'Seeded Super Admin',
    ]);
    User::factory()->dealer()->create([
        'email' => 'dealer-seed@pantau.com',
        'dealer_id' => $dealerA->id,
    ]);
    Review::factory()->count(2)->create(['dealer_id' => $dealerA->id, 'star_rate' => 5]);
    $profile = SocialMediaProfile::factory()->create(['nama_lengkap' => 'Creator Seed']);
    SocialMediaPosting::factory()->count(3)->create(['social_media_profile_id' => $profile->id]);

    $tempDir = storage_path('framework/testing');
    File::ensureDirectoryExists($tempDir);
    $sourcePath = $tempDir.DIRECTORY_SEPARATOR.'seed_source_'.uniqid().'.sqlite';
    $targetPath = $tempDir.DIRECTORY_SEPARATOR.'seed_target_'.uniqid().'.sqlite';

    try {
        $this->artisan('pantau:export-sqlite', [
            '--source' => 'sqlite',
            '--output' => $sourcePath,
        ])->assertSuccessful();

        touch($targetPath);
        Config::set('database.connections.sqlite_import_target', [
            'driver' => 'sqlite',
            'database' => $targetPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite_import_target');

        Artisan::call('migrate', [
            '--database' => 'sqlite_import_target',
            '--force' => true,
        ]);

        // Simulate initial placeholder Super Admin user created before data seeding
        DB::connection('sqlite_import_target')->table('users')->insert([
            'name' => 'Placeholder Admin',
            'username' => 'superadmin',
            'email' => 'superadmin@pantau.com',
            'password' => Hash::make('TempPassword123!'),
            'role' => 'super_admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('pantau:import-sqlite', [
            'source' => $sourcePath,
            '--database' => 'sqlite_import_target',
            '--replace-users' => true,
        ])->assertSuccessful();

        $targetDb = DB::connection('sqlite_import_target');
        expect($targetDb->table('dealers')->count())->toBe(1);
        expect($targetDb->table('users')->count())->toBe(2);
        expect($targetDb->table('users')->where('email', 'superadmin@pantau.com')->value('name'))->toBe('Seeded Super Admin');
        expect($targetDb->table('reviews')->count())->toBe(2);
        expect($targetDb->table('social_media_profiles')->count())->toBe(1);
        expect($targetDb->table('social_media_postings')->count())->toBe(3);
        expect($targetDb->select('PRAGMA foreign_key_check'))->toBe([]);
    } finally {
        DB::disconnect('sqlite_import_target');
        DB::purge('sqlite_import_target');
        cleanupSqliteExportFiles($sourcePath);
        cleanupSqliteExportFiles($targetPath);
    }
});
