<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\F162Reading;
use App\Models\OpportunityLog;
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
 * Verrou F162-Bis après un but pendant le scan réel (annexe v3, sections 6 et 9) et pari neutre seulement avec cote
 * (section 8). Série Leipzig – Lens : Lens marque (2-1), Leipzig est verrouillé, puis l’opposition de Lens est notée.
 */
class F162LockScanTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{0: int, 1: int, 2: int} Score domicile, extérieur, minute. */
    private array $live = [2, 0, 59];

    /** @var array<string, string> */
    private array $odds = ['2-0' => '1.80', '3-0' => '4.50', '2-1' => '6.00'];

    /** @var array<string, string> Lignes Over du total (pari 36). */
    private array $overLines = [];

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
        Setting::query()->whereIn('key', ['plancher.scan_depart_enabled', 'plancher.scan_pause_enabled', 'plancher.scan_soixante_enabled'])->update(['value' => '0']);
        CarbonImmutable::setTestNow('2026-11-24 21:00:00');
        RuleProfile::query()->create(['name' => 'Verrou', 'is_active' => true, 'settings' => ['active_rules' => RuleConfiguration::DEFINED_RULES]]);
        $this->fakeApi();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_the_first_drop_after_a_goal_is_locked_and_an_opposition_is_only_written_to_the_journal(): void
    {
        Setting::query()->where('key', 'rules.targeted_requires_gap_and_confidence')->update(['value' => '0']);
        $match = $this->match();
        $match->snapshots()->create(['minute' => 48, 'home_score' => 2, 'away_score' => 0, 'exact_score_odds' => ['2-0' => 1.8], 'statistics' => ['home' => ['shots' => 1, 'shots_on_target' => 0, 'corners' => 1], 'away' => ['shots' => 1, 'shots_on_target' => 1, 'corners' => 0]], 'captured_at' => CarbonImmutable::now()->subMinutes(12)]);
        $match->snapshots()->create(['minute' => 59, 'home_score' => 2, 'away_score' => 0, 'exact_score_odds' => $this->odds, 'statistics' => [], 'odds_captured_at' => CarbonImmutable::now()->subMinute(), 'captured_at' => CarbonImmutable::now()->subMinute()]);

        // 60' : Lens marque (2-1). Relevé de la détection : rien n’est décidé.
        $this->read([2, 1, 60], ['2-1' => '2.20', '3-1' => '4.00', '2-2' => '8.00']);
        $goal = F162Reading::query()->where('event', 'but')->sole();
        $this->assertSame(['away', 60], [$goal->scorer, $goal->minute]);

        // Première cote après la réouverture : la base (variation 0) ; aucun verrou.
        $this->read([2, 1, 60], ['2-1' => '2.20', '3-1' => '4.00', '2-2' => '8.00'], 15);
        $this->assertSame('abstention', F162Reading::query()->where('event', 'lecture')->latest('id')->first()->status);

        // 3-1 de 4.00 à 3.75 (−6.25 %) : première suggestion Leipzig, verrouillée ; alerte F162-Bis.
        $this->assertSame(1, $this->read([2, 1, 61], ['2-1' => '2.20', '3-1' => '3.75', '2-2' => '8.00'], 15));
        $alert = OpportunityLog::query()->where('decision', 'alert')->sole();
        $this->assertSame(['F162-Bis', 'home'], [$alert->rule_id, $alert->selection]);
        $this->assertStringContainsString('verrou F162-Bis après un but : première suggestion : domicile (−6.3 %)', $alert->reason);
        $reading = F162Reading::query()->where('event', 'lecture')->latest('id')->first();
        $this->assertSame(['premiere_suggestion', 'home', 3.75, -6.25, 0.0], [$reading->status, $reading->locked_side, $reading->home_odds, $reading->home_change, $reading->away_change]);
        $this->assertSame(1.55, $reading->home_gap);
        $this->assertSame(48, $reading->pressure['since'], 'Pression : différence avec le relevé de statistiques de la 48e.');
        $this->assertEqualsCanonicalizing(['home', 'away', 'since'], array_keys($reading->pressure));

        // 75' : Lens baisse (2-2 de 8.00 à 6.50) : opposition notée, aucune alerte sur Lens, le verrou reste sur Leipzig.
        Alert::query()->update(['status' => 'expired']);
        $this->assertSame(0, $this->read([2, 1, 75], ['2-1' => '2.37', '3-1' => '4.20', '2-2' => '6.50'], 840));
        $last = F162Reading::query()->where('event', 'lecture')->latest('id')->first();
        $this->assertSame(['opposition', 'home'], [$last->status, $last->locked_side]);
        $this->assertStringContainsString('Verrou F162-Bis : opposition : extérieur baisse (−18.8 %)', OpportunityLog::query()->where('event_type', 'evaluation')->latest('id')->first()->reason);
        $this->assertSame(['locked' => 'home', 'confirmations' => 0, 'low' => 3.75, 'score' => '2-1'], $match->fresh()->f162_lock);

        // But suivant : tout est remis à zéro.
        $this->read([3, 1, 77], ['3-1' => '1.50', '4-1' => '6.00', '3-2' => '9.00'], 60);
        $this->assertNull($match->fresh()->f162_lock);
        $this->assertSame('home', F162Reading::query()->where('event', 'but')->latest('id')->first()->scorer);

        // Bilan (section 9) : Leipzig verrouillé, Leipzig marque le but suivant : première suggestion juste.
        $this->artisan('f162:bilan')->expectsOutputToContain('juste')->assertSuccessful();
    }

    public function test_the_neutral_bet_is_kept_only_with_its_odds_and_the_targeted_bet_is_withheld_with_its_reason(): void
    {
        // Score 33 % (F121-C 90, F162-Bis 75) : seuil du pari ciblé atteint, mais écart +1.55 > 0.50.
        RuleProfile::query()->update(['settings' => ['active_rules' => RuleConfiguration::DEFINED_RULES, 'method_weights' => ['F121-E1' => 25, 'F121-C' => 20, 'F162-Bis' => 20, 'F121-D' => 15, 'F121-E2' => 10, 'F121-C.2' => 10], 'validation_threshold' => 55]]);
        $match = $this->match();
        $match->snapshots()->create(['minute' => 59, 'home_score' => 2, 'away_score' => 0, 'exact_score_odds' => $this->odds, 'statistics' => [], 'odds_captured_at' => CarbonImmutable::now()->subMinute(), 'captured_at' => CarbonImmutable::now()->subMinute()]);
        $this->read([2, 1, 60], ['2-1' => '2.20', '3-1' => '4.00', '2-2' => '8.00']);
        $this->read([2, 1, 60], ['2-1' => '2.20', '3-1' => '4.00', '2-2' => '8.00'], 15);
        $this->overLines = ['3.5' => '1.62'];

        $this->assertSame(1, $this->read([2, 1, 61], ['2-1' => '2.20', '3-1' => '3.75', '2-2' => '8.00'], 15));

        $log = OpportunityLog::query()->where('decision', 'alert')->sole();
        $this->assertSame('Over 3.5 buts', $log->selection, 'Alerte neutre : sélection = pari, sans équipe.');
        $this->assertSame('Over 3.5 buts', $log->suggested_action);
        $this->assertStringContainsString('Pari ciblé retiré : écart +1.55 supérieur à 0.50 (F121-G). Pari neutre seul', $log->reason);
        $this->assertStringContainsString('Confiance : 33 % · niveau : neutre + ciblé', $log->alert->message, 'Profil v6.1 : 33 % entre 30 et 55 %.');
        $this->assertStringNotContainsString('ALERTE FORTE', $log->alert->message);
        $this->assertStringContainsString('Pari ciblé retiré : écart +1.55 supérieur à 0.50 (F121-G).', $log->alert->message, 'Motif dans le message Telegram.');
        $this->assertSame([['neutral', 'Over 3.5', 1.62]], $log->alert->options->map(fn ($option): array => [$option->type, $option->line, $option->odds])->all());
    }

    private function match(): TrackedMatch
    {
        return TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '602', 'home_team' => 'RB Leipzig', 'away_team' => 'Lens', 'is_active' => true, 'statistics_available' => true]);
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $live
     * @param  array<string, string>  $odds
     */
    private function read(array $live, array $odds, int $seconds = 0): int
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));
        $this->live = $live;
        $this->odds = $odds;
        app()->forgetInstance(ScanService::class);

        return app(ScanService::class)->runOnce()->alertsCreated;
    }

    private function fakeApi(): void
    {
        $headers = ['x-ratelimit-requests-remaining' => '5000', 'x-ratelimit-requests-limit' => '7500'];

        Http::fake(function (Request $request) use ($headers) {
            $url = $request->url();
            if (str_contains($url, '/fixtures/statistics')) {
                $payload = json_decode((string) file_get_contents(database_path('fixtures/api-football/fixtures-statistics-covered.json')), true, flags: JSON_THROW_ON_ERROR);
                $payload['response'][0]['team']['id'] = 6021;
                $payload['response'][1]['team']['id'] = 6022;

                return Http::response(json_encode($payload, JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/fixtures')) {
                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 602, 'date' => '2026-11-24T20:00:00+00:00', 'status' => ['short' => '2H', 'long' => 'Second Half', 'elapsed' => $this->live[2]]],
                    'league' => ['id' => 2, 'name' => 'UEFA Champions League', 'season' => 2026],
                    'teams' => ['home' => ['id' => 6021, 'name' => 'RB Leipzig'], 'away' => ['id' => 6022, 'name' => 'Lens']],
                    'goals' => ['home' => $this->live[0], 'away' => $this->live[1]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/odds/live')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $bet = (int) ($query['bet'] ?? 0);
                $values = $bet === 23
                    ? array_map(fn (string $score, string $odd): array => ['value' => $score, 'odd' => $odd, 'suspended' => false], array_keys($this->odds), $this->odds)
                    : array_map(fn (string $line, string $odd): array => ['value' => 'Over', 'handicap' => $line, 'odd' => $odd, 'suspended' => false], array_keys($this->overLines), $this->overLines);

                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 602, 'status' => ['long' => 'Second Half', 'elapsed' => $this->live[2]]],
                    'status' => ['stopped' => false, 'blocked' => false, 'finished' => false],
                    'teams' => ['home' => ['goals' => $this->live[0]], 'away' => ['goals' => $this->live[1]]],
                    'odds' => [['id' => $bet, 'name' => 'Marché '.$bet, 'values' => $values]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            return Http::response('', 404);
        });
    }
}
