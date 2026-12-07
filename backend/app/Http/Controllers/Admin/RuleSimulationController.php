<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RuleProfile;
use App\Rules\EngineResult;
use App\Rules\RuleConfiguration;
use App\Rules\RuleEngine;
use App\Rules\RuleInput;
use App\Services\RuleConfigurationFactory;
use App\Services\ScanSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RuleSimulationController extends Controller
{
    public function __invoke(Request $request, RuleEngine $ruleEngine, RuleConfigurationFactory $configurationFactory, ScanSettings $settings): JsonResponse
    {
        $validated = $request->validate([
            'home_score' => ['required', 'integer', 'min:0'],
            'away_score' => ['required', 'integer', 'min:0'],
            'exact_score_odds' => ['required', 'array', 'min:1', 'max:200'],
            'exact_score_odds.*' => ['required', 'numeric', 'gt:0'],
            'vitality_score' => ['nullable', 'numeric', 'between:0,100'],
            'odds_change_percent' => ['nullable', 'numeric'],
            'tendance_source' => ['nullable', 'in:cote_suggeree'],
            'tendance_seuil_stable' => ['nullable', 'numeric', 'min:0'],
            'halftime' => ['nullable', 'boolean'],
            'under_2_5_odds' => ['nullable', 'numeric', 'gt:0'],
            'rule_profile_id' => ['nullable', 'integer', 'exists:rule_profiles,id'],
        ]);

        $input = new RuleInput(
            homeScore: (int) $validated['home_score'],
            awayScore: (int) $validated['away_score'],
            exactScoreOdds: array_map('floatval', $validated['exact_score_odds']),
            vitalityScore: isset($validated['vitality_score']) ? (float) $validated['vitality_score'] : null,
            oddsChangePercent: isset($validated['odds_change_percent']) ? (float) $validated['odds_change_percent'] : null,
            halftime: (bool) ($validated['halftime'] ?? false),
            under25Odds: isset($validated['under_2_5_odds']) ? (float) $validated['under_2_5_odds'] : null,
        );

        $profile = isset($validated['rule_profile_id']) ? RuleProfile::query()->findOrFail($validated['rule_profile_id']) : null;
        // Sans profil choisi : réglages du Testeur, mais poids et seuil du profil actif pour le score de confiance.
        $activeProfile = $profile === null ? RuleProfile::query()->where('is_active', true)->first() : null;
        $all = $settings->all();
        $configuration = $profile === null
            ? new RuleConfiguration(
                trendSource: $validated['tendance_source'] ?? 'cote_suggeree',
                stableOddsChangePercent: isset($validated['tendance_seuil_stable'])
                    ? (float) $validated['tendance_seuil_stable']
                    : 5.0,
                minimumConvergenceScore: $activeProfile === null ? 75.0 : $configurationFactory->make($activeProfile)->minimumConvergenceScore,
                methodWeights: is_array($activeProfile?->settings['method_weights'] ?? null) ? $activeProfile->settings['method_weights'] : [],
                targetedRequiresGapAndConfidence: ($all['rules.targeted_requires_gap_and_confidence'] ?? true) !== false,
                targetedMinimumConfidence: is_numeric($all['rules.targeted_min_confidence'] ?? null) ? (float) $all['rules.targeted_min_confidence'] : 30.0,
                neutralMinimumConfidence: is_numeric($all['rules.neutral_min_confidence'] ?? null) ? (float) $all['rules.neutral_min_confidence'] : 20.0,
                strongAlertMinimumConfidence: is_numeric($all['rules.strong_alert_min_confidence'] ?? null) ? (float) $all['rules.strong_alert_min_confidence'] : 55.0,
            )
            : $configurationFactory->make($profile);
        $result = $ruleEngine->evaluate($input, $configuration);

        return response()->json([
            'rules' => $this->serializeRules($result),
            'filters' => $this->serializeFilters($result),
            'decision' => [
                'shouldAlert' => $result->shouldAlert,
                'level' => $result->level,
                'rule' => $result->decisiveRule,
                'selection' => $result->selection,
                'suggestedAction' => $result->suggestedAction,
                'steps' => $result->steps,
                'sides' => $result->sides,
                'options' => $result->options,
                'convergenceScore' => $result->convergenceScore,
                'validationThreshold' => $configuration->minimumConvergenceScore,
                'convergenceStep' => in_array('convergence', $configuration->pipeline, true),
                'convergencePasses' => $result->convergenceScore === null ? null : $result->convergenceScore > $configuration->minimumConvergenceScore,
                'confidence' => $result->confidence,
                'confidenceProfile' => ($profile ?? $activeProfile)?->name,
                'reason' => $result->reason,
            ],
            'profile' => $profile?->name,
            'simulationOnly' => true,
        ]);
    }

    private function serializeRules(EngineResult $result): array
    {
        $rules = [];
        foreach ($result->rules as $ruleId => $rule) {
            $rules[$ruleId] = [
                'ruleId' => $rule->ruleId,
                'verdict' => $rule->verdict->value,
                'suggestedAction' => $rule->suggestedAction,
                'score' => $result->confidence['rules'][$ruleId]['score'] ?? null,
                'reason' => $rule->reason,
                'details' => $rule->details,
            ];
        }

        return $rules;
    }

    private function serializeFilters(EngineResult $result): array
    {
        $labels = [
            'gap' => 'Écart directionnel',
            'trend' => 'Tendance sur 2 minutes',
            'vitality' => 'Vitalité',
        ];
        $filters = [];
        foreach ($result->filters as $filterId => $filter) {
            $filters[$filterId] = [
                'label' => $labels[$filterId],
                'passed' => $filter->passed,
                'reason' => $filter->reason,
                'details' => $filter->details,
            ];
        }

        return $filters;
    }
}
