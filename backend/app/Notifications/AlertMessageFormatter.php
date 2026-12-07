<?php

namespace App\Notifications;

use App\Rules\ConfidenceTier;
use Carbon\CarbonInterface;

/**
 * Messages envoyés à l’administrateur, d’après l’exemple de la section 5 du CDC Phase 1 : courts, en français,
 * lisibles sur téléphone, en texte brut. Aucun message ne promet de gain.
 */
final class AlertMessageFormatter
{
    public const DISCLAIMER = 'Signal de détection, sans garantie de gain. Aucun pari n’est placé.';

    /**
     * @param  string  $level  Critique, Haute, Mi-temps, Neutre (ou un libellé configuré).
     * @param  string|null  $target  Équipe ciblée (prochain but), null pour un pari sur le total de buts.
     * @param  string|null  $bet  Pari suggéré quand il ne porte pas sur une équipe (Over 4.5, Over 0.5 2e MT).
     * @param  array<string, float>  $oddsLines  Cotes à afficher, par libellé (ex. « Cote suggérée (0-3) » => 3.75).
     * @param  list<array<string, mixed>>  $options  Options proposées : ciblée (prochain but d’une équipe) et neutre (un but de plus).
     * @param  bool  $vitalityUnavailable  Match suivi sans statistiques : vitalité non disponible.
     */
    public function opportunity(
        string $homeTeam,
        string $awayTeam,
        ?int $homeScore,
        ?int $awayScore,
        ?int $minute,
        string $level,
        string $rule,
        ?string $target,
        ?string $bet,
        array $oddsLines,
        ?float $gap,
        ?float $vitality,
        ?float $trend,
        CarbonInterface $expiresAt,
        ?float $confidence = null,
        array $options = [],
        bool $vitalityUnavailable = false,
        ?float $confidenceThreshold = null,
        ?string $note = null,
        ?string $confidenceTier = null,
        ?float $strongThreshold = null,
    ): string {
        $lines = [
            $this->levelTitle($level).' · valable jusqu’à '.$expiresAt->format('H:i'),
            $this->matchLine($homeTeam, $awayTeam, $homeScore, $awayScore, $minute),
            $target !== null ? "Prochain but : {$target}" : 'Pari : '.($bet ?? 'non précisé'),
        ];

        $odds = [];
        foreach ($oddsLines as $label => $value) {
            $odds[] = "{$label} : ".$this->decimal($value);
        }
        if ($target !== null) {
            $odds[] = 'Écart : '.($gap === null ? 'n.c.' : $this->signed($gap, 2));
        }
        if ($odds !== []) {
            $lines[] = implode(' | ', $odds);
        }

        array_push($lines, ...$this->optionLines($options, $homeTeam, $awayTeam));

        if ($target !== null || $vitality !== null || $vitalityUnavailable) {
            $lines[] = 'Vitalité : '.($vitalityUnavailable ? 'non disponible (statistiques non couvertes)' : ($vitality === null ? 'n.c.' : number_format($vitality, 0).'/100'))
                .' | Tendance : '.$this->trend($trend);
        }

        $lines[] = "Règle : {$rule}".($confidence === null ? '' : ' | Confiance : '.number_format($confidence, 0).' %'.($confidenceTier !== null ? ' · niveau : '.(ConfidenceTier::LABELS[$confidenceTier] ?? $confidenceTier) : self::confidenceLabel($confidence, $confidenceThreshold)));
        // Profil v6.1 : l’alerte forte (score de confiance au-dessus du dernier seuil) est annoncée en tête du message.
        if ($confidenceTier === ConfidenceTier::STRONG && $confidence !== null) {
            array_unshift($lines, '>>> ALERTE FORTE · confiance '.number_format($confidence, 0).' %'.($strongThreshold === null ? '' : ' (seuil '.number_format($strongThreshold, 0).' %)').' <<<');
        }
        if ($note !== null) {
            $lines[] = $note;
        }
        $lines[] = self::DISCLAIMER;

        return implode("\n", $lines);
    }

    /**
     * Scan Plancher (annexe « Quoi coder v2 ») : liste <= 8.00, total_max, plancher, paris central et prudent.
     *
     * @param  list<array{score: string, odds: float}>  $list
     * @param  list<array{type: string, bet: string, odds: float, lowValue: bool}>  $proposals
     */
    public function goalFloor(
        string $homeTeam,
        string $awayTeam,
        int $homeScore,
        int $awayScore,
        ?int $minute,
        string $scan,
        float $scoreOddsLimit,
        array $list,
        int $totalMax,
        int $floor,
        array $proposals,
    ): string {
        $title = match ($scan) {
            'depart' => 'PLANCHER · scan de départ',
            'pause' => 'PLANCHER · scan de la pause (E2)',
            'soixante' => 'PLANCHER · scan de la 60e',
            default => 'PLANCHER',
        };
        $lines = [
            $title,
            $this->matchLine($homeTeam, $awayTeam, $homeScore, $awayScore, $minute),
            'Liste ≤ '.$this->decimal($scoreOddsLimit).' : '.implode(', ', array_column($list, 'score')),
            "total_max {$totalMax} · Plancher +{$floor} but".($floor > 1 ? 's' : ''),
        ];
        foreach ($proposals as $proposal) {
            $lines[] = ($proposal['type'] === 'central' ? 'Pari central' : 'Pari prudent').' : '.$proposal['bet'].' @'.self::odds($proposal['odds'])
                .($proposal['lowValue'] ? ' (valeur faible)' : '');
        }
        $lines[] = 'Mode Plancher. Résultat probable, jamais garanti. Aucun pari n’est placé.';

        return implode("\n", $lines);
    }

    /**
     * Scan Plancher+ (annexe « Quoi coder v5 ») : régime, plafond, T_P, T_U (et la cote Under lue), N, action et pari.
     *
     * @param  array<string, mixed>  $scan  Résultat de GoalFloorPlus::scan() avec un pari proposé.
     */
    public function goalFloorPlus(string $homeTeam, string $awayTeam, int $homeScore, int $awayScore, ?int $minute, string $kind, array $scan, float $scoreOddsLimit): string
    {
        $title = match ($kind) {
            'depart' => 'PLANCHER+ · scan de départ',
            'pause' => 'PLANCHER+ · scan de la pause',
            default => 'PLANCHER+ · scan de suivi',
        };
        $proposal = $scan['proposal'];
        $lines = [
            $title,
            $this->matchLine($homeTeam, $awayTeam, $homeScore, $awayScore, $minute),
            'Régime '.($scan['regime'] ?? 'non lu').' · '.(($scan['ceiling'] ?? null) === null ? 'aucun plafond' : 'plafond '.$scan['ceiling'].' ('.$scan['ceilingSource'].')'),
            'T_P '.($scan['tp'] ?? 'absent').' · T_U '.($scan['tu'] === null ? 'absent' : $scan['tu'].' (Under '.$scan['underLine'].' à '.self::odds((float) $scan['underOdds']).')')
                .' · N = '.$scan['n'].(($scan['capped'] ?? false) ? ' (plafonné)' : ''),
        ];
        if ($scan['butPossible'] ?? false) {
            $lines[] = 'But possible : '.$scan['possible'].' buts (50 %, jamais parié).';
        }
        if ($scan['action'] !== 'proposer') {
            $lines[] = 'À ce scan : '.$scan['action'];
        }
        $lines[] = ($proposal['type'] === 'prudent' ? 'Pari prudent' : 'Pari central').' : '.$proposal['bet'].' @'.self::odds($proposal['odds'])
            .($proposal['lowValue'] ? ' (valeur faible)' : '');
        if ($scan['singleReading']) {
            $lines[] = 'Lecture unique : '.($scan['tp'] === null ? 'aucun score ≤ '.$this->decimal($scoreOddsLimit) : 'pas de cote Under '.$scan['underLine']).'.';
        }
        if ($scan['lowConfidence']) {
            $lines[] = 'Confiance faible : T_P et T_U s’écartent de plus d’un but.';
        }
        $lines[] = 'Mode Plancher+. Résultat probable, jamais garanti. Aucun pari n’est placé.';

        return implode("\n", $lines);
    }

    /**
     * Étiquette de confiance : « élevée » si le score atteint le seuil de validation du profil, sinon « faible ».
     */
    public static function confidenceLabel(?float $confidence, ?float $threshold): string
    {
        if ($confidence === null || $threshold === null) {
            return '';
        }

        return $confidence >= $threshold ? ' (confiance élevée)' : ' (confiance faible)';
    }

    /**
     * Cote sans zéro inutile, au moins deux décimales : 2.064, 1.69, 1.10.
     */
    public static function odds(float $value): string
    {
        $text = number_format($value, 3, '.', '');

        return str_ends_with($text, '0') ? substr($text, 0, -1) : $text;
    }

    public function abstention(string $homeTeam, string $awayTeam, ?int $homeScore, ?int $awayScore, ?int $minute, string $reason): string
    {
        return implode("\n", [
            'ABSTENTION',
            $this->matchLine($homeTeam, $awayTeam, $homeScore, $awayScore, $minute),
            "Motif : {$reason}",
            'Aucune alerte pour ce match à ce stade.',
        ]);
    }

    public function expired(string $homeTeam, string $awayTeam, string $rule, CarbonInterface $expiredAt): string
    {
        return implode("\n", [
            'ALERTE EXPIRÉE',
            "{$homeTeam} - {$awayTeam}",
            "L’alerte {$rule} n’est plus valable depuis ".$expiredAt->format('H:i').' : aucun but pendant sa durée de validité.',
        ]);
    }

    public function goalScored(string $homeTeam, string $awayTeam, int $previousHome, int $previousAway, int $homeScore, int $awayScore, ?int $minute): string
    {
        return implode("\n", [
            'BUT MARQUÉ · analyse relancée',
            "{$homeTeam} - {$awayTeam}  {$previousHome}-{$previousAway} → {$homeScore}-{$awayScore}".($minute === null ? '' : "  {$minute}'"),
            'L’alerte en cours sur ce match est annulée. Le match est réanalysé.',
        ]);
    }

    public function quotaEconomy(int $remaining, int $limit, float $percent): string
    {
        $percentLabel = rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',');

        return implode("\n", [
            "QUOTA API À {$percentLabel} %",
            "{$remaining} requêtes restantes sur {$limit} aujourd’hui.",
            'Mode économie : seuls les matchs chauds sont scannés.',
        ]);
    }

    public function test(string $channel): string
    {
        return implode("\n", [
            'TEST PRONOFOOT',
            'Le canal '.ucfirst($channel).' fonctionne : les alertes arriveront ici.',
            'Aucun pari n’est placé.',
        ]);
    }

    /**
     * Lignes des options : deux options (ciblée puis neutre) si une seule équipe est en signal, option neutre seule
     * si les deux équipes le sont. Aucune option n’est jouée automatiquement.
     *
     * @param  list<array<string, mixed>>  $options
     * @return list<string>
     */
    private function optionLines(array $options, string $homeTeam, string $awayTeam): array
    {
        // Pari F121-D : déjà dans la ligne « Pari » et sa cote dans les cotes affichées.
        $options = array_values(array_filter($options, fn (array $option): bool => ($option['type'] ?? null) !== 'over45'));
        if ($options === []) {
            return [];
        }

        $odds = fn (array $option): string => is_numeric($option['odds'] ?? null) ? 'cote '.$this->decimal((float) $option['odds']) : 'cote non disponible';
        $text = function (array $option) use ($odds, $homeTeam, $awayTeam): string {
            if (($option['type'] ?? null) === 'neutral') {
                return 'un but de plus dans le match — '.$option['line'].', '.$odds($option);
            }

            $team = ($option['side'] ?? null) === 'home' ? $homeTeam : $awayTeam;
            $gap = is_numeric($option['gap'] ?? null) ? ', écart '.$this->signed((float) $option['gap'], 2) : '';

            // Cote du marché « prochain but » (celle du pari), puis la cote du score exact suivant (celle des règles).
            $nextGoal = is_numeric($option['nextGoalOdds'] ?? null) ? 'cote prochain but '.$this->decimal((float) $option['nextGoalOdds']) : 'cote prochain but non disponible';

            return "prochain but {$team} — {$nextGoal} ; score {$option['scoreKey']}, cote du score ".(is_numeric($option['odds'] ?? null) ? $this->decimal((float) $option['odds']) : 'non disponible').$gap;
        };

        if (count($options) === 1 && ($options[0]['type'] ?? null) === 'neutral') {
            return array_values(array_filter([
                'Option neutre seule : '.$text($options[0]),
                ($options[0]['origin'] ?? null) === 'both_sides' ? 'Les deux équipes donnent un signal : pas d’équipe désignée.' : null,
                'Aucune option n’est jouée automatiquement.',
            ]));
        }

        $lines = [];
        foreach ($options as $index => $option) {
            $lines[] = 'Option '.($index + 1).' ('.(($option['type'] ?? null) === 'neutral' ? 'neutre' : 'ciblée').') : '.$text($option);
        }
        $lines[] = 'Aucune option n’est jouée automatiquement.';

        return $lines;
    }

    private function levelTitle(string $level): string
    {
        return match ($level) {
            'Critique' => 'ALERTE CRITIQUE',
            'Haute' => 'ALERTE HAUTE',
            'Mi-temps' => 'SIGNAL MI-TEMPS',
            'Neutre' => 'PARI NEUTRE',
            default => 'ALERTE '.mb_strtoupper($level),
        };
    }

    private function matchLine(string $homeTeam, string $awayTeam, ?int $homeScore, ?int $awayScore, ?int $minute): string
    {
        $score = $homeScore === null || $awayScore === null ? '?-?' : "{$homeScore}-{$awayScore}";

        return "{$homeTeam} - {$awayTeam}  {$score}".($minute === null ? '' : "  {$minute}'");
    }

    private function decimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private function signed(float $value, int $decimals): string
    {
        return ($value > 0 ? '+' : '').number_format($value, $decimals, '.', '');
    }

    private function trend(?float $trend): string
    {
        return match (true) {
            $trend === null => 'n.c.',
            abs($trend) < 0.05 => 'stable',
            default => $this->signed($trend, 1).' %',
        };
    }
}
