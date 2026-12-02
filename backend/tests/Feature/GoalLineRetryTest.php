<?php

namespace Tests\Feature;

use App\Models\OpportunityLog;
use App\Models\RuleProfile;
use App\Models\TrackedMatch;
use App\Rules\RuleConfiguration;
use App\Services\ScanService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Requêtes Over/Under répétées (2 décembre 2026) : un scan Plancher ou Plancher+ dû qui ne pouvait pas se faire
 * redemandait les lignes Over/Under à chaque relecture des cotes (toutes les 30 secondes). Désormais : réessai toutes
 * les 2 minutes, 3 essais au plus, puis « tenté sans résultat » au Journal ; aucune requête Over/Under sans cotes de
 * score exact pour le match.
 */
class GoalLineRetryTest extends TestCase
{
    use RefreshDatabase;

    private const SCORES = ['0-0' => '6.00', '1-0' => '5.00', '0-1' => '6.50', '1-1' => '7.00', '2-0' => '8.00', '2-1' => '11.00'];

    /** @var array{0: string, 1: string, 2: int, 3: int, 4: int} Statut court, long, minute, score domicile, extérieur. */
    private array $live = ['HT', 'Halftime', 45, 0, 0];

    /** @var array<string, string> */
    private array $exactScores = [];

    private bool $stopped = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.pronofoot.football_driver' => 'real',
            'services.pronofoot.odds_driver' => 'api_football',
            'services.football_api.base_url' => 'https://api.example.test',
            'services.football_api.api_key' => 'test-api-key',
        ]);
        Queue::fake();
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow('2026-12-02 20:15:00');
        RuleProfile::query()->create(['name' => 'v11', 'is_active' => true, 'settings' => ['active_rules' => RuleConfiguration::DEFINED_RULES]]);
        TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '901', 'home_team' => 'Hull City', 'away_team' => 'Nottingham Forest', 'is_active' => true]);
        $this->fakeApi();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_a_pause_without_exact_score_odds_asks_for_no_over_under_line_and_gives_up_after_three_spaced_attempts(): void
    {
        // Hull – Forest (2 décembre 2026) : 8 relevés de la mi-temps sans cotes de score exact. 13 passages de 30 s.
        foreach (range(0, 12) as $pass) {
            $this->scanAt($pass * 30);
            if ($pass === 4) {
                $this->assertSame(['count' => 2, 'reason' => 'pas de cotes de score exact'], array_intersect_key(TrackedMatch::query()->sole()->scan_attempts['plancher.pause'], ['count' => 1, 'reason' => 1]), 'Essais à 0 et 2 minutes, pas toutes les 30 secondes.');
            }
        }

        $this->assertSame([0, 0, 0], [$this->requests('bet=25'), $this->requests('bet=58'), $this->requests('bet=39')], 'Aucune ligne Over/Under (bet 25) ni Totaux d’équipe sans cotes de score exact (avant : bet 25 à chaque passage, 13). Le bet 36 de F121-E2 à la mi-temps ne change pas.');
        foreach (['plancher_scan' => 'Plancher, scan pause (E2)', 'plancher_plus_scan' => 'Plancher+, scan pause'] as $event => $label) {
            $log = OpportunityLog::query()->where('event_type', $event)->sole();
            $this->assertSame([true, 3, 'pas de cotes de score exact', 'no_alert'], [$log->plancher['failed'], $log->plancher['attempts'], $log->plancher['failureReason'], $log->decision]);
            $this->assertSame("{$label} : tenté 3 fois sans résultat (dernier motif : pas de cotes de score exact) ; aucun pari.", $log->reason);
            $this->assertNull($log->alert);
            $this->assertSame('2026-12-02T20:19:00+00:00', $log->evaluated_at->toIso8601String(), '3e essai à 4 minutes.');
        }
        $match = TrackedMatch::query()->sole();
        $this->assertArrayHasKey('pause', $match->plancher_scans, 'Scan marqué fait : plus aucun essai.');
        $this->assertArrayHasKey('pause', $match->plancher_plus);
        $this->assertNull($match->scan_attempts);
    }

    public function test_suspended_odds_at_departure_cost_two_line_requests_per_spaced_attempt_only(): void
    {
        $this->exactScores = self::SCORES;
        $this->stopped = true;

        // Départ (fenêtre 3e à 11e), cotes suspendues pendant 5 minutes : 11 passages de 30 s.
        foreach (range(0, 10) as $pass) {
            $this->live = ['1H', 'First Half', 4 + intdiv($pass * 30, 60), 0, 0];
            $this->scanAt($pass * 30);
        }

        $this->assertSame([3, 3, 3, 3], [$this->requests('bet=25'), $this->requests('bet=36'), $this->requests('bet=58'), $this->requests('bet=39')], 'Essais à 0, 2 et 4 minutes : avant, une requête de chaque à chaque passage (11 de chaque).');
        $this->assertSame(
            ['Plancher+, scan départ : tenté 3 fois sans résultat (dernier motif : cotes suspendues) ; aucun pari.', 'Plancher, scan départ : tenté 3 fois sans résultat (dernier motif : cotes suspendues) ; aucun pari.'],
            OpportunityLog::query()->whereIn('event_type', ['plancher_scan', 'plancher_plus_scan'])->orderBy('event_type')->pluck('reason')->all(),
        );
        $this->assertTrue(TrackedMatch::query()->sole()->plancher_plus['departFailed']);
    }

    public function test_a_scan_retried_after_two_minutes_runs_normally_when_the_odds_come_back(): void
    {
        $this->scanAt(0);
        $this->exactScores = self::SCORES;
        $this->scanAt(30);
        $this->scanAt(60);
        $this->assertSame(0, OpportunityLog::query()->where('event_type', 'plancher_scan')->count(), 'Délai de 2 minutes pas écoulé.');

        $this->scanAt(120);

        $log = OpportunityLog::query()->where('event_type', 'plancher_scan')->sole();
        $this->assertArrayNotHasKey('failed', $log->plancher);
        $this->assertSame('pause', $log->plancher['scan']);
        $this->assertSame(1, $this->requests('bet=25'), 'Lignes demandées une fois, au 2e essai.');
        $this->assertSame(1, OpportunityLog::query()->where('event_type', 'plancher_plus_scan')->count());
        $this->assertNull(TrackedMatch::query()->sole()->scan_attempts, 'Scan fait : essais effacés.');
    }

    private function scanAt(int $seconds): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 20:15:00')->addSeconds($seconds));
        app()->forgetInstance(ScanService::class);
        app(ScanService::class)->runOnce(forceRefresh: true);
    }

    private function requests(string $path): int
    {
        return Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), $path))->count();
    }

    private function fakeApi(): void
    {
        $headers = ['x-ratelimit-requests-remaining' => '5000', 'x-ratelimit-requests-limit' => '7500'];

        Http::fake(function (Request $request) use ($headers) {
            $url = $request->url();
            if (str_contains($url, '/fixtures/statistics')) {
                $payload = json_decode((string) file_get_contents(database_path('fixtures/api-football/fixtures-statistics-covered.json')), true, flags: JSON_THROW_ON_ERROR);
                $payload['response'][0]['team']['id'] = 9011;
                $payload['response'][1]['team']['id'] = 9012;

                return Http::response(json_encode($payload, JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/fixtures')) {
                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 901, 'date' => '2026-12-02T19:30:00+00:00', 'status' => ['short' => $this->live[0], 'long' => $this->live[1], 'elapsed' => $this->live[2]]],
                    'league' => ['id' => 39, 'name' => 'Premier League', 'season' => 2026],
                    'teams' => ['home' => ['id' => 9011, 'name' => 'Hull City'], 'away' => ['id' => 9012, 'name' => 'Nottingham Forest']],
                    'goals' => ['home' => $this->live[3], 'away' => $this->live[4]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/odds/live')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $bet = (int) ($query['bet'] ?? 0);
                $values = match ($bet) {
                    23 => array_map(fn (string $score, string $odd): array => ['value' => $score, 'odd' => $odd, 'suspended' => false], array_keys($this->exactScores), $this->exactScores),
                    25 => [['value' => 'Over', 'handicap' => '1.5', 'odd' => '1.40', 'suspended' => false], ['value' => 'Over', 'handicap' => '2.5', 'odd' => '2.10', 'suspended' => false], ['value' => 'Under', 'handicap' => '2.5', 'odd' => '1.70', 'suspended' => false]],
                    default => [],
                };

                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 901, 'status' => ['long' => $this->live[1], 'elapsed' => $this->live[2]]],
                    'status' => ['stopped' => $this->live[0] === 'HT' || $this->stopped, 'blocked' => false, 'finished' => false],
                    'teams' => ['home' => ['goals' => $this->live[3]], 'away' => ['goals' => $this->live[4]]],
                    'odds' => [['id' => $bet, 'name' => 'Marché '.$bet, 'values' => $values]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            return Http::response('', 404);
        });
    }
}
