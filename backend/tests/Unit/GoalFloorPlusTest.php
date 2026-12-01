<?php

namespace Tests\Unit;

use App\Rules\GoalFloorPlus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Module Plancher+ (annexe « Quoi coder v3 », sections 1 à 4) : échelles A et B, consensus N = min(T_P, T_U), lecture
 * unique, pari Over (N − 0.5) et les quatre cas du scan de la pause. Les dix exemples réels du document (section 4)
 * doivent donner exactement T_P, T_U, N et le pari du tableau.
 */
class GoalFloorPlusTest extends TestCase
{
    public function test_the_provisional_scales_include_their_bounds(): void
    {
        $this->assertSame([1, 2, 2, 3, 4, 5, 5], array_map(fn (float $odds): int => GoalFloorPlus::scale($odds, GoalFloorPlus::SCALE_A), [1.39, 1.40, 2.49, 2.50, 3.50, 4.50, 9.00]));
        $this->assertSame([1, 2, 3, 4], array_map(fn (float $odds): int => GoalFloorPlus::scale($odds, GoalFloorPlus::SCALE_B), [1.34, 1.35, 2.00, 3.00]));
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: array<string, float>, 3: array<string, float>, 4: array<string, float>, 5: int|null, 6: int, 7: int, 8: string, 9: float, 10: bool}>
     */
    public static function documentExamples(): array
    {
        return [
            'Arsenal–Dortmund, 5e (0-0)' => [0, 0, ['0-0' => 9.0, '1-0' => 7.0, '2-0' => 7.0, '1-1' => 8.0, '2-1' => 8.0, '0-1' => 8.5], ['2.5' => 2.16], ['1.5' => 1.236, '2.5' => 2.10], 3, 2, 2, 'Over 1.5', 1.236, true],
            'Brentford–Everton, 5e (0-0)' => [0, 0, ['0-0' => 6.5, '1-0' => 5.0, '1-1' => 7.5, '2-1' => 11.0], ['2.5' => 2.061], ['1.5' => 1.254], 2, 2, 2, 'Over 1.5', 1.254, false],
            'Man City–Napoli, 5e (0-0)' => [0, 0, ['0-0' => 9.0, '1-1' => 10.0, '1-0' => 12.0], ['2.5' => 3.545], ['3.5' => 1.793], null, 4, 4, 'Over 3.5', 1.793, false],
            'Paris FC–Angers, 11e (0-0)' => [0, 0, ['0-0' => 7.0, '1-0' => 6.0, '2-0' => 6.0, '3-0' => 8.0, '0-1' => 8.5], ['2.5' => 2.13], ['1.5' => 1.225], 3, 2, 2, 'Over 1.5', 1.225, true],
            'Anderlecht–OHL, pause (0-0)' => [0, 0, ['0-0' => 3.2, '1-0' => 4.0, '1-1' => 7.5], ['2.5' => 1.312], ['0.5' => 1.155], 2, 1, 1, 'Over 0.5', 1.155, true],
            'Chicago–Charlotte, pause (0-0)' => [0, 0, ['0-0' => 4.0, '1-0' => 4.5, '0-1' => 5.0, '1-1' => 7.0], ['2.5' => 1.49], ['1.5' => 1.48], 2, 2, 2, 'Over 1.5', 1.48, false],
            'Pachuca–Toluca, pause (0-0)' => [0, 0, ['0-0' => 4.2, '1-0' => 4.8, '1-1' => 6.5], ['2.5' => 1.445], ['1.5' => 1.57], 2, 2, 2, 'Over 1.5', 1.57, false],
            'Marseille–Le Mans, pause (2-0)' => [2, 0, ['2-0' => 3.0, '2-1' => 5.0, '3-0' => 5.5, '3-1' => 8.0, '4-0' => 11.0, '1-0' => 2.0], ['4.5' => 1.3], ['2.5' => 1.17], 4, 3, 3, 'Over 2.5', 1.17, true],
            'Miami–Columbus, 53e (0-2)' => [0, 2, ['0-2' => 9.5, '1-2' => 11.0], ['4.5' => 1.225], ['2.5' => 1.24], null, 3, 3, 'Over 2.5', 1.24, true],
            'Konyaspor–Besiktas, 61e (1-2)' => [1, 2, ['1-2' => 6.0, '2-2' => 5.5, '1-3' => 6.5, '2-3' => 8.0, '3-3' => 15.0], ['4.5' => 1.49], ['4.5' => 2.62], 5, 5, 5, 'Over 4.5', 2.62, false],
        ];
    }

    /**
     * @param  array<string, float>  $exact
     * @param  array<string, float>  $under
     * @param  array<string, float>  $over
     */
    #[DataProvider('documentExamples')]
    public function test_the_ten_real_examples_of_the_document(int $home, int $away, array $exact, array $under, array $over, ?int $tp, int $tu, int $n, string $bet, float $odds, bool $lowValue): void
    {
        $scan = (new GoalFloorPlus)->scan($home, $away, null, $exact, $under, $over, []);

        $this->assertSame([$tp, $tu, $n], [$scan['tp'], $scan['tu'], $scan['n']]);
        $this->assertSame(GoalFloorPlus::PROPOSE, $scan['action']);
        $this->assertSame(['type' => 'central', 'line' => $n - 0.5, 'bet' => $bet, 'odds' => $odds, 'lowValue' => $lowValue], $scan['proposal']);
        $this->assertSame($tp === null, $scan['singleReading'], 'T_P absent : lecture unique (T_U seul).');
        $this->assertFalse($scan['lowConfidence'], 'Aucun exemple n’a T_P et T_U écartés de plus d’un but.');
    }

    public function test_arsenal_step_by_step_counts_the_scores_at_t_p_and_keeps_the_under_used(): void
    {
        $scan = (new GoalFloorPlus)->consensus(0, 0, ['1-0' => 7.0, '2-0' => 7.0, '1-1' => 8.0, '2-1' => 8.0, '0-0' => 9.0], ['2.5' => 2.16]);

        $this->assertSame(['1-0', '1-1', '2-0', '2-1'], array_column($scan['list'], 'score'));
        $this->assertSame([3, 1], [$scan['tp'], $scan['tpCount']], 'Un seul score (2-1) au total T_P = 3.');
        $this->assertSame(['2.5', 2.16, 'A'], [$scan['underLine'], $scan['underOdds'], $scan['scale']]);
        $this->assertSame(['limit' => 9.0, 'tp' => 3, 'count' => 1], $scan['wide'], 'Plancher élargi (9.00) : colonne de test.');
    }

    public function test_the_four_pause_cases_compare_n_with_the_departure_n(): void
    {
        $module = new GoalFloorPlus;

        // Pachuca 0-0 : N = 2 au départ, N' = 2 à la pause → confirmer, ligne déjà posée.
        $pachuca = $module->scan(0, 0, 2, ['0-0' => 4.2, '1-0' => 4.8, '1-1' => 6.5], ['2.5' => 1.445], ['1.5' => 1.57], [1.5]);
        $this->assertSame([GoalFloorPlus::CONFIRM, null, 'ligne déjà posée'], [$pachuca['action'], $pachuca['proposal'], $pachuca['skipped']['reason']]);

        // Anderlecht 0-0 : N_dép supposé 2, N' = 1 → nouvelle suggestion Over 0.5 @1.155.
        $anderlecht = $module->scan(0, 0, 2, ['0-0' => 3.2, '1-0' => 4.0, '1-1' => 7.5], ['2.5' => 1.312], ['0.5' => 1.155], [1.5]);
        $this->assertSame([GoalFloorPlus::NEW_SUGGESTION, 'Over 0.5', 1.155], [$anderlecht['action'], $anderlecht['proposal']['bet'], $anderlecht['proposal']['odds']]);

        // Marseille 2-0 : N_dép supposé 2, g = 2, restant 1 → un but de plus, Over 2.5 @1.17.
        $marseille = $module->scan(2, 0, 2, ['2-1' => 5.0, '3-0' => 5.5, '3-1' => 8.0], ['4.5' => 1.3], ['2.5' => 1.17], [1.5]);
        $this->assertSame([GoalFloorPlus::ONE_MORE_GOAL, 'Over 2.5', 1, 3], [$marseille['action'], $marseille['proposal']['bet'], $marseille['remaining'], $marseille['n']]);

        // g >= N_dép et plus rien de restant : rien.
        $nothing = $module->scan(2, 0, 2, ['2-0' => 1.8], [], ['2.5' => 2.4], [1.5]);
        $this->assertSame([GoalFloorPlus::NOTHING, null, null], [$nothing['action'], $nothing['proposal'], $nothing['skipped']]);
    }

    public function test_confirm_posts_the_line_only_if_it_was_never_posted(): void
    {
        $scan = (new GoalFloorPlus)->scan(0, 0, 2, ['0-0' => 4.2, '1-1' => 6.5], ['2.5' => 1.445], ['1.5' => 1.57], []);

        $this->assertSame([GoalFloorPlus::CONFIRM, 'Over 1.5'], [$scan['action'], $scan['proposal']['bet']], 'Cote absente au départ : le pari est posé à la confirmation.');
    }

    public function test_low_confidence_single_reading_and_missing_readings(): void
    {
        $module = new GoalFloorPlus;

        $far = $module->consensus(0, 0, ['3-2' => 8.0, '1-0' => 6.0], ['2.5' => 1.30]);
        $this->assertSame([5, 1, 1, true], [$far['tp'], $far['tu'], $far['n'], $far['lowConfidence']], '|5 − 1| > 1 : confiance faible, sans bloquer.');

        $noUnder = $module->scan(0, 0, null, ['1-0' => 6.0, '1-1' => 7.0], [], ['1.5' => 1.40], []);
        $this->assertSame([2, null, 2, true, ['T_U']], [$noUnder['tp'], $noUnder['tu'], $noUnder['n'], $noUnder['singleReading'], $noUnder['missing']]);
        $this->assertSame('Over 1.5', $noUnder['proposal']['bet'], 'Lecture unique : on prend le Plancher seul.');

        $none = $module->scan(0, 0, null, ['0-0' => 12.0], ['2.5' => 1.001], ['0.5' => 1.10], []);
        $this->assertSame([null, GoalFloorPlus::NOTHING, ['T_P', 'T_U']], [$none['n'], $none['action'], $none['missing']], 'Cote verrouillée (1.001) : pas de lecture.');
    }

    public function test_from_three_goals_t_u_is_logged_but_n_is_t_p_alone(): void
    {
        $module = new GoalFloorPlus;

        // 2-1 : T_P 5, T_U 3 + 1 (Under 4.5 à 1.30) = 4 ; T_U ignoré → N = 5.
        $three = $module->scan(2, 1, null, ['2-1' => 3.0, '3-1' => 5.0, '2-2' => 6.0, '3-2' => 8.0], ['4.5' => 1.30], ['4.5' => 2.40], []);
        $this->assertSame([5, 4, true, 5, 'Over 4.5'], [$three['tp'], $three['tu'], $three['tuIgnored'], $three['n'], $three['proposal']['bet']]);
        $this->assertSame([false, false, []], [$three['lowConfidence'], $three['singleReading'], $three['missing']]);

        // Benfica – Famalicão, 82e, 4-0 (30/11) : Under 4.5 à 1.615 voulait dire « plus aucun but », l’échelle B en tirait +2.
        $benfica = $module->consensus(4, 0, ['4-0' => 1.615, '5-0' => 3.25], ['4.5' => 1.615]);
        $this->assertSame([5, 6, true, 5, false], [$benfica['tp'], $benfica['tu'], $benfica['tuIgnored'], $benfica['n'], $benfica['lowConfidence']]);

        // T_P absent à 3 buts : N absent, rien.
        $none = $module->scan(1, 2, null, ['1-2' => 9.5], ['4.5' => 1.30], [], []);
        $this->assertSame([null, GoalFloorPlus::NOTHING, ['T_P']], [$none['n'], $none['action'], $none['missing']]);

        // Sous le seuil, et avec un seuil plus haut, T_U décide toujours.
        $this->assertFalse($module->consensus(2, 0, [], ['4.5' => 1.30])['tuIgnored']);
        $this->assertSame(4, (new GoalFloorPlus(underIgnoredFromGoals: 4))->consensus(2, 1, ['2-1' => 3.0, '3-2' => 8.0], ['4.5' => 1.30])['n']);
    }

    public function test_the_prudent_bet_uses_n_minus_one_and_a_half_and_never_an_acquired_line(): void
    {
        $prudent = new GoalFloorPlus(betType: 'prudent');

        $scan = $prudent->scan(0, 0, null, [], ['2.5' => 3.545], ['2.5' => 1.30, '3.5' => 1.793], []);
        $this->assertSame(['prudent', 'Over 2.5', 1.30], [$scan['proposal']['type'], $scan['proposal']['bet'], $scan['proposal']['odds']]);

        $acquired = $prudent->scan(1, 0, null, ['1-0' => 3.0, '2-0' => 5.0], [], ['0.5' => 1.01], []);
        $this->assertSame([2, 'ligne déjà acquise'], [$acquired['n'], $acquired['skipped']['reason']], 'N = 2 à 1-0 : Over 0.5 déjà gagné.');
    }

    public function test_the_remaining_goals_distribution_comes_from_the_under_lines(): void
    {
        $scan = (new GoalFloorPlus)->consensus(1, 0, [], ['1.5' => 4.0, '2.5' => 2.0, '3.5' => 1.25, '4.5' => 1.0625]);

        $this->assertSame([25.0, 25.0, 30.0, 14.1], array_column($scan['distribution'], 'percent'));
        $this->assertSame([null, null, null, null], array_column((new GoalFloorPlus)->consensus(0, 0, [], [])['distribution'], 'percent'));
    }

    public function test_scan_moments_departure_follow_up_every_five_minutes_and_pause(): void
    {
        $this->assertNull(GoalFloorPlus::scanMoment('1H', 2, null));
        $this->assertSame('depart', GoalFloorPlus::scanMoment('1H', 5, null));
        $this->assertNull(GoalFloorPlus::scanMoment('1H', 9, ['depart' => 'x', 'lastMinute' => 5]));
        $this->assertSame('suivi', GoalFloorPlus::scanMoment('1H', 10, ['depart' => 'x', 'lastMinute' => 5]));
        $this->assertSame('suivi', GoalFloorPlus::scanMoment('1H', 20, null), 'Match suivi après la fenêtre de départ.');
        $this->assertSame('pause', GoalFloorPlus::scanMoment('HT', 45, ['lastMinute' => 45]));
        $this->assertNull(GoalFloorPlus::scanMoment('HT', 45, ['pause' => 'x', 'lastMinute' => 45]));
        $this->assertNull(GoalFloorPlus::scanMoment('2H', 49, ['pause' => 'x', 'lastMinute' => 45]));
        $this->assertSame('suivi', GoalFloorPlus::scanMoment('2H', 50, ['pause' => 'x', 'lastMinute' => 45]));
        $this->assertNull(GoalFloorPlus::scanMoment('2H', 70, ['lastMinute' => 45], enabled: ['depart', 'pause']), 'Suivi désactivé : départ et pause seulement.');
        $this->assertNull(GoalFloorPlus::scanMoment('ET', 95, ['lastMinute' => 85]));
    }
}
