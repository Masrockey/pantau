<?php

namespace App\Services;

use App\Models\Dealer;
use App\Models\Review;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use XMLReader;
use ZipArchive;

class ReviewExcelService
{
    /**
     * Parse and import review records from an uploaded Excel or CSV file.
     *
     * @return array{imported: int, updated: int, skipped: int, total: int, errors: array<int, string>}
     */
    public function import(UploadedFile $file, bool $updateExisting = true, ?int $scopedDealerId = null): array
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(600);

        $rows = $this->readRows($file);

        if (empty($rows)) {
            throw new Exception('File Excel kosong atau format tidak dapat dibaca.');
        }

        $headerRow = array_shift($rows);
        if ($headerRow === null) {
            throw new Exception('File Excel tidak memiliki baris judul (header).');
        }

        $colIndices = $this->detectColumns($headerRow);

        if ($colIndices['nama_reviewer'] === null && $colIndices['review'] === null) {
            throw new Exception(
                'Kolom header tidak sesuai. Pastikan terdapat kolom "Nama Reviewer" atau "Review".'
            );
        }

        // 1. Pre-fetch dealers into memory map for O(1) lookups
        $dealers = $scopedDealerId ? Dealer::where('id', $scopedDealerId)->get() : Dealer::all();
        $dealersByCode = [];
        $dealersByName = [];

        foreach ($dealers as $d) {
            $code = strtoupper(trim((string) $d->kode_dealer));
            $dealersByCode[$code] = $d;

            $cleanCode = ltrim($code, '0');
            if ($cleanCode !== '') {
                $dealersByCode[$cleanCode] = $d;
            }

            $dealersByName[mb_strtolower(trim($d->nama_dealer))] = $d;
        }

        // 2. Pre-fetch existing reviews in ONE single query for O(1) in-memory matching
        $reviewsQuery = Review::query()->select([
            'id',
            'dealer_id',
            'nama_reviewer',
            'tanggal_publish_review',
            'star_rate',
            'review',
            'respon_from_owner',
            'tanggal_respon',
            'respon',
            'google_review_url',
        ]);

        if ($scopedDealerId) {
            $reviewsQuery->where('dealer_id', $scopedDealerId);
        }

        $existingReviews = $reviewsQuery->get();

        $anonymousNames = ['pengguna google', 'google user', 'a google user', 'anonymous', 'google customer', 'pelanggan google'];

        $existingByUrl = [];
        $existingByNameDateNoUrl = [];
        $existingByNameDate = [];
        $existingByAnonDateText = [];

        foreach ($existingReviews as $rev) {
            $dId = (int) $rev->dealer_id;
            $existingUrl = trim((string) ($rev->google_review_url ?? ''));

            if ($existingUrl !== '') {
                $existingByUrl[$dId][$existingUrl] = $rev;
            }

            $cleanName = mb_strtolower(trim((string) ($rev->nama_reviewer ?? '')));
            $pubDate = $rev->tanggal_publish_review->format('Y-m-d');
            $revText = trim((string) ($rev->review ?? ''));
            $isExistingAnon = $cleanName === '' || in_array($cleanName, $anonymousNames, true);

            if (! $isExistingAnon) {
                $existingByNameDate[$dId][$cleanName.'|'.$pubDate] = $rev;
                if ($existingUrl === '') {
                    $existingByNameDateNoUrl[$dId][$cleanName.'|'.$pubDate] = $rev;
                }
            }

            if ($existingUrl === '' && $isExistingAnon && $revText !== '') {
                $existingByAnonDateText[$dId][$pubDate.'|'.md5($revText)] = $rev;
            }
        }

        $toInsert = [];
        $toUpdate = [];
        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $affectedDealerIds = [];
        $now = now()->toDateTimeString();

        foreach ($rows as $rowIndex => $row) {
            $rowNumber = $rowIndex + 2; // +1 for 0-indexed, +1 for header row

            $kodeDealer = $colIndices['kode_dealer'] !== null
                ? trim((string) ($row[$colIndices['kode_dealer']] ?? ''))
                : '';
            $namaDealer = $colIndices['nama_dealer'] !== null
                ? trim((string) ($row[$colIndices['nama_dealer']] ?? ''))
                : '';
            $namaReviewer = $colIndices['nama_reviewer'] !== null
                ? trim((string) ($row[$colIndices['nama_reviewer']] ?? ''))
                : '';
            $rawDate = $colIndices['tanggal_publish_review'] !== null
                ? trim((string) ($row[$colIndices['tanggal_publish_review']] ?? ''))
                : '';
            $rawStar = $colIndices['star_rate'] !== null
                ? trim((string) ($row[$colIndices['star_rate']] ?? ''))
                : '';
            $reviewText = $colIndices['review'] !== null
                ? trim((string) ($row[$colIndices['review']] ?? ''))
                : '';
            $rawResponOwner = $colIndices['respon_from_owner'] !== null
                ? trim((string) ($row[$colIndices['respon_from_owner']] ?? ''))
                : '';
            $rawTanggalRespon = $colIndices['tanggal_respon'] !== null
                ? trim((string) ($row[$colIndices['tanggal_respon']] ?? ''))
                : '';
            $responText = $colIndices['respon'] !== null
                ? trim((string) ($row[$colIndices['respon']] ?? ''))
                : '';
            $googleReviewUrl = $colIndices['google_review_url'] !== null
                ? trim((string) ($row[$colIndices['google_review_url']] ?? ''))
                : '';

            // Skip completely empty rows
            if ($kodeDealer === '' && $namaDealer === '' && $namaReviewer === '' && $rawStar === '' && $reviewText === '') {
                continue;
            }

            // Determine dealer using fast in-memory lookups
            $dealer = null;
            if ($scopedDealerId) {
                $dealer = $dealers->firstWhere('id', $scopedDealerId);
            } elseif ($kodeDealer !== '') {
                $upperKode = strtoupper($kodeDealer);
                $dealer = $dealersByCode[$upperKode]
                    ?? $dealersByCode[ltrim($upperKode, '0')]
                    ?? null;
            } elseif ($namaDealer !== '') {
                $lowerNama = mb_strtolower($namaDealer);
                $dealer = $dealersByName[$lowerNama] ?? null;
                if (! $dealer) {
                    foreach ($dealersByName as $dName => $dObj) {
                        if (str_contains($dName, $lowerNama) || str_contains($lowerNama, $dName)) {
                            $dealer = $dObj;
                            break;
                        }
                    }
                }
            }

            if (! $dealer) {
                $identifier = $kodeDealer !== '' ? "kode \"{$kodeDealer}\"" : ($namaDealer !== '' ? "nama \"{$namaDealer}\"" : 'tanpa identitas');
                $errors[] = "Baris {$rowNumber}: Dealer dengan {$identifier} tidak ditemukan dalam database.";

                continue;
            }

            $dId = (int) $dealer->id;

            // Fallback for reviewer name
            if ($namaReviewer === '') {
                $namaReviewer = 'Pengguna Google';
            }

            // Parse star rating (1 - 5)
            $starRate = 5.0;
            if ($rawStar !== '') {
                $cleanStar = str_replace(',', '.', preg_replace('/[^0-9,.]/', '', $rawStar));
                if (is_numeric($cleanStar)) {
                    $starRate = max(1.0, min(5.0, (float) $cleanStar));
                }
            }

            // Parse publish date
            $publishDate = $this->parseDate($rawDate);
            if (! $publishDate) {
                $publishDate = now()->format('Y-m-d');
            }

            // Parse owner response
            $hasOwnerResponse = $this->parseBoolean($rawResponOwner) || ! empty($responText);
            $tanggalRespon = null;
            if ($hasOwnerResponse) {
                $tanggalRespon = $this->parseDate($rawTanggalRespon) ?: $publishDate;
            }

            $cleanName = mb_strtolower($namaReviewer);
            $isAnonymous = in_array($cleanName, $anonymousNames, true);
            $nameDateKey = $cleanName.'|'.$publishDate;

            // Precise in-memory matching (O(1) hash lookups, zero SQL queries)
            $matched = null;

            if ($googleReviewUrl !== '') {
                if (isset($existingByUrl[$dId][$googleReviewUrl])) {
                    $matched = $existingByUrl[$dId][$googleReviewUrl];
                } elseif (! $isAnonymous && isset($existingByNameDateNoUrl[$dId][$nameDateKey])) {
                    $matched = $existingByNameDateNoUrl[$dId][$nameDateKey];
                }
            } else {
                if (! $isAnonymous && isset($existingByNameDate[$dId][$nameDateKey])) {
                    $matched = $existingByNameDate[$dId][$nameDateKey];
                } elseif ($isAnonymous && $reviewText !== '' && isset($existingByAnonDateText[$dId][$publishDate.'|'.md5($reviewText)])) {
                    $matched = $existingByAnonDateText[$dId][$publishDate.'|'.md5($reviewText)];
                }
            }

            if ($matched !== null) {
                if (! $updateExisting) {
                    $skipped++;
                } elseif ($matched instanceof Review) {
                    $existingPubDate = $matched->tanggal_publish_review->format('Y-m-d');
                    $existingRespDate = $matched->tanggal_respon?->format('Y-m-d') ?? '';

                    $starChanged = abs((float) $matched->star_rate - $starRate) > 0.01;
                    $responChanged = (bool) $matched->respon_from_owner !== $hasOwnerResponse;
                    $textChanged = $reviewText !== '' && $reviewText !== (string) $matched->review;
                    $replyChanged = $hasOwnerResponse && $responText !== '' && $responText !== (string) $matched->respon;
                    $dateChanged = $publishDate !== $existingPubDate;
                    $urlChanged = $googleReviewUrl !== '' && $googleReviewUrl !== (string) $matched->google_review_url;
                    $respDateChanged = $hasOwnerResponse && $tanggalRespon !== $existingRespDate;

                    if ($starChanged || $responChanged || $textChanged || $replyChanged || $dateChanged || $urlChanged || $respDateChanged) {
                        $toUpdate[] = [
                            'id' => $matched->id,
                            'nama_reviewer' => $namaReviewer,
                            'tanggal_publish_review' => $publishDate,
                            'star_rate' => $starRate,
                            'review' => $reviewText !== '' ? $reviewText : $matched->review,
                            'respon_from_owner' => $hasOwnerResponse ? 1 : 0,
                            'tanggal_respon' => $hasOwnerResponse ? $tanggalRespon : null,
                            'respon' => $hasOwnerResponse ? ($responText !== '' ? $responText : $matched->respon) : null,
                            'google_review_url' => $googleReviewUrl !== '' ? $googleReviewUrl : $matched->google_review_url,
                        ];

                        // Update in-memory copy so subsequent lines within the file see the latest state
                        $matched->nama_reviewer = $namaReviewer;
                        $matched->tanggal_publish_review = Carbon::parse($publishDate);
                        $matched->star_rate = $starRate;
                        $matched->review = $reviewText !== '' ? $reviewText : $matched->review;
                        $matched->respon_from_owner = $hasOwnerResponse;
                        $matched->tanggal_respon = $hasOwnerResponse ? Carbon::parse((string) $tanggalRespon) : null;
                        $matched->respon = $hasOwnerResponse ? ($responText !== '' ? $responText : $matched->respon) : null;
                        $matched->google_review_url = $googleReviewUrl !== '' ? $googleReviewUrl : $matched->google_review_url;

                        if ($googleReviewUrl !== '') {
                            $existingByUrl[$dId][$googleReviewUrl] = $matched;
                            unset($existingByNameDateNoUrl[$dId][$nameDateKey]);
                        }
                    }

                    $updated++;
                    $affectedDealerIds[$dId] = true;
                } elseif (isset($matched->insertIndex) && isset($toInsert[(int) $matched->insertIndex])) {
                    $insertIndex = (int) $matched->insertIndex;
                    $queued = $toInsert[$insertIndex];

                    $starChanged = abs((float) $queued['star_rate'] - $starRate) > 0.01;
                    $responChanged = (bool) $queued['respon_from_owner'] !== $hasOwnerResponse;
                    $textChanged = $reviewText !== '' && $reviewText !== (string) ($queued['review'] ?? '');
                    $replyChanged = $hasOwnerResponse && $responText !== '' && $responText !== (string) ($queued['respon'] ?? '');
                    $dateChanged = $publishDate !== (string) $queued['tanggal_publish_review'];
                    $urlChanged = $googleReviewUrl !== '' && $googleReviewUrl !== (string) ($queued['google_review_url'] ?? '');
                    $respDateChanged = $hasOwnerResponse && $tanggalRespon !== (string) ($queued['tanggal_respon'] ?? '');

                    if ($starChanged || $responChanged || $textChanged || $replyChanged || $dateChanged || $urlChanged || $respDateChanged) {
                        $toInsert[$insertIndex]['nama_reviewer'] = $namaReviewer;
                        $toInsert[$insertIndex]['tanggal_publish_review'] = $publishDate;
                        $toInsert[$insertIndex]['star_rate'] = $starRate;
                        $toInsert[$insertIndex]['review'] = $reviewText !== '' ? $reviewText : $queued['review'];
                        $toInsert[$insertIndex]['respon_from_owner'] = $hasOwnerResponse ? 1 : 0;
                        $toInsert[$insertIndex]['tanggal_respon'] = $hasOwnerResponse ? $tanggalRespon : null;
                        $toInsert[$insertIndex]['respon'] = $hasOwnerResponse ? ($responText !== '' ? $responText : $queued['respon']) : null;
                        $toInsert[$insertIndex]['google_review_url'] = $googleReviewUrl !== '' ? $googleReviewUrl : $queued['google_review_url'];

                        $matched->nama_reviewer = $toInsert[$insertIndex]['nama_reviewer'];
                        $matched->tanggal_publish_review = $toInsert[$insertIndex]['tanggal_publish_review'];
                        $matched->star_rate = $toInsert[$insertIndex]['star_rate'];
                        $matched->review = $toInsert[$insertIndex]['review'];
                        $matched->respon_from_owner = $toInsert[$insertIndex]['respon_from_owner'];
                        $matched->tanggal_respon = $toInsert[$insertIndex]['tanggal_respon'];
                        $matched->respon = $toInsert[$insertIndex]['respon'];
                        $matched->google_review_url = $toInsert[$insertIndex]['google_review_url'];

                        if ($googleReviewUrl !== '') {
                            $existingByUrl[$dId][$googleReviewUrl] = $matched;
                            unset($existingByNameDateNoUrl[$dId][$nameDateKey]);
                        }
                    }

                    $updated++;
                    $affectedDealerIds[$dId] = true;
                }
            } else {
                $newRec = [
                    'dealer_id' => $dId,
                    'nama_reviewer' => $namaReviewer,
                    'tanggal_publish_review' => $publishDate,
                    'star_rate' => $starRate,
                    'review' => $reviewText !== '' ? $reviewText : null,
                    'respon_from_owner' => $hasOwnerResponse ? 1 : 0,
                    'tanggal_respon' => $hasOwnerResponse ? $tanggalRespon : null,
                    'respon' => $hasOwnerResponse && $responText !== '' ? $responText : null,
                    'google_review_url' => $googleReviewUrl !== '' ? $googleReviewUrl : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $toInsert[] = $newRec;
                $insertIndex = count($toInsert) - 1;
                $imported++;
                $affectedDealerIds[$dId] = true;

                // Register into in-memory maps to update/deduplicate genuine duplicates within the same file
                $mockObj = (object) $newRec;
                $mockObj->id = null;
                $mockObj->insertIndex = $insertIndex;

                if ($googleReviewUrl !== '') {
                    $existingByUrl[$dId][$googleReviewUrl] = $mockObj;
                } elseif (! $isAnonymous) {
                    $existingByNameDateNoUrl[$dId][$nameDateKey] = $mockObj;
                    $existingByNameDate[$dId][$nameDateKey] = $mockObj;
                } elseif ($reviewText !== '') {
                    $existingByAnonDateText[$dId][$publishDate.'|'.md5($reviewText)] = $mockObj;
                }
            }
        }

        // 3. High-performance bulk database transaction
        DB::transaction(function () use ($toInsert, $toUpdate, $affectedDealerIds, $now): void {
            // Bulk insert in chunks of 500 rows
            foreach (array_chunk($toInsert, 500) as $chunk) {
                Review::insert($chunk);
            }

            // Bulk update using prepared statement inside transaction
            if (! empty($toUpdate)) {
                $pdo = DB::connection()->getPdo();
                $stmt = $pdo->prepare('UPDATE reviews SET nama_reviewer = ?, tanggal_publish_review = ?, star_rate = ?, review = ?, respon_from_owner = ?, tanggal_respon = ?, respon = ?, google_review_url = ?, updated_at = ? WHERE id = ?');

                foreach ($toUpdate as $item) {
                    $stmt->execute([
                        $item['nama_reviewer'],
                        $item['tanggal_publish_review'],
                        $item['star_rate'],
                        $item['review'],
                        $item['respon_from_owner'],
                        $item['tanggal_respon'],
                        $item['respon'],
                        $item['google_review_url'],
                        $now,
                        $item['id'],
                    ]);
                }
            }

            // Recalculate stats for affected dealers
            foreach (array_keys($affectedDealerIds) as $dId) {
                $stats = Review::where('dealer_id', $dId)
                    ->selectRaw('COUNT(*) as total, AVG(star_rate) as avg_star')
                    ->first();

                if ($stats && $stats->total > 0) {
                    Dealer::where('id', $dId)->update([
                        'total_review' => (int) $stats->total,
                        'star_rate' => round((float) $stats->avg_star, 2),
                    ]);
                }
            }
        });

        return [
            'imported' => $imported,
            'updated' => $updated,
            'skipped' => $skipped,
            'total' => $imported + $updated,
            'errors' => $errors,
        ];
    }

    /**
     * Parse date string into Y-m-d format.
     */
    protected function parseDate(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '-') {
            return null;
        }

        // Excel serial date number
        if (is_numeric($raw) && (int) $raw > 10000 && (int) $raw < 70000) {
            $unix = ((int) $raw - 25569) * 86400;

            return gmdate('Y-m-d', $unix);
        }

        $formats = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y', 'm/d/Y'];
        foreach ($formats as $fmt) {
            try {
                $parsed = Carbon::createFromFormat($fmt, $raw);
                if ($parsed && $parsed->year > 1990 && $parsed->year < 2100) {
                    return $parsed->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Try next format
            }
        }

        try {
            $parsed = Carbon::parse($raw);
            if ($parsed && $parsed->year > 1990 && $parsed->year < 2100) {
                return $parsed->format('Y-m-d');
            }
        } catch (\Throwable) {
            // Ignore parse errors
        }

        return null;
    }

    /**
     * Parse boolean string (ya/tidak, sudah/belum, 1/0, true/false).
     */
    protected function parseBoolean(string $value): bool
    {
        $clean = strtolower(trim($value));

        return in_array($clean, ['ya', 'yes', 'true', '1', 'sudah', 'y', 'v'], true);
    }

    /**
     * Read all rows from an Excel or CSV file.
     *
     * @return array<int, array<int, string>>
     */
    public function readRows(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if ($extension === 'csv' || $extension === 'txt') {
            return $this->readCsvRows($file->getPathname());
        }

        try {
            return $this->readXlsxRows($file->getPathname());
        } catch (Exception) {
            return $this->readCsvRows($file->getPathname());
        }
    }

    /**
     * Read rows from an XLSX spreadsheet using XMLReader streaming for minimal memory and maximum speed.
     *
     * @return array<int, array<int, string>>
     */
    protected function readXlsxRows(string $filePath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new Exception('Gagal membuka file Excel (.xlsx).');
        }

        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xlsx_read_'.uniqid('', true);
        if (! @mkdir($tempDir, 0777, true)) {
            $zip->close();
            throw new Exception('Gagal membuat direktori sementara untuk memproses Excel.');
        }

        try {
            // Locate worksheet
            $sheetPath = 'xl/worksheets/sheet1.xml';
            if ($zip->locateName($sheetPath) === false) {
                $found = false;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (str_starts_with($name, 'xl/worksheets/sheet') && str_ends_with($name, '.xml')) {
                        $sheetPath = $name;
                        $found = true;
                        break;
                    }
                }
                if (! $found) {
                    throw new Exception('Tidak ada lembar kerja (worksheet) dalam file Excel.');
                }
            }

            // Extract only the worksheet and sharedStrings (if present)
            $filesToExtract = [$sheetPath];
            $hasSharedStrings = $zip->locateName('xl/sharedStrings.xml') !== false;
            if ($hasSharedStrings) {
                $filesToExtract[] = 'xl/sharedStrings.xml';
            }

            $zip->extractTo($tempDir, $filesToExtract);
            $zip->close();

            // 1. Read shared strings using XMLReader streaming
            $sharedStrings = [];
            $sstFile = $tempDir.DIRECTORY_SEPARATOR.'xl'.DIRECTORY_SEPARATOR.'sharedStrings.xml';
            if ($hasSharedStrings && file_exists($sstFile)) {
                $reader = new XMLReader;
                if ($reader->open($sstFile)) {
                    $currentString = '';
                    $inSi = false;

                    while ($reader->read()) {
                        if ($reader->nodeType === XMLReader::ELEMENT) {
                            if ($reader->localName === 'si') {
                                $currentString = '';
                                $inSi = true;
                            } elseif ($inSi && $reader->localName === 't') {
                                $currentString .= $reader->readString();
                            }
                        } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                            $sharedStrings[] = $currentString;
                            $inSi = false;
                        }
                    }
                    $reader->close();
                }
            }

            // 2. Stream worksheet rows using XMLReader
            $rows = [];
            $sheetFile = $tempDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $sheetPath);
            if (file_exists($sheetFile)) {
                $reader = new XMLReader;
                if ($reader->open($sheetFile)) {
                    $currentRow = [];
                    $currentCellCol = 0;
                    $currentCellType = '';
                    $inCell = false;

                    while ($reader->read()) {
                        if ($reader->nodeType === XMLReader::ELEMENT) {
                            if ($reader->localName === 'row') {
                                $currentRow = [];
                            } elseif ($reader->localName === 'c') {
                                $cellRef = (string) ($reader->getAttribute('r') ?? '');
                                $currentCellCol = $cellRef !== '' ? $this->cellRefToColumnIndex($cellRef) : 0;
                                $currentCellType = (string) ($reader->getAttribute('t') ?? '');
                                $inCell = true;
                            } elseif ($inCell && ($reader->localName === 'v' || $reader->localName === 't')) {
                                $val = $reader->readString();
                                if ($currentCellType === 's') {
                                    $val = $sharedStrings[(int) $val] ?? '';
                                }
                                $currentRow[$currentCellCol] = $val;
                            }
                        } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                            if ($reader->localName === 'c') {
                                $inCell = false;
                            } elseif ($reader->localName === 'row') {
                                if (! empty($currentRow)) {
                                    $maxIndex = max(array_keys($currentRow));
                                    $normalizedRow = [];
                                    for ($i = 0; $i <= $maxIndex; $i++) {
                                        $normalizedRow[$i] = $currentRow[$i] ?? '';
                                    }
                                    $rows[] = $normalizedRow;
                                }
                            }
                        }
                    }
                    $reader->close();
                }
            }

            return $rows;
        } finally {
            $this->deleteDirectory($tempDir);
        }
    }

    /**
     * Delete directory and its contents recursively.
     */
    protected function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir.DIRECTORY_SEPARATOR.$item;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    /**
     * Read rows from a CSV file with automatic delimiter detection.
     *
     * @return array<int, array<int, string>>
     */
    protected function readCsvRows(string $filePath): array
    {
        $handle = fopen($filePath, 'r');
        if (! $handle) {
            return [];
        }

        $firstLine = fgets($handle);
        rewind($handle);

        $delimiter = ',';
        if ($firstLine !== false) {
            $delimiters = [',', ';', "\t", '|'];
            $bestCount = 0;
            foreach ($delimiters as $d) {
                $count = substr_count($firstLine, $d);
                if ($count > $bestCount) {
                    $bestCount = $count;
                    $delimiter = $d;
                }
            }
        }

        $rows = [];
        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            $rows[] = array_map(fn ($val) => trim((string) $val), $data);
        }

        fclose($handle);

        return $rows;
    }

    /**
     * Convert cell reference like "A1", "C2", "AA5" to 0-based column index.
     */
    protected function cellRefToColumnIndex(string $cellRef): int
    {
        if (preg_match('/^([A-Z]+)/i', $cellRef, $matches)) {
            $letters = strtoupper($matches[1]);
            $len = strlen($letters);
            $index = 0;
            for ($i = 0; $i < $len; $i++) {
                $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
            }

            return $index - 1;
        }

        return 0;
    }

    /**
     * Detect column indices based on header names.
     *
     * @param  array<int, string>  $headerRow
     * @return array{
     *     kode_dealer: int|null,
     *     nama_dealer: int|null,
     *     nama_reviewer: int|null,
     *     tanggal_publish_review: int|null,
     *     star_rate: int|null,
     *     review: int|null,
     *     respon_from_owner: int|null,
     *     tanggal_respon: int|null,
     *     respon: int|null,
     *     google_review_url: int|null
     * }
     */
    protected function detectColumns(array $headerRow): array
    {
        $indices = [
            'kode_dealer' => null,
            'nama_dealer' => null,
            'nama_reviewer' => null,
            'tanggal_publish_review' => null,
            'star_rate' => null,
            'review' => null,
            'respon_from_owner' => null,
            'tanggal_respon' => null,
            'respon' => null,
            'google_review_url' => null,
        ];

        foreach ($headerRow as $index => $header) {
            $clean = strtolower(trim(str_replace(['_', '-'], ' ', $header)));

            if ($indices['kode_dealer'] === null && (
                str_contains($clean, 'kode dealer') ||
                $clean === 'kode' ||
                $clean === 'kd dealer' ||
                $clean === 'kodedealer' ||
                $clean === 'dealer code'
            )) {
                $indices['kode_dealer'] = $index;
            } elseif ($indices['nama_dealer'] === null && (
                str_contains($clean, 'nama dealer') ||
                $clean === 'dealer' ||
                $clean === 'namadealer'
            )) {
                $indices['nama_dealer'] = $index;
            } elseif ($indices['nama_reviewer'] === null && (
                str_contains($clean, 'reviewer') ||
                str_contains($clean, 'pelanggan') ||
                str_contains($clean, 'customer') ||
                $clean === 'nama' ||
                $clean === 'author'
            )) {
                $indices['nama_reviewer'] = $index;
            } elseif ($indices['tanggal_publish_review'] === null && (
                str_contains($clean, 'tanggal review') ||
                str_contains($clean, 'tgl review') ||
                str_contains($clean, 'tanggal ulasan') ||
                str_contains($clean, 'tgl ulasan') ||
                str_contains($clean, 'publish') ||
                $clean === 'tanggal' ||
                $clean === 'date'
            )) {
                $indices['tanggal_publish_review'] = $index;
            } elseif ($indices['star_rate'] === null && (
                str_contains($clean, 'star') ||
                str_contains($clean, 'rating') ||
                str_contains($clean, 'bintang') ||
                $clean === 'rate' ||
                $clean === 'skor'
            )) {
                $indices['star_rate'] = $index;
            } elseif ($indices['respon_from_owner'] === null && (
                str_contains($clean, 'respon from owner') ||
                str_contains($clean, 'respon owner') ||
                str_contains($clean, 'status respon') ||
                str_contains($clean, 'sudah direspon') ||
                $clean === 'responded'
            )) {
                $indices['respon_from_owner'] = $index;
            } elseif ($indices['tanggal_respon'] === null && (
                str_contains($clean, 'tanggal respon') ||
                str_contains($clean, 'tgl respon') ||
                str_contains($clean, 'tanggal balas') ||
                str_contains($clean, 'response date')
            )) {
                $indices['tanggal_respon'] = $index;
            } elseif ($indices['respon'] === null && (
                str_contains($clean, 'balasan') ||
                str_contains($clean, 'tanggapan') ||
                str_contains($clean, 'isi respon') ||
                $clean === 'respon' ||
                $clean === 'reply'
            )) {
                $indices['respon'] = $index;
            } elseif ($indices['review'] === null && (
                str_contains($clean, 'ulasan') ||
                str_contains($clean, 'komentar') ||
                str_contains($clean, 'isi review') ||
                $clean === 'review' ||
                $clean === 'feedback' ||
                $clean === 'text'
            )) {
                $indices['review'] = $index;
            } elseif ($indices['google_review_url'] === null && (
                str_contains($clean, 'google review url') ||
                str_contains($clean, 'link review') ||
                str_contains($clean, 'url review') ||
                str_contains($clean, 'link') ||
                $clean === 'url'
            )) {
                $indices['google_review_url'] = $index;
            }
        }

        // Positional fallback if standard column order matches
        if ($indices['kode_dealer'] === null && isset($headerRow[0])) {
            $indices['kode_dealer'] = 0;
        }
        if ($indices['nama_reviewer'] === null && isset($headerRow[1])) {
            $indices['nama_reviewer'] = 1;
        }
        if ($indices['tanggal_publish_review'] === null && isset($headerRow[2])) {
            $indices['tanggal_publish_review'] = 2;
        }
        if ($indices['star_rate'] === null && isset($headerRow[3])) {
            $indices['star_rate'] = 3;
        }
        if ($indices['review'] === null && isset($headerRow[4])) {
            $indices['review'] = 4;
        }
        if ($indices['respon_from_owner'] === null && isset($headerRow[5])) {
            $indices['respon_from_owner'] = 5;
        }
        if ($indices['tanggal_respon'] === null && isset($headerRow[6])) {
            $indices['tanggal_respon'] = 6;
        }
        if ($indices['respon'] === null && isset($headerRow[7])) {
            $indices['respon'] = 7;
        }
        if ($indices['google_review_url'] === null && isset($headerRow[8])) {
            $indices['google_review_url'] = 8;
        }

        return $indices;
    }

    /**
     * Generate a valid, clean XLSX template string for download.
     */
    public function generateTemplateXlsx(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_rev_tmpl');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
<sheets><sheet name="Review" sheetId="1" r:id="rId1"/></sheets>
</workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>
</Relationships>');

        $strings = [
            // Row 1 - Headers
            'Kode Dealer',
            'Nama Reviewer',
            'Tanggal Review',
            'Star Rate',
            'Review',
            'Respon From Owner',
            'Tanggal Respon',
            'Respon',
            'Google Review URL',

            // Row 2 - Sample 1
            'DLR001',
            'Budi Santoso',
            '2024-05-15',
            '5',
            'Pelayanan sangat memuaskan, tempat bersih, mekanik ramah dan profesional.',
            'Ya',
            '2024-05-16',
            'Terima kasih atas ulasannya Bapak Budi, kami senang bisa melayani Anda!',
            'https://maps.app.goo.gl/sample1',

            // Row 3 - Sample 2
            'DLR001',
            'Siti Rahma',
            '2024-05-18',
            '4',
            'Servis motor cepat selesai, ruang tunggu ber-AC dan nyaman.',
            'Ya',
            '2024-05-18',
            'Terima kasih atas masukannya Ibu Siti, sukses selalu untuk Anda!',
            'https://maps.app.goo.gl/sample2',

            // Row 4 - Sample 3
            'DLR002',
            'Ahmad Pratama',
            '2024-05-20',
            '5',
            'Pilihan sparepart lengkap dan proses transaksi cepat.',
            'Tidak',
            '',
            '',
            '',
        ];

        $sstXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($strings).'" uniqueCount="'.count($strings).'">';
        foreach ($strings as $str) {
            $sstXml .= '<si><t>'.htmlspecialchars($str, ENT_XML1, 'UTF-8').'</t></si>';
        }
        $sstXml .= '</sst>';
        $zip->addFromString('xl/sharedStrings.xml', $sstXml);

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>'
            .'<row r="1">'
            .'<c r="A1" t="s"><v>0</v></c>'
            .'<c r="B1" t="s"><v>1</v></c>'
            .'<c r="C1" t="s"><v>2</v></c>'
            .'<c r="D1" t="s"><v>3</v></c>'
            .'<c r="E1" t="s"><v>4</v></c>'
            .'<c r="F1" t="s"><v>5</v></c>'
            .'<c r="G1" t="s"><v>6</v></c>'
            .'<c r="H1" t="s"><v>7</v></c>'
            .'<c r="I1" t="s"><v>8</v></c>'
            .'</row>'
            .'<row r="2">'
            .'<c r="A2" t="s"><v>9</v></c>'
            .'<c r="B2" t="s"><v>10</v></c>'
            .'<c r="C2" t="s"><v>11</v></c>'
            .'<c r="D2" t="s"><v>12</v></c>'
            .'<c r="E2" t="s"><v>13</v></c>'
            .'<c r="F2" t="s"><v>14</v></c>'
            .'<c r="G2" t="s"><v>15</v></c>'
            .'<c r="H2" t="s"><v>16</v></c>'
            .'<c r="I2" t="s"><v>17</v></c>'
            .'</row>'
            .'<row r="3">'
            .'<c r="A3" t="s"><v>18</v></c>'
            .'<c r="B3" t="s"><v>19</v></c>'
            .'<c r="C3" t="s"><v>20</v></c>'
            .'<c r="D3" t="s"><v>21</v></c>'
            .'<c r="E3" t="s"><v>22</v></c>'
            .'<c r="F3" t="s"><v>23</v></c>'
            .'<c r="G3" t="s"><v>24</v></c>'
            .'<c r="H3" t="s"><v>25</v></c>'
            .'<c r="I3" t="s"><v>26</v></c>'
            .'</row>'
            .'<row r="4">'
            .'<c r="A4" t="s"><v>27</v></c>'
            .'<c r="B4" t="s"><v>28</v></c>'
            .'<c r="C4" t="s"><v>29</v></c>'
            .'<c r="D4" t="s"><v>30</v></c>'
            .'<c r="E4" t="s"><v>31</v></c>'
            .'<c r="F4" t="s"><v>32</v></c>'
            .'<c r="G4" t="s"><v>33</v></c>'
            .'<c r="H4" t="s"><v>34</v></c>'
            .'<c r="I4" t="s"><v>35</v></c>'
            .'</row>'
            .'</sheetData>'
            .'</worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);

        $zip->close();
        $content = (string) file_get_contents($tmp);
        unlink($tmp);

        return $content;
    }

    /**
     * Export collection or array of reviews to a clean, well-formatted XLSX string.
     *
     * @param  iterable<Review>  $reviews
     */
    public function export(iterable $reviews): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_rev_exp');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
<sheets><sheet name="Data Review" sheetId="1" r:id="rId1"/></sheets>
</workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>');

        $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
<fonts count="2">
<font><name val="Calibri"/><sz val="11"/></font>
<font><b/><color rgb="FFFFFFFF"/><name val="Calibri"/><sz val="11"/></font>
</fonts>
<fills count="3">
<fill><patternFill patternType="none"/></fill>
<fill><patternFill patternType="gray125"/></fill>
<fill><patternFill patternType="solid"><fgColor rgb="FFDC2626"/></patternFill></fill>
</fills>
<borders count="2">
<border><left/><right/><top/><bottom/></border>
<border>
<left style="thin"><color rgb="FFD1D5DB"/></left>
<right style="thin"><color rgb="FFD1D5DB"/></right>
<top style="thin"><color rgb="FFD1D5DB"/></top>
<bottom style="thin"><color rgb="FFD1D5DB"/></bottom>
</border>
</borders>
<cellStyleXfs count="1"><xf/></cellStyleXfs>
<cellXfs count="4">
<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">
<alignment horizontal="center" vertical="center" wrapText="1"/>
</xf>
<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1">
<alignment horizontal="center" vertical="center"/>
</xf>
<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1">
<alignment vertical="center"/>
</xf>
</cellXfs>
</styleSheet>';
        $zip->addFromString('xl/styles.xml', $stylesXml);

        $headers = [
            'A' => ['title' => 'NO', 'width' => 8],
            'B' => ['title' => 'KODE DEALER', 'width' => 15],
            'C' => ['title' => 'NAMA DEALER', 'width' => 32],
            'D' => ['title' => 'NAMA REVIEWER', 'width' => 25],
            'E' => ['title' => 'TANGGAL REVIEW', 'width' => 16],
            'F' => ['title' => 'STAR RATE', 'width' => 12],
            'G' => ['title' => 'REVIEW', 'width' => 45],
            'H' => ['title' => 'RESPON OWNER', 'width' => 16],
            'I' => ['title' => 'TANGGAL RESPON', 'width' => 16],
            'J' => ['title' => 'RESPON', 'width' => 45],
            'K' => ['title' => 'GOOGLE REVIEW URL', 'width' => 35],
        ];

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<cols>';
        $colIdx = 1;
        foreach ($headers as $colDef) {
            $sheetXml .= '<col min="'.$colIdx.'" max="'.$colIdx.'" width="'.$colDef['width'].'" customWidth="1"/>';
            $colIdx++;
        }
        $sheetXml .= '</cols>'
            .'<sheetData>'
            .'<row r="1" ht="28" customHeight="1">';

        foreach ($headers as $colKey => $colDef) {
            $sheetXml .= '<c r="'.$colKey.'1" t="inlineStr" s="1"><is><t>'.$this->escapeXmlString($colDef['title']).'</t></is></c>';
        }
        $sheetXml .= '</row>';

        $rowNum = 2;
        $counter = 1;
        foreach ($reviews as $rev) {
            $kodeDealer = $rev->dealer?->kode_dealer ?? '';
            $namaDealer = $rev->dealer?->nama_dealer ?? '';
            $namaReviewer = $rev->nama_reviewer ?? '';
            $tglReview = $rev->tanggal_publish_review ? Carbon::parse($rev->tanggal_publish_review)->format('Y-m-d') : '';
            $starRate = $rev->star_rate !== null ? number_format((float) $rev->star_rate, 1) : '';
            $reviewText = $rev->review ?? '';
            $responStatus = $rev->respon_from_owner ? 'Sudah Direspon' : 'Belum Direspon';
            $tglRespon = $rev->tanggal_respon ? Carbon::parse($rev->tanggal_respon)->format('Y-m-d') : '';
            $responText = $rev->respon ?? '';
            $url = $rev->google_review_url ?? '';

            $sheetXml .= '<row r="'.$rowNum.'">'
                .'<c r="A'.$rowNum.'" t="inlineStr" s="2"><is><t>'.$counter.'</t></is></c>'
                .'<c r="B'.$rowNum.'" t="inlineStr" s="2"><is><t>'.$this->escapeXmlString($kodeDealer).'</t></is></c>'
                .'<c r="C'.$rowNum.'" t="inlineStr" s="3"><is><t>'.$this->escapeXmlString($namaDealer).'</t></is></c>'
                .'<c r="D'.$rowNum.'" t="inlineStr" s="3"><is><t>'.$this->escapeXmlString($namaReviewer).'</t></is></c>'
                .'<c r="E'.$rowNum.'" t="inlineStr" s="2"><is><t>'.$this->escapeXmlString($tglReview).'</t></is></c>'
                .'<c r="F'.$rowNum.'" t="inlineStr" s="2"><is><t>'.$this->escapeXmlString($starRate).'</t></is></c>'
                .'<c r="G'.$rowNum.'" t="inlineStr" s="3"><is><t>'.$this->escapeXmlString($reviewText).'</t></is></c>'
                .'<c r="H'.$rowNum.'" t="inlineStr" s="2"><is><t>'.$this->escapeXmlString($responStatus).'</t></is></c>'
                .'<c r="I'.$rowNum.'" t="inlineStr" s="2"><is><t>'.$this->escapeXmlString($tglRespon).'</t></is></c>'
                .'<c r="J'.$rowNum.'" t="inlineStr" s="3"><is><t>'.$this->escapeXmlString($responText).'</t></is></c>'
                .'<c r="K'.$rowNum.'" t="inlineStr" s="3"><is><t>'.$this->escapeXmlString($url).'</t></is></c>'
                .'</row>';

            $rowNum++;
            $counter++;
        }

        $sheetXml .= '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);

        $zip->close();
        $content = (string) file_get_contents($tmp);
        unlink($tmp);

        return $content;
    }

    private function escapeXmlString(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }
}
