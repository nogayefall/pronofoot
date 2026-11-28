<?php

namespace Tests\Unit;

use App\Rules\EngineResult;
use App\Rules\RuleConfiguration;
use App\Rules\RuleEngine;
use App\Rules\RuleInput;
use PHPUnit\Framework\TestCase;

/**
 * Annexe « Quoi coder v3 », section 8 : pari ciblé seulement si écart <= 0.50 ET score de confiance >= seuil (55 %) ;
 * pari neutre indépendant ; et section 6 : le verrou F162-Bis après un but ne concerne que F162-Bis.
 */
class TargetedGateTest extends TestCase
{
    private const WEIGHTS = ['F121-E1' => 25, 'F121-C' => 20, 'F162-Bis' => 20, 'F121-D' => 15, 'F121-E2' => 10, 'F121-C.2' => 10];

    public function test_targeted_bet_needs_a_small_gap_and_enough_confidence(): void
    {
        // Brentford – Everton : écart −0.50, baisse de 17 % (F162-Bis 95) : score (95 × 25 + 90 × 20 + 95 × 20) / 100 = 60.8.
        $kept = $this->decide(1, 0, ['1-0' => 3.00, '2-0' => 2.50, '1-1' => 8.00], ['home' => -17.0, 'away' => 2.0]);
        $this->assertSame('home', $kept->selection);
        $this->assertSame(['targeted', 'neutral'], array_column($kept->options, 'type'));
        $this->assertGreaterThanOrEqual(55.0, $kept->convergenceScore);

        // Leipzig 77' : écart +1.20 → neutre seul, motif dans la justification.
        $gap = $this->decide(2, 1, ['2-1' => 2.00, '3-1' => 3.20, '2-2' => 7.50], ['home' => -17.0, 'away' => 15.4]);
        $this->assertTrue($gap->shouldAlert);
        $this->assertNull($gap->selection);
        $this->assertSame('Over 3.5 buts', $gap->suggestedAction);
        $this->assertSame(['neutral'], array_column($gap->options, 'type'));
        $this->assertStringContainsString('Pari ciblé retiré : écart +1.20 supérieur à 0.50 (F121-G)', $gap->reason);
        $this->assertSame('targeted_gate', last($gap->steps)['step']);
    }

    public function test_low_or_missing_confidence_keeps_only_the_neutral_bet(): void
    {
        // Petit écart (+0.30) mais baisse modérée : score 37.0 < 55.
        $low = $this->decide(1, 0, ['1-0' => 2.92, '2-0' => 3.22, '1-1' => 8.50], ['home' => -1.0, 'away' => 0.0]);
        $this->assertNull($low->selection);
        $this->assertStringContainsString('score de confiance', $low->reason);
        $this->assertStringContainsString('inférieur à 55,0 %', $low->reason);

        $none = $this->decide(1, 0, ['1-0' => 2.92, '2-0' => 3.22, '1-1' => 8.50], ['home' => -1.0, 'away' => 0.0], new RuleConfiguration(targetedRequiresGapAndConfidence: true));
        $this->assertStringContainsString('score de confiance non calculé', $none->reason);
    }

    public function test_the_threshold_is_included_and_follows_the_profile(): void
    {
        $odds = ['1-0' => 3.00, '2-0' => 2.50, '1-1' => 8.00];
        $this->assertSame('home', $this->decide(1, 0, $odds, ['home' => -17.0, 'away' => 2.0], $this->configuration(60.8))->selection, '60.8 >= 60.8 : gardé.');
        $this->assertNull($this->decide(1, 0, $odds, ['home' => -17.0, 'away' => 2.0], $this->configuration(61.0))->selection);
    }

    public function test_two_teams_in_signal_keep_the_neutral_bet_alone(): void
    {
        $both = $this->decide(1, 1, ['1-1' => 3.00, '2-1' => 2.80, '1-2' => 3.30], ['home' => -1.0, 'away' => -7.0]);
        $this->assertNull($both->selection);
        $this->assertSame(['neutral'], array_column($both->options, 'type'));
    }

    public function test_after_a_goal_only_the_locked_team_can_get_a_strong_drop_signal(): void
    {
        $odds = ['2-1' => 2.00, '3-1' => 3.20, '2-2' => 2.40];
        $lock = ['status' => 'premiere_suggestion', 'signal' => 'away', 'label' => 'première suggestion : extérieur (−10 %)', 'locked' => 'away'];

        // Hors fenêtre : l’équipe verrouillée a un signal F162-Bis ; la baisse de 2 minutes de l’autre équipe n’en donne pas.
        $result = $this->decide(2, 1, $odds, ['home' => -20.0, 'away' => 0.0], new RuleConfiguration, $lock);
        $this->assertSame('away', $result->selection);
        $this->assertSame('F162-Bis', $result->decisiveRule);
        $this->assertStringContainsString('verrou F162-Bis après un but : première suggestion : extérieur', $result->reason);
        $this->assertStringContainsString('Verrou F162-Bis : première suggestion', $result->reason);

        // Opposition : aucune baisse ne donne de signal F162-Bis ; F121-E1 (écart négatif) reste géré comme avant.
        $opposition = ['status' => 'opposition', 'signal' => null, 'label' => 'opposition : domicile baisse', 'locked' => 'away'];
        $negative = $this->decide(2, 1, ['2-1' => 3.00, '3-1' => 2.90, '2-2' => 9.00], ['home' => -20.0, 'away' => 0.0], new RuleConfiguration, $opposition);
        $this->assertSame(['F121-E1', 'home'], [$negative->decisiveRule, $negative->selection]);

        // Dans la fenêtre de 2 minutes : seul le verrou décide F162-Bis.
        $window = (new RuleEngine)->evaluate(
            new RuleInput(homeScore: 2, awayScore: 1, exactScoreOdds: $odds, vitalityScore: 70, sidePostGoal: [
                'home' => ['phase' => RuleInput::POST_GOAL_WINDOW, 'change' => -20.0],
                'away' => ['phase' => RuleInput::POST_GOAL_WINDOW, 'change' => -10.0],
            ], f162Lock: $lock),
            new RuleConfiguration,
        );
        $this->assertSame(['F162-Bis', 'away'], [$window->decisiveRule, $window->selection]);
    }

    /**
     * @param  array<string, float>  $odds
     * @param  array{home: float|null, away: float|null}  $changes
     * @param  array<string, mixed>|null  $lock
     */
    private function decide(int $home, int $away, array $odds, array $changes, ?RuleConfiguration $configuration = null, ?array $lock = null): EngineResult
    {
        return (new RuleEngine)->evaluate(
            new RuleInput(homeScore: $home, awayScore: $away, exactScoreOdds: $odds, vitalityScore: 70, sideOddsChangePercent: $changes, f162Lock: $lock),
            $configuration ?? $this->configuration(55.0),
        );
    }

    private function configuration(float $threshold): RuleConfiguration
    {
        return new RuleConfiguration(minimumConvergenceScore: $threshold, methodWeights: self::WEIGHTS, targetedRequiresGapAndConfidence: true);
    }
}
