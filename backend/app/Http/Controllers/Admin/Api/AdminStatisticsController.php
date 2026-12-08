<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\BetCoverage;
use App\Models\OpportunityLog;
use App\Services\ApiRequestCounter;
use App\Services\RadarBilan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Statistiques des alertes : taux de réussite = gagnées ÷ (gagnées + perdues) ; les annulées et en attente ne comptent
 * pas. Par alerte (option principale), par règle, et par règle et type d’option (ciblée, neutre, Over 4.5, Over 0.5
 * 2e mi-temps, Plancher central et prudent), sur toutes les options (résultat automatique) et sur les seules options marquées « jouées ».
 * Les résultats automatiques et ceux notés à la main sont aussi donnés séparément (auto, manual), ainsi que par niveau
 * de confiance de l’alerte (élevée si le score atteint le seuil du profil, sinon faible) et par tranche de score.
 * Comparaison Plancher / Plancher+ (annexe « Quoi coder v3 », section 5) : une colonne par pari, avec le gain net pour
 * une mise de 1 à la cote réelle de chaque pari (gagné : cote − 1 ; perdu : −1).
 */
final class AdminStatisticsController extends Controller
{
    /** Paris comparés : Plancher (central, prudent) et Plancher+ (central ou prudent, selon le réglage). */
    private const GOAL_FLOOR_TYPES = ['plancher_central', 'plancher_prudent', 'plancher_plus_central', 'plancher_plus_prudent'];

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);
        $dateFilter = fn ($query) => $query
            ->when(isset($validated['date_from']), fn ($query) => $query->whereDate('evaluated_at', '>=', $validated['date_from']))
            ->when(isset($validated['date_to']), fn ($query) => $query->whereDate('evaluated_at', '<=', $validated['date_to']));
        $alertLogs = OpportunityLog::query()->whereHas('alert')->tap($dateFilter)->with('alert.options')->get(['id', 'tracked_match_id', 'rule_id', 'selection', 'outcome', 'confidence']);

        $options = collect();
        foreach ($alertLogs as $log) {
            $rule = $log->rule_id ?? 'non spécifiée';
            [$level, $band] = $this->confidenceGroups($log->confidence);
            $alertOptions = $log->alert?->options ?? collect();
            if ($alertOptions->isEmpty()) {
                // Alerte sans option enregistrée (antérieure ou saisie à la main) : son résultat vaut pour son option principale.
                $options->push(['rule' => $rule, 'type' => $this->inferType($log), 'position' => 1, 'decision' => 'unset', 'outcome' => $log->outcome ?? 'pending', 'source' => $log->outcome === null ? null : 'manual', 'level' => $level, 'band' => $band]);

                continue;
            }

            foreach ($alertOptions as $option) {
                $options->push(['rule' => $rule, 'type' => $option->type, 'position' => $option->position, 'decision' => $option->decision, 'outcome' => $option->outcome, 'source' => $option->outcome_source, 'level' => $level, 'band' => $band, 'odds' => $option->odds, 'nextGoalOdds' => $option->next_goal_odds, 'match' => $log->tracked_match_id]);
            }
        }

        $primary = $options->where('position', 1);
        $refusals = $this->refusals($dateFilter);

        return response()->json([
            'period' => [
                'from' => $validated['date_from'] ?? null,
                'to' => $validated['date_to'] ?? null,
            ],
            'alerts' => [
                'total' => $alertLogs->count(),
                'active' => Alert::query()->whereIn('status', ['queued', 'sent'])->count(),
                'won' => $primary->where('outcome', 'won')->count(),
                'lost' => $primary->where('outcome', 'lost')->count(),
                'cancelled' => $primary->where('outcome', 'cancelled')->count(),
                'unrated' => $primary->where('outcome', 'pending')->count(),
                'successRatePercent' => $this->rate($primary),
                ...$this->bySource($primary),
            ],
            'byRule' => $options->groupBy('rule')->map(function ($ruleOptions): array {
                $rulePrimary = $ruleOptions->where('position', 1);

                return [
                    'alerts' => $rulePrimary->count(),
                    'won' => $rulePrimary->where('outcome', 'won')->count(),
                    'lost' => $rulePrimary->where('outcome', 'lost')->count(),
                    'cancelled' => $rulePrimary->where('outcome', 'cancelled')->count(),
                    'successRatePercent' => $this->rate($rulePrimary),
                    ...$this->bySource($rulePrimary),
                    'byType' => $ruleOptions->groupBy('type')->map(fn ($typeOptions): array => $this->block($typeOptions)),
                ];
            }),
            'byType' => $options->groupBy('type')->map(fn ($typeOptions): array => $this->block($typeOptions)),
            'byConfidence' => $options->groupBy('level')->map(fn ($levelOptions) => $levelOptions->groupBy('type')->map(fn ($typeOptions): array => $this->block($typeOptions))),
            'byConfidenceBand' => $options->groupBy('band')->map(fn ($bandOptions) => $bandOptions->groupBy('type')->map(fn ($typeOptions): array => $this->block($typeOptions))),
            'goalFloorComparison' => collect(self::GOAL_FLOOR_TYPES)->mapWithKeys(fn (string $type): array => [$type => $this->goalFloorBlock($options->where('type', $type))]),
            // Pari ciblé à la cote réelle du marché « prochain but » (relevée depuis le 8 décembre 2026), par tranche de confiance.
            'targetedRealGain' => (function () use ($options): array {
                $targeted = $options->where('type', 'targeted');
                $rows = ['toutes' => $this->realGainBlock($targeted)];
                foreach (['0-20', '20-30', '30-40', '40-55', '55+'] as $band) {
                    $rows[$band] = $this->realGainBlock($targeted->where('band', $band));
                }

                return $rows;
            })(),
            // Couverture (document v2) : par type, résultats (case gagnante, aucun but, score hors liste) et gain net réel.
            'coverage' => (function () use ($validated): array {
                $coverages = BetCoverage::query()
                    ->when(isset($validated['date_from']), fn ($query) => $query->whereDate('created_at', '>=', $validated['date_from']))
                    ->when(isset($validated['date_to']), fn ($query) => $query->whereDate('created_at', '<=', $validated['date_to']))
                    ->get(['kind', 'budget', 'decision', 'outcome', 'winning_leg', 'net_result']);
                $rows = ['toutes' => $this->coverageBlock($coverages)];
                foreach (BetCoverage::KINDS as $kind) {
                    $rows[$kind] = $this->coverageBlock($coverages->where('kind', $kind));
                }

                return $rows;
            })(),
            'refusalsByFilter' => $refusals,
            'apiRequests' => app(ApiRequestCounter::class)->days($validated['date_from'] ?? null, $validated['date_to'] ?? null),
            // Radar F122 (profil v6, section 7) : bilan par groupe et derniers signaux (journal du radar).
            'radar' => (function (): array {
                $bilan = app(RadarBilan::class)->build(200);

                return [...$bilan, 'signals' => array_slice($bilan['signals'], 0, 100)];
            })(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function block($options): array
    {
        $played = $options->where('decision', 'played');

        return [
            'options' => $options->count(),
            'won' => $options->where('outcome', 'won')->count(),
            'lost' => $options->where('outcome', 'lost')->count(),
            'cancelled' => $options->where('outcome', 'cancelled')->count(),
            'pending' => $options->where('outcome', 'pending')->count(),
            'successRatePercent' => $this->rate($options),
            ...$this->bySource($options),
            'played' => [
                'options' => $played->count(),
                'won' => $played->where('outcome', 'won')->count(),
                'lost' => $played->where('outcome', 'lost')->count(),
                'successRatePercent' => $this->rate($played),
            ],
        ];
    }

    /**
     * Couvertures d’un type : proposées, jouées, résultats et gain net réel (FCFA) sur toutes les couvertures réglées et
     * sur les seules jouées ; ROI = gain net ÷ budget engagé.
     *
     * @return array<string, int|float|null>
     */
    private function coverageBlock($coverages): array
    {
        $settled = $coverages->whereIn('outcome', ['won', 'lost']);
        $played = $settled->where('decision', 'played');
        $roi = fn ($items): ?float => $items->sum('budget') > 0 ? round($items->sum('net_result') / $items->sum('budget') * 100, 1) : null;

        return [
            'proposed' => $coverages->count(),
            'played' => $coverages->where('decision', 'played')->count(),
            'ignored' => $coverages->where('decision', 'ignored')->count(),
            'won' => $settled->where('outcome', 'won')->count(),
            'noGoal' => $settled->where('winning_leg', 'aucun_but')->count(),
            'outsideList' => $settled->where('winning_leg', 'hors_liste')->count(),
            'cancelled' => $coverages->where('outcome', 'cancelled')->count(),
            'pending' => $coverages->where('outcome', 'pending')->count(),
            'successRatePercent' => $settled->isEmpty() ? null : round($settled->where('outcome', 'won')->count() / $settled->count() * 100, 1),
            'net' => (int) $settled->sum('net_result'),
            'roiPercent' => $roi($settled),
            'netPlayed' => (int) $played->sum('net_result'),
            'roiPlayedPercent' => $roi($played),
        ];
    }

    /**
     * Gain net réel du pari ciblé (mise 1) : seulement les options réglées dont la cote « prochain but » est connue ; la
     * cote moyenne du score exact est donnée à côté pour comparaison.
     *
     * @return array<string, mixed>
     */
    private function realGainBlock($options): array
    {
        $exactScore = $options->filter(fn (array $option): bool => is_numeric($option['odds'] ?? null));
        $block = $this->goalFloorBlock($options->map(fn (array $option): array => [...$option, 'odds' => $option['nextGoalOdds'] ?? null]));

        return [
            'options' => $block['options'],
            'withNextGoalOdds' => $options->filter(fn (array $option): bool => is_numeric($option['nextGoalOdds'] ?? null))->count(),
            'settledWithOdds' => $block['settledWithOdds'],
            'won' => $block['won'],
            'lost' => $block['lost'],
            'successRatePercent' => $block['successRatePercent'],
            'averageNextGoalOdds' => $block['averageOdds'],
            'averageExactScoreOdds' => $exactScore->isEmpty() ? null : round($exactScore->avg(fn (array $option): float => (float) $option['odds']), 3),
            'netUnits' => $block['netUnits'],
            'roiPercent' => $block['settledWithOdds'] > 0 && $block['netUnits'] !== null ? round($block['netUnits'] / $block['settledWithOdds'] * 100, 1) : null,
        ];
    }

    /**
     * Colonne de la comparaison Plancher / Plancher+ : paris, matchs, résultats, taux, cote moyenne et gain net (mise 1).
     *
     * @return array<string, mixed>
     */
    private function goalFloorBlock($options): array
    {
        $priced = $options->filter(fn (array $option): bool => is_numeric($option['odds'] ?? null));
        $decided = $priced->whereIn('outcome', ['won', 'lost']);
        $net = $decided->sum(fn (array $option): float => $option['outcome'] === 'won' ? (float) $option['odds'] - 1 : -1.0);

        return [
            'options' => $options->count(),
            'matches' => $options->pluck('match')->unique()->count(),
            'won' => $options->where('outcome', 'won')->count(),
            'lost' => $options->where('outcome', 'lost')->count(),
            'cancelled' => $options->where('outcome', 'cancelled')->count(),
            'pending' => $options->where('outcome', 'pending')->count(),
            'successRatePercent' => $this->rate($options),
            ...$this->bySource($options),
            'averageOdds' => $priced->isEmpty() ? null : round($priced->avg(fn (array $option): float => (float) $option['odds']), 3),
            'netUnits' => $decided->isEmpty() ? null : round($net, 3),
            'settledWithOdds' => $decided->count(),
        ];
    }

    /**
     * Niveau de confiance (« élevée » si le score atteint le seuil du profil enregistré avec l’alerte, sinon « faible ») et
     * tranche de score (0-20, 20-30, 30-40, 40-55, 55+).
     *
     * @param  array<string, mixed>|null  $confidence
     * @return array{0: string, 1: string}
     */
    private function confidenceGroups(?array $confidence): array
    {
        $score = $confidence['score'] ?? null;
        if (! is_numeric($score)) {
            return ['sans score', 'sans score'];
        }

        $score = (float) $score;
        $threshold = is_numeric($confidence['threshold'] ?? null) ? (float) $confidence['threshold'] : 55.0;

        return [
            $score >= $threshold ? 'élevée' : 'faible',
            match (true) {
                $score < 20 => '0-20',
                $score < 30 => '20-30',
                $score < 40 => '30-40',
                $score < 55 => '40-55',
                default => '55+',
            },
        ];
    }

    /**
     * Résultats automatiques et résultats notés à la main, séparément.
     *
     * @return array<string, array{won: int, lost: int, cancelled: int, successRatePercent: float|null}>
     */
    private function bySource($options): array
    {
        $sources = [];
        foreach (['auto', 'manual'] as $source) {
            $group = $options->where('source', $source);
            $sources[$source] = [
                'won' => $group->where('outcome', 'won')->count(),
                'lost' => $group->where('outcome', 'lost')->count(),
                'cancelled' => $group->where('outcome', 'cancelled')->count(),
                'successRatePercent' => $this->rate($group),
            ];
        }

        return $sources;
    }

    private function rate($options): ?float
    {
        $won = $options->where('outcome', 'won')->count();
        $decided = $won + $options->where('outcome', 'lost')->count();

        return $decided === 0 ? null : round($won / $decided * 100, 2);
    }

    private function inferType(OpportunityLog $log): string
    {
        return match (true) {
            $log->rule_id === 'F121-D' => 'over45',
            $log->rule_id === 'F121-E2' => 'halftime_over05',
            in_array($log->selection, ['home', 'away'], true) => 'targeted',
            default => 'neutral',
        };
    }

    /**
     * @return array<string, int>
     */
    private function refusals(\Closure $dateFilter): array
    {
        $refusals = [];
        foreach (OpportunityLog::query()->where('decision', 'no_alert')->tap($dateFilter)->get(['filter_results']) as $log) {
            foreach ($log->filter_results ?? [] as $filter => $result) {
                if (is_array($result) && ($result['passed'] ?? true) === false) {
                    $refusals[$filter] = ($refusals[$filter] ?? 0) + 1;
                }
            }
        }

        return $refusals;
    }
}
