<?php

namespace App\Rules;

/**
 * Module Plancher+ (annexe client « Quoi coder v5 », 2 décembre 2026, sections 2 à 5) : classe pure, séparée du
 * Plancher existant (GoalFloor), qu’elle ne modifie pas. Traduction de regimes.py (regime_over25, plafond, buts_equipe)
 * et du code Plancher+ (total_plancher, total_plancher_possible, total_under, consensus, scan_depart, scan_pause).
 *
 *  - Régime d’après l’Over 2.5, à 0-0 seulement (jamais à la pause) : festival < 1.40, maîtrisé 1.40 à 1.60 inclus,
 *    zone grise de 1.60 à 1.70, fermé > 1.70. Il ne pose aucun pari : il fixe le plafond.
 *  - Plafond, fixé au scan de départ puis mémorisé : maîtrisé, Under 4.5 validé → 4, sinon Under 5.5 validé → 5 ;
 *    fermé, Under 3.5 validé → 3, sinon Under 4.5 validé → 4 ; festival et zone grise : aucun. Une ligne Under est
 *    validée quand 1/cote >= 80 %. Contrôle des Totaux d’équipe (tous régimes, à 0-0) : somme des buts max des deux
 *    équipes d’après leur Under 2.5 (table provisoire). Plafond = le plus bas.
 *  - T_P : plus grand total soutenu par au moins 2 scores atteignables de cote <= 8.00. Le plus grand total soutenu
 *    par un seul score = « but possible, 50 % » : noté, jamais parié.
 *  - T_U : à 0-0, premier chiffre de l’Under 2.5 (minimum 1) ; avec au moins un but, buts + échelle B sur l’Under 4.5.
 *  - N = min(T_P, T_U, plafond) ; une seule lecture : on la prend ; |T_P − T_U| > 1 : « confiance faible ».
 *  - Pari central Over (N − 0.5) (prudent Over (N − 1.5) en réglage) ; jamais une ligne acquise, déjà posée par le
 *    Plancher+ ou sans cote ; cote < 1.25 : « valeur faible ».
 *  - Pause (et suivi, désactivé par défaut) : plafond atteint → rien ; buts >= N du départ → un but de plus s’il en
 *    reste, sinon rien ; même N → confirmer ; restant < 1 → rien ; sinon nouvelle suggestion.
 * Tous les seuils sont des réglages provisoires (Paramètres).
 */
final class GoalFloorPlus
{
    public const SCANS = ['depart', 'suivi', 'pause'];

    public const SCAN_LABELS = ['depart' => 'départ', 'suivi' => 'suivi', 'pause' => 'pause'];

    public const PROPOSE = 'proposer';

    public const CONFIRM = 'confirmer';

    public const NEW_SUGGESTION = 'nouvelle suggestion';

    public const ONE_MORE_GOAL = 'un but de plus';

    public const NOTHING = 'rien';

    public const CEILING_REACHED = 'rien (plafond atteint)';

    public const FESTIVAL = 'festival';

    public const CONTROLLED = 'maîtrisé';

    public const CLOSED = 'fermé';

    public const GREY = 'zone grise';

    /** Consignes du document (section 2), affichées au Journal : lecture de contexte, aucun pari. */
    public const ADVICE = [
        self::FESTIVAL => 'à jouer : Over 3.5, Over 4.5 ; aucun Under ne limite les buts',
        self::CONTROLLED => 'à jouer : Over 2.5 ; Under 4.5 piège, Under 5.5 sécurité ; 2 à 4 buts, 5 parfois',
        self::CLOSED => 'à jouer : Under 4.5 ; à éviter : Over élevés ; 1 à 3 buts',
        self::GREY => 'aucune consigne : lire le Plancher+',
    ];

    /** Ancienne échelle A (v3), gardée seulement comme colonne de test du Journal (section 8). */
    public const SCALE_A = [1.40, 2.50, 3.50, 4.50];

    /** Échelle B provisoire : Under 4.5 → buts de plus. Moins de 1.35 → 1 ; 1.35 à 1.99 → 2 ; 2.00 à 2.99 → 3 ; 3.00 et plus → 4. */
    public const SCALE_B = [1.35, 2.00, 3.00];

    /** Table provisoire des Totaux d’équipe : Under 2.5 d’une équipe → buts max. Moins de 1.40 → 1 ; 1.40 à 1.59 → 2 ; 1.60 à 1.99 → 3 ; 2.00 et plus → 4. */
    public const TEAM_TOTAL_SCALE = [1.40, 1.60, 2.00];

    /**
     * @param  list<float>  $scaleB  Bornes croissantes de l’échelle B.
     * @param  string  $betType  « central » (Over N − 0.5) ou « prudent » (Over N − 1.5).
     * @param  float  $wideScoreOddsLimit  Plancher élargi (colonne de test, sans décider) : scores jusqu’à 9.00 inclus.
     * @param  int  $minScores  Nombre de scores <= 8.00 qui doivent soutenir un total pour qu’il compte dans T_P.
     * @param  float  $ceilingPercent  Une ligne Under est validée quand 1/cote atteint ce pourcentage (80 %).
     * @param  list<float>  $teamTotalScale  Bornes croissantes de la table des Totaux d’équipe.
     */
    public function __construct(
        public readonly float $scoreOddsLimit = 8.00,
        public readonly float $lowValueOdds = 1.25,
        public readonly int $readingGapMax = 1,
        public readonly array $scaleB = self::SCALE_B,
        public readonly string $betType = 'central',
        public readonly float $wideScoreOddsLimit = 9.00,
        public readonly int $minScores = 2,
        public readonly float $festivalBelow = 1.40,
        public readonly float $controlledUpTo = 1.60,
        public readonly float $closedAbove = 1.70,
        public readonly float $ceilingPercent = 80.0,
        public readonly array $teamTotalScale = self::TEAM_TOTAL_SCALE,
        public readonly bool $teamTotalsEnabled = true,
    ) {}

    /**
     * Valeur d’une échelle : 1 sous la première borne, puis +1 à chaque borne atteinte (borne incluse).
     *
     * @param  list<float>  $bounds
     */
    public static function scale(float $odds, array $bounds): int
    {
        $value = 1;
        foreach ($bounds as $bound) {
            if ($odds < (float) $bound) {
                break;
            }
            $value++;
        }

        return $value;
    }

    /**
     * regime_over25() : régime du match, à 0-0 seulement ; null sans cote Over 2.5 ou dès qu’un but est marqué.
     */
    public function regime(?float $over25Odds, int $goals): ?string
    {
        $odds = $this->price($over25Odds);
        if ($odds === null || $goals > 0) {
            return null;
        }

        return match (true) {
            $odds < $this->festivalBelow => self::FESTIVAL,
            $odds <= $this->controlledUpTo => self::CONTROLLED,
            $odds > $this->closedAbove => self::CLOSED,
            default => self::GREY,
        };
    }

    /**
     * plafond() : plafond de buts fixé au départ, avec sa source et le détail des lignes Under et des Totaux d’équipe.
     *
     * @param  array<string, int|float|string|null>  $underLineOdds  Cotes Under du total du match par ligne.
     * @param  array{home?: float, away?: float}  $teamTotalUnder25  Under 2.5 de chaque équipe.
     * @return array{ceiling: int|null, source: string|null, under: array<string, array{odds: float|null, percent: float|null, validated: bool}>, underCeiling: int|null, underSource: string|null, teamCeiling: int|null, teamTotals: array{home: array{odds: float|null, goals: int|null}, away: array{odds: float|null, goals: int|null}}, teamControl: string, threeGoalsPossible: bool, ceilingFourValidated: bool}
     */
    public function ceiling(?string $regime, array $underLineOdds, array $teamTotalUnder25, int $goals): array
    {
        $under = [];
        foreach (['3.5', '4.5', '5.5'] as $line) {
            $odds = $this->price($underLineOdds[$line] ?? null);
            $percent = $odds === null ? null : round(100 / $odds, 1);
            $under[$line] = ['odds' => $odds, 'percent' => $percent, 'validated' => $odds !== null && 100 / $odds >= $this->ceilingPercent - 1e-9];
        }

        [$underCeiling, $underSource] = match (true) {
            $regime === self::CONTROLLED && $under['4.5']['validated'] => [4, 'Under 4.5'],
            $regime === self::CONTROLLED && $under['5.5']['validated'] => [5, 'Under 5.5'],
            $regime === self::CLOSED && $under['3.5']['validated'] => [3, 'Under 3.5'],
            $regime === self::CLOSED && $under['4.5']['validated'] => [4, 'Under 4.5'],
            default => [null, null],
        };

        $home = $this->price($teamTotalUnder25['home'] ?? null);
        $away = $this->price($teamTotalUnder25['away'] ?? null);
        $teamTotals = [
            'home' => ['odds' => $home, 'goals' => $home === null ? null : self::scale($home, $this->teamTotalScale)],
            'away' => ['odds' => $away, 'goals' => $away === null ? null : self::scale($away, $this->teamTotalScale)],
        ];
        [$teamCeiling, $teamControl] = match (true) {
            ! $this->teamTotalsEnabled => [null, 'désactivé dans Paramètres'],
            $goals > 0 => [null, 'non lu : score différent de 0-0'],
            $home === null || $away === null => [null, 'ignoré : cote Under 2.5 '.($home === null && $away === null ? 'des deux équipes' : ($home === null ? 'de l’équipe à domicile' : 'de l’équipe à l’extérieur')).' absente'],
            default => [$teamTotals['home']['goals'] + $teamTotals['away']['goals'], 'appliqué'],
        };

        $candidates = array_filter([$underCeiling, $teamCeiling], fn (?int $value): bool => $value !== null);
        $ceiling = $candidates === [] ? null : min($candidates);
        $source = match (true) {
            $ceiling === null => null,
            $underCeiling === $ceiling && $teamCeiling === $ceiling => "{$underSource} et Totaux d’équipe",
            $underCeiling === $ceiling => $underSource,
            default => 'Totaux d’équipe',
        };

        return [
            'ceiling' => $ceiling,
            'source' => $source,
            'under' => $under,
            'underCeiling' => $underCeiling,
            'underSource' => $underSource,
            'teamCeiling' => $teamCeiling,
            'teamTotals' => $teamTotals,
            'teamControl' => $teamControl,
            // contexte() du document : Under 3.5 sous 70 % (3 buts possibles), Under 4.5 à 80 % ou plus.
            'threeGoalsPossible' => $under['3.5']['odds'] !== null && 100 / $under['3.5']['odds'] < 70,
            'ceilingFourValidated' => $under['4.5']['validated'],
        ];
    }

    /**
     * consensus() du document, avec le détail à journaliser (section 8) et les colonnes de test.
     *
     * @param  array<string, int|float|string|null>  $exactScoreOdds  Cotes de score exact (« 1-2 » => 6.5).
     * @param  array<string, int|float|string|null>  $underLineOdds  Cotes Under du total du match par ligne (« 2.5 » => 2.16).
     * @param  int|null  $ceiling  Plafond mémorisé au départ (null : aucun).
     * @return array<string, mixed>
     */
    public function consensus(int $homeScore, int $awayScore, array $exactScoreOdds, array $underLineOdds, ?int $ceiling = null): array
    {
        $goals = $homeScore + $awayScore;
        $strict = $this->totals($homeScore, $awayScore, $exactScoreOdds, $this->scoreOddsLimit);
        $wide = $this->totals($homeScore, $awayScore, $exactScoreOdds, $this->wideScoreOddsLimit);

        $underLine = $goals === 0 ? '2.5' : '4.5';
        $underOdds = $this->price($underLineOdds[$underLine] ?? null);
        $tu = match (true) {
            $underOdds === null => null,
            $goals === 0 => max(1, (int) floor($underOdds)),
            default => $goals + self::scale($underOdds, $this->scaleB),
        };

        $readings = array_values(array_filter([$strict['tp'], $tu], fn (?int $total): bool => $total !== null));
        $n = $readings === [] ? null : min($readings);
        $capped = $n !== null && $ceiling !== null && $ceiling < $n;
        if ($capped) {
            $n = $ceiling;
        }
        $zeroZero = $goals === 0 ? $this->price($exactScoreOdds['0-0'] ?? null) : null;

        return [
            'goals' => $goals,
            'list' => $strict['list'],
            'totals' => $strict['counts'],
            'tp' => $strict['tp'],
            'tpCount' => $strict['tp'] === null ? 0 : $strict['counts'][$strict['tp']],
            'possible' => $strict['possible'],
            'tu' => $tu,
            'underLine' => $underLine,
            'underOdds' => $underOdds,
            'scale' => $goals === 0 ? 'premier chiffre' : 'B',
            'ceiling' => $ceiling,
            'n' => $n,
            'capped' => $capped,
            'remaining' => $n === null ? null : $n - $goals,
            'butPossible' => $strict['possible'] !== null && $n !== null && $strict['possible'] > $n,
            'lowConfidence' => $strict['tp'] !== null && $tu !== null && abs($strict['tp'] - $tu) > $this->readingGapMax,
            'singleReading' => count($readings) === 1,
            'missing' => array_values(array_filter([$strict['tp'] === null ? 'T_P' : null, $tu === null ? 'T_U' : null])),
            'wide' => ['limit' => $this->wideScoreOddsLimit, 'tp' => $wide['tp'], 'count' => $wide['tp'] === null ? 0 : $wide['counts'][$wide['tp']]],
            'oldScaleA' => $goals === 0 && $underOdds !== null ? self::scale($underOdds, self::SCALE_A) : null,
            'zeroZero' => $goals === 0 ? ['odds' => $zeroZero, 'atMostLimit' => $zeroZero !== null && $zeroZero <= $this->scoreOddsLimit] : null,
            'distribution' => $this->distribution($goals, $underLineOdds),
        ];
    }

    /**
     * Un scan : consensus plafonné, action et pari. Départ (ou sans N de référence) : proposer ; pause et suivi : les
     * cinq cas de la section 4. Le pari « confirmer » n’est reposé que s’il n’a jamais été posé (cote absente au
     * départ, par exemple) : une ligne déjà posée n’est jamais reposée.
     *
     * @param  int|null  $reference  N du dernier scan de ce match (N_dép du document), null s’il n’y en a pas.
     * @param  array<string, int|float|string|null>  $exactScoreOdds
     * @param  array<string, int|float|string|null>  $underLineOdds
     * @param  array<string, int|float|string|null>  $overLineOdds  Cotes Over du total du match par ligne.
     * @param  list<float>  $alreadyPosted  Lignes Over déjà posées par le Plancher+ sur ce match.
     * @param  int|null  $ceiling  Plafond fixé au départ.
     * @return array<string, mixed>
     */
    public function scan(
        int $homeScore,
        int $awayScore,
        ?int $reference,
        array $exactScoreOdds,
        array $underLineOdds,
        array $overLineOdds,
        array $alreadyPosted,
        ?int $ceiling = null,
    ): array {
        $consensus = $this->consensus($homeScore, $awayScore, $exactScoreOdds, $underLineOdds, $ceiling);
        $goals = $consensus['goals'];
        $n = $consensus['n'];
        $remaining = $consensus['remaining'];
        $offset = $this->betType === 'prudent' ? 1.5 : 0.5;

        [$action, $line] = match (true) {
            $n === null => [self::NOTHING, null],
            $ceiling !== null && $goals >= $ceiling => [self::CEILING_REACHED, null],
            $reference === null => $remaining < 1 ? [self::NOTHING, null] : [self::PROPOSE, $n - $offset],
            $goals >= $reference => $remaining >= 1 ? [self::ONE_MORE_GOAL, $goals + 0.5] : [self::NOTHING, null],
            $n === $reference => [self::CONFIRM, $n - $offset],
            $remaining < 1 => [self::NOTHING, null],
            default => [self::NEW_SUGGESTION, $n - $offset],
        };

        $proposal = null;
        $skipped = null;
        if ($line !== null) {
            $bet = 'Over '.GoalFloor::line($line);
            $odds = $this->price($overLineOdds[GoalFloor::line($line)] ?? null);
            $reason = match (true) {
                $line <= $goals => 'ligne déjà acquise',
                $this->posted($line, $alreadyPosted) => 'ligne déjà posée',
                $odds === null => 'cote absente ou verrouillée',
                default => null,
            };
            if ($reason === null) {
                $proposal = ['type' => $this->betType, 'line' => $line, 'bet' => $bet, 'odds' => $odds, 'lowValue' => $odds < $this->lowValueOdds];
            } else {
                $skipped = ['type' => $this->betType, 'line' => $line, 'bet' => $bet, 'reason' => $reason];
            }
        }

        return [...$consensus, 'reference' => $reference, 'action' => $action, 'betType' => $this->betType, 'proposal' => $proposal, 'skipped' => $skipped];
    }

    /**
     * Scan Plancher+ dû : « depart » (1re mi-temps, dans la fenêtre), « pause » (mi-temps), « suivi » (1re ou 2e
     * mi-temps, au moins $interval minutes de jeu après le scan précédent ; désactivé par défaut), sinon null.
     *
     * @param  string|null  $phase  « 1H », « HT » ou « 2H ».
     * @param  array<string, mixed>|null  $state  État du match : depart, pause (faits), lastMinute.
     * @param  array{0: int, 1: int}  $departWindow  Minutes incluses.
     * @param  list<string>  $enabled  Scans activés.
     */
    public static function scanMoment(?string $phase, ?int $minute, ?array $state, array $departWindow = [3, 11], int $interval = 5, array $enabled = self::SCANS): ?string
    {
        $state ??= [];
        [$from, $to] = $departWindow;
        $on = fn (string $scan): bool => in_array($scan, $enabled, true);
        $lastMinute = is_int($state['lastMinute'] ?? null) ? $state['lastMinute'] : null;

        if ($phase === 'HT') {
            return $on('pause') && empty($state['pause']) ? 'pause' : null;
        }

        if (! in_array($phase, ['1H', '2H'], true) || $minute === null || $minute < $from) {
            return null;
        }

        if ($phase === '1H' && $on('depart') && empty($state['depart']) && $lastMinute === null && $minute <= $to) {
            return 'depart';
        }

        if (! $on('suivi')) {
            return null;
        }

        if ($lastMinute === null) {
            // Premier scan du match : après la fenêtre de départ (match suivi tard) ou départ désactivé.
            return $minute > $to || ! $on('depart') ? 'suivi' : null;
        }

        return $minute - $lastMinute >= $interval ? 'suivi' : null;
    }

    /**
     * totaux_plancher() et total_plancher() : scores atteignables de cote <= $limit, nombre de scores par total, T_P
     * (plus grand total soutenu par au moins minScores scores) et total « possible » (plus grand total de la liste).
     *
     * @param  array<string, int|float|string|null>  $exactScoreOdds
     * @return array{list: list<array{score: string, odds: float}>, counts: array<int, int>, tp: int|null, possible: int|null}
     */
    private function totals(int $homeScore, int $awayScore, array $exactScoreOdds, float $limit): array
    {
        $list = (new GoalFloor($limit))->summary($homeScore, $awayScore, $exactScoreOdds)['list'] ?? [];
        $counts = [];
        foreach ($list as $item) {
            [$home, $away] = array_map('intval', explode('-', $item['score']));
            $counts[$home + $away] = ($counts[$home + $away] ?? 0) + 1;
        }
        ksort($counts);
        $supported = array_keys(array_filter($counts, fn (int $count): bool => $count >= $this->minScores));

        return ['list' => $list, 'counts' => $counts, 'tp' => $supported === [] ? null : max($supported), 'possible' => $counts === [] ? null : max(array_keys($counts))];
    }

    /**
     * Répartition des buts restants d’après les cotes Under (colonne de test, sans décider) : 1/cote de chaque ligne,
     * par différence. 0 but de plus = 1/Under (g + 0.5) ; k buts de plus = 1/Under (g + k + 0.5) − 1/Under (g + k − 0.5).
     *
     * @param  array<string, int|float|string|null>  $underLineOdds
     * @return list<array{goals: int, percent: float|null}>
     */
    private function distribution(int $goals, array $underLineOdds): array
    {
        $cumulative = [];
        foreach (range(0, 3) as $more) {
            $odds = $this->price($underLineOdds[GoalFloor::line($goals + $more + 0.5)] ?? null);
            $cumulative[$more] = $odds === null ? null : 1 / $odds;
        }

        $rows = [];
        foreach ($cumulative as $more => $probability) {
            $previous = $more === 0 ? 0.0 : $cumulative[$more - 1];
            $rows[] = ['goals' => $more, 'percent' => $probability === null || $previous === null ? null : round(($probability - $previous) * 100, 1)];
        }

        return $rows;
    }

    /**
     * @param  list<float>  $alreadyPosted
     */
    private function posted(float $line, array $alreadyPosted): bool
    {
        foreach ($alreadyPosted as $posted) {
            if (abs($posted - $line) < 0.001) {
                return true;
            }
        }

        return false;
    }

    private function price(mixed $odds): ?float
    {
        return is_numeric($odds) && is_finite((float) $odds) && (float) $odds > GoalFloor::LOCKED_ODDS ? (float) $odds : null;
    }
}
