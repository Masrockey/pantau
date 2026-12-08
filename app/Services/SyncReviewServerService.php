<?php

namespace App\Services;

use App\Models\Dealer;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\PhpExecutableFinder;

class SyncReviewServerService
{
    public const CACHE_STATUS_KEY = 'sync_reviews_server_status';

    public const CACHE_LOGS_KEY = 'sync_reviews_server_logs';

    public const CACHE_CANCEL_KEY = 'sync_reviews_server_cancel_signal';

    public const CACHE_STAGED_REVIEWS_KEY = 'sync_reviews_server_staged_reviews';

    public const CACHE_TTL_DAYS = 7;

    public function __construct(
        protected GoogleReviewScraperService $scraperService
    ) {}

    /**
     * Get the current sync session status from server cache.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        $default = [
            'status' => 'idle', // 'idle' | 'starting' | 'running' | 'completed' | 'failed' | 'cancelled'
            'syncMessage' => '',
            'syncError' => null,
            'progressPercent' => 0,
            'bulkProgress' => null,
            'syncResult' => null,
            'startedAt' => null,
            'heartbeatAt' => null,
            'target' => null,
        ];

        $status = Cache::get(self::CACHE_STATUS_KEY, $default);

        // Auto-heal stale or orphaned background processes
        if (in_array($status['status'] ?? 'idle', ['starting', 'running'], true)) {
            $isHealthy = $this->scraperService->isHealthy();
            $now = time();
            $lastActivity = (int) ($status['heartbeatAt'] ?? $status['startedAt'] ?? $now);

            // If scraper is offline while job was running/starting
            if (! $isHealthy && ($now - $lastActivity) > 5) {
                $status['status'] = 'failed';
                $status['syncError'] = 'Service Scraper API di port 3000 tidak aktif (Offline).';
                $status['syncMessage'] = 'Sinkronisasi terhenti: Service scraper di port 3000 offline.';
                Cache::put(self::CACHE_STATUS_KEY, $status, now()->addDays(self::CACHE_TTL_DAYS));
                Cache::forget(self::CACHE_CANCEL_KEY);
            }
            // If process hasn't updated heartbeat for more than 45 seconds
            elseif (($now - $lastActivity) > 45) {
                $status['status'] = 'failed';
                $status['syncError'] = 'Proses background terhenti atau timeout (tidak ada respon selama > 45 detik).';
                $status['syncMessage'] = 'Sinkronisasi terhenti karena proses server tidak merespon.';
                Cache::put(self::CACHE_STATUS_KEY, $status, now()->addDays(self::CACHE_TTL_DAYS));
                Cache::forget(self::CACHE_CANCEL_KEY);
            }
        }

        return $status;
    }

    /**
     * Get the log entries from server cache.
     *
     * @return array<int, array{id: string, time: string, type: string, message: string}>
     */
    public function getLogs(): array
    {
        return Cache::get(self::CACHE_LOGS_KEY, []);
    }

    /**
     * Append a log entry to server cache.
     */
    public function addLog(string $message, string $type = 'info'): void
    {
        $entry = [
            'id' => (string) Str::uuid(),
            'time' => Carbon::now()->format('H:i:s'),
            'type' => $type,
            'message' => $message,
        ];

        $logs = $this->getLogs();
        $logs[] = $entry;

        // Keep last 300 logs
        if (count($logs) > 300) {
            $logs = array_slice($logs, -300);
        }

        Cache::put(self::CACHE_LOGS_KEY, $logs, now()->addDays(self::CACHE_TTL_DAYS));
    }

    /**
     * Clear all logs in server cache.
     */
    public function clearLogs(): void
    {
        Cache::forget(self::CACHE_LOGS_KEY);
        $this->addLog('Log aktivitas server dibersihkan.', 'info');
    }

    /**
     * Get the staged reviews waiting for user confirmation before inserting into database.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getStagedReviews(): array
    {
        return Cache::get(self::CACHE_STAGED_REVIEWS_KEY, []);
    }

    /**
     * Save staged reviews list to cache.
     *
     * @param  array<int, array<string, mixed>>  $reviews
     */
    public function saveStagedReviews(array $reviews): void
    {
        Cache::put(self::CACHE_STAGED_REVIEWS_KEY, $reviews, now()->addDays(self::CACHE_TTL_DAYS));
    }

    /**
     * Append newly scraped reviews to the staged reviews cache.
     * Deduplicates within the preview list by dealer_id + reviewer name + review text.
     *
     * @param  array<int, array<string, mixed>>  $newReviews
     */
    public function appendStagedReviews(array $newReviews): void
    {
        $existing = $this->getStagedReviews();
        $map = [];

        foreach ($existing as $rev) {
            $key = ($rev['dealer_id'] ?? '').'|'.mb_strtolower(trim($rev['nama_reviewer'] ?? '')).'|'.trim($rev['review'] ?? '');
            $map[$key] = $rev;
        }

        foreach ($newReviews as $rev) {
            $key = ($rev['dealer_id'] ?? '').'|'.mb_strtolower(trim($rev['nama_reviewer'] ?? '')).'|'.trim($rev['review'] ?? '');
            $map[$key] = $rev;
        }

        $this->saveStagedReviews(array_values($map));
    }

    /**
     * Clear all staged review preview records from cache.
     */
    public function clearStagedReviews(): void
    {
        Cache::forget(self::CACHE_STAGED_REVIEWS_KEY);
        $this->addLog('Daftar pratinjau hasil scraping dibersihkan.', 'info');
    }

    /**
     * Commit staged review items to the MySQL database.
     *
     * @param  array<int, string>|null  $selectedIds
     * @return array{imported: int, updated: int, total: int}
     */
    public function commitStagedReviews(?array $selectedIds = null): array
    {
        $allStaged = $this->getStagedReviews();

        if (empty($allStaged)) {
            return [
                'imported' => 0,
                'updated' => 0,
                'total' => 0,
            ];
        }

        $toCommit = [];
        $remaining = [];

        if ($selectedIds === null || empty($selectedIds)) {
            $toCommit = $allStaged;
            $remaining = [];
        } else {
            $selectedMap = array_flip($selectedIds);
            foreach ($allStaged as $item) {
                if (isset($selectedMap[$item['id']])) {
                    $toCommit[] = $item;
                } else {
                    $remaining[] = $item;
                }
            }
        }

        $result = $this->scraperService->commitStagedReviews($toCommit);
        $this->saveStagedReviews($remaining);

        $msg = "Berhasil memasukkan {$result['imported']} ulasan baru dan memperbarui {$result['updated']} ulasan ke database (Total: {$result['total']} ulasan).";
        $this->addLog($msg, 'success');

        return $result;
    }

    /**
     * Update the server sync session status in cache.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateStatus(array $data): void
    {
        $default = [
            'status' => 'idle',
            'syncMessage' => '',
            'syncError' => null,
            'progressPercent' => 0,
            'bulkProgress' => null,
            'syncResult' => null,
            'startedAt' => null,
            'heartbeatAt' => null,
            'target' => null,
        ];

        $current = Cache::get(self::CACHE_STATUS_KEY, $default);
        $merged = array_merge($current, $data);

        Cache::put(self::CACHE_STATUS_KEY, $merged, now()->addDays(self::CACHE_TTL_DAYS));
    }

    /**
     * Reset the server sync status back to idle.
     */
    public function resetStatus(): void
    {
        Cache::forget(self::CACHE_CANCEL_KEY);
        Cache::put(self::CACHE_STATUS_KEY, [
            'status' => 'idle',
            'syncMessage' => '',
            'syncError' => null,
            'progressPercent' => 0,
            'bulkProgress' => null,
            'syncResult' => null,
            'startedAt' => null,
            'heartbeatAt' => null,
            'target' => null,
        ], now()->addDays(self::CACHE_TTL_DAYS));
        $this->addLog('Status monitoring sinkronisasi direset ke Siap (Idle).', 'info');
    }

    /**
     * Check if a cancel request was signaled from any client.
     */
    public function isCancelRequested(): bool
    {
        return (bool) Cache::get(self::CACHE_CANCEL_KEY, false);
    }

    /**
     * Signal a cancel request from a client.
     */
    public function requestCancel(): void
    {
        Cache::put(self::CACHE_CANCEL_KEY, true, now()->addHours(2));
        $this->addLog('Permintaan pembatalan diterima. Menunggu proses saat ini berhenti...', 'warn');
        $this->updateStatus([
            'syncMessage' => 'Menghentikan sinkronisasi setelah proses saat ini selesai...',
            'heartbeatAt' => time(),
        ]);
    }

    /**
     * Immediately force stop the server sync session and mark as cancelled.
     */
    public function forceStop(): void
    {
        Cache::forget(self::CACHE_CANCEL_KEY);
        $this->addLog('Sinkronisasi dihentikan secara paksa oleh pengguna.', 'warn');
        $this->updateStatus([
            'status' => 'cancelled',
            'syncMessage' => 'Sinkronisasi berhasil dihentikan secara paksa.',
            'progressPercent' => 0,
            'heartbeatAt' => time(),
        ]);
    }

    /**
     * Launch the server-side sync background process.
     */
    public function launchBackgroundProcess(string $target, int $limit, string $sort, bool $useProxy): void
    {
        // Reset cancel signal & initialize state
        Cache::forget(self::CACHE_CANCEL_KEY);

        $initialMessage = $target === 'all'
            ? 'Memulai background job sinkronisasi semua showroom di server...'
            : 'Memulai background job sinkronisasi showroom di server...';

        $this->updateStatus([
            'status' => 'starting',
            'syncMessage' => $initialMessage,
            'syncError' => null,
            'progressPercent' => 5,
            'bulkProgress' => null,
            'syncResult' => null,
            'startedAt' => time(),
            'heartbeatAt' => time(),
            'target' => $target,
        ]);

        $this->addLog($initialMessage, 'info');

        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $cmd = $this->buildBackgroundSyncCommand($target, $limit, $sort, $useProxy, $isWindows);

        if ($isWindows) {
            $process = popen($cmd, 'r');
            if (is_resource($process)) {
                pclose($process);
            }
        } else {
            exec($cmd);
        }
    }

    /**
     * Resolve the PHP CLI binary and optional subcommand prefix args (e.g. FrankenPHP php-cli).
     *
     * @return array{binary: string, prefixArgs: array<int, string>}
     */
    public function resolvePhpCliCommandParts(): array
    {
        $configuredBinary = trim((string) config('services.php_cli.binary', ''));

        if ($configuredBinary !== '') {
            $isAbsolute = str_starts_with($configuredBinary, '/')
                || str_starts_with($configuredBinary, '\\')
                || preg_match('/^[A-Za-z]:[\\\\\/]/', $configuredBinary) === 1;

            $binary = $isAbsolute ? $configuredBinary : base_path($configuredBinary);
            $rawPrefix = trim((string) config('services.php_cli.prefix_args', ''));
            $prefixArgs = $rawPrefix !== ''
                ? (preg_split('/\s+/', $rawPrefix, -1, PREG_SPLIT_NO_EMPTY) ?: [])
                : [];

            return [
                'binary' => $binary,
                'prefixArgs' => $prefixArgs,
            ];
        }

        $phpBinary = null;

        if (defined('PHP_BINARY') && PHP_BINARY !== '' && is_file(PHP_BINARY)) {
            $lowerBinary = strtolower(basename(PHP_BINARY));
            if (
                ! str_contains($lowerBinary, 'apache')
                && ! str_contains($lowerBinary, 'httpd')
                && ! str_contains($lowerBinary, 'fpm')
                && ! str_contains($lowerBinary, 'cgi')
            ) {
                $phpBinary = PHP_BINARY;
            }
        }

        if ($phpBinary === null) {
            $finder = new PhpExecutableFinder;
            $phpBinary = $finder->find(false) ?: 'php';
            if (str_contains(strtolower($phpBinary), 'apache') || str_contains(strtolower($phpBinary), 'httpd')) {
                $phpBinary = 'php';
            }
        }

        return [
            'binary' => $phpBinary,
            'prefixArgs' => [],
        ];
    }

    /**
     * Build the OS-specific background command for executing reviews:sync-server.
     */
    public function buildBackgroundSyncCommand(
        string $target,
        int $limit,
        string $sort,
        bool $useProxy,
        ?bool $isWindows = null
    ): string {
        $isWindows ??= strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';

        $cliParts = $this->resolvePhpCliCommandParts();
        $escapedCommandParts = array_merge(
            [escapeshellarg($cliParts['binary'])],
            array_map(fn (string $arg): string => escapeshellarg($arg), $cliParts['prefixArgs']),
            [escapeshellarg(base_path('artisan'))],
        );

        $commandHead = implode(' ', $escapedCommandParts);
        $proxyFlag = $useProxy ? '--proxy' : '--no-proxy';
        $targetArg = escapeshellarg($target);
        $sortArg = escapeshellarg($sort);

        if ($isWindows) {
            return sprintf(
                'start /B "" %s reviews:sync-server --target=%s --limit=%d --sort=%s %s',
                $commandHead,
                $targetArg,
                $limit,
                $sortArg,
                $proxyFlag
            );
        }

        return sprintf(
            'nohup %s reviews:sync-server --target=%s --limit=%d --sort=%s %s >> %s 2>&1 &',
            $commandHead,
            $targetArg,
            $limit,
            $sortArg,
            $proxyFlag,
            escapeshellarg(storage_path('logs/sync-server.log'))
        );
    }

    /**
     * Execute the full sync process directly on the server.
     * This method is called by the Artisan command running in background on the server.
     */
    public function executeServerSync(string $target, int $limit, string $sort, bool $useProxy): void
    {
        $limit = max(1, min(5000, $limit));

        if (! $this->scraperService->isHealthy()) {
            $errMsg = 'Service Scraper API di port 3000 tidak aktif atau tidak dapat dihubungi.';
            $this->addLog("[Error] {$errMsg}", 'error');
            $this->updateStatus([
                'status' => 'failed',
                'syncError' => $errMsg,
                'syncMessage' => $errMsg,
            ]);

            return;
        }

        $this->updateStatus([
            'status' => 'running',
            'progressPercent' => 10,
            'heartbeatAt' => time(),
        ]);

        try {
            if ($target === 'all') {
                $this->executeBulkSync($limit, $sort, $useProxy);
            } else {
                $this->executeSingleSync((int) $target, $limit, $sort, $useProxy);
            }
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            $this->addLog("[Error] {$errMsg}", 'error');
            $this->updateStatus([
                'status' => 'failed',
                'syncError' => $errMsg,
                'syncMessage' => $errMsg,
            ]);
        }
    }

    /**
     * Execute single dealer sync on server.
     */
    protected function executeSingleSync(int $dealerId, int $limit, string $sort, bool $useProxy): void
    {
        $dealer = Dealer::find($dealerId);

        if (! $dealer) {
            $errMsg = 'Showroom tidak ditemukan.';
            $this->addLog("[Error] {$errMsg}", 'error');
            $this->updateStatus([
                'status' => 'failed',
                'syncError' => $errMsg,
                'syncMessage' => $errMsg,
            ]);

            return;
        }

        if (empty($dealer->link_google_maps)) {
            $errMsg = "Dealer {$dealer->nama_dealer} belum memiliki link Google Maps.";
            $this->addLog("[Error] {$errMsg}", 'error');
            $this->updateStatus([
                'status' => 'failed',
                'syncError' => $errMsg,
                'syncMessage' => $errMsg,
            ]);

            return;
        }

        $startMsg = "Scraper server memulai ekstraksi ulasan Google Maps untuk {$dealer->kode_dealer} - {$dealer->nama_dealer} (Limit: {$limit} ulasan)...";
        $this->addLog($startMsg, 'info');
        $this->updateStatus([
            'syncMessage' => $startMsg,
            'progressPercent' => 20,
            'heartbeatAt' => time(),
        ]);

        try {
            $jobData = $this->scraperService->startScrapingJob(
                dealer: $dealer,
                maxReviews: $limit,
                sortBy: $sort,
                useProxy: $useProxy
            );

            $jobId = $jobData['jobId'];
            $runMsg = "Scraping job #{$jobId} aktif. Browser Playwright sedang mengambil data...";
            $this->addLog($runMsg, 'info');
            $this->updateStatus([
                'syncMessage' => $runMsg,
                'progressPercent' => 35,
                'heartbeatAt' => time(),
            ]);

            $startTime = time();
            $maxWait = 300; // 5 menit
            $completed = false;

            while (! $completed && (time() - $startTime) < $maxWait) {
                if ($this->isCancelRequested()) {
                    $this->addLog("Sinkronisasi untuk {$dealer->nama_dealer} dibatalkan oleh pengguna.", 'warn');
                    $this->updateStatus([
                        'status' => 'cancelled',
                        'syncMessage' => 'Sinkronisasi dibatalkan oleh pengguna.',
                    ]);

                    return;
                }

                if (! $this->scraperService->isHealthy()) {
                    throw new Exception('Koneksi ke service scraper (port 3000) terputus saat proses scraping berlangsung.');
                }

                sleep(2);
                $elapsed = time() - $startTime;
                $pct = min(90, 35 + (int) ($elapsed / 3));
                $this->updateStatus([
                    'progressPercent' => $pct,
                    'heartbeatAt' => time(),
                ]);

                $statusData = $this->scraperService->getJobStatus($jobId);
                $status = $statusData['status'] ?? 'unknown';

                if ($status === 'completed') {
                    $completed = true;
                    $result = $statusData['result'] ?? null;
                    if (! is_array($result)) {
                        throw new Exception('Data hasil scraping tidak valid dari scraper service.');
                    }

                    $stagedData = $this->scraperService->prepareStagedReviewsFromJobResult($dealer, $result);
                    $this->appendStagedReviews($stagedData['reviews']);

                    $doneMsg = "Scraping selesai! {$stagedData['total']} ulasan berhasil diekstrak (+{$stagedData['new_count']} baru, {$stagedData['update_count']} update). Data siap diperiksa pada Tabel Hasil Scraping.";

                    $this->addLog(
                        "[Hasil Scraping] {$dealer->nama_dealer}: {$stagedData['total']} ulasan siap dipratinjau (+{$stagedData['new_count']} baru, {$stagedData['update_count']} terupdate). Rating Google: ★ ".($stagedData['dealer_profile']['star_rate'] ?? '-').' ('.($stagedData['dealer_profile']['total_review'] ?? '-').' ulasan)',
                        'success'
                    );

                    $this->updateStatus([
                        'status' => 'completed',
                        'progressPercent' => 100,
                        'syncMessage' => $doneMsg,
                        'syncResult' => [
                            'imported' => $stagedData['new_count'],
                            'updated' => $stagedData['update_count'],
                            'total_scraped' => $stagedData['total'],
                            'dealer_nama' => $dealer->nama_dealer,
                            'dealer_rating' => $stagedData['dealer_profile']['star_rate'] ?? null,
                            'dealer_total_review' => $stagedData['dealer_profile']['total_review'] ?? null,
                            'waiting_confirmation' => true,
                        ],
                    ]);

                    return;
                }

                if ($status === 'failed') {
                    $errMsg = $statusData['error'] ?? 'Scraper API melaporkan kegagalan job.';
                    throw new Exception($errMsg);
                }
            }

            throw new Exception("Scraping timeout melebihi batas {$maxWait} detik.");
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            $this->addLog("[Error] {$errMsg}", 'error');
            $this->updateStatus([
                'status' => 'failed',
                'syncError' => $errMsg,
                'syncMessage' => $errMsg,
            ]);
        }
    }

    /**
     * Execute bulk sync for all ready dealers on server.
     */
    protected function executeBulkSync(int $limit, string $sort, bool $useProxy): void
    {
        $dealers = Dealer::whereNotNull('link_google_maps')
            ->where('link_google_maps', '!=', '')
            ->orderBy('nama_dealer')
            ->get();

        if ($dealers->isEmpty()) {
            $errMsg = 'Tidak ada showroom dengan link Google Maps yang siap disinkronkan.';
            $this->addLog("[Error] {$errMsg}", 'error');
            $this->updateStatus([
                'status' => 'failed',
                'syncError' => $errMsg,
                'syncMessage' => $errMsg,
            ]);

            return;
        }

        $totalDealers = $dealers->count();
        $this->addLog(
            "Memulai sinkronisasi server untuk {$totalDealers} showroom (Limit: {$limit} ulasan per showroom, Urutan: {$sort})...",
            'info'
        );

        $totalImported = 0;
        $totalUpdated = 0;
        $processedCount = 0;

        foreach ($dealers as $index => $dealer) {
            $this->updateStatus(['heartbeatAt' => time()]);

            if ($this->isCancelRequested()) {
                $this->addLog('Sinkronisasi massal dihentikan oleh pengguna.', 'warn');
                $finalMsg = "Sinkronisasi dihentikan. Berhasil memproses {$processedCount} dari {$totalDealers} showroom.";
                $this->updateStatus([
                    'status' => 'cancelled',
                    'syncMessage' => $finalMsg,
                    'progressPercent' => 100,
                    'syncResult' => [
                        'imported' => $totalImported,
                        'updated' => $totalUpdated,
                        'total_scraped' => $totalImported + $totalUpdated,
                        'dealer_nama' => "Semua Showroom ({$processedCount} selesai)",
                        'waiting_confirmation' => true,
                    ],
                ]);

                return;
            }

            if (! $this->scraperService->isHealthy()) {
                throw new Exception('Proses massal dihentikan karena service scraper offline.');
            }

            $currentStep = $index + 1;
            $currentPct = (int) round(($index / $totalDealers) * 100);

            $bulkData = [
                'current' => $currentStep,
                'total' => $totalDealers,
                'currentDealerName' => "{$dealer->kode_dealer} - {$dealer->nama_dealer}",
                'currentImported' => $totalImported,
                'currentUpdated' => $totalUpdated,
            ];

            $stepMsg = "[{$currentStep}/{$totalDealers}] Sedang mengekstrak: {$dealer->nama_dealer}...";
            $this->addLog($stepMsg, 'info');

            $this->updateStatus([
                'progressPercent' => $currentPct,
                'syncMessage' => $stepMsg,
                'bulkProgress' => $bulkData,
            ]);

            try {
                $jobData = $this->scraperService->startScrapingJob(
                    dealer: $dealer,
                    maxReviews: $limit,
                    sortBy: $sort,
                    useProxy: $useProxy
                );

                $jobId = $jobData['jobId'];
                $completed = false;
                $startTime = time();
                $maxWait = 180;

                while (! $completed && (time() - $startTime) < $maxWait) {
                    if ($this->isCancelRequested()) {
                        break;
                    }

                    if (! $this->scraperService->isHealthy()) {
                        throw new Exception('Koneksi ke service scraper (port 3000) terputus saat proses scraping berlangsung.');
                    }

                    sleep(2);
                    $this->updateStatus(['heartbeatAt' => time()]);
                    $statusData = $this->scraperService->getJobStatus($jobId);
                    $status = $statusData['status'] ?? 'unknown';

                    if ($status === 'completed') {
                        $completed = true;
                        $result = $statusData['result'] ?? null;
                        if (is_array($result)) {
                            $stagedData = $this->scraperService->prepareStagedReviewsFromJobResult($dealer, $result);
                            $this->appendStagedReviews($stagedData['reviews']);

                            $imp = $stagedData['new_count'] ?? 0;
                            $upd = $stagedData['update_count'] ?? 0;
                            $tot = $stagedData['total'] ?? 0;
                            $totalImported += $imp;
                            $totalUpdated += $upd;
                            $processedCount++;

                            $bulkData['currentImported'] = $totalImported;
                            $bulkData['currentUpdated'] = $totalUpdated;
                            $this->updateStatus(['bulkProgress' => $bulkData]);

                            $this->addLog(
                                "[Hasil Scraping] {$dealer->nama_dealer}: {$tot} ulasan siap ditinjau (+{$imp} baru, {$upd} update).",
                                'success'
                            );
                        }
                    } elseif ($status === 'failed') {
                        $completed = true;
                        $this->addLog("[Gagal] {$dealer->nama_dealer}: ".($statusData['error'] ?? 'Scraper gagal'), 'warn');
                    }
                }
            } catch (\Throwable $e) {
                $this->addLog("[Kendala] {$dealer->nama_dealer}: ".$e->getMessage(), 'warn');
                if (! $this->scraperService->isHealthy()) {
                    throw new Exception('Proses massal dihentikan karena service scraper offline.');
                }
            }
        }

        $totalScraped = $totalImported + $totalUpdated;
        $finalMsg = "Selesai seluruhnya! Berhasil mengekstrak ulasan dari {$processedCount} dari {$totalDealers} showroom. Total {$totalScraped} ulasan siap ditinjau (+{$totalImported} baru, {$totalUpdated} update).";
        $this->addLog($finalMsg, 'success');

        $this->updateStatus([
            'status' => 'completed',
            'progressPercent' => 100,
            'syncMessage' => $finalMsg,
            'syncResult' => [
                'imported' => $totalImported,
                'updated' => $totalUpdated,
                'total_scraped' => $totalScraped,
                'dealer_nama' => "Semua Showroom ({$processedCount} selesai)",
                'waiting_confirmation' => true,
            ],
            'bulkProgress' => [
                'current' => $totalDealers,
                'total' => $totalDealers,
                'currentDealerName' => 'Selesai',
                'currentImported' => $totalImported,
                'currentUpdated' => $totalUpdated,
            ],
        ]);
    }
}
