<?php

namespace App\Rules;

/**
 * Module Plancher+ (annexe client « Quoi coder v3 », sections 1 à 5, 29 novembre 2026) : classe pure, séparée du
 * Plancher existant (GoalFloor), qu’elle ne modifie pas. Traduction de total_plancher(), total_under(), consensus(),
 * pari_over(), scan_depart() et scan_pause().
 *
 *  - T_P : total maximal des scores exacts atteignables de cote <= 8.00 (8.00 inclus), même calcul que le Plancher.
 *  - T_U : à 0-0, cote Under 2.5 convertie en buts par l’échelle A ; avec au moins un but, cote Under 4.5 convertie en
 *    buts de plus par l’échelle B, plus les buts déjà marqués. Échelles provisoires, réglables dans Paramètres.
 *  - À partir de 3 buts marqués (réglage provisoire du 1er décembre 2026), T_U est journalisé mais ignoré : N = T_P seul.
 *  - N = min(T_P, T_U) ; une seule lecture disponible : on la prend (« lecture unique », choix du client du
 *    29 novembre 2026) ; |T_P − T_U| > 1 : « confiance faible » (affiché, pas bloqué).
 *  - Pari central Over (N − 0.5) ou prudent Over (N − 1.5) selon le réglage (point ouvert 6 du document) ; jamais une
 *    ligne déjà acquise, déjà posée par le Plancher+ ou sans cote ; cote < 1.25 : « valeur faible » (pas bloqué).
 *  - Scans : départ (1re mi-temps, minute 3 à 11), suivi toutes les 5 minutes de jeu (demande du client du
 *    29 novembre 2026) et pause. Le suivi et la pause comparent N au N de référence (dernier N calculé) : confirmer,
 *    nouvelle suggestion, un but de plus, ou rien (logique de scan_pause() du document).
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

    /** Échelle A (document v3) : Under 2.5 à 0-0 → buts. Moins de 1.40 → 1 ; 1.40 à 2.49 → 2 ; … ; 4.50 et plus → 5. */
    public const SCALE_A = [1.40, 2.50, 3.50, 4.50];

    /** Échelle B (document v3) : Under 4.5 → buts de plus. Moins de 1.35 → 1 ; 1.35 à 1.99 → 2 ; … ; 3.00 et plus → 4. */
    public const SCALE_B = [1.35, 2.00, 3.00];

    /**
     * @param  list<float>  $scaleA  Bornes croissantes de l’échelle A.
     * @param  list<float>  $scaleB  Bornes croissantes de l’échelle B.
     * @param  string  $betType  « central » (Over N − 0.5) ou « prudent » (Over N − 1.5).
     * @param  float  $wideScoreOddsLimit  Plancher élargi (colonne de test, sans décider) : scores jusqu’à 9.00 inclus.
     * @param  int|null  $underIgnoredFromGoals  À partir de ce nombre de buts marqués, T_U ne décide plus (N = T_P seul).
     */
    public function __construct(
        public readonly float $scoreOddsLimit = 8.00,
        public readonly float $lowValueOdds = 1.25,
        public readonly int $readingGapMax = 1,
        public readonly array $scaleA = self::SCALE_A,
        public readonly array $scaleB = self::SCALE_B,
        public readonly string $betType = 'central',
        public readonly float $wideScoreOddsLimit = 9.00,
        public readonly ?int $underIgnoredFromGoals = 3,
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
     * consensus() du document, avec le détail à journaliser (section 5) et les colonnes de test (Plancher élargi,
     * répartition des buts restants par les cotes Under).
     *
     * @param  array<string, int|float|string|null>  $exactScoreOdds  Cotes de score exact (« 1-2 » => 6.5).
     * @param  array<string, int|float|string|null>  $underLineOdds  Cotes Under du total du match par ligne (« 2.5 » => 2.16).
     * @return array{goals: int, list: list<array{score: string, odds: float}>, tp: int|null, tpCount: int, tu: int|null, underLine: string, underOdds: float|null, scale: string, n: int|null, remaining: int|null, tuIgnored: bool, underIgnoredFromGoals: int|null, lowConfidence: bool, singleReading: bool, missing: list<string>, wide: array{limit: float, tp: int|null, count: int}, distribution: list<array{goals: int, percent: float|null}>}
     */
    public function consensus(int $homeScore, int $awayScore, array $exactScoreOdds, array $underLineOdds): array
    {
        $goals = $homeScore + $awayScore;
        $strict = (new GoalFloor($this->scoreOddsLimit))->summary($homeScore, $awayScore, $exactScoreOdds);
        $wide = (new GoalFloor($this->wideScoreOddsLimit))->summary($homeScore, $awayScore, $exactScoreOdds);
        $tp = $strict['totalMax'] ?? null;

        $underLine = $goals === 0 ? '2.5' : '4.5';
        $underOdds = $this->price($underLineOdds[$underLine] ?? null);
        $tu = match (true) {
            $underOdds === null => null,
            $goals === 0 => self::scale($underOdds, $this->scaleA),
            default => $goals + self::scale($underOdds, $this->scaleB),
        };

        // Ajustement du 1er décembre 2026 (provisoire) : à partir de 3 buts marqués, l’Under 4.5 ne dit plus « buts de
        // plus » (à 4-0, il veut dire « plus aucun but ») : T_U est journalisé mais ne décide plus, N = T_P seul.
        $tuIgnored = $this->underIgnoredFromGoals !== null && $goals >= $this->underIgnoredFromGoals;
        $readings = array_values(array_filter([$tp, $tuIgnored ? null : $tu], fn (?int $total): bool => $total !== null));
        $n = $readings === [] ? null : min($readings);

        return [
            'goals' => $goals,
            'list' => $strict['list'] ?? [],
            'tp' => $tp,
            'tpCount' => $this->countAtTotal($strict['list'] ?? [], $tp),
            'tu' => $tu,
            'underLine' => $underLine,
            'underOdds' => $underOdds,
            'scale' => $goals === 0 ? 'A' : 'B',
            'n' => $n,
            'remaining' => $n === null ? null : $n - $goals,
            'tuIgnored' => $tuIgnored,
            'underIgnoredFromGoals' => $this->underIgnoredFromGoals,
            'lowConfidence' => ! $tuIgnored && $tp !== null && $tu !== null && abs($tp - $tu) > $this->readingGapMax,
            'singleReading' => ! $tuIgnored && count($readings) === 1,
            'missing' => array_values(array_filter([$tp === null ? 'T_P' : null, ! $tuIgnored && $tu === null ? 'T_U' : null])),
            'wide' => [
                'limit' => $this->wideScoreOddsLimit,
                'tp' => $wide['totalMax'] ?? null,
                'count' => $this->countAtTotal($wide['list'] ?? [], $wide['totalMax'] ?? null),
            ],
            'distribution' => $this->distribution($goals, $underLineOdds),
        ];
    }

    /**
     * Un scan : consensus, action (départ ou sans référence : proposer ; suivi et pause : confirmer, nouvelle
     * suggestion, un but de plus, rien) et pari. Le pari « confirmer » n’est reposé que s’il n’a jamais été posé (cote
     * absente au scan précédent, par exemple) : une ligne déjà posée n’est jamais reposée.
     *
     * @param  int|null  $reference  N du dernier scan de ce match (N_dép du document), null s’il n’y en a pas.
     * @param  array<string, int|float|string|null>  $exactScoreOdds
     * @param  array<string, int|float|string|null>  $underLineOdds
     * @param  array<string, int|float|string|null>  $overLineOdds  Cotes Over du total du match par ligne.
     * @param  list<float>  $alreadyPosted  Lignes Over déjà posées par le Plancher+ sur ce match.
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
    ): array {
        $consensus = $this->consensus($homeScore, $awayScore, $exactScoreOdds, $underLineOdds);
        $goals = $consensus['goals'];
        $n = $consensus['n'];
        $remaining = $consensus['remaining'];
        $offset = $this->betType === 'prudent' ? 1.5 : 0.5;

        [$action, $line] = match (true) {
            $n === null => [self::NOTHING, null],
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
     * mi-temps, au moins $interval minutes de jeu après le scan précédent ; premier scan d’un match suivi après la
     * fenêtre de départ), sinon null.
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
     * @param  list<array{score: string, odds: float}>  $list
     */
    private function countAtTotal(array $list, ?int $total): int
    {
        return $total === null ? 0 : count(array_filter($list, function (array $item) use ($total): bool {
            [$home, $away] = array_map('intval', explode('-', $item['score']));

            return $home + $away === $total;
        }));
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
