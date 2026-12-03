<?php

namespace App\Rules;

/**
 * « La baisse continue » (profil V11.9 v6, section 4) : une seule fonction pour la confirmation ×n du verrou F162-Bis et
 * la « baisse continue ×n » du radar F122. Une lecture continue la baisse si sa cote est strictement plus basse que la
 * cote de comparaison et qu’elle baisse d’au moins $minimumDropPercent % (arrondi à 2 décimales, comme le code du radar).
 *
 *  - F162-Bis : comparaison avec la cote de la dernière suggestion ou confirmation, sans minimum (0 %).
 *  - Radar : comparaison avec la lecture précédente, au moins 1 %.
 */
final class DropStreak
{
    public static function continues(?float $previous, ?float $current, float $minimumDropPercent = 0.0): bool
    {
        if ($previous === null || $current === null || $previous <= 0 || $current >= $previous) {
            return false;
        }

        return self::step($previous, $current) <= -$minimumDropPercent;
    }

    /**
     * Variation (%) d’une cote par rapport à la précédente, arrondie à 2 décimales.
     */
    public static function step(float $previous, float $current): float
    {
        return round(($current / $previous - 1) * 100, 2);
    }

    /**
     * Compteur ×n : +1 si la baisse continue, sinon remis à 0.
     */
    public static function next(int $count, ?float $previous, ?float $current, float $minimumDropPercent): int
    {
        return self::continues($previous, $current, $minimumDropPercent) ? $count + 1 : 0;
    }
}
