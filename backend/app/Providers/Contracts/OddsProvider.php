<?php

namespace App\Providers\Contracts;

use App\Providers\Data\OddsFeed;

interface OddsProvider
{
    /**
     * @param  bool  $includeUnder25  Ajoute la cote Under 2.5 buts (total du match) nécessaire à F121-E2.
     * @param  bool  $includeGoalLines  Ajoute les cotes Over et Under du total du match par ligne (mode Plancher),
     *                                  demandées seulement quand un scan Plancher est dû.
     * @param  bool  $includeTeamTotals  Ajoute la cote Under 2.5 de chaque équipe (Totaux d’équipe, Plancher+), demandée
     *                                   seulement quand un scan de départ Plancher+ est dû.
     * @param  list<string>|null  $goalLinesFor  Matchs (identifiants fournisseur) pour lesquels les lignes sont demandées :
     *                                           sans cotes de score exact pour aucun d’eux dans le relevé, ni lignes Over/Under
     *                                           ni Totaux d’équipe ne sont demandés. Null : pas de filtre.
     */
    public function getLiveOdds(int $scanNumber = 0, bool $includeUnder25 = false, bool $includeGoalLines = false, bool $includeTeamTotals = false, ?array $goalLinesFor = null): OddsFeed;

    /**
     * Cotes Over du total de buts par match et par ligne (« 2.5 » => 1.95), marché Over/Under (pari 36).
     * Appelée seulement à la création d’une alerte (option neutre), jamais à chaque relevé ; réponse gardée 60 s.
     *
     * @return array<string, array<string, float>>
     */
    public function getOverLineOdds(): array;

    /**
     * Cotes du marché « prochain but » d’un match : « Which team will score the Nth goal? » (N = buts marqués + 1),
     * valeurs 1 (domicile), 2 (extérieur) et « No goal ». Appelée seulement à la création d’une alerte ciblée.
     *
     * @return array{home: float|null, away: float|null, none: float|null}|null Null si le marché est absent.
     */
    public function getNextGoalOdds(string $fixtureId, int $goalNumber): ?array;
}
