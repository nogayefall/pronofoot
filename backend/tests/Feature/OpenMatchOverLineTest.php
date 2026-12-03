<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\AlertOption;
use App\Models\OpportunityLog;
use App\Models\RadarReading;
use App\Models\RuleProfile;
use App\Models\Setting;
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
 * Cas du client (3 décembre 2026) : après un Over 4.5 gagné (3-2), l’alerte suivante à 4-2 proposait encore « Over 4.5 »
 * (déjà acquis). Cause : F121-D posait toujours « Over 4.5 ». Désormais Over (buts marqués + 0.5) avec la cote de la ligne
 * exacte, jamais une ligne déjà acquise ou déjà posée ; sans cote, pas d’alerte. Le radar F122 en journal y est aussi testé.
 */
class OpenMatchOverLineTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> Cotes Over par ligne dans le pari 36 (vide : ligne indisponible). */
    private array $overLines = [];

    /** @var array<string, string> */
    private array $exactScores = ['4-2' => '4.20', '5-2' => '5.50', '4-3' => '6.00'];

    /** @var array{0: int, 1: int, 2: int} Minute, score domicile, extérieur. */
    private array $live = [70, 4, 2];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::query()->whereIn('key', ['plancher_plus.enabled', 'plancher.scan_depart_enabled', 'plancher.scan_pause_enabled', 'plancher.scan_soixante_enabled'])->update(['value' => '0']);
        config([
            'services.pronofoot.football_driver' => 'real',
            'services.pronofoot.odds_driver' => 'api_football',
            'services.football_api.base_url' => 'https://api.example.test',
            'services.football_api.api_key' => 'test-api-key',
        ]);
        Queue::fake();
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow('2026-12-02 18:40:00');
        RuleProfile::query()->create(['name' => 'v11', 'is_active' => true, 'settings' => ['active_rules' => RuleConfiguration::DEFINED_RULES]]);
        $this->fakeApi();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_after_an_over_four_point_five_won_at_three_two_the_alert_at_four_two_bets_over_six_point_five(): void
    {
        $match = $this->trackWithPreviousOver45();
        $this->overLines = ['6.5' => '1.65', '4.5' => '1.01'];

        $this->scan();

        $log = OpportunityLog::query()->where('decision', 'alert')->latest('id')->first();
        $this->assertSame(['F121-D', 'Over 6.5 buts'], [$log->rule_id, $log->suggested_action], 'Avant : « Over 4.5 buts » (déjà acquis à 4-2).');
        $option = AlertOption::query()->where('alert_id', $log->alert->id)->sole();
        $this->assertSame(['over45', 'Over 6.5', 1.65], [$option->type, $option->line, (float) $option->odds]);
        $message = Alert::query()->whereKey($log->alert->id)->value('message');
        $this->assertStringContainsString('Pari : Over 6.5 buts', $message);
        $this->assertStringContainsString('Cote Over 6.5 : 1.65', $message);
        $this->assertStringNotContainsString('Over 4.5', $message);
        $this->assertSame(1, $match->fresh()->is_active ? 1 : 0);
    }

    public function test_without_odds_for_the_exact_line_there_is_no_alert(): void
    {
        $this->trackWithPreviousOver45();
        $this->overLines = ['7.5' => '2.40'];

        $this->scan();

        $this->assertSame(1, Alert::query()->count(), 'Seule l’alerte Over 4.5 du 3-2.');
        $log = OpportunityLog::query()->where('event_type', 'evaluation')->latest('id')->first();
        $this->assertSame('no_alert', $log->decision);
        $this->assertStringStartsWith('Abstention : aucun pari à proposer. Pari F121-D Over 6.5 non affiché : cote absente.', $log->reason);
    }

    public function test_a_line_already_posted_on_the_match_is_never_proposed_again(): void
    {
        $match = $this->trackWithPreviousOver45();
        $this->overLines = ['6.5' => '1.65'];
        $this->scan();
        Alert::query()->update(['status' => 'expired', 'expires_at' => CarbonImmutable::now()]);

        CarbonImmutable::setTestNow('2026-12-02 18:58:00');
        $this->live = [74, 4, 2];
        $this->scan();

        $this->assertSame(2, Alert::query()->count(), 'Pas de nouvelle alerte Over 6.5 sur le même match.');
        $this->assertStringContainsString('Pari F121-D Over 6.5 non affiché : ligne déjà posée sur ce match.', (string) OpportunityLog::query()->where('tracked_match_id', $match->id)->where('event_type', 'evaluation')->latest('id')->value('reason'));
    }

    public function test_radar_journal_with_last_ten_minutes_pressure_and_reset_at_each_goal(): void
    {
        Setting::query()->where('key', 'radar.enabled')->update(['value' => '1']);
        $this->live = [60, 1, 0];
        $this->exactScores = ['1-0' => '2.20', '2-0' => '4.00', '1-1' => '6.00'];
        $match = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '991', 'home_team' => 'Deventer', 'away_team' => 'Telstar', 'is_active' => true]);
        $earlier = CarbonImmutable::now()->subMinutes(12);
        $match->snapshots()->create(['minute' => 48, 'home_score' => 1, 'away_score' => 0, 'exact_score_odds' => ['1-0' => 2.2, '2-0' => 4.0, '1-1' => 6.0],
            'statistics' => ['home' => ['shots' => 4, 'shots_on_target' => 2, 'corners' => 3, 'possession' => 55], 'away' => ['shots' => 3, 'shots_on_target' => 1, 'corners' => 1, 'possession' => 45]],
            'statistics_captured_at' => $earlier, 'odds_captured_at' => $earlier, 'captured_at' => $earlier]);

        foreach ([[0, 60, '4.00'], [60, 61, '3.90'], [120, 62, '3.85'], [180, 63, '3.80']] as [$seconds, $minute, $odds]) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 18:40:00')->addSeconds($seconds));
            $this->live = [$minute, 1, 0];
            $this->exactScores['2-0'] = $odds;
            $this->scan();
        }

        $home = RadarReading::query()->where('side', 'home')->orderBy('id')->get();
        $this->assertSame([0.0, -2.5, -3.75, -5.0], $home->pluck('drop_percent')->all());
        $this->assertSame(['surveillance', 'surveillance', 'surveillance', 'alerte haute'], $home->pluck('level')->all());
        $this->assertSame([0, 1, 2, 3], $home->pluck('streak')->all());
        $this->assertSame(2, RadarReading::query()->where('minute', 63)->count(), 'Une ligne par équipe et par lecture.');
        $pressure = $home->last()->pressure;
        $this->assertSame(['since' => 48], array_intersect_key($pressure, ['since' => 1]));
        $this->assertArrayHasKey('possession', $pressure['home'], 'F124 : possession des 10 dernières minutes.');
        $this->assertArrayHasKey('F124', OpportunityLog::query()->where('event_type', 'evaluation')->latest('id')->first()->rule_results ?? []);
        $this->assertArrayHasKey('F122', OpportunityLog::query()->where('event_type', 'evaluation')->latest('id')->first()->rule_results ?? []);

        // But (2-0) : remise à zéro, la première cote après la réouverture devient la référence.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 18:44:00'));
        $this->live = [64, 2, 0];
        $this->exactScores = ['2-0' => '1.90', '3-0' => '5.00', '2-1' => '6.00'];
        $this->scan();
        $this->assertNull($match->fresh()->radar_state);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 18:45:00'));
        $this->scan();
        $first = RadarReading::query()->where('side', 'home')->where('home_score', 2)->sole();
        $this->assertSame([5.0, 5.0, 0.0, 0], [$first->odds, $first->reference, $first->drop_percent, $first->streak]);
        $this->assertSame(0, Alert::query()->count(), 'Radar en journal seulement : aucune alerte de radar.');
    }

    private function trackWithPreviousOver45(): TrackedMatch
    {
        $match = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '991', 'home_team' => 'Leverkusen', 'away_team' => 'Leipzig', 'is_active' => true]);
        $before = CarbonImmutable::now()->subMinutes(13);
        $base = $match->snapshots()->create(['minute' => 67, 'home_score' => 3, 'away_score' => 2, 'exact_score_odds' => ['3-2' => 2.0, '4-2' => 5.0, '3-3' => 6.0], 'statistics' => [], 'odds_captured_at' => $before, 'captured_at' => $before]);
        $log = OpportunityLog::query()->create(['tracked_match_id' => $match->id, 'match_snapshot_id' => $base->id, 'event_type' => 'evaluation', 'rule_id' => 'F121-D', 'selection' => 'Over 4.5 buts', 'decision' => 'alert', 'suggested_action' => 'Over 4.5 buts', 'reason' => 'Match ouvert.', 'evaluated_at' => $before, 'first_evaluated_at' => $before, 'repeat_count' => 1]);
        $alert = Alert::query()->create(['opportunity_log_id' => $log->id, 'channel' => 'log', 'status' => 'expired', 'message' => 'Over 4.5', 'expires_at' => $before->addMinutes(15)]);
        $alert->options()->create(['position' => 1, 'type' => 'over45', 'label' => 'Over 4.5 buts (F121-D)', 'line' => 'Over 4.5', 'decision' => 'unset', 'outcome' => 'won']);
        $last = CarbonImmutable::now()->subMinutes(2);
        $match->snapshots()->create(['minute' => 68, 'home_score' => 4, 'away_score' => 2, 'exact_score_odds' => ['4-2' => 4.2, '5-2' => 5.5, '4-3' => 6.0], 'statistics' => [], 'odds_captured_at' => $last, 'captured_at' => $last]);
        $match->forceFill(['last_goal_detected_at' => CarbonImmutable::now()->subMinutes(10)])->save();

        return $match;
    }

    private function scan(): void
    {
        app()->forgetInstance(ScanService::class);
        app(ScanService::class)->runOnce(forceRefresh: true);
    }

    private function fakeApi(): void
    {
        $headers = ['x-ratelimit-requests-remaining' => '5000', 'x-ratelimit-requests-limit' => '7500'];

        Http::fake(function (Request $request) use ($headers) {
            $url = $request->url();
            if (str_contains($url, '/fixtures/statistics')) {
                $payload = json_decode((string) file_get_contents(database_path('fixtures/api-football/fixtures-statistics-covered.json')), true, flags: JSON_THROW_ON_ERROR);
                $payload['response'][0]['team']['id'] = 9911;
                $payload['response'][1]['team']['id'] = 9912;

                return Http::response(json_encode($payload, JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/fixtures')) {
                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 991, 'date' => '2026-12-02T17:20:00+00:00', 'status' => ['short' => '2H', 'long' => 'Second Half', 'elapsed' => $this->live[0]]],
                    'league' => ['id' => 78, 'name' => 'Bundesliga', 'season' => 2026],
                    'teams' => ['home' => ['id' => 9911, 'name' => 'Home'], 'away' => ['id' => 9912, 'name' => 'Away']],
                    'goals' => ['home' => $this->live[1], 'away' => $this->live[2]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/odds/live')) {
                $bet = (int) ($request->data()['bet'] ?? 0);
                $values = match ($bet) {
                    23 => array_map(fn (string $score, string $odd): array => ['value' => $score, 'odd' => $odd, 'suspended' => false], array_keys($this->exactScores), $this->exactScores),
                    36 => array_merge(...array_map(fn (string $line, string $odd): array => [
                        ['value' => 'Over', 'odd' => $odd, 'handicap' => $line, 'main' => true, 'suspended' => false],
                        ['value' => 'Under', 'odd' => '1.80', 'handicap' => $line, 'main' => true, 'suspended' => false],
                    ], array_keys($this->overLines), $this->overLines)),
                    default => [],
                };

                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 991, 'status' => ['long' => 'Second Half', 'elapsed' => $this->live[0]]],
                    'status' => ['stopped' => false, 'blocked' => false, 'finished' => false],
                    'teams' => ['home' => ['goals' => $this->live[1]], 'away' => ['goals' => $this->live[2]]],
                    'odds' => [['id' => $bet, 'name' => 'Marché '.$bet, 'values' => $values]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            return Http::response('', 404);
        });
    }
}
