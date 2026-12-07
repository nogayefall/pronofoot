<?php

namespace App\Rules;

/**
 * Les 4 niveaux du score de confiance (profil V11.9 v6.1, section 1) : moins de 20 % abstention ; 20 à 30 % pari neutre
 * seul ; 30 à 55 % neutre + ciblé ; 55 % et plus alerte forte. Bornes basses incluses, seuils réglables
 * (rules.neutral_min_confidence, rules.targeted_min_confidence, rules.strong_alert_min_confidence).
 *
 * Le niveau dit ce que vaut le score ; les options réellement proposées peuvent être plus prudentes (carton rouge,
 * F121-K, écart F121-G : pari ciblé retiré), le motif est alors indiqué.
 */
final class ConfidenceTier
{
    public const ABSTENTION = 'abstention';

    public const NEUTRAL_ONLY = 'neutre_seul';

    public const NEUTRAL_AND_TARGETED = 'neutre_cible';

    public const STRONG = 'alerte_forte';

    public const LABELS = [
        self::ABSTENTION => 'abstention',
        self::NEUTRAL_ONLY => 'neutre seul',
        self::NEUTRAL_AND_TARGETED => 'neutre + ciblé',
        self::STRONG => 'alerte forte',
    ];

    public static function of(?float $score, float $neutralMinimum, float $targetedMinimum, float $strongMinimum): ?string
    {
        return match (true) {
            $score === null => null,
            $score >= $strongMinimum => self::STRONG,
            $score >= $targetedMinimum => self::NEUTRAL_AND_TARGETED,
            $score >= $neutralMinimum => self::NEUTRAL_ONLY,
            default => self::ABSTENTION,
        };
    }

    public static function forConfiguration(?float $score, RuleConfiguration $configuration): ?string
    {
        return self::of($score, $configuration->neutralMinimumConfidence, $configuration->targetedMinimumConfidence, $configuration->strongAlertMinimumConfidence);
    }
}
