<?php

namespace Tests\Unit;

use App\Rules\Coverage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Couverture (document « Quoi coder : couverture du prochain but » v2) : les exemples chiffrés de la section 5,
 * budget 10 000 FCFA, sortie exacte du code du document.
 */
class CoverageTest extends TestCase
{
    public function test_al_hilal_al_ain_next_goal_balanced(): void
    {
        // A. Cas normal, 0-0 à 53' : Équipe 1 à 1.575, Équipe 2 à 5.65 (Pas de but à 3.72).
        $result = Coverage::calculerCouverture(1.575, 5.65, 10000);

        $this->assertSame([7800, 2200, 2285, 2430, -10000], [$result['mise_a'], $result['mise_b'], $result['gain_net_si_a'], $result['gain_net_si_b'], $result['perte_si_aucun']]);
        $this->assertSame(0.8119, $result['somme_probas']);
        $this->assertSame(0.8119, $result['seuil_equilibre']);
        $this->assertFalse($result['gain_garanti']);
        $this->assertSame(27, Coverage::impliedPercent(3.72), 'Pas de but à 3.72 : environ 27 %.');
    }

    public function test_weighted_mode_puts_the_chosen_share_on_team_a(): void
    {
        $result = Coverage::calculerCouverture(1.575, 5.65, 10000, Coverage::WEIGHTED, 0.70);

        $this->assertSame([7000, 3000], [$result['mise_a'], $result['mise_b']]);
        $this->assertSame([1025, 6950], [$result['gain_net_si_a'], $result['gain_net_si_b']], 'Deux retours différents, affichés tous les deux.');
        $this->assertNull($result['seuil_equilibre']);
    }

    public function test_anderlecht_halftime_scores(): void
    {
        // B. Exception mi-temps 0-0, total vu 1 : 1-0 à 4.00, 0-1 à 8.00 ; final 1-0 → +16 600.
        $scores = Coverage::scoresPourTotal(['0-0' => 5.32, '1-0' => 4.0, '0-1' => 8.0, '1-1' => 6.5, '2-0' => 6.5], 1);
        $result = Coverage::couvertureScores($scores, 10000);

        $this->assertSame(['1-0' => 4.0, '0-1' => 8.0], $scores);
        $this->assertSame(['1-0' => 6650, '0-1' => 3350], $result['mises']);
        $this->assertSame(16600.0, $result['gain_net_si']['1-0']);
        $this->assertSame(0.375, $result['somme_probas']);
        $this->assertSame(-10000, $result['perte_si_autre_score']);
    }

    public function test_chicago_halftime_scores_lost_with_a_score_outside_the_list(): void
    {
        // B. Chicago – Charlotte, 0-0 à la pause, total vu 2 : 1-1 à 6.50, 2-0 à 7.50 (0-2 non relevé) ; final 1-2.
        $scores = Coverage::scoresPourTotal(['1-1' => 6.5, '2-0' => 7.5, '1-0' => 4.5], 2);
        $result = Coverage::couvertureScores($scores, 10000);

        $this->assertSame(['1-1' => 5350, '2-0' => 4650], $result['mises']);
        $this->assertArrayNotHasKey('1-2', $result['gain_net_si'], 'Le score final 1-2 n’est dans aucune case : −10 000.');
    }

    public function test_huesca_girona_end_of_match_scores(): void
    {
        // C. 2-2 à 61', total 5 : 2-3 à 4.00, 3-2 à 5.50 ; le 3-3 (total 6) est exclu. Final 2-3 : +13 200.
        $scores = Coverage::scoresPourTotal(['2-2' => 2.9, '2-3' => 4.0, '3-2' => 5.5, '3-3' => 7.5], 5);
        $result = Coverage::couvertureScores($scores, 10000);

        $this->assertSame(['2-3' => 5800, '3-2' => 4200], $result['mises']);
        $this->assertSame(['2-3' => 13200.0, '3-2' => 13100.0], $result['gain_net_si']);
        $this->assertSame(0.4318, $result['somme_probas']);
    }

    public function test_a_single_score_or_bad_input_gives_no_coverage(): void
    {
        // DFB Pokal : un seul score de total 6 (3-3) → pas de couverture.
        $this->assertSame([], Coverage::scoresPourTotal(['3-3' => 8.0, '2-4' => 9.0, '4-2' => 12.0], 6));
        $this->assertSame([], Coverage::scoresPourTotal(['1-0' => 9.0, '0-1' => 11.0], 1), 'Au-dessus de 8.00.');

        $this->expectException(InvalidArgumentException::class);
        Coverage::calculerCouverture(1.0, 5.0, 10000);
    }

    public function test_rounding_step_is_configurable(): void
    {
        $this->assertSame([7800, 2200], array_values(array_slice(Coverage::calculerCouverture(1.575, 5.65, 10000, arrondi: 100), 0, 2)));
        $this->assertSame([7820, 2180], array_values(array_slice(Coverage::calculerCouverture(1.575, 5.65, 10000, arrondi: 10), 0, 2)));
    }
}
