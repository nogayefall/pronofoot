<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApiRequestCounter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Compteur de requêtes API-Football par jour (UTC) et par type, alimenté par les événements du client HTTP, affiché
 * dans Statistiques.
 */
class ApiRequestCounterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.football_api.base_url' => 'https://api.example.test']);
        CarbonImmutable::setTestNow('2026-12-01 23:59:30');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_request_types_are_read_from_the_url(): void
    {
        $base = 'https://api.example.test';
        $this->assertSame('fixtures (live)', ApiRequestCounter::type("{$base}/fixtures?live=all", $base));
        $this->assertSame('fixtures (ids)', ApiRequestCounter::type("{$base}/fixtures?ids=1-2-3", $base.'/'));
        $this->assertSame('fixtures/statistics', ApiRequestCounter::type("{$base}/fixtures/statistics?fixture=12", $base));
        $this->assertSame('odds/live bet=25', ApiRequestCounter::type("{$base}/odds/live?bet=25", $base));
        $this->assertNull(ApiRequestCounter::type('https://api.telegram.org/bot/sendMessage', $base), 'Telegram ne compte pas.');
        $this->assertNull(ApiRequestCounter::type('https://api.example.test.evil/fixtures', $base));
        $this->assertNull(ApiRequestCounter::type("{$base}/fixtures", ''));
    }

    public function test_every_api_football_request_is_counted_per_day_and_type_and_shown_in_statistics(): void
    {
        Http::fake([
            'api.example.test/*' => Http::response('{"response":[]}'),
            'api.telegram.org/*' => Http::response('{"ok":true}'),
        ]);

        Http::get('https://api.example.test/fixtures', ['live' => 'all']);
        Http::get('https://api.example.test/odds/live', ['bet' => 23]);
        Http::get('https://api.example.test/odds/live', ['bet' => 23]);
        Http::get('https://api.example.test/odds/live', ['bet' => 36]);
        Http::post('https://api.telegram.org/bot/sendMessage');
        CarbonImmutable::setTestNow('2026-12-02 00:00:10');
        Http::get('https://api.example.test/fixtures', ['live' => 'all']);

        $this->assertSame(
            [['2026-12-01', 'fixtures (live)', 1], ['2026-12-01', 'odds/live bet=23', 2], ['2026-12-01', 'odds/live bet=36', 1], ['2026-12-02', 'fixtures (live)', 1]],
            DB::table('api_request_counts')->orderBy('day')->orderBy('type')->get()->map(fn ($row): array => [substr((string) $row->day, 0, 10), $row->type, (int) $row->requests])->all(),
        );

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->getJson(route('admin.api.statistics'))
            ->assertJsonPath('apiRequests.0.day', '2026-12-02')
            ->assertJsonPath('apiRequests.1.total', 4)
            ->assertJsonPath('apiRequests.1.byType.odds/live bet=23', 2)
            ->assertJsonPath('apiRequests.1.failures', 0);
    }

    public function test_a_connection_failure_is_counted_apart(): void
    {
        Http::fake(['api.example.test/*' => Http::failedConnection()]);

        try {
            Http::get('https://api.example.test/fixtures', ['live' => 'all']);
        } catch (\Throwable) {
        }

        $day = app(ApiRequestCounter::class)->days()[0];
        $this->assertSame([0, 1, ['fixtures (live) (échec de connexion)' => 1]], [$day['total'], $day['failures'], $day['byType']]);
    }
}
