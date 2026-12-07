<?php

namespace App\Services;

use App\Models\RuleProfile;
use App\Rules\RuleConfiguration;
use InvalidArgumentException;

/**
 * Construit la configuration du moteur à partir d’un profil de règles (module 3.6) et des paramètres enregistrés.
 * Utilisée à l’identique par le scan et par « Tester la combinaison ».
 */
final class RuleConfigurationFactory
{
    public function __construct(private readonly ScanSettings $settings) {}

    /**
     * @param  array<string, int|float|bool|array|string|null>|null  $settings  Paramètres déjà chargés (sinon lus en base).
     */
    public function make(RuleProfile $profile, ?array $settings = null): RuleConfiguration
    {
        $settings ??= $this->settings->all();
        $profileSettings = $profile->settings ?? [];
        $activeRules = $profileSettings['active_rules'] ?? RuleConfiguration::DEFINED_RULES;
        $methodWeights = $profileSettings['method_weights'] ?? [];

        if (! is_array($activeRules) || ! is_array($methodWeights)) {
            throw new InvalidArgumentException('Le profil contient une liste de règles ou des poids invalides.');
        }

        return new RuleConfiguration(
            activeRules: array_values($activeRules),
            maximumDirectionalGap: $this->settings->decimal($settings, 'rules.maximum_directional_gap'),
            zeroZeroOddsWaitThreshold: $this->settings->decimal($settings, 'rules.zero_zero_odds_wait_threshold'),
            zeroZeroGapThreshold: $this->settings->decimal($settings, 'rules.zero_zero_gap_threshold'),
            upcomingScoreOddsLimit: $this->settings->decimal($settings, 'rules.upcoming_score_odds_limit'),
            minimumVitality: $this->settings->decimal($settings, 'rules.minimum_vitality'),
            trendSource: $this->settings->nullableString($settings, 'tendance_source'),
            stableOddsChangePercent: $this->settings->nullableFloat($settings, 'tendance_seuil_stable'),
            minimumConvergenceScore: $this->validationThreshold($profile, $settings),
            methodWeights: $methodWeights,
            openMatchMinimumGoals: is_int($settings['rules.open_match_min_goals'] ?? null) ? $settings['rules.open_match_min_goals'] : 4,
            halftimeUnderMinimum: $this->settings->decimal($settings, 'rules.halftime_under25_min'),
            halftimeUnderMaximum: $this->settings->decimal($settings, 'rules.halftime_under25_max'),
            negativeGapLevel: $this->settings->nullableString($settings, 'alerts.level_negative_gap') ?? 'Critique',
            positiveGapLevel: $this->settings->nullableString($settings, 'alerts.level_positive_gap') ?? 'Haute',
            pipeline: $this->pipeline($settings),
            abstentionGapThreshold: is_numeric($settings['rules.abstention_gap_threshold'] ?? null) ? (float) $settings['rules.abstention_gap_threshold'] : 0.50,
            minimumMinutesRemaining: is_int($settings['rules.minutes_remaining_min'] ?? null) ? $settings['rules.minutes_remaining_min'] : 5,
            crossGapMaximum: is_numeric($settings['rules.f121x_cross_gap_max'] ?? null) ? (float) $settings['rules.f121x_cross_gap_max'] : 1.0,
            followLeader: ($settings['rules.follow_leader_enabled'] ?? false) === true,
            // Scan Plancher de la pause actif : il devient le scan E2, le signal Under 2.5 d’origine ne décide plus.
            halftimeSignalDecides: ($settings['plancher.scan_pause_enabled'] ?? false) === false,
            targetedRequiresGapAndConfidence: ($settings['rules.targeted_requires_gap_and_confidence'] ?? true) !== false,
            targetedMinimumConfidence: is_numeric($settings['rules.targeted_min_confidence'] ?? null) ? (float) $settings['rules.targeted_min_confidence'] : 30.0,
            neutralMinimumConfidence: is_numeric($settings['rules.neutral_min_confidence'] ?? null) ? (float) $settings['rules.neutral_min_confidence'] : 20.0,
            crossGapTrapEnabled: ($settings['rules.f121k_enabled'] ?? true) !== false,
            crossGapTrapMinimum: is_numeric($settings['rules.f121k_cross_gap_min'] ?? null) ? (float) $settings['rules.f121k_cross_gap_min'] : 1.0,
            radarAlerts: ($settings['radar.enabled'] ?? false) === true && ($settings['radar.alerts_enabled'] ?? false) === true,
            strongAlertMinimumConfidence: is_numeric($settings['rules.strong_alert_min_confidence'] ?? null) ? (float) $settings['rules.strong_alert_min_confidence'] : 55.0,
        );
    }

    /**
     * Seuil de validation du profil (« Score de confiance > X % »), sinon le seuil global du PRD/TRD.
     *
     * @param  array<string, int|float|bool|array|string|null>  $settings
     */
    public function validationThreshold(RuleProfile $profile, array $settings): float
    {
        $profileThreshold = $profile->settings['validation_threshold'] ?? null;

        return is_numeric($profileThreshold)
            ? (float) $profileThreshold
            : $this->settings->decimal($settings, 'rules.minimum_convergence_score');
    }

    /**
     * Étapes facultatives : « minutes_remaining » (juste après F121-E2) et « convergence » (en fin d’ordre) ne sont
     * ajoutées que si leur paramètre les active ; elles sont retirées de l’ordre enregistré sinon.
     *
     * @param  array<string, int|float|bool|array|string|null>  $settings
     * @return list<string>
     */
    public function pipeline(array $settings): array
    {
        $pipeline = array_values(array_filter(
            $this->stringList($settings, 'rules.decision_pipeline', RuleConfiguration::DEFAULT_PIPELINE),
            fn (string $step): bool => ! in_array($step, ['convergence', 'minutes_remaining', 'F121-X'], true),
        ));

        if (($settings['rules.minutes_remaining_enabled'] ?? false) === true) {
            $position = array_search('F121-E2', $pipeline, true);
            array_splice($pipeline, $position === false ? 0 : $position + 1, 0, ['minutes_remaining']);
        }

        // F121-X (écart croisé, à confirmer) : juste après F121-D quand le paramètre l’active.
        if (($settings['rules.f121x_enabled'] ?? false) === true) {
            $position = array_search('F121-D', $pipeline, true);
            array_splice($pipeline, $position === false ? 0 : $position + 1, 0, ['F121-X']);
        }

        if (($settings['rules.convergence_enabled'] ?? false) === true) {
            $pipeline[] = 'convergence';
        }

        return $pipeline;
    }

    /**
     * @param  array<string, int|float|bool|array|string|null>  $settings
     * @param  list<string>  $default
     * @return list<string>
     */
    private function stringList(array $settings, string $key, array $default): array
    {
        $value = $settings[$key] ?? null;
        if (! is_array($value)) {
            return $default;
        }

        return array_values(array_map('strval', $value));
    }
}
