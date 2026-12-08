<?php

namespace Tests\Feature;

use App\Jobs\SendAlertNotification;
use App\Models\Alert;
use App\Models\BetCoverage;
use App\Models\OpportunityLog;
use App\Models\RuleProfile;
use App\Models\Setting;
use App\Models\TrackedMatch;
use App\Models\User;
use App\Rules\RuleConfiguration;
use App\Services\ScanService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Module Plancher+ pendant le scan réel (annexe « Quoi coder v5 ») : scan de départ (régime, plafond, Totaux d’équipe),
 * pause qui relit le plafond, suivi (désactivé par défaut), Journal et alerte « PLANCHER+ » séparés du Plancher, pas de
 * doublon sur une ligne, coût en
 * requêtes, résultat automatique et comparaison avec le Plancher dans Statistiques.
 */
class GoalFloorPlusScanTest extends TestCase
{
    use RefreshDatabase;

    /** Arsenal – Dortmund, 5e, 0-0 (document v5, section 6) : totaux 1 (1-0), 2 (2-0, 1-1), 3 (2-1) → T_P 2, but possible 3. */
    private const ARSENAL = ['0-0' => '9.00', '1-0' => '7.00', '2-0' => '7.00', '1-1' => '8.00', '2-1' => '8.00', '0-1' => '8.50'];

    /**
     * Over 2.5 à 1.81 (fermé), Under 3.5 à 70 % (faible), Under 4.5 à 87 % (validé) → plafond 4 ; Totaux d’équipe :
     * Under 2.5 domicile 1.47 → 2, extérieur 1.72 → 3 → 5.
     */
    private const DEPARTURE_LINES = [
        25 => [['Over', '1.5', '1.236'], ['Over', '2.5', '1.81'], ['Under', '2.5', '2.16'], ['Under', '3.5', '1.428'], ['Under', '4.5', '1.149']],
        36 => [['Over', '2.5', '1.85'], ['Under', '2.5', '1.70']],
        58 => [['Over', '2.5', '2.60'], ['Under', '2.5', '1.47'], ['Under', '1.5', '2.10']],
        39 => [['Over', '2.5', '1.95'], ['Under', '2.5', '1.72']],
    ];

    /** @var array{0: string, 1: string, 2: int, 3: int, 4: int} Statut court, long, minute, score domicile, extérieur. */
    private array $live = ['1H', 'First Half', 5, 0, 0];

    /** @var array<string, string> */
    private array $exactScores = self::ARSENAL;

    /** @var array<int, list<array{0: string, 1: string, 2: string}>> Valeurs Over/Under par pari (25, 36, 58, 39). */
    private array $lines = self::DEPARTURE_LINES;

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
        CarbonImmutable::setTestNow('2026-11-29 20:00:00');
        RuleProfile::query()->create(['name' => 'v11', 'is_active' => true, 'settings' => ['active_rules' => RuleConfiguration::DEFINED_RULES]]);
        $this->fakeApi();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_the_departure_fixes_the_regime_and_the_ceiling_and_the_pause_reuses_them(): void
    {
        $this->plancherOff();
        $match = $this->match();

        $this->scan();

        $depart = $this->logs()->sole();
        $p = $depart->plancher;
        $this->assertSame(['fermé', 1.81, 4, 'Under 4.5', false], [$p['regime'], $p['regimeOver25'], $p['ceiling'], $p['ceilingSource'], $p['ceilingFromDeparture']]);
        $this->assertSame(['appliqué', 5, 2, 3], [$p['ceilingDetail']['teamControl'], $p['ceilingDetail']['teamCeiling'], $p['ceilingDetail']['teamTotals']['home']['goals'], $p['ceilingDetail']['teamTotals']['away']['goals']]);
        $this->assertSame([2, 2, 3, true, 2, 2, false, 2], [$p['tp'], $p['tpCount'], $p['possible'], $p['butPossible'], $p['tu'], $p['n'], $p['capped'], $p['oldScaleA']]);
        $this->assertEquals(['odds' => 9.0, 'atMostLimit' => false], $p['zeroZero'], 'Hypothèse « 0-0 ≤ 8.00 » : non (9.00).');
        $this->assertStringContainsString('Plancher+, scan départ : régime fermé (Over 2.5 à 1.81) ; plafond 4 (Under 4.5) ; Totaux d’équipe 2 + 3 = 5 ; T_P 2 (2 scores) ; but possible 3 (50 %, jamais parié) ; T_U 2 (Under 2.5 à 2.16, premier chiffre) ; N 2 ; action : proposer ; pari central Over 1.5 @1.236 (valeur faible).', $depart->reason);
        $this->assertStringContainsString("PLANCHER+ · scan de départ\nArsenal - Dortmund  0-0  5'\nRégime fermé · plafond 4 (Under 4.5)\nT_P 2 · T_U 2 (Under 2.5 à 2.16) · N = 2\nBut possible : 3 buts (50 %, jamais parié).\nPari central : Over 1.5 @1.236 (valeur faible)", $depart->alert->message);
        $this->assertSame([1, 1, 1, 1], [$this->requests('bet=25'), $this->requests('bet=36'), $this->requests('bet=58'), $this->requests('bet=39')], 'Départ : lignes Over/Under (2 requêtes) et Totaux d’équipe (2 requêtes).');
        $this->assertSame(['fermé', 4, 'Under 4.5'], [$match->fresh()->plancher_plus['regime'], $match->fresh()->plancher_plus['ceiling'], $match->fresh()->plancher_plus['ceilingSource']]);

        // Pause à 2-2 : l’Over 2.5 ne dit plus rien du régime (jamais relu) ; plafond 4 du départ atteint → rien.
        $this->exactScores = ['2-2' => '2.50', '3-2' => '4.50', '2-3' => '5.00'];
        $this->lines = [25 => [['Over', '2.5', '1.05'], ['Over', '4.5', '1.90'], ['Under', '4.5', '2.20']], 36 => []];
        $this->advance(['1H', 'First Half', 30, 1, 1]);
        $this->advance(['1H', 'First Half', 40, 2, 2]);
        $this->advance(['HT', 'Halftime', 45, 2, 2]);
        $pause = $this->logs()->latest('id')->first();
        $this->assertSame(['pause', 'fermé', 4, true, 'rien (plafond atteint)', 'no_alert'], [$pause->plancher['scan'], $pause->plancher['regime'], $pause->plancher['ceiling'], $pause->plancher['ceilingFromDeparture'], $pause->plancher['action'], $pause->decision]);
        $this->assertStringContainsString('régime fermé (Over 2.5 à 1.81) ; plafond 4 (Under 4.5, fixé au départ)', $pause->reason);
        $this->assertSame(1, $this->requests('bet=58'), 'Totaux d’équipe : jamais relus à la pause.');
    }

    public function test_follow_up_scans_are_off_by_default_departure_and_pause_remain(): void
    {
        $this->plancherOff();
        $match = $this->match();

        $this->scan();
        $this->advance(['1H', 'First Half', 10, 0, 0]);
        $this->advance(['1H', 'First Half', 30, 0, 0]);
        $this->assertSame(['depart'], $this->logs()->get()->map(fn ($log) => $log->plancher['scan'])->all(), 'Suivi désactivé : aucun scan entre le départ et la pause.');
        $this->assertSame(1, $this->requests('bet=25'));

        $this->advance(['HT', 'Halftime', 45, 0, 0]);
        $this->advance(['2H', 'Second Half', 60, 0, 0]);
        $this->assertSame(['depart', 'pause'], $this->logs()->get()->map(fn ($log) => $log->plancher['scan'])->all());
        $this->assertSame([2, 1], [$this->requests('bet=25'), $this->requests('bet=58')], 'Départ et pause : 2 passages ; Totaux d’équipe au départ seulement.');
        $this->assertSame(2, $match->fresh()->plancher_plus['reference']);

        // Couverture, exception 1 (document v2) : 0-0 à la pause, N = 2 → 2-0 à 7.00 et 1-1 à 8.00, budget 10 000.
        $coverage = BetCoverage::query()->sole();
        $this->assertSame(['scores_mi_temps', 2, '0-0'], [$coverage->kind, $coverage->total, "{$coverage->home_score}-{$coverage->away_score}"]);
        $this->assertSame(['2-0' => 5350, '1-1' => 4650], collect($coverage->legs)->pluck('stake', 'key')->all());
    }

    public function test_follow_up_when_enabled_never_posts_a_line_twice_and_keeps_the_ceiling(): void
    {
        $this->plancherOff();
        Setting::query()->where('key', 'plancher_plus.scan_suivi_enabled')->update(['value' => '1']);
        $match = $this->match();

        $this->scan();
        $depart = $this->logs()->sole();
        $this->assertSame(['Plancher+', 'alert', 'Over 1.5'], [$depart->rule_id, $depart->decision, $depart->suggested_action]);
        $alert = $depart->alert;
        $this->assertNull($alert->expires_at);
        $this->assertSame([['plancher_plus_central', 'Plancher+ central', 'Over 1.5', 1.236]], $alert->options->map(fn ($option): array => [$option->type, $option->label, $option->line, $option->odds])->all());
        Queue::assertPushed(SendAlertNotification::class, fn (SendAlertNotification $job): bool => $job->alertId === $alert->id);

        // 8e : pas encore 5 minutes de jeu, aucun scan ni requête de lignes.
        $this->advance(['1H', 'First Half', 8, 0, 0]);
        $this->assertSame([1, 1], [$this->logs()->count(), $this->requests('bet=25')]);

        // 10e : suivi, même N → confirmer ; Over 1.5 déjà posé, pas de nouvelle alerte.
        $this->advance(['1H', 'First Half', 10, 0, 0]);
        $follow = $this->logs()->latest('id')->first();
        $this->assertSame(['suivi', 'confirmer', 'no_alert', 'ligne déjà posée', 4], [$follow->plancher['scan'], $follow->plancher['action'], $follow->decision, $follow->plancher['skipped']['reason'], $follow->plancher['ceiling']]);
        $this->assertSame(1, Alert::query()->count());

        // 15e : but (1-0), suivi dû. Pas de scan au relevé du but ; l’alerte Plancher+ reste valable.
        $this->exactScores = ['1-0' => '3.50', '2-0' => '5.00', '1-1' => '6.00', '2-1' => '7.50', '3-0' => '7.00', '3-1' => '12.00'];
        $this->lines = [25 => [['Over', '2.5', '1.62'], ['Under', '4.5', '1.50']], 36 => []];
        $this->advance(['1H', 'First Half', 15, 1, 0]);
        $this->assertSame(2, $this->logs()->count());
        $this->assertSame('queued', $alert->fresh()->status);

        // 16e, 1-0 : T_P 3 (2-1, 3-0), T_U 1 + 2 (Under 4.5 à 1.50, échelle B) = 3 → N 3 ≠ 2 → nouvelle suggestion Over 2.5.
        $this->advance(['1H', 'First Half', 16, 1, 0]);
        $new = $this->logs()->latest('id')->first();
        $this->assertSame(['suivi', 'nouvelle suggestion', 3, 3, 'B', 'Over 2.5'], [$new->plancher['scan'], $new->plancher['action'], $new->plancher['tu'], $new->plancher['n'], $new->plancher['scale'], $new->suggested_action]);
        $this->assertStringContainsString("À ce scan : nouvelle suggestion\nPari central : Over 2.5 @1.62", $new->alert->message);

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->getJson(route('admin.api.journal.index', ['rule_id' => 'Plancher+']))
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.plancher.mode', 'Plancher+')
            ->assertJsonPath('data.0.alert.options.0.type', 'plancher_plus_central');
    }

    public function test_plancher_and_plancher_plus_share_the_same_over_under_requests_and_stay_separate(): void
    {
        $this->match();

        $this->scan();

        $this->assertSame([1, 1, 1], [$this->requests('bet=25'), $this->requests('bet=36'), $this->requests('bet=58')], 'Départ Plancher et départ Plancher+ au même passage : mêmes requêtes.');
        $this->assertSame(1, OpportunityLog::query()->where('event_type', 'plancher_scan')->count());
        $this->assertSame(1, $this->logs()->count());
        $plancher = OpportunityLog::query()->where('event_type', 'plancher_scan')->sole();
        $this->assertSame(['plancher_central', 'plancher_prudent'], $plancher->alert->options->pluck('type')->all(), 'Plancher : Over 2.5 et Over 1.5.');
        $this->assertSame('Over 1.5', $this->logs()->sole()->alert->options->sole()->line, 'Plancher+ pose sa ligne même si le Plancher l’a déjà proposée : deux modules comparés.');
    }

    public function test_without_under_odds_or_team_totals_the_journal_says_what_is_missing(): void
    {
        $this->plancherOff();
        $this->lines = [25 => [['Over', '2.5', '1.95'], ['Over', '1.5', '1.30']], 36 => []];
        $this->match();

        $this->scan();

        $log = $this->logs()->sole();
        $this->assertSame([2, null, 2, true, ['T_U'], null], [$log->plancher['tp'], $log->plancher['tu'], $log->plancher['n'], $log->plancher['singleReading'], $log->plancher['missing'], $log->plancher['ceiling']]);
        $this->assertStringContainsString('régime fermé (Over 2.5 à 1.95) ; aucun plafond ; Totaux d’équipe ignoré : cote Under 2.5 des deux équipes absente', $log->reason);
        $this->assertStringContainsString('T_U absent (pas de cote Under 2.5) ; N 2 (lecture unique)', $log->reason);
        $this->assertStringContainsString('Lecture unique : pas de cote Under 2.5.', $log->alert->message);
    }

    public function test_the_pause_scan_adds_one_more_goal_and_the_bet_is_settled_and_compared(): void
    {
        $this->plancherOff();
        Setting::query()->where('key', 'plancher_plus.notify')->update(['value' => '0']);
        // Marseille – Le Mans, pause 2-0 (document v5) : N_dép supposé 2, sans plafond (régime non relevé au départ).
        $match = $this->match();
        $match->forceFill(['plancher_plus' => ['depart' => '2026-11-29T19:05:00+00:00', 'lastMinute' => 40, 'reference' => 2, 'regime' => null, 'ceiling' => null]])->save();
        $this->exactScores = ['2-0' => '3.00', '2-1' => '6.00', '3-0' => '4.75', '3-1' => '6.00', '4-0' => '11.00'];
        $this->lines = [25 => [['Over', '2.5', '1.17'], ['Under', '4.5', '1.30']], 36 => []];
        $this->live = ['HT', 'Halftime', 45, 2, 0];

        $this->scan();

        $log = $this->logs()->sole();
        $this->assertSame(['pause', 'un but de plus', 3, 3, 3, 'Over 2.5'], [$log->plancher['scan'], $log->plancher['action'], $log->plancher['tp'], $log->plancher['tu'], $log->plancher['n'], $log->suggested_action]);
        $this->assertSame('silent', $log->alert->status, 'Telegram désactivé : Journal seulement.');
        Queue::assertNotPushed(SendAlertNotification::class);
        $this->assertSame(0, $this->requests('bet=58'), 'Pause : pas de Totaux d’équipe.');

        // Final 2-3 : Over 2.5 gagné à 1.17.
        $this->advance(['2H', 'Second Half', 70, 2, 3]);
        $this->advance(['FT', 'Match Finished', 90, 2, 3]);
        $option = $log->alert->options->first()->fresh();
        $this->assertSame(['won', 'auto'], [$option->outcome, $option->outcome_source]);

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->getJson(route('admin.api.statistics'))
            ->assertJsonPath('byRule.Plancher+.byType.plancher_plus_central.won', 1)
            ->assertJsonPath('goalFloorComparison.plancher_plus_central.won', 1)
            ->assertJsonPath('goalFloorComparison.plancher_plus_central.netUnits', 0.17)
            ->assertJsonPath('goalFloorComparison.plancher_plus_central.averageOdds', 1.17)
            ->assertJsonPath('goalFloorComparison.plancher_central.options', 0);
    }

    public function test_a_disabled_module_asks_for_no_over_under_line(): void
    {
        $this->plancherOff();
        Setting::query()->where('key', 'plancher_plus.enabled')->update(['value' => '0']);
        $this->match();

        $this->scan();

        $this->assertSame(0, $this->logs()->count());
        $this->assertSame([0, 0], [$this->requests('bet=25'), $this->requests('bet=58')]);
    }

    public function test_team_totals_can_be_disabled_without_losing_the_under_ceiling(): void
    {
        $this->plancherOff();
        Setting::query()->where('key', 'plancher_plus.team_totals_enabled')->update(['value' => '0']);
        $this->match();

        $this->scan();

        $log = $this->logs()->sole();
        $this->assertSame([4, 'Under 4.5', 'désactivé dans Paramètres'], [$log->plancher['ceiling'], $log->plancher['ceilingSource'], $log->plancher['ceilingDetail']['teamControl']]);
        $this->assertSame([1, 0, 0], [$this->requests('bet=25'), $this->requests('bet=58'), $this->requests('bet=39')]);
    }

    private function plancherOff(): void
    {
        Setting::query()->whereIn('key', ['plancher.scan_depart_enabled', 'plancher.scan_pause_enabled', 'plancher.scan_soixante_enabled'])->update(['value' => '0']);
    }

    private function logs()
    {
        return OpportunityLog::query()->where('event_type', 'plancher_plus_scan');
    }

    private function match(): TrackedMatch
    {
        return TrackedMatch::query()->create([
            'provider' => 'real',
            'provider_match_id' => '801',
            'home_team' => 'Arsenal',
            'away_team' => 'Dortmund',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array{0: string, 1: string, 2: int, 3: int, 4: int}  $live
     */
    private function advance(array $live): void
    {
        $this->live = $live;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(3));
        $this->scan();
    }

    private function scan(): void
    {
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
                $payload['response'][0]['team']['id'] = 8011;
                $payload['response'][1]['team']['id'] = 8012;

                return Http::response(json_encode($payload, JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/fixtures/events')) {
                return Http::response('{"errors":[],"response":[]}', 200, $headers);
            }

            if (str_contains($url, '/fixtures')) {
                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 801, 'date' => '2026-11-29T19:00:00+00:00', 'status' => ['short' => $this->live[0], 'long' => $this->live[1], 'elapsed' => $this->live[2]]],
                    'league' => ['id' => 2, 'name' => 'UEFA Champions League', 'season' => 2026],
                    'teams' => ['home' => ['id' => 8011, 'name' => 'Arsenal'], 'away' => ['id' => 8012, 'name' => 'Dortmund']],
                    'goals' => ['home' => $this->live[3], 'away' => $this->live[4]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            if (str_contains($url, '/odds/live')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $bet = (int) ($query['bet'] ?? 0);
                $values = $bet === 23
                    ? array_map(fn (string $score, string $odd): array => ['value' => $score, 'odd' => $odd, 'suspended' => false], array_keys($this->exactScores), $this->exactScores)
                    : array_map(fn (array $line): array => ['value' => $line[0], 'handicap' => $line[1], 'odd' => $line[2], 'suspended' => false], $this->lines[$bet] ?? []);

                return Http::response(json_encode(['errors' => [], 'response' => [[
                    'fixture' => ['id' => 801, 'status' => ['long' => $this->live[1], 'elapsed' => $this->live[2]]],
                    'status' => ['stopped' => $this->live[0] === 'HT', 'blocked' => false, 'finished' => false],
                    'teams' => ['home' => ['goals' => $this->live[3]], 'away' => ['goals' => $this->live[4]]],
                    'odds' => [['id' => $bet, 'name' => 'Marché '.$bet, 'values' => $values]],
                ]]], JSON_THROW_ON_ERROR), 200, $headers);
            }

            return Http::response('', 404);
        });
    }
}
