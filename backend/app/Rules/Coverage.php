<?php

namespace App\Rules;

use InvalidArgumentException;

/**
 * Couverture : un montant sur plusieurs issues en même temps (document « Quoi coder : couverture du prochain but », v2
 * du 7 décembre 2026). Classe pure, traduction des fonctions testées du document (calculer_couverture,
 * scores_pour_total, couverture_scores) ; les arrondis suivent ceux de Python (au pair le plus proche), pour retrouver
 * exactement les chiffres du document.
 *
 * Ce n’est PAS un pari sûr : si aucune case ne gagne (aucun but, score hors liste), tout le budget est perdu. Jamais
 * « sûr » ni « garanti » dans l’application ; toujours la ligne « perte si aucune case ne gagne ».
 */
final class Coverage
{
    public const BALANCED = 'equilibre';

    public const WEIGHTED = 'pondere';

    public const DEFAULT_ROUNDING = 50;

    /**
     * Prochain but : répartit le budget entre l’équipe A (celle choisie par le système) et l’équipe B. Équilibré : même
     * gain si A ou B marque (mise proportionnelle à 1/cote). Pondéré : part_a du budget sur A, deux retours différents.
     *
     * @return array{mise_a: int, mise_b: int, gain_net_si_a: int, gain_net_si_b: int, perte_si_aucun: int, somme_probas: float, seuil_equilibre: float|null, gain_garanti: false}
     */
    public static function calculerCouverture(float $coteA, float $coteB, int $budget, string $mode = self::BALANCED, ?float $partA = null, int $arrondi = self::DEFAULT_ROUNDING): array
    {
        if ($coteA <= 1 || $coteB <= 1 || $budget <= 0) {
            throw new InvalidArgumentException('cotes > 1 et budget > 0');
        }

        $s = 1 / $coteA + 1 / $coteB;
        if ($mode === self::BALANCED) {
            $partA = (1 / $coteA) / $s;
        } elseif ($mode === self::WEIGHTED) {
            if ($partA === null || $partA <= 0 || $partA >= 1) {
                throw new InvalidArgumentException('part_a entre 0 et 1');
            }
        } else {
            throw new InvalidArgumentException('mode inconnu');
        }

        $miseA = self::arrondi($budget * $partA, $arrondi);
        $miseB = $budget - $miseA;

        return [
            'mise_a' => $miseA,
            'mise_b' => $miseB,
            'gain_net_si_a' => (int) self::round($miseA * $coteA - $budget),
            'gain_net_si_b' => (int) self::round($miseB * $coteB - $budget),
            'perte_si_aucun' => -$budget,
            'somme_probas' => self::round($s, 4),
            'seuil_equilibre' => $mode === self::BALANCED ? self::round($s, 4) : null,
            'gain_garanti' => false,
        ];
    }

    /**
     * Scores exacts dont la somme des buts vaut le total (confirmé par le Plancher), cote ≤ cote_max ; moins de 2
     * scores : [] (pas de couverture).
     *
     * @param  array<string, float>  $cotesScores  {"1-0": 4.0, "0-1": 8.0, …}
     * @return array<string, float>
     */
    public static function scoresPourTotal(array $cotesScores, int $total, float $coteMax = 8.00): array
    {
        $out = [];
        foreach ($cotesScores as $score => $cote) {
            if (preg_match('/^(\d+)-(\d+)$/', (string) $score, $match) !== 1 || ! is_numeric($cote)) {
                continue;
            }
            if ((int) $match[1] + (int) $match[2] === $total && (float) $cote <= $coteMax) {
                $out[(string) $score] = (float) $cote;
            }
        }

        return count($out) >= 2 ? $out : [];
    }

    /**
     * Répartit le budget entre n scores exacts (mise proportionnelle à 1/cote, même retour quel que soit le score
     * gagnant). Le plus gros pari absorbe l’écart d’arrondi.
     *
     * @param  array<string, float>  $cotes
     * @return array{mises: array<string, int>, gain_net_si: array<string, float>, perte_si_autre_score: int, somme_probas: float, gain_garanti: false}
     */
    public static function couvertureScores(array $cotes, int $budget, int $arrondi = self::DEFAULT_ROUNDING): array
    {
        if (count($cotes) < 2 || $budget <= 0 || array_filter($cotes, fn ($cote): bool => (float) $cote <= 1) !== []) {
            throw new InvalidArgumentException('au moins 2 scores, cotes > 1, budget > 0');
        }

        $s = array_sum(array_map(fn ($cote): float => 1 / (float) $cote, $cotes));
        $mises = [];
        foreach ($cotes as $score => $cote) {
            $mises[$score] = self::arrondi($budget * (1 / (float) $cote) / $s, $arrondi);
        }
        // Le plus gros pari (le premier en cas d’égalité, comme max() en Python) absorbe l’écart d’arrondi.
        $gros = array_keys($mises, max($mises), true)[0];
        $mises[$gros] += $budget - array_sum($mises);

        $gains = [];
        foreach ($cotes as $score => $cote) {
            $gains[$score] = self::round($mises[$score] * (float) $cote - $budget, 2);
        }

        return [
            'mises' => $mises,
            'gain_net_si' => $gains,
            'perte_si_autre_score' => -$budget,
            'somme_probas' => self::round($s, 4),
            'gain_garanti' => false,
        ];
    }

    /**
     * Probabilité implicite d’une cote (1/cote), en % arrondi : « Pas de but (cote 3.72, ~27 %) ».
     */
    public static function impliedPercent(float $odds): int
    {
        return $odds > 0 ? (int) self::round(100 / $odds) : 0;
    }

    private static function arrondi(float $value, int $pas): int
    {
        return (int) (self::round($value / max(1, $pas)) * max(1, $pas));
    }

    /**
     * round() de Python : au pair le plus proche (0.5 → 0, 1.5 → 2).
     */
    private static function round(float $value, int $precision = 0): float
    {
        return round($value, $precision, PHP_ROUND_HALF_EVEN);
    }
}
