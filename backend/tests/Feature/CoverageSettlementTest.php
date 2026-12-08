<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\BetCoverage;
use App\Models\OpportunityLog;
use App\Models\Setting;
use App\Models\TrackedMatch;
use App\Services\CoverageService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Couverture (document v2) : création selon les réglages et résultat à la fin du match (case gagnante, aucun but,
 * score hors liste, annulé), avec le gain net réel.
 */
class CoverageSettlementTest extends TestCase
{
    use RefreshDatabase;

    private TrackedMatch $match;

    protected function setUp(): void
    {
        parent::setUp();
        $this->match = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '77', 'home_team' => 'Al Hilal', 'away_team' => 'Al Ain', 'is_active' => true]);
    }

    public function test_al_hilal_next_goal_coverage_and_no_goal_loses_the_budget(): void
    {
        $alert = $this->targetedAlert();
        $coverage = app(CoverageService::class)->forTargetedAlert($alert, $this->match, null, 'home', ['home' => 1.575, 'away' => 5.65, 'none' => 3.72], 0, 0, 53);

        $this->assertSame([7800, 2200], collect($coverage->legs)->pluck('stake')->all());
        $this->assertSame([2285, 2430], collect($coverage->legs)->pluck('netIfWins')->all());
        $this->assertSame(['noGoalPercent' => 27, 'thresholdPercent' => 81, 'lossIfNone' => -10000], array_intersect_key(CoverageService::serialize($coverage), array_flip(['noGoalPercent', 'thresholdPercent', 'lossIfNone'])));

        $alert->options()->first()->forceFill(['outcome' => 'lost'])->save();
        app(CoverageService::class)->settleMatch($this->match, false, ['home' => 0, 'away' => 0, 'minute' => 90]);

        $this->assertSame(['lost', 'aucun_but', -10000], [$coverage->fresh()->outcome, $coverage->fresh()->winning_leg, $coverage->fresh()->net_result]);
    }

    public function test_the_chosen_team_scoring_wins_its_case_and_a_cancelled_match_costs_nothing(): void
    {
        $alert = $this->targetedAlert();
        $coverage = app(CoverageService::class)->forTargetedAlert($alert, $this->match, null, 'home', ['home' => 1.575, 'away' => 5.65, 'none' => 3.72], 0, 0, 53);
        $alert->options()->first()->forceFill(['outcome' => 'won'])->save();
        app(CoverageService::class)->settleMatch($this->match, false, ['home' => 1, 'away' => 0, 'minute' => 90]);
        $this->assertSame(['won', 'home', 2285], [$coverage->fresh()->outcome, $coverage->fresh()->winning_leg, $coverage->fresh()->net_result]);

        $other = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '78', 'home_team' => 'A', 'away_team' => 'B', 'is_active' => true]);
        $cancelled = app(CoverageService::class)->forTargetedAlert($this->targetedAlert($other), $other, null, 'away', ['home' => 2.0, 'away' => 3.0, 'none' => 5.0], 0, 0, 30);
        app(CoverageService::class)->settleMatch($other, true, null);
        $this->assertSame(['cancelled', 0], [$cancelled->fresh()->outcome, $cancelled->fresh()->net_result]);
    }

    public function test_no_market_or_disabled_setting_means_no_coverage(): void
    {
        $service = app(CoverageService::class);

        $this->assertNull($service->forTargetedAlert($this->targetedAlert(), $this->match, null, 'home', null, 0, 0, 20), 'Pas de marché prochain but : pas de repli sur le score exact.');
        $this->assertNull($service->forTargetedAlert($this->targetedAlert(), $this->match, null, 'home', ['home' => 1.6, 'away' => null, 'none' => 3.0], 0, 0, 20));

        Setting::query()->where('key', 'coverage.enabled')->update(['value' => '0']);
        $this->assertNull($service->forTargetedAlert($this->targetedAlert(), $this->match, null, 'home', ['home' => 1.6, 'away' => 5.0, 'none' => 3.0], 0, 0, 20));
        $this->assertSame(0, BetCoverage::query()->count());
    }

    public function test_huesca_end_of_match_scores_won_and_dfb_pokal_score_outside_the_list(): void
    {
        $service = app(CoverageService::class);
        $odds = ['2-2' => 2.9, '2-3' => 4.0, '3-2' => 5.5, '3-3' => 7.5];

        $huesca = $service->forScores('scores_fin', $this->match, null, null, null, $odds, 5, 2, 2, 61);
        $this->assertSame(['2-3' => 5800, '3-2' => 4200], collect($huesca->legs)->pluck('stake', 'key')->all());
        $this->assertNull($service->forScores('scores_fin', $this->match, null, null, null, $odds, 5, 2, 2, 62), 'Une seule couverture par match et par total.');

        $service->settleMatch($this->match, false, ['home' => 2, 'away' => 3, 'minute' => 90]);
        $this->assertSame(['won', '2-3', 13200], [$huesca->fresh()->outcome, $huesca->fresh()->winning_leg, $huesca->fresh()->net_result]);

        // DFB Pokal : couverture 2-3 / 3-2, final 3-3 → score hors liste, tout le budget est perdu.
        $pokal = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '79', 'home_team' => 'C', 'away_team' => 'D', 'is_active' => true]);
        $coverage = $service->forScores('scores_fin', $pokal, null, null, null, $odds, 5, 2, 2, 70);
        $service->settleMatch($pokal, false, ['home' => 3, 'away' => 3, 'minute' => 90]);
        $this->assertSame(['lost', 'hors_liste', -10000], [$coverage->fresh()->outcome, $coverage->fresh()->winning_leg, $coverage->fresh()->net_result]);
    }

    public function test_end_of_match_coverage_can_be_disabled_and_the_budget_and_rounding_follow_the_settings(): void
    {
        Setting::query()->where('key', 'coverage.budget')->update(['value' => '5000']);
        Setting::query()->where('key', 'coverage.rounding')->update(['value' => '100']);
        $coverage = app(CoverageService::class)->forScores('scores_mi_temps', $this->match, null, null, null, ['1-0' => 4.0, '0-1' => 8.0], 1, 0, 0, 45);
        $this->assertSame(['1-0' => 3300, '0-1' => 1700], collect($coverage->legs)->pluck('stake', 'key')->all());

        Setting::query()->where('key', 'coverage.end_of_match_enabled')->update(['value' => '0']);
        $this->assertNull(app(CoverageService::class)->forScores('scores_fin', $this->match, null, null, null, ['2-3' => 4.0, '3-2' => 5.5], 5, 2, 2, 61));
    }

    private function targetedAlert(?TrackedMatch $match = null): Alert
    {
        $match ??= $this->match;
        $log = OpportunityLog::query()->create(['tracked_match_id' => $match->id, 'event_type' => 'evaluation', 'rule_id' => 'F121-E1', 'selection' => 'home', 'decision' => 'alert', 'evaluated_at' => CarbonImmutable::now()]);
        $alert = $log->alert()->create(['channel' => 'telegram', 'status' => 'sent', 'message' => 'ALERTE CRITIQUE', 'expires_at' => CarbonImmutable::now()->addMinutes(15)]);
        $alert->options()->create(['position' => 1, 'type' => 'targeted', 'label' => 'Prochain but', 'side' => 'home', 'score_key' => '1-0', 'odds' => 3.10, 'decision' => 'unset', 'outcome' => 'pending']);

        return $alert->fresh('options');
    }
}
