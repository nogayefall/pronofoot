<?php

namespace Tests\Feature;

use App\Models\OpportunityLog;
use App\Models\TrackedMatch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cartes du cockpit : données structurées de chaque alerte active (options et cotes de la base, minute, niveau, motif
 * du neutre retiré), pour ne plus afficher le texte brut du message Telegram.
 */
class DashboardAlertCardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_alerts_carry_their_options_level_and_the_reason_of_a_missing_neutral_bet(): void
    {
        config(['services.pronofoot.football_driver' => 'fake', 'services.pronofoot.odds_driver' => 'fake', 'services.pronofoot.fake_scenario' => 'baseline']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $match = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '195', 'home_team' => 'Sevilla', 'away_team' => 'Malaga', 'is_active' => true]);
        $snapshot = $match->snapshots()->create(['minute' => 48, 'home_score' => 2, 'away_score' => 1, 'statistics' => [], 'captured_at' => CarbonImmutable::now()]);
        $log = OpportunityLog::query()->create([
            'tracked_match_id' => $match->id, 'match_snapshot_id' => $snapshot->id, 'event_type' => 'evaluation', 'rule_id' => 'F162-Bis', 'selection' => 'home', 'decision' => 'alert',
            'confidence' => ['score' => 57.0, 'tier' => 'alerte_forte'],
            'reason' => 'Alerte Critique : une seule équipe en signal (domicile). Pari ciblé retiré : écart +1.55 supérieur à 0.50 (F121-G). Pari neutre Over 3.5 non affiché : ligne déjà posée sur ce match.',
            'evaluated_at' => CarbonImmutable::now(),
        ]);
        $alert = $log->alert()->create(['channel' => 'telegram', 'status' => 'sent', 'message' => ">>> ALERTE FORTE · confiance 57 % (seuil 55 %) <<<\nALERTE CRITIQUE · valable jusqu’à 21:23", 'expires_at' => CarbonImmutable::now()->addMinutes(15)]);
        $alert->options()->create(['position' => 1, 'type' => 'targeted', 'label' => 'Prochain but Sevilla', 'side' => 'home', 'score_key' => '3-1', 'odds' => 3.75, 'next_goal_odds' => 1.727, 'decision' => 'unset', 'outcome' => 'pending']);

        $card = $this->getJson(route('admin.api.dashboard'))->assertOk()->json('activeAlerts.0');

        $this->assertSame([$match->id, 'Sevilla', 'Malaga', 'F162-Bis', 'home', 48, '2-1', 'alerte_forte'], [$card['matchId'], $card['homeTeam'], $card['awayTeam'], $card['rule'], $card['selection'], $card['minute'], $card['score'], $card['confidenceTier']]);
        $this->assertEquals(57, $card['confidence']);
        $this->assertSame(['targeted', '3-1'], [$card['options'][0]['type'], $card['options'][0]['scoreKey']]);
        $this->assertEquals([3.75, 1.727], [$card['options'][0]['odds'], $card['options'][0]['nextGoalOdds']]);
        $this->assertSame('Over 3.5 non proposé : ligne déjà posée sur ce match', $card['neutralNote']);
        $this->assertSame('écart +1.55 supérieur à 0.50 (F121-G)', $card['withheldNote']);
    }
}
