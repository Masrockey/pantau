<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

#[Signature('pantau:import-sqlite {source : Path file SQLite sumber} {--database= : Nama koneksi SQLite tujuan (default: koneksi aktif)} {--replace-users : Hapus user placeholder yang ada sebelum menyalin tabel users jika sumber memiliki user}')]
#[Description('Impor data tabel aplikasi dari file SQLite sumber ke database SQLite aktif')]
class ImportSqliteCommand extends Command
{
    private const IMPORT_TABLES = [
        'dealers',
        'users',
        'password_reset_tokens',
        'reviews',
        'scraping_schedules',
        'social_media_profiles',
        'social_media_postings',
    ];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $rawSource = trim((string) $this->argument('source'));
        $sourcePath = $this->resolvePath($rawSource);

        if ($sourcePath === '' || ! File::exists($sourcePath)) {
            $this->error("File SQLite sumber tidak ditemukan di [{$sourcePath}].");

            return self::FAILURE;
        }

        $targetConnectionName = trim((string) ($this->option('database') ?? '')) ?: (string) config('database.default');
        $connection = DB::connection($targetConnectionName);

        if ($connection->getDriverName() !== 'sqlite') {
            $this->error("Koneksi tujuan [{$targetConnectionName}] harus menggunakan driver sqlite.");

            return self::FAILURE;
        }

        $replaceUsers = (bool) $this->option('replace-users');
        $attached = false;

        try {
            $connection->statement('PRAGMA foreign_keys = OFF');
            $connection->statement('ATTACH DATABASE ? AS seed_db', [$sourcePath]);
            $attached = true;

            $summaryRows = [];

            $connection->transaction(function () use ($connection, $replaceUsers, &$summaryRows): void {
                if ($replaceUsers && $this->sqliteTableExists($connection, 'seed_db', 'users')) {
                    $seedUserRow = $connection->selectOne('SELECT COUNT(*) AS cnt FROM seed_db.users');
                    $seedUserCount = (int) ($seedUserRow->cnt ?? 0);

                    if ($seedUserCount > 0 && $this->sqliteTableExists($connection, 'main', 'users')) {
                        $connection->statement('DELETE FROM main.users');
                    }
                }

                foreach (self::IMPORT_TABLES as $table) {
                    if (! $this->sqliteTableExists($connection, 'seed_db', $table) || ! $this->sqliteTableExists($connection, 'main', $table)) {
                        continue;
                    }

                    $sourceCols = $this->getSqliteColumns($connection, 'seed_db', $table);
                    $targetCols = $this->getSqliteColumns($connection, 'main', $table);
                    $columns = array_values(array_intersect($sourceCols, $targetCols));

                    if ($columns === []) {
                        continue;
                    }

                    $colList = implode(', ', array_map(
                        fn (string $col): string => '"'.str_replace('"', '""', $col).'"',
                        $columns
                    ));

                    $connection->statement(
                        "INSERT OR IGNORE INTO main.\"{$table}\" ({$colList}) SELECT {$colList} FROM seed_db.\"{$table}\""
                    );

                    $sourceCountRow = $connection->selectOne("SELECT COUNT(*) AS cnt FROM seed_db.\"{$table}\"");
                    $targetCountRow = $connection->selectOne("SELECT COUNT(*) AS cnt FROM main.\"{$table}\"");

                    $summaryRows[] = [
                        $table,
                        (int) ($sourceCountRow->cnt ?? 0),
                        (int) ($targetCountRow->cnt ?? 0),
                    ];
                }
            });

            $connection->statement('PRAGMA foreign_keys = ON');
            $violations = $connection->select('PRAGMA foreign_key_check');

            if ($violations !== []) {
                $this->error('Ditemukan pelanggaran foreign key setelah impor SQLite.');

                return self::FAILURE;
            }

            $this->info("Berhasil mengimpor data dari [{$sourcePath}] ke koneksi [{$targetConnectionName}].");
            $this->table(['Tabel', 'Baris Sumber', 'Baris Tujuan'], $summaryRows);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Gagal mengimpor SQLite: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if ($attached) {
                try {
                    $connection->statement('DETACH DATABASE seed_db');
                } catch (Throwable) {
                    // Ignore detach error on cleanup
                }
            }

            try {
                $connection->statement('PRAGMA foreign_keys = ON');
            } catch (Throwable) {
                // Ignore pragma cleanup error
            }
        }
    }

    /**
     * Resolve relative or absolute file path.
     */
    protected function resolvePath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;

        return $isAbsolute ? $path : base_path($path);
    }

    /**
     * Check whether a table exists in the given SQLite schema ('main' or 'seed_db').
     */
    protected function sqliteTableExists(Connection $connection, string $schema, string $table): bool
    {
        $row = $connection->selectOne(
            "SELECT name FROM \"{$schema}\".sqlite_master WHERE type = 'table' AND name = ?",
            [$table]
        );

        return $row !== null;
    }

    /**
     * List column names for a SQLite table in the given schema.
     *
     * @return array<int, string>
     */
    protected function getSqliteColumns(Connection $connection, string $schema, string $table): array
    {
        $rows = $connection->select("PRAGMA \"{$schema}\".table_info(\"{$table}\")");

        return array_values(array_map(
            function (object $row): string {
                $data = (array) $row;

                return (string) ($data['name'] ?? '');
            },
            $rows
        ));
    }
}
