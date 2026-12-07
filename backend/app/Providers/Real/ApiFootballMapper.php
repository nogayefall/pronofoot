<?php

namespace App\Providers\Real;

use App\Providers\Data\FootballFeed;
use App\Providers\Data\FootballMatch;
use App\Providers\Data\OddsFeed;
use App\Providers\Data\OddsMatch;
use JsonException;

final class ApiFootballMapper
{
    /**
     * Codes « In Play » de la documentation API-Football (docs/api-football-documentation.md).
     */
    private const IN_PLAY_STATUS_CODES = ['1H', 'HT', '2H', 'ET', 'BT', 'P', 'SUSP', 'INT', 'LIVE'];

    public function map(string $rawResponse): FootballFeed
    {
        return $this->mapFootball($rawResponse);
    }

    /**
     * @param  array<string, string>  $rawStatisticsResponses  Réponses fixtures/statistics brutes, indexées par identifiant de match.
     */
    public function mapFootball(
        string $rawResponse,
        ?string $rawStatisticsResponse = null,
        ?string $statisticsMatchId = null,
        ?int $requestsUsed = null,
        ?int $requestsRemaining = null,
        ?int $requestsLimit = null,
        ?string $rawCoverageResponse = null,
        array $rawStatisticsResponses = [],
    ): FootballFeed {
        $statisticsResponses = $rawStatisticsResponses;
        if ($rawStatisticsResponse !== null && $statisticsMatchId !== null) {
            $statisticsResponses[$statisticsMatchId] ??= $rawStatisticsResponse;
        }

        try {
            $payload = json_decode($rawResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new FootballFeed(
                driver: 'real',
                reachable: false,
                statisticsAvailable: null,
                statusMessage: 'La réponse fixtures?live=all ne contient pas un document JSON valide.',
                requestsUsed: $requestsUsed,
                requestsRemaining: $requestsRemaining,
                requestsLimit: $requestsLimit,
                rawResponse: $rawResponse,
                statisticsMatchId: $statisticsMatchId,
                rawStatisticsResponse: $rawStatisticsResponse,
            );
        }

        if (! is_array($payload) || ! is_array($payload['response'] ?? null)) {
            return new FootballFeed(
                driver: 'real',
                reachable: true,
                statisticsAvailable: null,
                statusMessage: 'La réponse fixtures?live=all ne contient pas la liste response attendue.',
                requestsUsed: $requestsUsed,
                requestsRemaining: $requestsRemaining,
                requestsLimit: $requestsLimit,
                rawResponse: $rawResponse,
                statisticsMatchId: $statisticsMatchId,
                rawStatisticsResponse: $rawStatisticsResponse,
            );
        }

        $coverage = $this->statisticsCoverageByLeague($rawCoverageResponse);
        $matches = [];
        foreach ($payload['response'] as $item) {
            if (! is_array($item) || ! is_array($item['fixture'] ?? null)) {
                continue;
            }

            $fixtureId = $item['fixture']['id'] ?? null;
            if ((! is_string($fixtureId) || ! ctype_digit($fixtureId))
                && (! is_int($fixtureId) || $fixtureId < 1)) {
                continue;
            }

            $status = $item['fixture']['status'] ?? [];
            $teams = $item['teams'] ?? [];
            $goals = $item['goals'] ?? [];
            $league = is_array($item['league'] ?? null) ? $item['league'] : [];
            $leagueId = is_numeric($league['id'] ?? null) ? (int) $league['id'] : null;
            $matchSeason = is_numeric($league['season'] ?? null) ? (int) $league['season'] : null;
            $leagueCoverage = $leagueId === null ? null : ($coverage[(string) $leagueId] ?? null);
            $coverageSeason = $matchSeason;
            $coverageFallback = false;
            $statisticsCoverage = null;
            if ($leagueCoverage !== null) {
                if ($matchSeason !== null && array_key_exists((string) $matchSeason, $leagueCoverage['seasons'])) {
                    $statisticsCoverage = $leagueCoverage['seasons'][(string) $matchSeason];
                } elseif ($leagueCoverage['current'] !== null) {
                    $coverageFallback = true;
                    $coverageSeason = $leagueCoverage['current'];
                    $statisticsCoverage = $leagueCoverage['seasons'][(string) $coverageSeason] ?? null;
                }
            }
            $homeTeamId = $this->teamId($teams['home']['id'] ?? null);
            $awayTeamId = $this->teamId($teams['away']['id'] ?? null);
            $rawMatchStatistics = $statisticsResponses[(string) $fixtureId] ?? null;
            $matches[] = new FootballMatch(
                providerMatchId: (string) $fixtureId,
                homeTeam: $this->availableString($teams['home']['name'] ?? null),
                awayTeam: $this->availableString($teams['away']['name'] ?? null),
                status: $this->availableString($status['long'] ?? null),
                minute: is_numeric($status['elapsed'] ?? null) ? (int) $status['elapsed'] : null,
                homeScore: is_numeric($goals['home'] ?? null) ? (int) $goals['home'] : null,
                awayScore: is_numeric($goals['away'] ?? null) ? (int) $goals['away'] : null,
                competition: $this->competition($league),
                kickoffAt: is_string($item['fixture']['date'] ?? null) && trim($item['fixture']['date']) !== ''
                    ? $item['fixture']['date']
                    : null,
                statistics: $rawMatchStatistics === null
                    ? []
                    : $this->teamStatistics($rawMatchStatistics, $homeTeamId, $awayTeamId),
                leagueId: $leagueId,
                statisticsCoverage: $statisticsCoverage,
                statisticsCoverageFallback: $coverageFallback,
                statisticsCoverageSeason: $coverageSeason,
                homeTeamId: $homeTeamId,
                awayTeamId: $awayTeamId,
                inPlay: is_string($status['short'] ?? null)
                    ? in_array($status['short'], self::IN_PLAY_STATUS_CODES, true)
                    : null,
                statusShort: is_string($status['short'] ?? null) && trim($status['short']) !== '' ? strtoupper(trim($status['short'])) : null,
                redCards: $this->redCards($item['events'] ?? null, $homeTeamId, $awayTeamId),
            );
        }

        $statisticsAvailable = $statisticsResponses === []
            ? null
            : collect($matches)->contains(fn (FootballMatch $match): bool => $this->hasStatisticValue($match->statistics));
        $statisticsMessage = $statisticsAvailable === true
            ? 'Statistiques API-Football lues par équipe : tirs, tirs cadrés, corners et possession. La vitalité est calculée par le scan selon le barème de l’annexe.'
            : $this->statisticsStatusMessage($statisticsResponses === [] ? null : (string) reset($statisticsResponses));

        return new FootballFeed(
            driver: 'real',
            reachable: true,
            statisticsAvailable: $statisticsAvailable,
            statusMessage: $statisticsMessage,
            matches: $matches,
            requestsUsed: $requestsUsed,
            requestsRemaining: $requestsRemaining,
            requestsLimit: $requestsLimit,
            rawResponse: $rawResponse,
            statisticsMatchId: $statisticsMatchId,
            rawStatisticsResponse: $rawStatisticsResponse,
        );
    }

    /**
     * @return array<string, array{seasons: array<string, bool|null>, current: int|null}>
     */
    private function statisticsCoverageByLeague(?string $rawResponse): array
    {
        if ($rawResponse === null) {
            return [];
        }

        try {
            $payload = json_decode($rawResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($payload) || ! is_array($payload['response'] ?? null)) {
            return [];
        }

        $coverage = [];
        foreach ($payload['response'] as $entry) {
            if (! is_array($entry)
                || ! is_array($entry['league'] ?? null)
                || ! is_array($entry['seasons'] ?? null)) {
                continue;
            }

            $leagueId = $entry['league']['id'] ?? null;
            if (! is_int($leagueId) && ! (is_string($leagueId) && ctype_digit($leagueId))) {
                continue;
            }

            $coverage[(string) $leagueId] ??= ['seasons' => [], 'current' => null];
            foreach ($entry['seasons'] as $season) {
                if (! is_array($season)) {
                    continue;
                }

                $year = $season['year'] ?? null;
                if (! is_int($year) && ! (is_string($year) && ctype_digit($year))) {
                    continue;
                }

                $statistics = $season['coverage']['fixtures']['statistics_fixtures'] ?? null;
                $coverage[(string) $leagueId]['seasons'][(string) $year] = is_bool($statistics) ? $statistics : null;
                if (($season['current'] ?? null) === true) {
                    $coverage[(string) $leagueId]['current'] = (int) $year;
                }
            }
        }

        return $coverage;
    }

    public function mapOdds(
        string $rawResponse,
        ?int $requestsUsed = null,
        ?int $requestsRemaining = null,
        ?int $requestsLimit = null,
    ): OddsFeed {
        try {
            $payload = json_decode($rawResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new OddsFeed(
                driver: 'api_football',
                reachable: false,
                exactScoreMarketAvailable: false,
                overUnderMarketAvailable: null,
                statusMessage: 'La réponse odds/live?bet=23 ne contient pas un document JSON valide.',
                requestsUsed: $requestsUsed,
                requestsRemaining: $requestsRemaining,
                rawResponse: $rawResponse,
                matchesWithExactScoreMarket: 0,
                requestsLimit: $requestsLimit,
            );
        }

        if (! is_array($payload) || ! is_array($payload['response'] ?? null)) {
            return new OddsFeed(
                driver: 'api_football',
                reachable: true,
                exactScoreMarketAvailable: false,
                overUnderMarketAvailable: null,
                statusMessage: 'La réponse odds/live?bet=23 ne contient pas la liste response attendue.',
                requestsUsed: $requestsUsed,
                requestsRemaining: $requestsRemaining,
                rawResponse: $rawResponse,
                matchesWithExactScoreMarket: 0,
                requestsLimit: $requestsLimit,
            );
        }

        $matches = [];
        $matchesWithMarket = 0;
        foreach ($payload['response'] as $item) {
            if (! is_array($item) || ! is_array($item['odds'] ?? null)) {
                continue;
            }

            $exactScoreOdds = [];
            $hasMarket = false;
            foreach ($item['odds'] as $market) {
                if (! is_array($market)
                    || ($market['id'] ?? null) !== 23
                    || ! is_array($market['values'] ?? null)) {
                    continue;
                }

                $hasMarket = true;
                foreach ($market['values'] as $value) {
                    if (! is_array($value)
                        || ($value['suspended'] ?? false) === true
                        || ! is_string($value['value'] ?? null)
                        || ! preg_match('/^\d{1,2}-\d{1,2}$/', $value['value'])
                        || ! is_numeric($value['odd'] ?? null)
                        || ! is_finite((float) $value['odd'])
                        || (float) $value['odd'] <= 0) {
                        continue;
                    }

                    $exactScoreOdds[$value['value']] = (float) $value['odd'];
                }
            }

            if ($hasMarket) {
                $matchesWithMarket++;
            }

            if (! $hasMarket
                || ! is_array($item['fixture'] ?? null)
                || ! is_array($item['fixture']['status'] ?? null)
                || ! is_array($item['status'] ?? null)
                || ! isset($item['fixture']['id'])) {
                continue;
            }

            $fixtureStatus = $item['fixture']['status'];
            $status = $item['status'];
            if (strcasecmp((string) ($fixtureStatus['long'] ?? ''), 'Not Started') === 0) {
                continue;
            }

            $teams = $item['teams'] ?? [];
            $matches[] = new OddsMatch(
                providerMatchId: (string) $item['fixture']['id'],
                exactScoreOdds: $exactScoreOdds,
                minute: is_numeric($fixtureStatus['elapsed'] ?? null) ? (int) $fixtureStatus['elapsed'] : null,
                homeScore: is_numeric($teams['home']['goals'] ?? null) ? (int) $teams['home']['goals'] : null,
                awayScore: is_numeric($teams['away']['goals'] ?? null) ? (int) $teams['away']['goals'] : null,
                stopped: is_bool($status['stopped'] ?? null) ? $status['stopped'] : null,
            );
        }

        return new OddsFeed(
            driver: 'api_football',
            reachable: true,
            exactScoreMarketAvailable: $matchesWithMarket > 0,
            overUnderMarketAvailable: null,
            statusMessage: $matchesWithMarket > 0
                ? 'Marché API-Football bet 23 disponible ; les cotes suspendues sont ignorées.'
                : 'Aucun match ne contient le marché API-Football bet 23.',
            matches: $matches,
            requestsUsed: $requestsUsed,
            requestsRemaining: $requestsRemaining,
            rawResponse: $rawResponse,
            matchesWithExactScoreMarket: $matchesWithMarket,
            requestsLimit: $requestsLimit,
        );
    }

    /**
     * Nom de la ligue suivi du pays fourni par API-Football (sauf « World »), pour distinguer les homonymes.
     *
     * @param  array<string, mixed>  $league
     */
    /**
     * Cartons rouges de chaque équipe d’après les événements du flux en direct (aucune requête de plus) : « Red Card » et
     * « Second Yellow card ». Null si les événements manquent.
     *
     * @return array{home: int, away: int}|null
     */
    private function redCards(mixed $events, ?int $homeTeamId, ?int $awayTeamId): ?array
    {
        if (! is_array($events) || $homeTeamId === null || $awayTeamId === null) {
            return null;
        }

        $cards = ['home' => 0, 'away' => 0];
        foreach ($events as $event) {
            if (! is_array($event) || ($event['type'] ?? null) !== 'Card' || ! in_array($event['detail'] ?? null, ['Red Card', 'Second Yellow card'], true)) {
                continue;
            }

            $team = $this->teamId($event['team']['id'] ?? null);
            if ($team === $homeTeamId) {
                $cards['home']++;
            } elseif ($team === $awayTeamId) {
                $cards['away']++;
            }
        }

        return $cards;
    }

    private function competition(array $league): string
    {
        $name = $this->availableString($league['name'] ?? null);
        $country = $league['country'] ?? null;
        if ($name === 'Non disponible' || ! is_string($country) || trim($country) === '' || $country === 'World') {
            return $name;
        }

        return "{$name} · {$country}";
    }

    /**
     * Cote Under 2.5 (total du match) par match, lue dans odds/live?bet=36 « Over/Under Line ».
     * Format observé dans la capture réelle du 13 novembre 2026 : valeurs « Over »/« Under », handicap texte
     * (« 2.5 ») égal au total de buts du match, champ suspended. Seule une valeur unique, non suspendue et de cote
     * positive est retenue ; plusieurs valeurs Under 2.5 pour un même match rendent la cote indisponible.
     *
     * @return array<string, float>|null Null si la réponse n’a pas la structure attendue.
     */
    public function mapUnder25Odds(string $rawResponse): ?array
    {
        try {
            $payload = json_decode($rawResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($payload) || ! is_array($payload['response'] ?? null)) {
            return null;
        }

        $odds = [];
        foreach ($payload['response'] as $item) {
            $fixtureId = $item['fixture']['id'] ?? null;
            if (! is_array($item) || (! is_int($fixtureId) && ! (is_string($fixtureId) && ctype_digit($fixtureId)))) {
                continue;
            }

            $candidates = [];
            foreach (is_array($item['odds'] ?? null) ? $item['odds'] : [] as $market) {
                if (! is_array($market) || ($market['id'] ?? null) !== 36 || ! is_array($market['values'] ?? null)) {
                    continue;
                }

                foreach ($market['values'] as $value) {
                    if (is_array($value)
                        && ($value['value'] ?? null) === 'Under'
                        && is_numeric($value['handicap'] ?? null)
                        && (float) $value['handicap'] === 2.5
                        && ($value['suspended'] ?? null) === false
                        && is_numeric($value['odd'] ?? null)
                        && is_finite((float) $value['odd'])
                        && (float) $value['odd'] > 0) {
                        $candidates[] = (float) $value['odd'];
                    }
                }
            }

            if (count($candidates) === 1) {
                $odds[(string) $fixtureId] = $candidates[0];
            }
        }

        return $odds;
    }

    /**
     * Cotes « Over » du total de buts par ligne (« 1.5 » => 1.85), lues dans odds/live?bet=36 « Over/Under Line ».
     * Option neutre « un but de plus dans le match ». Mêmes contrôles que l’Under 2.5 : valeur non suspendue, cote
     * positive, une seule valeur par ligne (sinon la ligne est ignorée).
     *
     * @return array<string, array<string, float>>|null Null si la réponse n’a pas la structure attendue.
     */
    /**
     * Marché « Which team will score the Nth goal? » (N = rang du prochain but) dans odds/live?fixture=ID : valeurs
     * 1 (domicile), 2 (extérieur), « No goal » ; valeur suspendue ou cote non positive : null. Le marché des prolongations
     * (« … goal in extra time? ») est ignoré.
     *
     * @return array{home: float|null, away: float|null, none: float|null}|null Null si le marché est absent.
     */
    public function mapNextGoalOdds(string $rawResponse, int $goalNumber): ?array
    {
        try {
            $payload = json_decode($rawResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        foreach (is_array($payload['response'] ?? null) ? $payload['response'] : [] as $item) {
            foreach (is_array($item['odds'] ?? null) ? $item['odds'] : [] as $market) {
                if (preg_match('/^Which team will score the (\d+)(st|nd|rd|th) goal\?$/', (string) ($market['name'] ?? ''), $match) !== 1 || (int) $match[1] !== $goalNumber) {
                    continue;
                }

                $odds = ['home' => null, 'away' => null, 'none' => null];
                foreach (is_array($market['values'] ?? null) ? $market['values'] : [] as $value) {
                    $key = ['1' => 'home', '2' => 'away', 'No goal' => 'none'][(string) ($value['value'] ?? '')] ?? null;
                    if ($key !== null && empty($value['suspended']) && is_numeric($value['odd'] ?? null) && (float) $value['odd'] > 1) {
                        $odds[$key] = (float) $value['odd'];
                    }
                }
                if ($odds['home'] !== null || $odds['away'] !== null) {
                    return $odds;
                }
            }
        }

        return null;
    }

    public function mapOverLineOdds(string $rawResponse): ?array
    {
        return $this->mapGoalLineOdds($rawResponse, 36, 'Over', false);
    }

    /**
     * Cotes Over ou Under du total de buts par ligne, lues dans odds/live?bet=36 (« Over/Under Line ») ou bet=25
     * (« Match Goals »). Valeur non suspendue, cote positive, une seule valeur par ligne (sinon la ligne est ignorée).
     * Mode Plancher : lignes entières et quarts de ligne (2.25, 2.75) ignorés, ils ne servent ni aux paris ni au Journal.
     *
     * @return array<string, array<string, float>>|null Null si la réponse n’a pas la structure attendue.
     */
    public function mapGoalLineOdds(string $rawResponse, int $betId, string $side, bool $halfLinesOnly = true): ?array
    {
        try {
            $payload = json_decode($rawResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($payload) || ! is_array($payload['response'] ?? null)) {
            return null;
        }

        $odds = [];
        foreach ($payload['response'] as $item) {
            $fixtureId = is_array($item) ? ($item['fixture']['id'] ?? null) : null;
            if (! is_int($fixtureId) && ! (is_string($fixtureId) && ctype_digit($fixtureId))) {
                continue;
            }

            $lines = [];
            foreach (is_array($item['odds'] ?? null) ? $item['odds'] : [] as $market) {
                if (! is_array($market) || ($market['id'] ?? null) !== $betId || ! is_array($market['values'] ?? null)) {
                    continue;
                }

                foreach ($market['values'] as $value) {
                    if (is_array($value)
                        && ($value['value'] ?? null) === $side
                        && is_numeric($value['handicap'] ?? null)
                        && (! $halfLinesOnly || fmod((float) $value['handicap'], 1.0) === 0.5)
                        && ($value['suspended'] ?? null) === false
                        && is_numeric($value['odd'] ?? null)
                        && is_finite((float) $value['odd'])
                        && (float) $value['odd'] > 0) {
                        $lines[number_format((float) $value['handicap'], 1, '.', '')][] = (float) $value['odd'];
                    }
                }
            }

            foreach ($lines as $line => $candidates) {
                if (count($candidates) === 1) {
                    $odds[(string) $fixtureId][(string) $line] = $candidates[0];
                }
            }
        }

        return $odds;
    }

    private function availableString(mixed $value): string
    {
        return is_string($value) && trim($value) !== '' ? $value : 'Non disponible';
    }

    private function statisticsStatusMessage(?string $rawStatisticsResponse): string
    {
        if ($rawStatisticsResponse === null) {
            return 'Les champs football live sont lus ; les statistiques ne sont pas demandées.';
        }

        try {
            $payload = json_decode($rawStatisticsResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'Les statistiques du match échantillon ne sont pas disponibles : réponse JSON invalide.';
        }

        if (is_array($payload) && ($payload['results'] ?? null) === 0) {
            return 'Les statistiques du match échantillon ne sont pas disponibles : API-Football a renvoyé results=0.';
        }

        return 'Les statistiques sont non disponibles : aucune valeur de tirs, tirs cadrés, corners ou possession n’est associée aux équipes du match.';
    }

    /**
     * Lit uniquement les quatre statistiques retenues, associées au domicile et à l’extérieur par team.id.
     *
     * @return array{}|array{home: array{shots: int|float|null, shots_on_target: int|float|null, corners: int|float|null, possession: int|float|null}, away: array{shots: int|float|null, shots_on_target: int|float|null, corners: int|float|null, possession: int|float|null}}
     */
    private function teamStatistics(string $rawStatisticsResponse, ?int $homeTeamId, ?int $awayTeamId): array
    {
        try {
            $payload = json_decode($rawStatisticsResponse, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($payload) || ! is_array($payload['response'] ?? null)) {
            return [];
        }

        $byTeam = [];
        foreach ($payload['response'] as $entry) {
            if (! is_array($entry) || ! is_array($entry['statistics'] ?? null)) {
                continue;
            }

            $teamId = $this->teamId($entry['team']['id'] ?? null);
            if ($teamId !== null) {
                $byTeam[$teamId] = $entry['statistics'];
            }
        }

        $home = $homeTeamId === null ? null : ($byTeam[$homeTeamId] ?? null);
        $away = $awayTeamId === null ? null : ($byTeam[$awayTeamId] ?? null);
        if ($home === null && $away === null) {
            return [];
        }

        return [
            'home' => $this->readStatistics($home ?? []),
            'away' => $this->readStatistics($away ?? []),
        ];
    }

    /**
     * @param  array<int, mixed>  $statistics
     * @return array{shots: int|float|null, shots_on_target: int|float|null, corners: int|float|null, possession: int|float|null}
     */
    private function readStatistics(array $statistics): array
    {
        $types = [
            'Total Shots' => 'shots',
            'Shots on Goal' => 'shots_on_target',
            'Corner Kicks' => 'corners',
            'Ball Possession' => 'possession',
        ];
        $values = array_fill_keys(array_values($types), null);

        foreach ($statistics as $statistic) {
            if (! is_array($statistic) || ! is_string($statistic['type'] ?? null)) {
                continue;
            }

            $key = $types[$statistic['type']] ?? null;
            if ($key === null) {
                continue;
            }

            $values[$key] = $key === 'possession'
                ? $this->percentage($statistic['value'] ?? null)
                : $this->count($statistic['value'] ?? null);
        }

        return $values;
    }

    private function count(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private function percentage(mixed $value): int|float|null
    {
        if (is_string($value) && preg_match('/^\s*(\d{1,3}(?:\.\d+)?)\s*%\s*$/', $value, $matches) === 1) {
            $number = (float) $matches[1];
        } elseif (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } else {
            return null;
        }

        if ($number < 0 || $number > 100) {
            return null;
        }

        return floor($number) === $number ? (int) $number : $number;
    }

    private function teamId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * @param  array<string, mixed>  $statistics
     */
    private function hasStatisticValue(array $statistics): bool
    {
        foreach (['home', 'away'] as $side) {
            foreach (is_array($statistics[$side] ?? null) ? $statistics[$side] : [] as $value) {
                if ($value !== null) {
                    return true;
                }
            }
        }

        return false;
    }
}
