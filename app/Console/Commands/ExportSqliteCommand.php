<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

#[Signature('pantau:export-sqlite {--source=mysql : Nama koneksi database sumber} {--output= : Path file SQLite tujuan (default: database/database.sqlite)} {--force : Timpa file SQLite tujuan jika sudah ada}')]
#[Description('Export data aplikasi dari database sumber ke database SQLite yang terisolasi')]
class ExportSqliteCommand extends Command
{
    private const EXPORT_TABLES = [
        'dealers',
        'users',
        'password_reset_tokens',
        'reviews',
        'scraping_schedules',
        'social_media_profiles',
        'social_media_postings',
    ];

    private const CHUNK_SIZE = 300;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $source = trim((string) ($this->option('source') ?? 'mysql'));
        $rawOutput = trim((string) ($this->option('output') ?? ''));
        $force = (bool) $this->option('force');

        $outputPath = $this->resolveOutputPath($rawOutput);

        if (! $this->validateSourceConnection($source)) {
            return self::FAILURE;
        }

        if (! $this->prepareTargetFile($outputPath, $force)) {
            return self::FAILURE;
        }

        $exportConnection = 'sqlite_export';
        $this->configureExportConnection($exportConnection, $outputPath);

        try {
            $migrateExitCode = Artisan::call('migrate', [
                '--database' => $exportConnection,
                '--force' => true,
            ]);

            if ($migrateExitCode !== 0) {
                $this->error('Gagal menjalankan migrasi skema pada file SQLite tujuan.');

                return self::FAILURE;
            }

            $summaryRows = [];

            foreach (self::EXPORT_TABLES as $table) {
                $rowSummary = $this->copyTable($source, $exportConnection, $table);

                if ($rowSummary === null) {
                    return self::FAILURE;
                }

                $summaryRows[] = $rowSummary;
            }

            if (! $this->verifyForeignKeys($exportConnection)) {
                return self::FAILURE;
            }

            $this->info("Berhasil mengekspor database [{$source}] ke SQLite: {$outputPath}");
            $this->table(['Tabel', 'Baris Sumber', 'Baris SQLite'], $summaryRows);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Terjadi kesalahan saat ekspor ke SQLite: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            DB::disconnect($exportConnection);
            DB::purge($exportConnection);
        }
    }

    /**
     * Resolve the SQLite destination path.
     */
    protected function resolveOutputPath(string $rawOutput): string
    {
        if ($rawOutput === '') {
            return database_path('database.sqlite');
        }

        $isAbsolute = str_starts_with($rawOutput, '/')
            || str_starts_with($rawOutput, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $rawOutput) === 1;

        return $isAbsolute ? $rawOutput : base_path($rawOutput);
    }

    /**
     * Validate that the source database connection exists and can connect.
     */
    protected function validateSourceConnection(string $source): bool
    {
        $connectionConfig = config("database.connections.{$source}");

        if (! is_array($connectionConfig)) {
            $this->error("Koneksi sumber [{$source}] tidak ditemukan di config/database.php.");

            return false;
        }

        try {
            DB::connection($source)->getPdo();
        } catch (Throwable $e) {
            $this->error("Gagal terhubung ke koneksi sumber [{$source}]: ".$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Prepare the destination SQLite file path and remove stale WAL/SHM files when overwriting.
     */
    protected function prepareTargetFile(string $outputPath, bool $force): bool
    {
        if (File::exists($outputPath)) {
            if (! $force) {
                $this->error("File SQLite tujuan sudah ada di [{$outputPath}]. Gunakan opsi --force untuk menimpanya.");

                return false;
            }

            foreach ([$outputPath, "{$outputPath}-wal", "{$outputPath}-shm"] as $file) {
                if (File::exists($file)) {
                    File::delete($file);
                }
            }
        }

        File::ensureDirectoryExists(dirname($outputPath));

        if (! touch($outputPath)) {
            $this->error("Gagal membuat file SQLite di [{$outputPath}].");

            return false;
        }

        return true;
    }

    /**
     * Configure a temporary isolated SQLite connection for exporting data.
     */
    protected function configureExportConnection(string $connectionName, string $outputPath): void
    {
        Config::set("database.connections.{$connectionName}", [
            'driver' => 'sqlite',
            'url' => null,
            'database' => $outputPath,
            'prefix' => '',
            'foreign_key_constraints' => false,
            'busy_timeout' => 5000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'transaction_mode' => 'DEFERRED',
        ]);

        DB::purge($connectionName);
    }

    /**
     * Copy a single table from source to target SQLite connection and verify row counts.
     *
     * @return array{0: string, 1: int, 2: int}|null
     */
    protected function copyTable(string $source, string $target, string $table): ?array
    {
        if (! Schema::connection($source)->hasTable($table) || ! Schema::connection($target)->hasTable($table)) {
            return [$table, 0, 0];
        }

        $sourceColumns = Schema::connection($source)->getColumnListing($table);
        $targetColumns = Schema::connection($target)->getColumnListing($table);
        $columns = array_values(array_intersect($sourceColumns, $targetColumns));

        if ($columns === []) {
            $this->error("Tidak ada kolom yang cocok pada tabel [{$table}].");

            return null;
        }

        $sourceCount = DB::connection($source)->table($table)->count();

        if ($sourceCount > 0) {
            DB::connection($target)->transaction(function () use ($source, $target, $table, $columns): void {
                if (in_array('id', $columns, true)) {
                    DB::connection($source)
                        ->table($table)
                        ->select($columns)
                        ->orderBy('id')
                        ->chunkById(self::CHUNK_SIZE, function (Collection $rows) use ($target, $table): void {
                            $batch = $rows
                                ->map(fn (object $row): array => (array) $row)
                                ->all();

                            if ($batch !== []) {
                                DB::connection($target)->table($table)->insert($batch);
                            }
                        }, 'id');
                } else {
                    $allRows = DB::connection($source)
                        ->table($table)
                        ->select($columns)
                        ->get()
                        ->map(fn (object $row): array => (array) $row)
                        ->all();

                    foreach (array_chunk($allRows, self::CHUNK_SIZE) as $batch) {
                        DB::connection($target)->table($table)->insert($batch);
                    }
                }
            });
        }

        $targetCount = DB::connection($target)->table($table)->count();

        if ($sourceCount !== $targetCount) {
            $this->error("Jumlah baris tabel [{$table}] tidak cocok: sumber={$sourceCount}, sqlite={$targetCount}.");

            return null;
        }

        return [$table, $sourceCount, $targetCount];
    }

    /**
     * Enable foreign keys and verify there are no foreign key violations in the exported SQLite DB.
     */
    protected function verifyForeignKeys(string $target): bool
    {
        $connection = DB::connection($target);
        $connection->statement('PRAGMA foreign_keys = ON');
        $violations = $connection->select('PRAGMA foreign_key_check');

        if ($violations !== []) {
            $this->error('Ditemukan pelanggaran foreign key pada hasil ekspor SQLite.');

            return false;
        }

        return true;
    }
}
