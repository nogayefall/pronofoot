<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\AlertOption;
use App\Models\BetCoverage;
use App\Models\Setting;
use App\Models\TrackedMatch;
use App\Rules\ConfidenceTier;
use App\Services\CoverageService;
use App\Services\ScanSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

final class AdminDashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $now = CarbonImmutable::now();
        $matches = TrackedMatch::query()
            ->where('is_active', true)
            ->orderBy('home_team')
            ->get()
            ->map(function (TrackedMatch $match): array {
                $snapshot = $match->snapshots()->latest('captured_at')->first();

                return [
                    'id' => $match->id,
                    'homeTeam' => $match->home_team,
                    'awayTeam' => $match->away_team,
                    'competition' => $match->competition,
                    'status' => $match->status,
                    'trackingMode' => $match->tracking_mode,
                    'statisticsAvailable' => $match->statistics_available !== false,
                    'minute' => $snapshot?->minute,
                    'homeScore' => $snapshot?->home_score,
                    'awayScore' => $snapshot?->away_score,
                    'vitality' => $snapshot?->vitality_score,
                    'teamStatistics' => $this->teamStatistics($snapshot?->statistics),
                    'statisticsCapturedAt' => $snapshot?->statistics_captured_at?->toIso8601String(),
                    'capturedAt' => $snapshot?->captured_at?->toIso8601String(),
                ];
            });

        $settings = app(ScanSettings::class)->all();
        $threshold = fn (string $key, float $default): float => is_numeric($settings[$key] ?? null) ? (float) $settings[$key] : $default;
        $tierThresholds = [$threshold('rules.neutral_min_confidence', 20.0), $threshold('rules.targeted_min_confidence', 30.0), $threshold('rules.strong_alert_min_confidence', 55.0)];
        $alerts = Alert::query()
            ->whereIn('status', ['queued', 'sent'])
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->with(['opportunityLog.trackedMatch', 'opportunityLog.matchSnapshot', 'options', 'coverage'])
            ->orderBy('expires_at')
            ->get()
            ->map(function (Alert $alert) use ($tierThresholds): array {
                $log = $alert->opportunityLog;
                $match = $log?->trackedMatch;
                $snapshot = $log?->matchSnapshot;
                $confidence = is_array($log?->confidence) ? $log->confidence : null;
                $score = is_numeric($confidence['score'] ?? null) ? (float) $confidence['score'] : null;

                // Données structurées de la carte (le texte Telegram reste dans message, il n’est plus affiché tel quel).
                return [
                    'id' => $alert->id,
                    'message' => $alert->message,
                    'status' => $alert->status,
                    'channel' => $alert->channel,
                    'fallbackUsed' => $alert->fallback_used,
                    'expiresAt' => $alert->expires_at?->toIso8601String(),
                    'createdAt' => $alert->created_at?->toIso8601String(),
                    'match' => $match === null ? null : "{$match->home_team} - {$match->away_team}",
                    'matchId' => $match?->id,
                    'homeTeam' => $match?->home_team,
                    'awayTeam' => $match?->away_team,
                    'rule' => $log?->rule_id,
                    'selection' => $log?->selection,
                    'minute' => $snapshot?->minute,
                    'score' => $snapshot === null || $snapshot->home_score === null ? null : "{$snapshot->home_score}-{$snapshot->away_score}",
                    'confidence' => $score,
                    'confidenceTier' => is_string($confidence['tier'] ?? null) ? $confidence['tier'] : ($score === null ? null : ConfidenceTier::of($score, ...$tierThresholds)),
                    'options' => $alert->options->map(fn (AlertOption $option): array => [
                        'id' => $option->id,
                        'type' => $option->type,
                        'label' => $option->label,
                        'side' => $option->side,
                        'line' => $option->line,
                        'scoreKey' => $option->score_key,
                        'odds' => $option->odds,
                        'nextGoalOdds' => $option->next_goal_odds,
                    ])->values(),
                    // Pari neutre retiré par le scan (ligne déjà posée ou acquise, cote absente) : motif du Journal.
                    'neutralNote' => preg_match('/Pari neutre (Over \d+(?:\.\d+)?) non affiché : (.+?)\.(?:\s|$)/u', (string) $log?->reason, $note) === 1 ? "{$note[1]} non proposé : {$note[2]}" : null,
                    'withheldNote' => preg_match('/Pari ciblé retiré : (.+?)\.(?:\s|$)/u', (string) $log?->reason, $withheld) === 1 ? $withheld[1] : null,
                    // Couverture (document v2) proposée avec cette alerte, s’il y en a une.
                    'coverage' => $alert->coverage === null ? null : CoverageService::serialize($alert->coverage),
                ];
            });

        // Couvertures sans alerte active (mi-temps 0-0, fin de match par le plafond) : encore à décider, proposées depuis
        // moins de la durée d’une alerte.
        $window = $now->subMinutes(max(1, (int) ($settings['alerts.expiration_minutes'] ?? 15)));
        $pendingCoverages = BetCoverage::query()
            ->where('decision', 'unset')
            ->where('outcome', 'pending')
            ->where('created_at', '>', $window)
            ->where(fn ($query) => $query->whereNull('alert_id')->orWhereNotIn('alert_id', $alerts->pluck('id')->all()))
            ->with('trackedMatch:id,home_team,away_team')
            ->latest('id')
            ->get()
            ->map(fn (BetCoverage $coverage): array => [
                ...CoverageService::serialize($coverage),
                'match' => $coverage->trackedMatch === null ? null : $coverage->trackedMatch->home_team.' - '.$coverage->trackedMatch->away_team,
            ])
            ->values();

        $lastPassAt = Cache::get('pronofoot.scan.last_pass_at');
        $scanRunning = Cache::get('pronofoot.scan.running', false);
        $providerStatus = Cache::get('pronofoot.provider_status', []);

        return response()->json([
            'simulation' => config('services.pronofoot.football_driver') === 'fake'
                || config('services.pronofoot.odds_driver') === 'fake',
            'scan' => [
                'active' => $scanRunning === true,
                'lastPassAt' => is_string($lastPassAt) ? $lastPassAt : null,
            ],
            'trackedMatches' => $matches,
            'activeAlerts' => $alerts,
            'pendingCoverages' => $pendingCoverages,
            'quotaMode' => Cache::get('pronofoot.quota.mode', 'normal'),
            'scanMode' => [
                'mode' => Setting::query()->where('key', 'scan.auto_mode')->value('value') === '0' ? 'manual' : 'auto',
                'paused' => Setting::query()->where('key', 'scan.paused')->value('value') === '1',
            ],
            'quotas' => [
                'football' => $providerStatus['football']['requestsRemaining'] ?? null,
                'odds' => $providerStatus['odds']['requestsRemaining'] ?? null,
            ],
            'providerStatus' => $providerStatus,
        ]);
    }

    /**
     * Statistiques brutes par équipe ; une valeur absente reste null et n’est jamais remplacée par 0.
     *
     * @param  array<string, mixed>|null  $statistics
     * @return array{home: array<string, int|float|null>, away: array<string, int|float|null>}|null
     */
    private function teamStatistics(?array $statistics): ?array
    {
        if (! is_array($statistics['home'] ?? null) && ! is_array($statistics['away'] ?? null)) {
            return null;
        }

        $teamStatistics = [];
        foreach (['home', 'away'] as $side) {
            $values = is_array($statistics[$side] ?? null) ? $statistics[$side] : [];
            foreach (['shots', 'shots_on_target', 'corners', 'possession'] as $key) {
                $value = $values[$key] ?? null;
                $teamStatistics[$side][$key] = is_int($value) || is_float($value) ? $value : null;
            }
        }

        return $teamStatistics;
    }
}
