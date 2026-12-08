<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\BetCoverage;
use App\Models\MatchSnapshot;
use App\Models\OpportunityLog;
use App\Models\TrackedMatch;
use App\Rules\Coverage;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Couvertures (document « Quoi coder : couverture du prochain but », v2) : création, résultat et décision.
 *
 *  - Cas normal : alerte ciblée et marché « prochain but » disponible → calculer_couverture (équipe désignée = A).
 *    Pas de marché : pas de couverture (pas de repli sur le score exact).
 *  - Mi-temps : 0-0 à la pause, total N du Plancher+ de 1 à coverage.halftime_max_total → scores de total N.
 *  - Fin de match : F121-D déclenchée, ou buts marqués = plafond − 1 → scores du total buts + 1.
 *
 * Résultat à la fin du match : case gagnante (gain net = mise × cote − budget), « aucun_but » ou « hors_liste »
 * (−budget), annulé (0). Rien n’est misé automatiquement.
 */
final class CoverageService
{
    public function __construct(private readonly ScanSettings $scanSettings) {}

    /**
     * @return array{enabled: bool, budget: int, rounding: int, mode: string, share: float, halftimeMaxTotal: int, endOfMatch: bool}
     */
    public function settings(): array
    {
        $settings = $this->scanSettings->all();
        $int = fn (string $key, int $default): int => is_int($settings[$key] ?? null) && $settings[$key] > 0 ? $settings[$key] : $default;
        $share = $settings['coverage.weighted_share'] ?? null;

        return [
            'enabled' => ($settings['coverage.enabled'] ?? true) !== false,
            'budget' => $int('coverage.budget', 10000),
            'rounding' => $int('coverage.rounding', Coverage::DEFAULT_ROUNDING),
            'mode' => ($settings['coverage.mode'] ?? null) === Coverage::WEIGHTED ? Coverage::WEIGHTED : Coverage::BALANCED,
            'share' => is_numeric($share) && (float) $share > 0 && (float) $share < 1 ? (float) $share : 0.70,
            'halftimeMaxTotal' => $int('coverage.halftime_max_total', 2),
            'endOfMatch' => ($settings['coverage.end_of_match_enabled'] ?? true) !== false,
        ];
    }

    /**
     * Cas normal : couverture prochain but d’une alerte ciblée (équipe désignée en A).
     *
     * @param  array{home: float|null, away: float|null, none: float|null}|null  $market
     */
    public function forTargetedAlert(Alert $alert, TrackedMatch $trackedMatch, ?MatchSnapshot $snapshot, string $side, ?array $market, int $homeScore, int $awayScore, ?int $minute): ?BetCoverage
    {
        $settings = $this->settings();
        $other = $side === 'home' ? 'away' : 'home';
        $oddsA = $market[$side] ?? null;
        $oddsB = $market[$other] ?? null;
        if (! $settings['enabled'] || ! in_array($side, ['home', 'away'], true) || ! is_float($oddsA) || ! is_float($oddsB) || $oddsA <= 1 || $oddsB <= 1) {
            return null;
        }

        try {
            $result = Coverage::calculerCouverture($oddsA, $oddsB, $settings['budget'], $settings['mode'], $settings['mode'] === Coverage::WEIGHTED ? $settings['share'] : null, $settings['rounding']);
        } catch (InvalidArgumentException) {
            return null;
        }

        $team = fn (string $key): string => $key === 'home' ? $trackedMatch->home_team : $trackedMatch->away_team;

        return BetCoverage::query()->create([
            'tracked_match_id' => $trackedMatch->id,
            'opportunity_log_id' => $alert->opportunity_log_id,
            'alert_id' => $alert->id,
            'match_snapshot_id' => $snapshot?->id,
            'kind' => 'prochain_but',
            'mode' => $settings['mode'],
            'budget' => $settings['budget'],
            'rounding' => $settings['rounding'],
            'legs' => [
                ['key' => $side, 'label' => $team($side), 'odds' => $oddsA, 'stake' => $result['mise_a'], 'netIfWins' => $result['gain_net_si_a'], 'chosen' => true],
                ['key' => $other, 'label' => $team($other), 'odds' => $oddsB, 'stake' => $result['mise_b'], 'netIfWins' => $result['gain_net_si_b'], 'chosen' => false],
            ],
            'no_goal_odds' => is_float($market['none'] ?? null) ? $market['none'] : null,
            'sum_probabilities' => $result['somme_probas'],
            'minute' => $minute,
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'total' => null,
        ]);
    }

    /**
     * Exceptions mi-temps 0-0 et fin de match : scores exacts ≤ 8.00 dont la somme des buts vaut le total, au moins 2.
     * Une seule couverture par match, par type et par total.
     *
     * @param  array<string, float>  $exactScoreOdds
     */
    public function forScores(string $kind, TrackedMatch $trackedMatch, ?OpportunityLog $log, ?Alert $alert, ?MatchSnapshot $snapshot, array $exactScoreOdds, int $total, int $homeScore, int $awayScore, ?int $minute, float $scoreOddsLimit = 8.00): ?BetCoverage
    {
        $settings = $this->settings();
        if (! $settings['enabled'] || ! in_array($kind, ['scores_mi_temps', 'scores_fin'], true) || ($kind === 'scores_fin' && ! $settings['endOfMatch'])) {
            return null;
        }

        if (BetCoverage::query()->where('tracked_match_id', $trackedMatch->id)->where('kind', $kind)->where('total', $total)->exists()) {
            return null;
        }

        $scores = Coverage::scoresPourTotal($exactScoreOdds, $total, $scoreOddsLimit);
        if ($scores === []) {
            return null;
        }

        $result = Coverage::couvertureScores($scores, $settings['budget'], $settings['rounding']);
        $legs = [];
        foreach ($scores as $score => $odds) {
            $legs[] = ['key' => $score, 'label' => $score, 'odds' => $odds, 'stake' => $result['mises'][$score], 'netIfWins' => (int) round($result['gain_net_si'][$score]), 'chosen' => false];
        }

        return BetCoverage::query()->create([
            'tracked_match_id' => $trackedMatch->id,
            'opportunity_log_id' => $log?->id,
            'alert_id' => $alert?->id,
            'match_snapshot_id' => $snapshot?->id,
            'kind' => $kind,
            'mode' => Coverage::BALANCED,
            'budget' => $settings['budget'],
            'rounding' => $settings['rounding'],
            'legs' => $legs,
            'no_goal_odds' => null,
            'sum_probabilities' => $result['somme_probas'],
            'minute' => $minute,
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'total' => $total,
        ]);
    }

    /**
     * Fin de match : résultat de chaque couverture du match encore en attente.
     *
     * @param  array{home: int, away: int, minute: int|null}|null  $finalScore
     */
    public function settleMatch(TrackedMatch $trackedMatch, bool $cancelled, ?array $finalScore, ?CarbonImmutable $now = null): int
    {
        $final = $finalScore ?? $this->lastScore($trackedMatch);
        $settled = 0;
        foreach (BetCoverage::query()->where('tracked_match_id', $trackedMatch->id)->where('outcome', 'pending')->with('alert.options')->get() as $coverage) {
            $settled += $this->settle($coverage, $cancelled, $final, $now) ? 1 : 0;
        }

        return $settled;
    }

    /**
     * Après une correction manuelle de l’option ciblée : la couverture prochain but de l’alerte suit (match terminé).
     */
    public function resyncAlert(Alert $alert): void
    {
        $coverage = BetCoverage::query()->where('alert_id', $alert->id)->where('kind', 'prochain_but')->with('alert.options', 'trackedMatch')->first();
        if ($coverage === null || $coverage->trackedMatch?->is_active !== false) {
            return;
        }

        $coverage->forceFill(['outcome' => 'pending', 'winning_leg' => null, 'net_result' => null, 'settled_at' => null]);
        $this->settle($coverage, false, $this->lastScore($coverage->trackedMatch));
    }

    /**
     * @param  array{home: int, away: int}|null  $final
     */
    private function settle(BetCoverage $coverage, bool $cancelled, ?array $final, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        if ($cancelled) {
            $coverage->forceFill(['outcome' => 'cancelled', 'winning_leg' => null, 'net_result' => 0, 'settled_at' => $now])->save();

            return true;
        }

        $winner = match ($coverage->kind) {
            'prochain_but' => $this->nextGoalWinner($coverage, $final),
            default => $final === null ? null : ($this->legByKey($coverage, "{$final['home']}-{$final['away']}") !== null ? "{$final['home']}-{$final['away']}" : 'hors_liste'),
        };
        if ($winner === null) {
            return false;
        }

        if ($winner === 'annule') {
            $coverage->forceFill(['outcome' => 'cancelled', 'winning_leg' => null, 'net_result' => 0, 'settled_at' => $now])->save();

            return true;
        }

        $leg = $this->legByKey($coverage, $winner);
        $coverage->forceFill([
            'outcome' => $leg === null ? 'lost' : 'won',
            'winning_leg' => $winner,
            'net_result' => $leg === null ? -$coverage->budget : (int) round($leg['stake'] * $leg['odds'] - $coverage->budget),
            'settled_at' => $now,
        ])->save();

        return true;
    }

    /**
     * Prochain but : d’après le résultat (automatique ou corrigé) de l’option ciblée de l’alerte. Gagnée : l’équipe
     * désignée a marqué ; perdue : l’autre équipe si un but a suivi, sinon aucun but. Null tant que l’option attend.
     *
     * @param  array{home: int, away: int}|null  $final
     */
    private function nextGoalWinner(BetCoverage $coverage, ?array $final): ?string
    {
        $targeted = $coverage->alert?->options->firstWhere('type', 'targeted');
        $chosen = collect($coverage->legs)->firstWhere('chosen', true)['key'] ?? null;
        $other = collect($coverage->legs)->firstWhere('chosen', false)['key'] ?? null;

        return match ($targeted?->outcome) {
            'won' => $chosen,
            'cancelled' => 'annule',
            'lost' => $final !== null && $coverage->home_score + $coverage->away_score < $final['home'] + $final['away'] ? $other : 'aucun_but',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function legByKey(BetCoverage $coverage, string $key): ?array
    {
        return collect($coverage->legs)->firstWhere('key', $key);
    }

    /**
     * @return array{home: int, away: int}|null
     */
    private function lastScore(TrackedMatch $trackedMatch): ?array
    {
        $snapshot = $trackedMatch->snapshots()->whereNotNull('home_score')->whereNotNull('away_score')->latest('captured_at')->latest('id')->first();

        return $snapshot === null ? null : ['home' => (int) $snapshot->home_score, 'away' => (int) $snapshot->away_score];
    }

    /**
     * Décision de l’admin (Joué / Ignoré), comme les options.
     */
    public function decide(BetCoverage $coverage, string $decision): BetCoverage
    {
        if (! in_array($decision, BetCoverage::DECISIONS, true)) {
            throw new InvalidArgumentException('Décision inconnue.');
        }

        $coverage->forceFill(['decision' => $decision])->save();

        return $coverage;
    }

    /**
     * Données d’affichage (cockpit, Journal) : cases, risque « perte si aucune case ne gagne », seuil d’équilibre.
     *
     * @return array<string, mixed>
     */
    public static function serialize(BetCoverage $coverage): array
    {
        return [
            'id' => $coverage->id,
            'kind' => $coverage->kind,
            'kindLabel' => BetCoverage::KIND_LABELS[$coverage->kind] ?? $coverage->kind,
            'mode' => $coverage->mode,
            'budget' => $coverage->budget,
            'legs' => array_values($coverage->legs ?? []),
            'noGoalOdds' => $coverage->no_goal_odds,
            'noGoalPercent' => $coverage->no_goal_odds === null ? null : Coverage::impliedPercent($coverage->no_goal_odds),
            'sumProbabilities' => $coverage->sum_probabilities,
            'thresholdPercent' => (int) round($coverage->sum_probabilities * 100),
            'lossIfNone' => -$coverage->budget,
            'minute' => $coverage->minute,
            'score' => "{$coverage->home_score}-{$coverage->away_score}",
            'total' => $coverage->total,
            'decision' => $coverage->decision,
            'outcome' => $coverage->outcome,
            'winningLeg' => $coverage->winning_leg,
            'netResult' => $coverage->net_result,
            'settledAt' => $coverage->settled_at?->toIso8601String(),
        ];
    }
}
