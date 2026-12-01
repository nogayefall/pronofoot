<?php

namespace App\Services;

use App\Jobs\SendAlertNotification;
use App\Models\AlertOption;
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
 * Scans du module Plancher+ (annexe « Quoi coder v3 », sections 1 à 5) pendant le scan réel, séparés du Plancher :
 * départ (1re mi-temps, minute 3 à 11), suivi toutes les 5 minutes de jeu et pause, jamais au relevé d’un but. Réutilise
 * les relevés du passage (scores exacts, lignes Over/Under du total du match, communes à tous les matchs du passage).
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
        $result = $module->scan($home, $away, $reference, $oddsMatch?->exactScoreOdds ?? [], $underLines, $oddsMatch?->overLineOdds ?? [], $posted);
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
            'scaleA' => $module->scaleA,
            'scaleB' => $module->scaleB,
            ...$result,
            'alreadyPosted' => $posted,
            'oddsAvailable' => $oddsMatch !== null,
            'notified' => $notify,
        ];

        return DB::transaction(function () use ($trackedMatch, $snapshot, $profile, $kind, $details, $proposal, $notify, $now, $footballMatch, $module, $result, $home, $away): array {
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
            $trackedMatch->forceFill(['plancher_plus' => $state])->save();

            if ($proposal === null) {
                return ['log' => $log, 'alert' => false];
            }

            $alert = $log->alert()->create([
                'channel' => $notify ? 'pending' : 'none',
                'status' => $notify ? 'queued' : 'silent',
                'message' => $this->formatter->goalFloorPlus($trackedMatch->home_team, $trackedMatch->away_team, $home, $away, $footballMatch->minute, $kind, $result, $module->scoreOddsLimit),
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
            if ($notify) {
                DB::afterCommit(fn () => SendAlertNotification::dispatch($alert->id));
            }

            return ['log' => $log, 'alert' => true];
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
            $this->scale($settings, 'plancher_plus.under25_scale', GoalFloorPlus::SCALE_A),
            $this->scale($settings, 'plancher_plus.under45_scale', GoalFloorPlus::SCALE_B),
            ($settings['plancher_plus.bet_line'] ?? 'central') === 'prudent' ? 'prudent' : 'central',
            $this->decimal($settings, 'plancher_plus.wide_score_odds_limit', 9.00),
            $this->integer($settings, 'plancher_plus.under_ignored_from_goals', 3),
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function reason(array $details): string
    {
        $scan = GoalFloorPlus::SCAN_LABELS[$details['scan']] ?? $details['scan'];
        $limit = number_format($details['scoreOddsLimit'], 2, '.', '');
        $text = "Plancher+, scan {$scan} : "
            .'T_P '.($details['tp'] === null ? "absent (aucun score ≤ {$limit})" : "{$details['tp']} ({$details['tpCount']} score".($details['tpCount'] > 1 ? 's' : '').' à ce total)')
            .' ; T_U '.($details['tu'] === null ? "absent (pas de cote Under {$details['underLine']})" : "{$details['tu']} (Under {$details['underLine']} à ".AlertMessageFormatter::odds($details['underOdds']).", échelle {$details['scale']})")
            .($details['tuIgnored'] ? " ; T_U ignoré ({$details['underIgnoredFromGoals']} buts ou plus)" : '')
            .' ; N '.($details['n'] ?? 'absent').($details['tuIgnored'] ? ' (T_P seul)' : '');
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
