<?php

namespace App\Providers\Data;

final readonly class FootballMatch
{
    /**
     * @param  array<string, int|float|null|array<string, int|float|null>>  $statistics  Fake : valeurs plates ; API-Football : clés home et away, chacune avec shots, shots_on_target, corners et possession.
     * @param  array<string, int|float>  $exactScoreOdds
     * @param  array{home: int, away: int}|null  $redCards  Cartons rouges (rouge direct ou second jaune) lus dans les événements du flux en direct.
     */
    public function __construct(
        public string $providerMatchId,
        public string $homeTeam,
        public string $awayTeam,
        public string $status,
        public ?string $scenario = null,
        public ?string $competition = null,
        public ?string $kickoffAt = null,
        public ?int $minute = null,
        public ?int $homeScore = null,
        public ?int $awayScore = null,
        public array $statistics = [],
        public ?float $vitalityScore = null,
        public ?string $statusSeconds = null,
        public ?bool $stopped = null,
        public ?bool $blocked = null,
        public ?bool $finished = null,
        public ?string $updatedAt = null,
        public array $exactScoreOdds = [],
        public ?int $leagueId = null,
        public ?bool $statisticsCoverage = null,
        public bool $statisticsCoverageFallback = false,
        public ?int $statisticsCoverageSeason = null,
        public ?int $homeTeamId = null,
        public ?int $awayTeamId = null,
        public ?bool $inPlay = null,
        public ?string $statusShort = null,
        public ?array $redCards = null,
    ) {}
}
