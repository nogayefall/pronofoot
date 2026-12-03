<?php

namespace App\Services;

use App\Models\F162Reading;
use App\Models\RadarReading;
use App\Models\TrackedMatch;
use App\Rules\PressureRadar;
use Illuminate\Support\Collection;

/**
 * Bilan du radar F122 (profil V11.9 v6, section 7) : l’équipe désignée a-t-elle marqué le but suivant ?
 * Un signal = la première lecture d’une équipe à un niveau (alerte haute, critique, très forte) entre deux buts. Résultat :
 * « juste » si cette équipe marque le but suivant, « fausse » si c’est l’adversaire, « aucun but » si le match se termine
 * sans but (hors taux), « en attente » si le match continue. Groupes : par niveau, avec ou sans baisse continue (×2 ou
 * plus), avec ou sans pression de son côté (F124, plus de tirs + corners sur 10 minutes), écart ≤ 0.50 ou plus.
 */
final class RadarBilan
{
    /**
     * @return array{signals: list<array<string, mixed>>, groups: list<array{label: string, good: int, bad: int, rate: float|null}>}
     */
    public function build(?int $limitMatches = null): array
    {
        $matchIds = RadarReading::query()->select('tracked_match_id')->distinct()->orderByDesc('tracked_match_id')
            ->when($limitMatches !== null, fn ($query) => $query->limit($limitMatches))
            ->pluck('tracked_match_id');
        $matches = TrackedMatch::query()->whereIn('id', $matchIds)->get()->keyBy('id');
        $goals = F162Reading::query()->whereIn('tracked_match_id', $matchIds)->where('event', F162Reading::GOAL)
            ->orderBy('captured_at')->orderBy('id')->get()->groupBy('tracked_match_id');
        $signals = [];
        RadarReading::query()->whereIn('tracked_match_id', $matchIds)
            ->whereIn('level', [PressureRadar::HIGH, PressureRadar::CRITICAL, PressureRadar::VERY_STRONG])
            ->orderBy('captured_at')->orderBy('id')
            ->get()
            ->groupBy('tracked_match_id')
            ->each(function (Collection $readings, int $matchId) use (&$signals, $matches, $goals): void {
                $signals = [...$signals, ...$this->signals($readings, $goals[$matchId] ?? collect(), $matches[$matchId] ?? null)];
            });
        usort($signals, fn (array $left, array $right): int => strcmp((string) $right['at'], (string) $left['at']));

        return ['signals' => $signals, 'groups' => $this->groups($signals)];
    }

    /**
     * @param  Collection<int, RadarReading>  $readings
     * @param  Collection<int, F162Reading>  $goals
     * @return list<array<string, mixed>>
     */
    public function signals(Collection $readings, Collection $goals, ?TrackedMatch $match): array
    {
        $seen = [];
        $signals = [];
        foreach ($readings as $reading) {
            $segment = $goals->filter(fn (F162Reading $goal): bool => $goal->captured_at->lessThanOrEqualTo($reading->captured_at))->count();
            $key = "{$segment}.{$reading->side}.{$reading->level}";
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $next = $goals->first(fn (F162Reading $goal): bool => $goal->captured_at->greaterThan($reading->captured_at));
            $result = match (true) {
                $next === null && ($match === null || $match->is_active) => 'en attente',
                $next === null => 'aucun but',
                $next->scorer === $reading->side => 'juste',
                $next->scorer === 'both' => 'incertain',
                default => 'fausse',
            };
            $signals[] = [
                'match' => $match === null ? '?' : $match->home_team.' - '.$match->away_team,
                'at' => $reading->captured_at->toIso8601String(),
                'minute' => $reading->minute,
                'score' => "{$reading->home_score}-{$reading->away_score}",
                'side' => $reading->side,
                'team' => $match === null ? $reading->side : ($reading->side === 'home' ? $match->home_team : $match->away_team),
                'level' => $reading->level,
                'drop' => $reading->drop_percent,
                'odds' => $reading->odds,
                'reference' => $reading->reference,
                'streak' => $reading->streak,
                'gap' => $reading->gap,
                'role' => $reading->role,
                'pressure' => PressureRadar::pressureSide($reading->pressure) === $reading->side,
                'pressureKnown' => PressureRadar::pressureSide($reading->pressure) !== null,
                'next' => $next === null ? null : ['scorer' => $next->scorer, 'minute' => $next->minute],
                'result' => $result,
            ];
        }

        return $signals;
    }

    /**
     * @param  list<array<string, mixed>>  $signals
     * @return list<array{label: string, good: int, bad: int, rate: float|null}>
     */
    public function groups(array $signals): array
    {
        $decided = array_values(array_filter($signals, fn (array $signal): bool => in_array($signal['result'], ['juste', 'fausse'], true)));
        $groups = [
            'Tous les signaux' => $decided,
            'Alerte haute' => fn (array $signal): bool => $signal['level'] === PressureRadar::HIGH,
            'Alerte critique' => fn (array $signal): bool => $signal['level'] === PressureRadar::CRITICAL,
            'Très forte' => fn (array $signal): bool => $signal['level'] === PressureRadar::VERY_STRONG,
            'Avec baisse continue (×2 ou plus)' => fn (array $signal): bool => $signal['streak'] >= 2,
            'Sans baisse continue' => fn (array $signal): bool => $signal['streak'] < 2,
            'Avec pression de son côté' => fn (array $signal): bool => $signal['pressure'],
            'Sans pression de son côté' => fn (array $signal): bool => $signal['pressureKnown'] && ! $signal['pressure'],
            'Écart ≤ 0.50' => fn (array $signal): bool => $signal['gap'] !== null && $signal['gap'] <= 0.5,
            'Écart > 0.50' => fn (array $signal): bool => $signal['gap'] !== null && $signal['gap'] > 0.5,
        ];
        $rows = [];
        foreach ($groups as $label => $filter) {
            $members = is_array($filter) ? $filter : array_filter($decided, $filter);
            $good = count(array_filter($members, fn (array $signal): bool => $signal['result'] === 'juste'));
            $total = count($members);
            $rows[] = ['label' => $label, 'good' => $good, 'bad' => $total - $good, 'rate' => $total === 0 ? null : round($good / $total * 100, 1)];
        }

        return $rows;
    }
}
