<?php

namespace Tests\Unit;

use App\Rules\GoalFloorPlus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Module Plancher+ (annexe « Quoi coder v5 », sections 2 à 7) : régimes, plafond (lignes Under et Totaux d’équipe),
 * T_P soutenu par 2 scores, T_U au premier chiffre de l’Under 2.5, N = min(T_P, T_U, plafond) et les cinq cas de la
 * pause. Les exemples du document doivent donner exactement les valeurs de ses tableaux.
 */
class GoalFloorPlusTest extends TestCase
{
    public function test_provisional_scales_include_their_bounds(): void
    {
        $this->assertSame([1, 2, 3, 4], array_map(fn (float $odds): int => GoalFloorPlus::scale($odds, GoalFloorPlus::SCALE_B), [1.34, 1.35, 2.00, 3.00]));
        // Totaux d’équipe : 1.20 et 1.25 → 1 ; 1.47 → 2 ; 1.72 → 3 ; 2.00 → 4 (lectures du document).
        $this->assertSame([1, 1, 2, 2, 3, 4], array_map(fn (float $odds): int => GoalFloorPlus::scale($odds, GoalFloorPlus::TEAM_TOTAL_SCALE), [1.20, 1.25, 1.40, 1.47, 1.72, 2.00]));
    }

    public function test_t_u_at_nil_nil_is_the_first_digit_of_the_under_two_and_a_half(): void
    {
        $module = new GoalFloorPlus;

        $this->assertSame([1, 2, 3, 1], array_map(fn (float $odds): ?int => $module->consensus(0, 0, [], ['2.5' => $odds])['tu'], [1.98, 2.16, 3.545, 1.30]));
        $this->assertSame([2, 'premier chiffre'], [$module->consensus(0, 0, [], ['2.5' => 1.98])['oldScaleA'], $module->consensus(0, 0, [], ['2.5' => 1.98])['scale']], 'Ancienne échelle A gardée en colonne de test.');
    }

    public function test_regimes_from_the_over_two_and_a_half_at_nil_nil_only(): void
    {
        $module = new GoalFloorPlus;

        $this->assertSame(
            ['festival', 'maîtrisé', 'maîtrisé', 'zone grise', 'zone grise', 'fermé'],
            array_map(fn (float $odds): ?string => $module->regime($odds, 0), [1.39, 1.40, 1.60, 1.61, 1.70, 1.71]),
        );
        $this->assertNull($module->regime(1.225, 2), 'Getafe à 0-2 : l’Over 2.5 dépend du score, pas de régime.');
        $this->assertNull($module->regime(null, 0));
    }

    /**
     * Section 7 : plafond de départ sur les relevés d’avant-match.
     *
     * @return array<string, array{0: float, 1: array<string, float>, 2: string, 3: int|null, 4: string|null}>
     */
    public static function ceilingExamples(): array
    {
        return [
            'Venezia–Bologna' => [2.309, ['3.5' => 1.234, '4.5' => 1.053], 'fermé', 3, 'Under 3.5'],
            'Arsenal–Dortmund' => [1.81, ['3.5' => 1.428, '4.5' => 1.149], 'fermé', 4, 'Under 4.5'],
            'Brentford–Everton' => [1.886, ['3.5' => 1.389, '4.5' => 1.123], 'fermé', 4, 'Under 4.5'],
            'Paris FC–Angers' => [1.768, ['3.5' => 1.449, '4.5' => 1.149], 'fermé', 4, 'Under 4.5'],
            'Brest–Paris FC' => [1.96, ['3.5' => 1.351, '4.5' => 1.111], 'fermé', 4, 'Under 4.5'],
            'Levante–Elche' => [1.734, ['3.5' => 1.492, '4.5' => 1.176], 'fermé', 4, 'Under 4.5'],
            'Forest–Chelsea' => [1.825, ['3.5' => 1.428, '4.5' => 1.143], 'fermé', 4, 'Under 4.5'],
            'Man City–Napoli' => [1.294, ['3.5' => 2.174, '4.5' => 1.515], 'festival', null, null],
            'Levante–Racing (Under 5.5 non relevé)' => [1.449, ['3.5' => 1.786, '4.5' => 1.316], 'maîtrisé', null, null],
            'Monza–Fiorentina' => [1.631, ['3.5' => 1.5625, '4.5' => 1.205], 'zone grise', null, null],
        ];
    }

    /**
     * @param  array<string, float>  $under
     */
    #[DataProvider('ceilingExamples')]
    public function test_the_departure_ceiling_of_the_document(float $over25, array $under, string $regime, ?int $ceiling, ?string $source): void
    {
        $module = new GoalFloorPlus;
        $read = $module->regime($over25, 0);
        $result = $module->ceiling($read, $under, [], 0);

        $this->assertSame([$regime, $ceiling, $source], [$read, $result['ceiling'], $result['source']]);
        $this->assertSame('ignoré : cote Under 2.5 des deux équipes absente', $result['teamControl']);
    }

    public function test_the_controlled_regime_uses_the_under_five_and_a_half_when_the_under_four_and_a_half_is_weak(): void
    {
        $result = (new GoalFloorPlus)->ceiling('maîtrisé', ['4.5' => 1.316, '5.5' => 1.111], [], 0);

        $this->assertSame([5, 'Under 5.5', false], [$result['ceiling'], $result['source'], $result['ceilingFourValidated']]);
        $this->assertSame(80.0, (new GoalFloorPlus)->ceiling('fermé', ['3.5' => 1.25], [], 0)['under']['3.5']['percent'], '1/1.25 = 80 % : validée (80 % inclus).');
        $this->assertSame(3, (new GoalFloorPlus)->ceiling('fermé', ['3.5' => 1.25], [], 0)['ceiling']);
    }

    /**
     * Section 6 : exemples réels (T_P, T_U, N et pari). Brest–Paris FC (cote non relevée) a son propre test.
     *
     * @return array<string, array{0: int, 1: int, 2: array<string, float>, 3: array<string, float>, 4: array<string, float>, 5: int|null, 6: int, 7: int, 8: string, 9: float, 10: bool}>
     */
    public static function documentExamples(): array
    {
        return [
            'Arsenal–Dortmund, 5e (0-0)' => [0, 0, ['0-0' => 9.0, '1-0' => 7.0, '2-0' => 7.0, '1-1' => 8.0, '2-1' => 8.0], ['2.5' => 2.16], ['1.5' => 1.236], 2, 2, 2, 'Over 1.5', 1.236, true],
            'Brentford–Everton, 5e (0-0)' => [0, 0, ['0-0' => 6.5, '1-0' => 5.0, '1-1' => 7.5], ['2.5' => 2.061], ['1.5' => 1.254], null, 2, 2, 'Over 1.5', 1.254, false],
            'Man City–Napoli, 5e (0-0)' => [0, 0, ['0-0' => 9.0, '1-1' => 10.0], ['2.5' => 3.545], ['2.5' => 1.294], null, 3, 3, 'Over 2.5', 1.294, false],
            'Paris FC–Angers, 11e (0-0)' => [0, 0, ['0-0' => 7.0, '1-0' => 6.0, '2-0' => 6.0, '3-0' => 8.0, '0-1' => 8.5], ['2.5' => 2.13], ['1.5' => 1.225], null, 2, 2, 'Over 1.5', 1.225, true],
            'Anderlecht–OHL, pause (0-0)' => [0, 0, ['0-0' => 3.2, '1-0' => 4.0, '1-1' => 7.5, '2-0' => 8.0], ['2.5' => 1.312], ['0.5' => 1.155], 2, 1, 1, 'Over 0.5', 1.155, true],
            'Chicago–Charlotte, pause (0-0)' => [0, 0, ['0-0' => 4.0, '1-0' => 4.5, '0-1' => 5.0, '1-1' => 7.0, '2-0' => 8.0], ['2.5' => 1.49], ['0.5' => 1.10], 2, 1, 1, 'Over 0.5', 1.10, true],
            'Pachuca–Toluca, pause (0-0)' => [0, 0, ['0-0' => 4.2, '1-0' => 4.8, '0-1' => 5.5, '1-1' => 6.5], ['2.5' => 1.445], ['0.5' => 1.104], 1, 1, 1, 'Over 0.5', 1.104, true],
            'Marseille–Le Mans, pause (2-0)' => [2, 0, ['2-0' => 3.0, '2-1' => 6.0, '3-0' => 4.75, '3-1' => 6.0, '1-0' => 2.0], ['4.5' => 1.3], ['2.5' => 1.17], 3, 3, 3, 'Over 2.5', 1.17, true],
            'Miami–Columbus, 53e (0-2)' => [0, 2, ['0-2' => 9.5, '1-2' => 11.0], ['4.5' => 1.225], ['2.5' => 1.24], null, 3, 3, 'Over 2.5', 1.24, true],
            'Konyaspor–Besiktas, 61e (1-2)' => [1, 2, ['1-2' => 6.0, '2-2' => 5.5, '1-3' => 6.5, '2-3' => 8.0, '3-3' => 15.0], ['4.5' => 1.49], ['3.5' => 1.31], 4, 5, 4, 'Over 3.5', 1.31, false],
            'Forest–Chelsea, avant match' => [0, 0, ['1-1' => 6.5, '1-0' => 8.5], ['2.5' => 2.14], ['1.5' => 1.237], null, 2, 2, 'Over 1.5', 1.237, true],
            'Levante–Racing, avant match' => [0, 0, ['1-1' => 7.0], ['2.5' => 2.745], ['1.5' => 1.117], null, 2, 2, 'Over 1.5', 1.117, true],
            'Venezia–Bologna, avant match' => [0, 0, ['1-1' => 5.5, '0-1' => 7.0, '1-0' => 7.5, '0-0' => 8.0], ['2.5' => 1.717], ['0.5' => 1.041], 1, 1, 1, 'Over 0.5', 1.041, true],
        ];
    }

    /**
     * @param  array<string, float>  $exact
     * @param  array<string, float>  $under
     * @param  array<string, float>  $over
     */
    #[DataProvider('documentExamples')]
    public function test_the_real_examples_of_the_document(int $home, int $away, array $exact, array $under, array $over, ?int $tp, int $tu, int $n, string $bet, float $odds, bool $lowValue): void
    {
        $scan = (new GoalFloorPlus)->scan($home, $away, null, $exact, $under, $over, []);

        $this->assertSame([$tp, $tu, $n], [$scan['tp'], $scan['tu'], $scan['n']]);
        $this->assertSame(GoalFloorPlus::PROPOSE, $scan['action']);
        $this->assertSame(['type' => 'central', 'line' => $n - 0.5, 'bet' => $bet, 'odds' => $odds, 'lowValue' => $lowValue], $scan['proposal']);
        $this->assertSame($tp === null, $scan['singleReading'], 'T_P absent : lecture unique (T_U seul).');
        $this->assertFalse($scan['capped']);
    }

    public function test_venezia_bologna_step_by_step_the_only_loss(): void
    {
        $module = new GoalFloorPlus;
        $ceiling = $module->ceiling($module->regime(2.309, 0), ['3.5' => 1.234, '4.5' => 1.053], [], 0);
        $scan = $module->scan(0, 0, null, ['1-1' => 5.5, '0-1' => 7.0, '1-0' => 7.5, '0-0' => 8.0], ['2.5' => 1.717], ['0.5' => 1.041], [], $ceiling['ceiling']);

        $this->assertSame([0 => 1, 1 => 2, 2 => 1], $scan['totals'], 'Total 2 par 1-1 seul ; total 1 par 0-1 et 1-0 ; total 0 par 0-0 seul.');
        $this->assertSame([1, 2, 2, true], [$scan['tp'], $scan['tpCount'], $scan['possible'], $scan['butPossible']], 'Le total 2 est « possible 50 % », jamais parié.');
        $this->assertSame([1, 1, 3, false], [$scan['tu'], $scan['n'], $scan['ceiling'], $scan['capped']]);
        $this->assertSame(['odds' => 8.0, 'atMostLimit' => true], $scan['zeroZero'], 'Hypothèse « 0-0 ≤ 8.00 » : oui à Venezia, fini 0-0.');
        $this->assertSame('Over 0.5', $scan['proposal']['bet']);
    }

    public function test_brest_paris_fc_step_by_step(): void
    {
        $module = new GoalFloorPlus;
        $ceiling = $module->ceiling($module->regime(1.96, 0), ['3.5' => 1.351, '4.5' => 1.111], [], 0);
        $scan = $module->scan(0, 0, null, ['1-1' => 6.0, '0-1' => 8.0, '1-2' => 8.0], ['2.5' => 1.98], [], [], $ceiling['ceiling']);

        $this->assertSame([null, 3, 1, 1, 4], [$scan['tp'], $scan['possible'], $scan['tu'], $scan['n'], $scan['ceiling']], 'Trois totaux à un seul score : T_P absent ; Under 2.5 à 1.98 → T_U = 1.');
        $this->assertSame(2, $scan['oldScaleA'], 'Avec l’ancienne échelle, T_U = 2 : ce match était perdu.');
        $this->assertSame([GoalFloorPlus::PROPOSE, 'Over 0.5', 'cote absente ou verrouillée'], [$scan['action'], $scan['skipped']['bet'], $scan['skipped']['reason']]);
    }

    public function test_man_city_napoli_festival_has_no_ceiling(): void
    {
        $module = new GoalFloorPlus;
        $ceiling = $module->ceiling($module->regime(1.294, 0), ['3.5' => 2.174, '4.5' => 1.515], [], 0);
        $scan = $module->scan(0, 0, null, ['0-0' => 9.0], ['2.5' => 3.545], ['2.5' => 1.294], [], $ceiling['ceiling']);

        $this->assertSame([null, null, 3, 3, 'Over 2.5'], [$ceiling['ceiling'], $scan['tp'], $scan['tu'], $scan['n'], $scan['proposal']['bet']]);
        $this->assertTrue($ceiling['threeGoalsPossible'], 'Under 3.5 à 46 % : 3 buts possibles.');
    }

    public function test_huesca_girona_two_two_at_sixty_one_minutes(): void
    {
        $scan = (new GoalFloorPlus)->scan(2, 2, null, ['2-2' => 2.66, '2-3' => 4.0, '3-2' => 5.5, '3-3' => 7.5], ['4.5' => 2.66], ['4.5' => 1.44, '5.5' => 2.805], []);

        $this->assertSame([5, 2, 6, true], [$scan['tp'], $scan['tpCount'], $scan['possible'], $scan['butPossible']], 'Total 5 confirmé deux fois ; 6 par 3-3 seul (50 %).');
        $this->assertSame([7, 5, 'Over 4.5', 1.44], [$scan['tu'], $scan['n'], $scan['proposal']['bet'], $scan['proposal']['odds']], 'Pas l’Over 5.5 à 2.805 (perdu).');
    }

    public function test_the_five_pause_cases(): void
    {
        $module = new GoalFloorPlus;

        // Marseille 2-0 : N_dép supposé 2, g = 2, N' = 3 → un but de plus, Over 2.5 @1.17.
        $marseille = $module->scan(2, 0, 2, ['2-1' => 6.0, '3-0' => 4.75, '3-1' => 6.0], ['4.5' => 1.3], ['2.5' => 1.17], [1.5]);
        $this->assertSame([GoalFloorPlus::ONE_MORE_GOAL, 3, 'Over 2.5', 1.17], [$marseille['action'], $marseille['n'], $marseille['proposal']['bet'], $marseille['proposal']['odds']]);

        // Pachuca : N = 1 au départ et à la pause → confirmer, Over 0.5 déjà posé.
        $pachuca = $module->scan(0, 0, 1, ['0-0' => 4.2, '1-0' => 4.8, '0-1' => 5.5, '1-1' => 6.5], ['2.5' => 1.445], ['0.5' => 1.104], [0.5]);
        $this->assertSame([GoalFloorPlus::CONFIRM, null, 'ligne déjà posée'], [$pachuca['action'], $pachuca['proposal'], $pachuca['skipped']['reason']]);

        // Anderlecht : N_dép supposé 2, N' = 1 → nouvelle suggestion Over 0.5 @1.155.
        $anderlecht = $module->scan(0, 0, 2, ['0-0' => 3.2, '1-0' => 4.0, '1-1' => 7.5, '2-0' => 8.0], ['2.5' => 1.312], ['0.5' => 1.155], [1.5]);
        $this->assertSame([GoalFloorPlus::NEW_SUGGESTION, 'Over 0.5', 1.155], [$anderlecht['action'], $anderlecht['proposal']['bet'], $anderlecht['proposal']['odds']]);

        // g >= N_dép et plus rien de restant : rien.
        $nothing = $module->scan(2, 0, 2, ['2-0' => 1.8, '2-1' => 6.0], [], ['2.5' => 2.4], [1.5]);
        $this->assertSame([GoalFloorPlus::NOTHING, null, null], [$nothing['action'], $nothing['proposal'], $nothing['skipped']]);

        // Cas construit 2 : plafond 4, 2-2 à la mi-temps → rien (plafond atteint), alors que sans plafond : Over 4.5.
        $exact = ['2-2' => 2.5, '3-2' => 4.5, '2-3' => 5.0];
        $this->assertSame([GoalFloorPlus::ONE_MORE_GOAL, 'Over 4.5'], [$module->scan(2, 2, 3, $exact, ['4.5' => 2.2], ['4.5' => 1.9], [])['action'], $module->scan(2, 2, 3, $exact, ['4.5' => 2.2], ['4.5' => 1.9], [])['proposal']['bet']]);
        $capped = $module->scan(2, 2, 3, $exact, ['4.5' => 2.2], ['4.5' => 1.9], [], 4);
        $this->assertSame([GoalFloorPlus::CEILING_REACHED, null, null], [$capped['action'], $capped['proposal'], $capped['skipped']]);
    }

    public function test_constructed_case_one_the_ceiling_cuts_the_sixty_minute_trap(): void
    {
        $module = new GoalFloorPlus;
        $exact = ['3-0' => 2.0, '4-0' => 5.0, '3-1' => 6.0, '5-0' => 6.5, '4-1' => 7.5];
        $over = ['3.5' => 1.35, '4.5' => 2.1];

        $free = $module->scan(3, 0, null, $exact, ['4.5' => 1.9], $over, []);
        $this->assertSame([5, 5, 5, 'Over 4.5'], [$free['tp'], $free['tu'], $free['n'], $free['proposal']['bet']], 'Sans plafond : 2 buts de plus.');

        $capped = $module->scan(3, 0, null, $exact, ['4.5' => 1.9], $over, [], 4);
        $this->assertSame([4, true, 'Over 3.5', 1.35], [$capped['n'], $capped['capped'], $capped['proposal']['bet'], $capped['proposal']['odds']], 'Plafond 4 fixé au départ : 1 but de plus au maximum.');
    }

    public function test_constructed_case_three_the_team_totals_cap_a_false_open_match(): void
    {
        $module = new GoalFloorPlus;
        $regime = $module->regime(1.9, 0);
        $ceiling = $module->ceiling($regime, [], ['home' => 1.20, 'away' => 1.25], 0);
        $this->assertSame(['fermé', 2, 'Totaux d’équipe', 'appliqué', 1, 1], [$regime, $ceiling['ceiling'], $ceiling['source'], $ceiling['teamControl'], $ceiling['teamTotals']['home']['goals'], $ceiling['teamTotals']['away']['goals']]);

        $scan = $module->scan(0, 0, null, ['3-1' => 7.5, '2-2' => 8.0, '1-1' => 6.0], ['2.5' => 3.1], ['1.5' => 1.2], [], $ceiling['ceiling']);
        $this->assertSame([4, 3, 2, true, 'Over 1.5', 1.2], [$scan['tp'], $scan['tu'], $scan['n'], $scan['capped'], $scan['proposal']['bet'], $scan['proposal']['odds']]);

        // Les deux sources : le plus bas, et l’égalité est nommée.
        $both = $module->ceiling('fermé', ['4.5' => 1.111], ['home' => 1.47, 'away' => 1.30], 0);
        $this->assertSame([3, 'Totaux d’équipe'], [$both['ceiling'], $both['source']]);
        $tie = $module->ceiling('fermé', ['3.5' => 1.20], ['home' => 1.47, 'away' => 1.30], 0);
        $this->assertSame([3, 'Under 3.5 et Totaux d’équipe'], [$tie['ceiling'], $tie['source']]);
        $this->assertSame('non lu : score différent de 0-0', $module->ceiling('fermé', [], ['home' => 1.2, 'away' => 1.2], 1)['teamControl']);
        $this->assertSame('désactivé dans Paramètres', (new GoalFloorPlus(teamTotalsEnabled: false))->ceiling('fermé', [], ['home' => 1.2, 'away' => 1.2], 0)['teamControl']);
    }

    public function test_low_confidence_single_reading_and_missing_readings(): void
    {
        $module = new GoalFloorPlus;

        $far = $module->consensus(0, 0, ['3-2' => 8.0, '2-3' => 7.0, '1-0' => 6.0], ['2.5' => 1.30]);
        $this->assertSame([5, 1, 1, true], [$far['tp'], $far['tu'], $far['n'], $far['lowConfidence']], '|5 − 1| > 1 : confiance faible, sans bloquer.');

        $noUnder = $module->scan(0, 0, null, ['1-1' => 6.0, '2-0' => 7.0], [], ['1.5' => 1.40], []);
        $this->assertSame([2, null, 2, true, ['T_U']], [$noUnder['tp'], $noUnder['tu'], $noUnder['n'], $noUnder['singleReading'], $noUnder['missing']]);

        $none = $module->scan(0, 0, null, ['0-0' => 12.0], ['2.5' => 1.001], ['0.5' => 1.10], []);
        $this->assertSame([null, GoalFloorPlus::NOTHING, ['T_P', 'T_U']], [$none['n'], $none['action'], $none['missing']], 'Cote verrouillée (1.001) : pas de lecture.');
    }

    public function test_the_prudent_bet_uses_n_minus_one_and_a_half_and_never_an_acquired_line(): void
    {
        $prudent = new GoalFloorPlus(betType: 'prudent');

        $scan = $prudent->scan(0, 0, null, [], ['2.5' => 3.545], ['1.5' => 1.10, '2.5' => 1.294], []);
        $this->assertSame(['prudent', 'Over 1.5', 1.10], [$scan['proposal']['type'], $scan['proposal']['bet'], $scan['proposal']['odds']]);

        $acquired = $prudent->scan(1, 0, null, ['1-0' => 3.0, '2-0' => 5.0, '1-1' => 5.0], [], ['0.5' => 1.01], []);
        $this->assertSame([2, 'ligne déjà acquise'], [$acquired['n'], $acquired['skipped']['reason']], 'N = 2 à 1-0 : Over 0.5 déjà gagné.');
    }

    public function test_the_remaining_goals_distribution_comes_from_the_under_lines(): void
    {
        $scan = (new GoalFloorPlus)->consensus(1, 0, [], ['1.5' => 4.0, '2.5' => 2.0, '3.5' => 1.25, '4.5' => 1.0625]);

        $this->assertSame([25.0, 25.0, 30.0, 14.1], array_column($scan['distribution'], 'percent'));
        $this->assertSame([null, null, null, null], array_column((new GoalFloorPlus)->consensus(0, 0, [], [])['distribution'], 'percent'));
    }

    public function test_scan_moments_departure_follow_up_and_pause(): void
    {
        $this->assertNull(GoalFloorPlus::scanMoment('1H', 2, null));
        $this->assertSame('depart', GoalFloorPlus::scanMoment('1H', 5, null));
        $this->assertNull(GoalFloorPlus::scanMoment('1H', 9, ['depart' => 'x', 'lastMinute' => 5]));
        $this->assertSame('suivi', GoalFloorPlus::scanMoment('1H', 10, ['depart' => 'x', 'lastMinute' => 5]));
        $this->assertSame('suivi', GoalFloorPlus::scanMoment('1H', 20, null), 'Match suivi après la fenêtre de départ.');
        $this->assertSame('pause', GoalFloorPlus::scanMoment('HT', 45, ['lastMinute' => 45]));
        $this->assertNull(GoalFloorPlus::scanMoment('HT', 45, ['pause' => 'x', 'lastMinute' => 45]));
        $this->assertSame('suivi', GoalFloorPlus::scanMoment('2H', 50, ['pause' => 'x', 'lastMinute' => 45]));
        $this->assertNull(GoalFloorPlus::scanMoment('2H', 70, ['lastMinute' => 45], enabled: ['depart', 'pause']), 'Suivi désactivé : départ et pause seulement.');
        $this->assertNull(GoalFloorPlus::scanMoment('1H', 20, null, enabled: ['depart', 'pause']));
        $this->assertNull(GoalFloorPlus::scanMoment('ET', 95, ['lastMinute' => 85]));
    }
}
