<?php

use App\Models\Dealer;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

test('guests are redirected to login when visiting daily report', function () {
    $this->get(route('daily-report.index'))->assertRedirect(route('login'));
});

test('authenticated user sees h123, h23, and dealers below 4.8 summary on daily report', function () {
    $user = User::factory()->superAdmin()->create();

    $h123Good = Dealer::factory()->create([
        'nama_dealer' => 'Dealer H123 Bagus',
        'type_dealer' => 'H123',
        'star_rate' => 4.9,
        'total_review' => 300,
    ]);
    $h123Low = Dealer::factory()->create([
        'nama_dealer' => 'Dealer H123 Perlu Boost',
        'type_dealer' => 'H123',
        'star_rate' => 4.7,
        'total_review' => 120,
    ]);
    $h23Low = Dealer::factory()->create([
        'nama_dealer' => 'Dealer H23 Perlu Boost',
        'type_dealer' => 'H23',
        'star_rate' => 4.4,
        'total_review' => 80,
    ]);
    $h23Null = Dealer::factory()->create([
        'nama_dealer' => 'Dealer H23 Tanpa Rating',
        'type_dealer' => 'H23',
        'star_rate' => null,
        'total_review' => 0,
    ]);

    Review::factory()->count(2)->create([
        'dealer_id' => $h123Good->id,
        'tanggal_publish_review' => '2026-09-05',
    ]);
    Review::factory()->create([
        'dealer_id' => $h123Low->id,
        'tanggal_publish_review' => '2026-09-06',
    ]);
    Review::factory()->count(3)->create([
        'dealer_id' => $h23Low->id,
        'tanggal_publish_review' => '2026-09-07',
    ]);
    Review::factory()->create([
        'dealer_id' => $h123Good->id,
        'tanggal_publish_review' => '2026-08-15',
    ]);

    $response = $this->actingAs($user)->get(route('daily-report.index', ['month' => '2026-09']));

    $response->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('isGlobal', true)
            ->where('totalFilteredDealers', 4)
            ->where('h123.dealer_count', 2)
            ->where('h123.rating_gmb', 4.8)
            ->where('h123.jumlah_review', 3)
            ->where('h123.below_target_count', 1)
            ->where('h23.dealer_count', 2)
            ->where('h23.rating_gmb', 4.4)
            ->where('h23.jumlah_review', 3)
            ->where('h23.below_target_count', 2)
            ->has('dealersBelowTarget', 3)
            ->where('dealersBelowTarget.0.id', $h23Low->id)
            ->where('dealersBelowTarget.1.id', $h123Low->id)
            ->where('dealersBelowTarget.2.id', $h23Null->id)
        );
});

test('daily report filters reviews by custom date range, all dates, and handles invalid dates', function () {
    $user = User::factory()->superAdmin()->create();

    $h123Dealer = Dealer::factory()->create([
        'nama_dealer' => 'Dealer H123 Date',
        'type_dealer' => 'H123',
        'star_rate' => 4.6,
        'total_review' => 50,
    ]);
    $h23Dealer = Dealer::factory()->create([
        'nama_dealer' => 'Dealer H23 Date',
        'type_dealer' => 'H23',
        'star_rate' => 4.5,
        'total_review' => 40,
    ]);

    Review::factory()->create([
        'dealer_id' => $h123Dealer->id,
        'tanggal_publish_review' => '2026-08-31',
    ]);
    Review::factory()->create([
        'dealer_id' => $h123Dealer->id,
        'tanggal_publish_review' => '2026-09-05',
    ]);
    Review::factory()->count(2)->create([
        'dealer_id' => $h23Dealer->id,
        'tanggal_publish_review' => '2026-09-10',
    ]);
    Review::factory()->create([
        'dealer_id' => $h23Dealer->id,
        'tanggal_publish_review' => '2026-09-25',
    ]);

    $rangeResponse = $this->actingAs($user)->get(route('daily-report.index', [
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-15',
    ]));

    $rangeResponse->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('isDateRangeActive', true)
            ->where('startDate', '2026-09-01')
            ->where('endDate', '2026-09-15')
            ->where('h123.jumlah_review', 1)
            ->where('h23.jumlah_review', 2)
            ->where('dealersBelowTarget.0.id', $h23Dealer->id)
            ->where('dealersBelowTarget.0.jumlah_review', 2)
            ->where('dealersBelowTarget.1.id', $h123Dealer->id)
            ->where('dealersBelowTarget.1.jumlah_review', 1)
        );

    $swappedResponse = $this->actingAs($user)->get(route('daily-report.index', [
        'start_date' => '2026-09-15',
        'end_date' => '2026-09-01',
    ]));

    $swappedResponse->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('isDateRangeActive', true)
            ->where('startDate', '2026-09-01')
            ->where('endDate', '2026-09-15')
            ->where('h123.jumlah_review', 1)
            ->where('h23.jumlah_review', 2)
        );

    $allTimeResponse = $this->actingAs($user)->get(route('daily-report.index', [
        'month' => 'all',
    ]));

    $allTimeResponse->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('activeMonth', 'all')
            ->where('h123.jumlah_review', 2)
            ->where('h23.jumlah_review', 3)
        );

    $invalidResponse = $this->actingAs($user)->get(route('daily-report.index', [
        'start_date' => 'invalid-date',
        'month' => '2026-09',
    ]));

    $invalidResponse->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('isDateRangeActive', false)
            ->where('activeMonth', '2026-09')
            ->where('h123.jumlah_review', 1)
            ->where('h23.jumlah_review', 3)
        );
});

test('daily report supports dealer_id and type_dealer filters', function () {
    $user = User::factory()->superAdmin()->create();

    $dealerH123 = Dealer::factory()->create([
        'nama_dealer' => 'Dealer Alpha H123',
        'type_dealer' => 'H123',
        'star_rate' => 4.7,
    ]);
    $dealerH23 = Dealer::factory()->create([
        'nama_dealer' => 'Dealer Beta H23',
        'type_dealer' => 'H23',
        'star_rate' => 4.3,
    ]);
    $dealerH1 = Dealer::factory()->create([
        'nama_dealer' => 'Dealer Gamma H1',
        'type_dealer' => 'H1',
        'star_rate' => 4.5,
    ]);
    $dealerEmpty = Dealer::factory()->create([
        'nama_dealer' => 'Dealer Delta Empty',
        'type_dealer' => null,
        'star_rate' => 4.2,
    ]);

    Review::factory()->count(4)->create([
        'dealer_id' => $dealerH123->id,
        'tanggal_publish_review' => '2026-09-05',
    ]);
    Review::factory()->count(2)->create([
        'dealer_id' => $dealerH23->id,
        'tanggal_publish_review' => '2026-09-06',
    ]);

    $dealerScopedResponse = $this->actingAs($user)->get(route('daily-report.index', [
        'month' => '2026-09',
        'dealer_id' => $dealerH123->id,
    ]));

    $dealerScopedResponse->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('selectedDealerId', (string) $dealerH123->id)
            ->where('totalFilteredDealers', 1)
            ->where('h123.dealer_count', 1)
            ->where('h123.jumlah_review', 4)
            ->where('h23.dealer_count', 0)
            ->where('h23.jumlah_review', 0)
            ->has('dealersBelowTarget', 1)
            ->where('dealersBelowTarget.0.id', $dealerH123->id)
        );

    $typeH23Response = $this->actingAs($user)->get(route('daily-report.index', [
        'month' => '2026-09',
        'type_dealer' => ['H23'],
    ]));

    $typeH23Response->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('selectedTypeDealers', ['H23'])
            ->where('totalFilteredDealers', 1)
            ->where('h123.dealer_count', 0)
            ->where('h23.dealer_count', 1)
            ->where('h23.jumlah_review', 2)
            ->has('dealersBelowTarget', 1)
            ->where('dealersBelowTarget.0.id', $dealerH23->id)
        );

    $mixedTypeResponse = $this->actingAs($user)->get(route('daily-report.index', [
        'month' => '2026-09',
        'type_dealer' => ['H1', '__empty__'],
    ]));

    $mixedTypeResponse->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('selectedTypeDealers', ['H1', '__empty__'])
            ->where('totalFilteredDealers', 2)
            ->where('hasEmptyTypeDealer', true)
            ->where('h123.dealer_count', 1)
            ->where('h123.rating_gmb', 4.5)
            ->where('h123.below_target_count', 1)
            ->has('dealersBelowTarget', 2)
            ->where('dealersBelowTarget.0.id', $dealerEmpty->id)
            ->where('dealersBelowTarget.1.id', $dealerH1->id)
        );
});

test('dealer user is locked to their own dealer on daily report', function () {
    $dealerA = Dealer::factory()->create([
        'nama_dealer' => 'Dealer A',
        'type_dealer' => 'H123',
        'star_rate' => 4.6,
    ]);
    $dealerB = Dealer::factory()->create([
        'nama_dealer' => 'Dealer B',
        'type_dealer' => 'H23',
        'star_rate' => 4.1,
    ]);

    Review::factory()->count(2)->create([
        'dealer_id' => $dealerA->id,
        'tanggal_publish_review' => '2026-09-05',
    ]);
    Review::factory()->count(5)->create([
        'dealer_id' => $dealerB->id,
        'tanggal_publish_review' => '2026-09-05',
    ]);

    $dealerUser = User::factory()->dealer()->create([
        'dealer_id' => $dealerA->id,
    ]);

    $response = $this->actingAs($dealerUser)->get(route('daily-report.index', [
        'month' => '2026-09',
        'dealer_id' => $dealerB->id,
    ]));

    $response->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('daily-report')
            ->where('isGlobal', false)
            ->where('selectedDealerId', (string) $dealerA->id)
            ->where('totalFilteredDealers', 1)
            ->where('h123.dealer_count', 1)
            ->where('h123.jumlah_review', 2)
            ->where('h23.dealer_count', 0)
            ->has('dealersBelowTarget', 1)
            ->where('dealersBelowTarget.0.id', $dealerA->id)
        );
});

test('daily report distinct type_dealer query does not retain nama_dealer in order by clause', function () {
    $user = User::factory()->superAdmin()->create();
    Dealer::factory()->create(['type_dealer' => 'H123']);
    Dealer::factory()->create(['type_dealer' => 'H23']);

    $distinctQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$distinctQueries): void {
        if (str_contains(strtolower($query->sql), 'distinct') && str_contains(strtolower($query->sql), 'type_dealer')) {
            $distinctQueries[] = strtolower($query->sql);
        }
    });

    $this->actingAs($user)->get(route('daily-report.index'))->assertOk();

    expect($distinctQueries)->not->toBeEmpty();
    foreach ($distinctQueries as $sql) {
        expect($sql)->not->toContain('nama_dealer')
            ->and($sql)->toContain('type_dealer');
    }
});
