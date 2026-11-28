<?php

namespace Tests\Unit;

use App\Rules\EngineResult;
use App\Rules\RuleConfiguration;
use App\Rules\RuleEngine;
use App\Rules\RuleInput;
use PHPUnit\Framework\TestCase;

/**
 * Section 8 (seuils du 28 novembre 2026) : sous 20 % de confiance, abstention ; de 20 à 30 %, neutre seul ; à partir de
 * 30 %, ciblé (si écart <= 0.50 et équipe sans carton rouge) + neutre ; et section 6 : le verrou F162-Bis après un but ne concerne que F162-Bis.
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

    public function test_confidence_bands_decide_between_abstention_neutral_only_and_targeted(): void
    {
        // Petit écart (+0.30) et baisse modérée : score 18 % (F121-C seul) → sous 20 %, abstention.
        $low = $this->decide(1, 0, ['1-0' => 2.92, '2-0' => 3.22, '1-1' => 8.50], ['home' => -1.0, 'away' => 0.0]);
        $this->assertFalse($low->shouldAlert);
        $this->assertStringStartsWith('Abstention : score de confiance 18,0 % inférieur à 20,0 % (seuil du pari neutre).', $low->reason);

        // Baisse de 6 % en plus : score 33 % → ciblé + neutre (écart +0.30).
        $high = $this->decide(1, 0, ['1-0' => 2.92, '2-0' => 3.22, '1-1' => 8.50], ['home' => -6.0, 'away' => 0.0]);
        $this->assertSame(['targeted', 'neutral'], array_column($high->options, 'type'));

        // Seuil du pari ciblé relevé à 34 % : 33 % donne le neutre seul, motif dans la justification.
        $middle = $this->decide(1, 0, ['1-0' => 2.92, '2-0' => 3.22, '1-1' => 8.50], ['home' => -6.0, 'away' => 0.0], $this->configuration(34.0));
        $this->assertNull($middle->selection);
        $this->assertStringContainsString('Pari ciblé retiré : score de confiance 33,0 % inférieur à 34,0 % (seuil du pari ciblé)', $middle->reason);

        $none = $this->decide(1, 0, ['1-0' => 2.92, '2-0' => 3.22, '1-1' => 8.50], ['home' => -1.0, 'away' => 0.0], new RuleConfiguration(targetedRequiresGapAndConfidence: true));
        $this->assertStringStartsWith('Abstention : score de confiance non calculé (seuil du pari neutre).', $none->reason);
    }

    public function test_the_thresholds_are_included(): void
    {
        $odds = ['1-0' => 2.92, '2-0' => 3.22, '1-1' => 8.50];
        $this->assertSame('home', $this->decide(1, 0, $odds, ['home' => -6.0, 'away' => 0.0], $this->configuration(33.0))->selection, '33 >= 33 : gardé.');
        $this->assertTrue($this->decide(1, 0, $odds, ['home' => -1.0, 'away' => 0.0], $this->configuration(30.0, 18.0))->shouldAlert, '18 >= 18 : neutre.');
    }

    public function test_a_team_with_a_red_card_is_never_the_target(): void
    {
        // Strasbourg à domicile avec un rouge : même avec un écart négatif et un bon score, neutre seul.
        $odds = ['1-0' => 3.00, '2-0' => 2.50, '1-1' => 8.00];
        $red = (new RuleEngine)->evaluate(
            new RuleInput(homeScore: 1, awayScore: 0, exactScoreOdds: $odds, vitalityScore: 70, sideOddsChangePercent: ['home' => -17.0, 'away' => 2.0], redCards: ['home' => 1, 'away' => 0]),
            $this->configuration(),
        );
        $this->assertNull($red->selection);
        $this->assertSame(['neutral'], array_column($red->options, 'type'));
        $this->assertStringContainsString('Pari ciblé retiré : l’équipe a reçu un carton rouge.', $red->reason);

        // Règle de la section 8 désactivée : le carton rouge s’applique quand même.
        $off = (new RuleEngine)->evaluate(
            new RuleInput(homeScore: 1, awayScore: 0, exactScoreOdds: $odds, vitalityScore: 70, sideOddsChangePercent: ['home' => -17.0, 'away' => 2.0], redCards: ['home' => 1, 'away' => 0]),
            new RuleConfiguration,
        );
        $this->assertNull($off->selection);

        $otherTeam = (new RuleEngine)->evaluate(
            new RuleInput(homeScore: 1, awayScore: 0, exactScoreOdds: $odds, vitalityScore: 70, sideOddsChangePercent: ['home' => -17.0, 'away' => 2.0], redCards: ['home' => 0, 'away' => 1]),
            $this->configuration(),
        );
        $this->assertSame('home', $otherTeam->selection, 'Le rouge de l’adversaire ne retire pas le ciblé.');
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
            $configuration ?? $this->configuration(),
        );
    }

    private function configuration(float $targeted = 30.0, float $neutral = 20.0): RuleConfiguration
    {
        return new RuleConfiguration(methodWeights: self::WEIGHTS, targetedRequiresGapAndConfidence: true, targetedMinimumConfidence: $targeted, neutralMinimumConfidence: $neutral);
    }
}
