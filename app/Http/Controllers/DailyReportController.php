<?php

namespace App\Http\Controllers;

use App\Models\Dealer;
use App\Models\Review;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class DailyReportController extends Controller
{
    private const float TARGET_RATING = 4.8;

    /**
     * Display the Daily Report page.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $isGlobal = $user?->hasGlobalAccess() ?? false;
        $userDealerId = $user?->dealer_id;

        $selectedDealerIdParam = $request->string('dealer_id')->trim()->value();
        $dealerScopeId = ! $isGlobal
            ? $userDealerId
            : ($selectedDealerIdParam !== '' && is_numeric($selectedDealerIdParam) ? (int) $selectedDealerIdParam : null);

        $selectedMonth = $request->string('month')->trim()->value();
        $startDateParam = $request->string('start_date')->trim()->value();
        $endDateParam = $request->string('end_date')->trim()->value();

        $availableMonths = Review::query()
            ->selectRaw('substr(tanggal_publish_review, 1, 7) as ym')
            ->whereNotNull('tanggal_publish_review')
            ->groupBy('ym')
            ->orderByDesc('ym')
            ->pluck('ym')
            ->filter()
            ->values()
            ->all();

        $currentMonth = date('Y-m');

        if (! in_array($currentMonth, $availableMonths, true)) {
            array_unshift($availableMonths, $currentMonth);
        }

        $isAllTime = ($selectedMonth === 'all' || $startDateParam === 'all');
        $startDate = null;
        $endDate = null;
        $activeRangeLabel = 'Semua Tanggal';
        $isDateRangeActive = false;
        $activeMonth = $currentMonth;

        if ($isAllTime) {
            $activeMonth = 'all';
            $activeRangeLabel = 'Semua Tanggal';
        } elseif ($startDateParam !== '' || $endDateParam !== '') {
            try {
                $rawStart = $startDateParam !== '' ? $startDateParam : $endDateParam;
                $rawEnd = $endDateParam !== '' ? $endDateParam : $startDateParam;
                $startDate = Carbon::parse($rawStart)->toDateString();
                $endDate = Carbon::parse($rawEnd)->toDateString();

                if ($startDate > $endDate) {
                    [$startDate, $endDate] = [$endDate, $startDate];
                }

                $startCarbon = Carbon::parse($startDate);
                $endCarbon = Carbon::parse($endDate);
                $activeRangeLabel = $startDate === $endDate
                    ? $startCarbon->translatedFormat('d M Y')
                    : $startCarbon->translatedFormat('d M Y').' - '.$endCarbon->translatedFormat('d M Y');
                $activeMonth = substr($startDate, 0, 7);
                $isDateRangeActive = true;
            } catch (\Throwable) {
                $startDate = null;
                $endDate = null;
                $isDateRangeActive = false;
            }
        }

        if (! $isAllTime && ! $isDateRangeActive) {
            $activeMonth = ($selectedMonth !== '' && in_array($selectedMonth, $availableMonths, true))
                ? $selectedMonth
                : (in_array($currentMonth, $availableMonths, true) ? $currentMonth : ($availableMonths[0] ?? $currentMonth));

            $monthCarbon = Carbon::parse($activeMonth.'-01');
            $startDate = $monthCarbon->copy()->startOfMonth()->toDateString();
            $endDate = $monthCarbon->copy()->endOfMonth()->toDateString();
            $activeRangeLabel = $monthCarbon->translatedFormat('F Y');
        }

        $baseDealersQuery = Dealer::query()->orderBy('nama_dealer');

        if (! $isGlobal) {
            if ($userDealerId !== null) {
                $baseDealersQuery->where('id', $userDealerId);
            } else {
                $baseDealersQuery->whereRaw('1 = 0');
            }
        }

        $availableTypeDealers = $this->resolveAvailableTypeDealers($baseDealersQuery);
        $hasEmptyTypeDealer = (clone $baseDealersQuery)
            ->where(function ($query): void {
                $query->whereNull('type_dealer')
                    ->orWhere('type_dealer', '');
            })
            ->exists();

        $dealersList = (clone $baseDealersQuery)
            ->get(['id', 'kode_dealer', 'nama_dealer', 'type_dealer'])
            ->map(fn (Dealer $dealer): array => [
                'id' => $dealer->id,
                'kode_dealer' => $dealer->kode_dealer,
                'nama_dealer' => $dealer->nama_dealer,
                'type_dealer' => $dealer->type_dealer,
            ])
            ->values()
            ->all();

        $selectedTypeDealers = $this->parseTypeDealerFilters(
            $request->input('type_dealer'),
            $availableTypeDealers,
        );

        $filteredDealersQuery = clone $baseDealersQuery;

        if ($dealerScopeId !== null) {
            $filteredDealersQuery->where('id', $dealerScopeId);
        }

        $this->applyTypeDealerFilters($filteredDealersQuery, $selectedTypeDealers);

        /** @var EloquentCollection<int, Dealer> $dealers */
        $dealers = $filteredDealersQuery
            ->withCount('reviews')
            ->get(['id', 'kode_dealer', 'nama_dealer', 'type_dealer', 'star_rate', 'total_review']);

        $filteredDealerIds = $dealers->pluck('id')->all();

        /** @var Collection<int, int> $reviewStatsByDealer */
        $reviewStatsByDealer = collect();

        if ($filteredDealerIds !== []) {
            $reviewsQuery = Review::query()->whereIn('dealer_id', $filteredDealerIds);

            if (! $isAllTime && $startDate !== null && $endDate !== null) {
                $reviewsQuery->whereBetween('tanggal_publish_review', [$startDate, $endDate.' 23:59:59']);
            }

            $reviewStatsByDealer = $reviewsQuery
                ->selectRaw('dealer_id, COUNT(*) as review_count')
                ->groupBy('dealer_id')
                ->pluck('review_count', 'dealer_id')
                ->map(fn (mixed $count): int => (int) $count);
        }

        $h123Dealers = $dealers->filter(
            fn (Dealer $dealer): bool => in_array(strtoupper(trim((string) $dealer->type_dealer)), ['H123', 'H1'], true),
        );
        $h23Dealers = $dealers->filter(
            fn (Dealer $dealer): bool => in_array(strtoupper(trim((string) $dealer->type_dealer)), ['H23', 'H2'], true),
        );

        $h123Summary = $this->summarizeGroup($h123Dealers, $reviewStatsByDealer);
        $h23Summary = $this->summarizeGroup($h23Dealers, $reviewStatsByDealer);

        $dealersBelowTarget = $dealers
            ->filter(fn (Dealer $dealer): bool => $dealer->star_rate === null || (float) $dealer->star_rate < self::TARGET_RATING)
            ->map(function (Dealer $dealer) use ($reviewStatsByDealer): array {
                $starRate = $dealer->star_rate !== null ? (float) $dealer->star_rate : null;
                $gapToTarget = $starRate !== null ? round(max(0.0, self::TARGET_RATING - $starRate), 2) : null;

                return [
                    'id' => $dealer->id,
                    'kode_dealer' => $dealer->kode_dealer,
                    'nama_dealer' => $dealer->nama_dealer,
                    'type_dealer' => $dealer->type_dealer,
                    'star_rate' => $starRate,
                    'gap_to_target' => $gapToTarget,
                    'jumlah_review' => (int) ($reviewStatsByDealer->get($dealer->id, 0)),
                    'total_review_all' => (int) ($dealer->total_review ?? $dealer->reviews_count ?? 0),
                ];
            })
            ->sort(function (array $a, array $b): int {
                if ($a['star_rate'] === null && $b['star_rate'] !== null) {
                    return 1;
                }
                if ($a['star_rate'] !== null && $b['star_rate'] === null) {
                    return -1;
                }
                if ($a['star_rate'] !== $b['star_rate']) {
                    return $a['star_rate'] <=> $b['star_rate'];
                }

                return strcasecmp($a['nama_dealer'], $b['nama_dealer']);
            })
            ->values()
            ->all();

        return Inertia::render('daily-report', [
            'h123' => $h123Summary,
            'h23' => $h23Summary,
            'dealersBelowTarget' => $dealersBelowTarget,
            'totalFilteredDealers' => $dealers->count(),
            'targetRating' => self::TARGET_RATING,
            'dealersList' => $dealersList,
            'availableMonths' => $availableMonths,
            'activeMonth' => $activeMonth,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'activeRangeLabel' => $activeRangeLabel,
            'isDateRangeActive' => $isDateRangeActive,
            'selectedDealerId' => $dealerScopeId !== null ? (string) $dealerScopeId : '',
            'availableTypeDealers' => $availableTypeDealers,
            'selectedTypeDealers' => $selectedTypeDealers,
            'hasEmptyTypeDealer' => $hasEmptyTypeDealer,
            'isGlobal' => $isGlobal,
            'userRole' => $user?->role->value ?? '',
        ]);
    }

    /**
     * Build rating & review summary metrics for a dealer group.
     *
     * @param  EloquentCollection<int, Dealer>  $groupDealers
     * @param  Collection<int, int>  $reviewStatsByDealer
     * @return array{
     *     dealer_count: int,
     *     rating_gmb: float|null,
     *     jumlah_review: int,
     *     total_review_all: int,
     *     below_target_count: int,
     * }
     */
    private function summarizeGroup(EloquentCollection $groupDealers, Collection $reviewStatsByDealer): array
    {
        $validScores = $groupDealers
            ->pluck('star_rate')
            ->filter(fn (mixed $score): bool => $score !== null);

        $ratingGmb = $validScores->count() > 0
            ? round((float) $validScores->avg(), 2)
            : null;

        $jumlahReview = (int) $groupDealers->sum(
            fn (Dealer $dealer): int => (int) ($reviewStatsByDealer->get($dealer->id, 0)),
        );

        $totalReviewAll = (int) $groupDealers->sum(
            fn (Dealer $dealer): int => (int) ($dealer->total_review ?? $dealer->reviews_count ?? 0),
        );

        $belowTargetCount = $groupDealers
            ->filter(fn (Dealer $dealer): bool => $dealer->star_rate === null || (float) $dealer->star_rate < self::TARGET_RATING)
            ->count();

        return [
            'dealer_count' => $groupDealers->count(),
            'rating_gmb' => $ratingGmb,
            'jumlah_review' => $jumlahReview,
            'total_review_all' => $totalReviewAll,
            'below_target_count' => $belowTargetCount,
        ];
    }
}
