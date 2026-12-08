<?php

namespace App\Services;

use App\Jobs\SendAlertNotification;
use App\Models\AlertOption;
use App\Models\BetCoverage;
use App\Models\MatchSnapshot;
use App\Models\OpportunityLog;
use App\Models\RuleProfile;
use App\Models\TrackedMatch;
use App\Notifications\AlertMessageFormatter;
use App\Providers\Data\FootballMatch;
use App\Providers\Data\OddsMatch;
use App\Rules\GoalFloorPlus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Scans du module Plancher+ (annexe « Quoi coder v5 », sections 2 à 5 et 8) pendant le scan réel, séparés du Plancher :
 * départ (1re mi-temps, minute 3 à 11) et pause ; le suivi toutes les 5 minutes existe mais est désactivé. Jamais au
 * relevé d’un but. Au départ, le régime (Over 2.5 à 0-0) et le plafond de buts (lignes Under et Totaux d’équipe) sont
 * lus puis mémorisés dans l’état du match : la pause les relit, ils ne sont jamais recalculés. Réutilise les relevés du
 * passage (scores exacts, lignes Over/Under du total du match, Totaux d’équipe au départ).
 * Chaque scan écrit une ligne au Journal (règle « Plancher+ ») ; s’il propose un pari, une alerte « PLANCHER+ » avec une
 * option (central ou prudent), notée à la fin du match, et un message Telegram si le réglage l’autorise.
 */
final class GoalFloorPlusScanService
{
    public const RULE_ID = 'Plancher+';

    public const EVENT_TYPE = 'plancher_plus_scan';

    public const OPTION_TYPES = ['plancher_plus_central', 'plancher_plus_prudent'];

    public function __construct(private readonly AlertMessageFormatter $formatter = new AlertMessageFormatter) {}

    /**
     * Scan Plancher+ dû pour ce match à ce relevé, d’après les réglages (module activé, fenêtre de départ, intervalle
     * du suivi, scans activés).
     *
     * @param  array<string, int|float|bool|array|string|null>  $settings
     */
    public function dueScan(TrackedMatch $trackedMatch, FootballMatch $footballMatch, array $settings): ?string
    {
        if (! $this->enabled($settings, 'plancher_plus.enabled')) {
            return null;
        }

        $enabled = array_values(array_filter([
            'depart',
            $this->enabled($settings, 'plancher_plus.scan_suivi_enabled') ? 'suivi' : null,
            $this->enabled($settings, 'plancher_plus.scan_pause_enabled') ? 'pause' : null,
        ]));

        return GoalFloorPlus::scanMoment(
            GoalFloorScanService::phase($footballMatch),
            $footballMatch->minute,
            is_array($trackedMatch->plancher_plus) ? $trackedMatch->plancher_plus : null,
            [$this->integer($settings, 'plancher_plus.depart_minute_from', 3), $this->integer($settings, 'plancher_plus.depart_minute_to', 11)],
            $this->integer($settings, 'plancher_plus.suivi_interval_minutes', 5),
            $enabled,
        );
    }

    /**
     * Exécute le scan, l’inscrit au Journal et met à jour l’état du match (scans faits, minute, N de référence).
     *
     * @param  array<string, int|float|bool|array|string|null>  $settings
     * @return array{log: OpportunityLog, alert: bool}
     */
    public function scan(
        TrackedMatch $trackedMatch,
        MatchSnapshot $snapshot,
        FootballMatch $footballMatch,
        ?OddsMatch $oddsMatch,
        string $kind,
        array $settings,
        ?RuleProfile $profile,
        CarbonImmutable $now,
    ): array {
        $module = $this->module($settings);
        $home = (int) $footballMatch->homeScore;
        $away = (int) $footballMatch->awayScore;
        $state = is_array($trackedMatch->plancher_plus) ? $trackedMatch->plancher_plus : [];
        $reference = is_int($state['reference'] ?? null) ? $state['reference'] : null;
        $posted = $this->postedLines($trackedMatch);
        $underLines = $oddsMatch?->underLineOdds ?? [];
        if (! isset($underLines['2.5']) && $oddsMatch?->under25Odds !== null) {
            $underLines['2.5'] = $oddsMatch->under25Odds;
        }
        if ($kind === 'depart') {
            // Régime et plafond : lus au départ seulement, puis mémorisés (section 2).
            $over25 = $oddsMatch?->overLineOdds['2.5'] ?? null;
            $regime = $module->regime(is_numeric($over25) ? (float) $over25 : null, $home + $away);
            $ceilingInfo = $module->ceiling($regime, $underLines, $oddsMatch?->teamTotalUnder25 ?? [], $home + $away);
            $context = [
                'regime' => $regime,
                'regimeOver25' => is_numeric($over25) ? (float) $over25 : null,
                'regimeNote' => $regime !== null ? null : ($home + $away > 0 ? 'non lu : un but déjà marqué au départ' : 'non lu : cote Over 2.5 absente'),
                'ceiling' => $ceilingInfo['ceiling'],
                'ceilingSource' => $ceilingInfo['source'],
                'ceilingDetail' => $ceilingInfo,
                'ceilingFromDeparture' => false,
            ];
        } else {
            $context = [
                'regime' => $state['regime'] ?? null,
                'regimeOver25' => $state['regimeOver25'] ?? null,
                'regimeNote' => match (true) {
                    ! isset($state['depart']) => 'pas de scan de départ : ni régime ni plafond',
                    ! empty($state['departFailed']) => 'départ tenté sans résultat : ni régime ni plafond',
                    default => null,
                },
                'ceiling' => is_int($state['ceiling'] ?? null) ? $state['ceiling'] : null,
                'ceilingSource' => $state['ceilingSource'] ?? null,
                'ceilingDetail' => null,
                'ceilingFromDeparture' => isset($state['depart']),
            ];
        }
        $result = $module->scan($home, $away, $reference, $oddsMatch?->exactScoreOdds ?? [], $underLines, $oddsMatch?->overLineOdds ?? [], $posted, $context['ceiling']);
        $proposal = $result['proposal'];
        $notify = $proposal !== null && $this->enabled($settings, 'plancher_plus.notify');

        $details = [
            'mode' => 'Plancher+',
            'scan' => $kind,
            'minute' => $footballMatch->minute,
            'score' => "{$home}-{$away}",
            'scoreOddsLimit' => $module->scoreOddsLimit,
            'lowValueOdds' => $module->lowValueOdds,
            'readingGapMax' => $module->readingGapMax,
            'minScores' => $module->minScores,
            'scaleB' => $module->scaleB,
            ...$context,
            'advice' => GoalFloorPlus::ADVICE[$context['regime']] ?? null,
            ...$result,
            'alreadyPosted' => $posted,
            'oddsAvailable' => $oddsMatch !== null,
            'notified' => $notify,
        ];

        return DB::transaction(function () use ($trackedMatch, $snapshot, $profile, $kind, $details, $proposal, $notify, $now, $footballMatch, $module, $result, $home, $away, $context, $oddsMatch): array {
            TrackedMatch::query()->whereKey($trackedMatch->id)->lockForUpdate()->firstOrFail();
            $log = OpportunityLog::query()->create([
                'tracked_match_id' => $trackedMatch->id,
                'match_snapshot_id' => $snapshot->id,
                'rule_profile_id' => $profile?->id,
                'event_type' => self::EVENT_TYPE,
                'rule_id' => self::RULE_ID,
                'decision' => $proposal === null ? 'no_alert' : 'alert',
                'suggested_action' => $proposal['bet'] ?? null,
                'plancher' => $details,
                'reason' => $this->reason($details),
                'evaluated_at' => $now,
                'first_evaluated_at' => $now,
                'repeat_count' => 1,
            ]);

            $state = is_array($trackedMatch->plancher_plus) ? $trackedMatch->plancher_plus : [];
            // Départ et pause : faits une seule fois ; suivi : nombre de scans.
            $state[$kind] = $kind === 'suivi' ? (int) ($state['suivi'] ?? 0) + 1 : $now->toIso8601String();
            $state['lastMinute'] = $footballMatch->minute ?? ($kind === 'pause' ? 45 : ($state['lastMinute'] ?? null));
            if ($result['n'] !== null) {
                $state['reference'] = $result['n'];
            }
            if ($kind === 'depart') {
                $state['regime'] = $context['regime'];
                $state['regimeOver25'] = $context['regimeOver25'];
                $state['ceiling'] = $context['ceiling'];
                $state['ceilingSource'] = $context['ceilingSource'];
            }
            $trackedMatch->forceFill(['plancher_plus' => $state])->save();

            // Couverture, exception 1 (document v2) : 0-0 à la pause, le Plancher+ voit 1 à 2 buts → scores de ce total.
            $coverage = $this->halftimeCoverage($trackedMatch, $log, $snapshot, $kind, $home, $away, $result['n'], $oddsMatch, $footballMatch, $module->scoreOddsLimit);

            if ($proposal === null) {
                return ['log' => $log, 'alert' => false];
            }

            $alert = $log->alert()->create([
                'channel' => $notify ? 'pending' : 'none',
                'status' => $notify ? 'queued' : 'silent',
                'message' => $this->formatter->goalFloorPlus($trackedMatch->home_team, $trackedMatch->away_team, $home, $away, $footballMatch->minute, $kind, [...$context, ...$result], $module->scoreOddsLimit),
                // Pari sur le total du match : valable jusqu’à la fin du match.
                'expires_at' => null,
            ]);
            $alert->options()->create([
                'position' => 1,
                'type' => 'plancher_plus_'.$proposal['type'],
                'label' => $proposal['type'] === 'prudent' ? 'Plancher+ prudent' : 'Plancher+ central',
                'line' => $proposal['bet'],
                'odds' => $proposal['odds'],
                'decision' => 'unset',
                'outcome' => 'pending',
            ]);
            $coverage?->forceFill(['alert_id' => $alert->id])->save();
            if ($notify) {
                DB::afterCommit(fn () => SendAlertNotification::dispatch($alert->id));
            }

            return ['log' => $log, 'alert' => true];
        });
    }

    private function halftimeCoverage(TrackedMatch $trackedMatch, OpportunityLog $log, MatchSnapshot $snapshot, string $kind, int $home, int $away, mixed $total, ?OddsMatch $oddsMatch, FootballMatch $footballMatch, float $scoreOddsLimit): ?BetCoverage
    {
        if ($kind !== 'pause' || $home + $away !== 0 || ! is_int($total) || $total < 1 || $oddsMatch === null) {
            return null;
        }

        try {
            $coverages = app(CoverageService::class);
            if ($total > $coverages->settings()['halftimeMaxTotal']) {
                return null;
            }

            return $coverages->forScores('scores_mi_temps', $trackedMatch, $log, null, $snapshot, $oddsMatch->exactScoreOdds, $total, $home, $away, $footballMatch->minute ?? 45, $scoreOddsLimit);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Scan tenté sans résultat (essais épuisés) : ligne au Journal avec le motif, scan marqué fait (départ sans régime ni
     * plafond, pause), ou suivi suivant reporté de l’intervalle. Aucun pari.
     */
    public function markFailed(
        TrackedMatch $trackedMatch,
        ?MatchSnapshot $snapshot,
        ?FootballMatch $footballMatch,
        string $kind,
        string $reason,
        int $attempts,
        ?RuleProfile $profile,
        CarbonImmutable $now,
    ): OpportunityLog {
        $label = GoalFloorPlus::SCAN_LABELS[$kind] ?? $kind;
        $score = $footballMatch?->homeScore === null || $footballMatch->awayScore === null ? null : "{$footballMatch->homeScore}-{$footballMatch->awayScore}";

        return DB::transaction(function () use ($trackedMatch, $snapshot, $footballMatch, $kind, $reason, $attempts, $profile, $now, $label, $score): OpportunityLog {
            TrackedMatch::query()->whereKey($trackedMatch->id)->lockForUpdate()->firstOrFail();
            $log = OpportunityLog::query()->create([
                'tracked_match_id' => $trackedMatch->id,
                'match_snapshot_id' => $snapshot?->id,
                'rule_profile_id' => $profile?->id,
                'event_type' => self::EVENT_TYPE,
                'rule_id' => self::RULE_ID,
                'decision' => 'no_alert',
                'plancher' => ['mode' => 'Plancher+', 'scan' => $kind, 'minute' => $footballMatch?->minute, 'score' => $score, 'failed' => true, 'attempts' => $attempts, 'failureReason' => $reason],
                'reason' => "Plancher+, scan {$label} : tenté {$attempts} fois sans résultat (dernier motif : {$reason}) ; aucun pari.",
                'evaluated_at' => $now,
                'first_evaluated_at' => $now,
                'repeat_count' => 1,
            ]);
            $state = is_array($trackedMatch->plancher_plus) ? $trackedMatch->plancher_plus : [];
            $state[$kind] = $kind === 'suivi' ? (int) ($state['suivi'] ?? 0) + 1 : $now->toIso8601String();
            $state['lastMinute'] = $footballMatch?->minute ?? ($kind === 'pause' ? 45 : ($state['lastMinute'] ?? null));
            if ($kind === 'depart') {
                $state['departFailed'] = true;
            }
            $trackedMatch->forceFill(['plancher_plus' => $state])->save();

            return $log;
        });
    }

    /**
     * Lignes Over déjà posées par le Plancher+ sur ce match, quelle que soit leur décision : jamais de doublon sur la
     * même ligne. Le Plancher et l’option neutre ne comptent pas (deux modules séparés, comparés dans Statistiques).
     *
     * @return list<float>
     */
    public function postedLines(TrackedMatch $trackedMatch): array
    {
        return AlertOption::query()
            ->whereIn('type', self::OPTION_TYPES)
            ->whereHas('alert.opportunityLog', fn ($query) => $query->where('tracked_match_id', $trackedMatch->id))
            ->pluck('line')
            ->map(fn (?string $line): ?float => is_string($line) && preg_match('/Over\s+(\d+(?:\.\d+)?)/i', $line, $match) ? (float) $match[1] : null)
            ->filter(fn (?float $line): bool => $line !== null)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, int|float|bool|array|string|null>  $settings
     */
    private function module(array $settings): GoalFloorPlus
    {
        return new GoalFloorPlus(
            $this->decimal($settings, 'plancher_plus.score_odds_limit', 8.00),
            $this->decimal($settings, 'plancher_plus.low_value_odds', 1.25),
            $this->integer($settings, 'plancher_plus.reading_gap_max', 1),
            $this->scale($settings, 'plancher_plus.under45_scale', GoalFloorPlus::SCALE_B),
            ($settings['plancher_plus.bet_line'] ?? 'central') === 'prudent' ? 'prudent' : 'central',
            $this->decimal($settings, 'plancher_plus.wide_score_odds_limit', 9.00),
            $this->integer($settings, 'plancher_plus.tp_min_scores', 2),
            $this->decimal($settings, 'plancher_plus.regime_festival_below', 1.40),
            $this->decimal($settings, 'plancher_plus.regime_controlled_up_to', 1.60),
            $this->decimal($settings, 'plancher_plus.regime_closed_above', 1.70),
            $this->decimal($settings, 'plancher_plus.ceiling_validated_percent', 80.0),
            $this->scale($settings, 'plancher_plus.team_total_scale', GoalFloorPlus::TEAM_TOTAL_SCALE),
            $this->enabled($settings, 'plancher_plus.team_totals_enabled'),
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function reason(array $details): string
    {
        $scan = GoalFloorPlus::SCAN_LABELS[$details['scan']] ?? $details['scan'];
        $limit = number_format($details['scoreOddsLimit'], 2, '.', '');
        $regime = $details['regime'] === null
            ? 'régime '.($details['regimeNote'] ?? 'non lu')
            : "régime {$details['regime']}".($details['regimeOver25'] === null ? '' : ' (Over 2.5 à '.AlertMessageFormatter::odds((float) $details['regimeOver25']).')');
        $ceiling = $details['ceiling'] === null
            ? 'aucun plafond'
            : "plafond {$details['ceiling']} ({$details['ceilingSource']}".($details['ceilingFromDeparture'] ? ', fixé au départ' : '').')';
        $team = $details['ceilingDetail']['teamControl'] ?? null;
        $text = "Plancher+, scan {$scan} : {$regime} ; {$ceiling}"
            .($team === null ? '' : ' ; Totaux d’équipe '.($team === 'appliqué'
                ? $details['ceilingDetail']['teamTotals']['home']['goals'].' + '.$details['ceilingDetail']['teamTotals']['away']['goals'].' = '.$details['ceilingDetail']['teamCeiling']
                : $team))
            .' ; T_P '.($details['tp'] === null ? "absent (aucun total soutenu par {$details['minScores']} scores ≤ {$limit})" : "{$details['tp']} ({$details['tpCount']} scores)")
            .($details['butPossible'] ? " ; but possible {$details['possible']} (50 %, jamais parié)" : '')
            .' ; T_U '.($details['tu'] === null ? "absent (pas de cote Under {$details['underLine']})" : "{$details['tu']} (Under {$details['underLine']} à ".AlertMessageFormatter::odds($details['underOdds']).", {$details['scale']})")
            .' ; N '.($details['n'] ?? 'absent').($details['capped'] ? ' (plafonné)' : '');
        if ($details['singleReading']) {
            $text .= ' (lecture unique)';
        }
        if ($details['lowConfidence']) {
            $text .= ' ; confiance faible';
        }
        if ($details['reference'] !== null) {
            $text .= " ; N de référence {$details['reference']}";
        }

        $text .= ' ; action : '.$details['action'];
        if ($details['proposal'] !== null) {
            $proposal = $details['proposal'];

            return $text.' ; pari '.($proposal['type'] === 'prudent' ? 'prudent ' : 'central ').$proposal['bet'].' @'.AlertMessageFormatter::odds($proposal['odds'])
                .($proposal['lowValue'] ? ' (valeur faible)' : '').'.';
        }

        return $text.($details['skipped'] === null ? ' ; aucun pari.' : " ; {$details['skipped']['bet']} écarté ({$details['skipped']['reason']}).");
    }

    /**
     * @param  array<string, int|float|bool|array|string|null>  $settings
     * @param  list<float>  $default
     * @return list<float>
     */
    private function scale(array $settings, string $key, array $default): array
    {
        $value = $settings[$key] ?? null;
        if (! is_array($value) || $value === [] || array_filter($value, fn (mixed $bound): bool => ! is_int($bound) && ! is_float($bound)) !== []) {
            return $default;
        }

        return array_map('floatval', array_values($value));
    }

    /**
     * @param  array<string, int|float|bool|array|string|null>  $settings
     */
    private function enabled(array $settings, string $key): bool
    {
        return ($settings[$key] ?? true) !== false;
    }

    /**
     * @param  array<string, int|float|bool|array|string|null>  $settings
     */
    private function integer(array $settings, string $key, int $default): int
    {
        return is_int($settings[$key] ?? null) ? $settings[$key] : $default;
    }

    /**
     * @param  array<string, int|float|bool|array|string|null>  $settings
     */
    private function decimal(array $settings, string $key, float $default): float
    {
        $value = $settings[$key] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : $default;
    }
}
