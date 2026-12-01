<?php

namespace Tests\Feature;

use App\Jobs\SendAlertNotification;
use App\Models\Alert;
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
 * Module Plancher+ pendant le scan réel (annexe « Quoi coder v3 », sections 1 à 5) : scan de départ, suivi toutes les
 * 5 minutes de jeu, pause, Journal et alerte « PLANCHER+ » séparés du Plancher, pas de doublon sur une ligne, coût en
 * requêtes, résultat automatique et comparaison avec le Plancher dans Statistiques.
 */
class GoalFloorPlusScanTest extends TestCase
{
    use RefreshDatabase;

    /** Arsenal – Dortmund, 5e, 0-0 (document v3, section 4). */
    private const ARSENAL = ['0-0' => '9.00', '1-0' => '7.00', '2-0' => '7.00', '1-1' => '8.00', '2-1' => '8.00', '0-1' => '8.50'];

    /** @var array{0: string, 1: string, 2: int, 3: int, 4: int} Statut court, long, minute, score domicile, extérieur. */
    private array $live = ['1H', 'First Half', 5, 0, 0];

    /** @var array<string, string> */
    private array $exactScores = self::ARSENAL;

    /** @var array<int, list<array{0: string, 1: string, 2: string}>> Valeurs Over/Under par pari (25, 36). */
    private array $lines = [
        25 => [['Over', '1.5', '1.236'], ['Over', '2.5', '2.10'], ['Under', '2.5', '2.16'], ['Under', '1.5', '3.40']],
        36 => [['Over', '2.5', '2.12'], ['Under', '2.5', '1.70']],
    ];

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

    public function test_follow_up_scans_are_off_by_default_departure_and_pause_remain(): void
    {
        $this->plancherOff();
        $match = $this->match();

        $this->scan();
        $this->advance(['1H', 'First Half', 10, 0, 0]);
        $this->advance(['1H', 'First Half', 30, 0, 0]);
        $this->assertSame(['depart'], $this->logs()->get()->map(fn ($log) => $log->plancher['scan'])->all(), 'Suivi désactivé (1er décembre 2026) : aucun scan entre le départ et la pause.');
        $this->assertSame(1, $this->requests('bet=25'));

        $this->advance(['HT', 'Halftime', 45, 0, 0]);
        $this->advance(['2H', 'Second Half', 60, 0, 0]);
        $this->assertSame(['depart', 'pause'], $this->logs()->get()->map(fn ($log) => $log->plancher['scan'])->all());
        $this->assertSame(2, $this->requests('bet=25'), 'Départ et pause : 2 passages, 4 requêtes Over/Under.');
        $this->assertSame(2, $match->fresh()->plancher_plus['reference']);
    }

    public function test_from_three_goals_the_pause_scan_ignores_t_u_and_says_so(): void
    {
        $this->plancherOff();
        $this->match();
        $this->exactScores = ['2-1' => '3.00', '3-1' => '5.00', '2-2' => '6.00', '3-2' => '8.00', '4-1' => '13.00'];
        $this->lines = [25 => [['Over', '4.5', '2.40'], ['Under', '4.5', '1.30']], 36 => []];
        $this->live = ['HT', 'Halftime', 45, 2, 1];

        $this->scan();

        $log = $this->logs()->sole();
        $this->assertSame([5, 4, true, 5, 'Over 4.5'], [$log->plancher['tp'], $log->plancher['tu'], $log->plancher['tuIgnored'], $log->plancher['n'], $log->suggested_action]);
        $this->assertStringContainsString('T_U ignoré (3 buts ou plus) ; N 5 (T_P seul)', $log->reason);
        $this->assertStringContainsString("T_U ignoré (3 buts ou plus) : N = T_P seul.\nPari central : Over 4.5 @2.40", $log->alert->message);
    }

    public function test_departure_scan_then_follow_up_every_five_minutes_without_posting_a_line_twice(): void
    {
        $this->plancherOff();
        Setting::query()->where('key', 'plancher_plus.scan_suivi_enabled')->update(['value' => '1']);
        $match = $this->match();

        // 5e, 0-0 : T_P 3, T_U 2 (Under 2.5 à 2.16), N 2 → Over 1.5 @1.236 (valeur faible). Under de bet 25 avant bet 36.
        $this->scan();
        $depart = $this->logs()->sole();
        $this->assertSame(['Plancher+', 'alert', 'Over 1.5'], [$depart->rule_id, $depart->decision, $depart->suggested_action]);
        $this->assertSame(['Plancher+', 'depart', 3, 1, 2, 2.16, 2, 'proposer'], [
            $depart->plancher['mode'], $depart->plancher['scan'], $depart->plancher['tp'], $depart->plancher['tpCount'],
            $depart->plancher['tu'], $depart->plancher['underOdds'], $depart->plancher['n'], $depart->plancher['action'],
        ]);
        $this->assertStringContainsString('T_P 3 (1 score à ce total) ; T_U 2 (Under 2.5 à 2.16, échelle A) ; N 2 ; action : proposer ; pari central Over 1.5 @1.236 (valeur faible).', $depart->reason);
        $alert = $depart->alert;
        $this->assertNull($alert->expires_at);
        $this->assertSame([['plancher_plus_central', 'Plancher+ central', 'Over 1.5', 1.236]], $alert->options->map(fn ($option): array => [$option->type, $option->label, $option->line, $option->odds])->all());
        $this->assertStringContainsString("PLANCHER+ · scan de départ\nArsenal - Dortmund  0-0  5'\nT_P 3 · T_U 2 (Under 2.5 à 2.16) · N = 2\nPari central : Over 1.5 @1.236 (valeur faible)", $alert->message);
        Queue::assertPushed(SendAlertNotification::class, fn (SendAlertNotification $job): bool => $job->alertId === $alert->id);
        $this->assertSame(['lastMinute' => 5, 'reference' => 2], array_intersect_key($match->fresh()->plancher_plus, ['lastMinute' => 1, 'reference' => 1]));
        $this->assertSame([1, 1], [$this->requests('bet=25'), $this->requests('bet=36')], 'Un scan : 2 requêtes de lignes Over/Under.');

        // 8e : pas encore 5 minutes de jeu, aucun scan ni requête de lignes.
        $this->advance(['1H', 'First Half', 8, 0, 0]);
        $this->assertSame(1, $this->logs()->count());
        $this->assertSame(1, $this->requests('bet=25'));

        // 10e : suivi, même N → confirmer ; Over 1.5 déjà posé, pas de nouvelle alerte.
        $this->advance(['1H', 'First Half', 10, 0, 0]);
        $follow = $this->logs()->latest('id')->first();
        $this->assertSame(['suivi', 'confirmer', 'no_alert', 'ligne déjà posée'], [$follow->plancher['scan'], $follow->plancher['action'], $follow->decision, $follow->plancher['skipped']['reason']]);
        $this->assertSame(1, Alert::query()->count());

        // 15e : but (1-0), suivi dû. Pas de scan au relevé du but ; l’alerte Plancher+ reste valable.
        $this->exactScores = ['1-0' => '3.50', '2-0' => '5.00', '1-1' => '6.00', '2-1' => '7.50', '3-1' => '12.00'];
        $this->lines = [25 => [['Over', '2.5', '1.62'], ['Under', '4.5', '1.50']], 36 => []];
        $this->advance(['1H', 'First Half', 15, 1, 0]);
        $this->assertSame(2, $this->logs()->count());
        $this->assertSame('queued', $alert->fresh()->status);

        // 16e, 1-0 : T_P 3, T_U 1 + 2 (Under 4.5 à 1.50, échelle B) = 3 → N 3 ≠ 2 → nouvelle suggestion Over 2.5.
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

        $this->assertSame([1, 1], [$this->requests('bet=25'), $this->requests('bet=36')], 'Départ Plancher et départ Plancher+ au même passage : mêmes requêtes.');
        $this->assertSame(1, OpportunityLog::query()->where('event_type', 'plancher_scan')->count());
        $this->assertSame(1, $this->logs()->count());
        $plancher = OpportunityLog::query()->where('event_type', 'plancher_scan')->sole();
        $this->assertSame(['plancher_central', 'plancher_prudent'], $plancher->alert->options->pluck('type')->all(), 'Plancher : Over 2.5 et Over 1.5.');
        $this->assertSame('Over 1.5', $this->logs()->sole()->alert->options->sole()->line, 'Plancher+ pose sa ligne même si le Plancher l’a déjà proposée : deux modules comparés.');
    }

    public function test_without_under_odds_the_plancher_reading_is_used_alone_and_written_to_the_journal(): void
    {
        $this->plancherOff();
        $this->lines = [25 => [['Over', '2.5', '1.95']], 36 => []];
        $this->match();

        $this->scan();

        $log = $this->logs()->sole();
        $this->assertSame([3, null, 3, true, ['T_U']], [$log->plancher['tp'], $log->plancher['tu'], $log->plancher['n'], $log->plancher['singleReading'], $log->plancher['missing']]);
        $this->assertStringContainsString('T_U absent (pas de cote Under 2.5) ; N 3 (lecture unique)', $log->reason);
        $this->assertStringContainsString('Lecture unique : pas de cote Under 2.5.', $log->alert->message);
    }

    public function test_the_pause_scan_adds_one_more_goal_and_the_bet_is_settled_and_compared(): void
    {
        $this->plancherOff();
        Setting::query()->where('key', 'plancher_plus.notify')->update(['value' => '0']);
        // Marseille – Le Mans, pause 2-0 (document v3) : N_dép supposé 2.
        $match = $this->match();
        $match->forceFill(['plancher_plus' => ['depart' => '2026-11-29T19:05:00+00:00', 'lastMinute' => 40, 'reference' => 2]])->save();
        $this->exactScores = ['2-0' => '3.00', '2-1' => '5.00', '3-0' => '5.50', '3-1' => '8.00', '4-0' => '11.00'];
        $this->lines = [25 => [['Over', '2.5', '1.17'], ['Under', '4.5', '1.30']], 36 => []];
        $this->live = ['HT', 'Halftime', 45, 2, 0];

        $this->scan();

        $log = $this->logs()->sole();
        $this->assertSame(['pause', 'un but de plus', 4, 3, 3, 'Over 2.5'], [$log->plancher['scan'], $log->plancher['action'], $log->plancher['tp'], $log->plancher['tu'], $log->plancher['n'], $log->suggested_action]);
        $this->assertSame('silent', $log->alert->status, 'Telegram désactivé : Journal seulement.');
        Queue::assertNotPushed(SendAlertNotification::class);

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
        $this->assertSame(0, $this->requests('bet=25'));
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
