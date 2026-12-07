<?php

namespace App\Rules;

/**
 * F122, radar de baisse de la cote « prochain but » (profil V11.9 v6, section 4 ; traduction du code testé radar.py).
 * Classe pure : l’état (historique des lectures et compteur ×n) est gardé par le scan, par équipe, et remis à zéro à chaque
 * but (F157) : la première cote après la réouverture devient la référence.
 *
 *  - Référence = la cote la plus haute des N dernières minutes (20, paramètre à tester), lecture courante comprise si
 *    l’historique est vide.
 *  - Niveaux (baisse depuis la référence) : surveillance (< 5 %), alerte haute (5 % inclus à 10 %), alerte critique
 *    (plus de 10 %), très forte (30 % ou plus).
 *  - Baisse continue ×n : n lectures de suite qui baissent chacune d’au moins 1 % sur la précédente (DropStreak, même
 *    fonction que la confirmation ×n du verrou F162-Bis).
 *
 * Rôle après un verrou F162-Bis (roles()) : l’équipe verrouillée qui continue de baisser renforce l’alerte ; l’adversaire
 * qui baisse de 30 % ou plus, ou qui continue de baisser avec la pression de son côté, est un contre-verrou.
 */
final class PressureRadar
{
    public const WATCH = 'surveillance';

    public const HIGH = 'alerte haute';

    public const CRITICAL = 'alerte critique';

    public const VERY_STRONG = 'très forte';

    public const LEVELS = [self::WATCH, self::HIGH, self::CRITICAL, self::VERY_STRONG];

    public const REINFORCE = 'renforce';

    public const COUNTER_LOCK = 'contre_verrou';

    public function __construct(
        public readonly int $windowMinutes = 20,
        public readonly float $highPercent = 5.0,
        public readonly float $criticalPercent = 10.0,
        public readonly float $veryStrongPercent = 30.0,
        public readonly float $stepPercent = 1.0,
    ) {}

    /**
     * @param  array{hist?: list<array{0: int|float, 1: float}>, streak?: int}|null  $state
     * @return array{state: array{hist: list<array{0: int|float, 1: float}>, streak: int}, reading: array{minute: int|float, odds: float, reference: float, drop: float, step: float|null, level: string, streak: int}}
     */
    public function read(?array $state, int|float $minute, float $odds): array
    {
        $history = array_values(array_filter(
            is_array($state['hist'] ?? null) ? $state['hist'] : [],
            fn (mixed $entry): bool => is_array($entry) && isset($entry[0], $entry[1]) && $minute - $entry[0] <= $this->windowMinutes,
        ));
        // Comme radar.py : max(historique, défaut = cote courante) ; la lecture courante n’entre pas dans la référence.
        $reference = $history === [] ? $odds : max(array_map(fn (array $entry): float => (float) $entry[1], $history));
        $drop = round(($odds / $reference - 1) * 100, 2);
        $previous = $history === [] ? null : (float) $history[array_key_last($history)][1];
        $step = $previous === null ? null : DropStreak::step($previous, $odds);
        $streak = DropStreak::next((int) ($state['streak'] ?? 0), $previous, $odds, $this->stepPercent);
        $level = $this->level($drop);
        $history[] = [$minute, $odds];

        return [
            'state' => ['hist' => $history, 'streak' => $streak],
            'reading' => ['minute' => $minute, 'odds' => $odds, 'reference' => $reference, 'drop' => $drop, 'step' => $step, 'level' => $level, 'streak' => $streak],
        ];
    }

    public function level(float $drop): string
    {
        return match (true) {
            $drop <= -$this->veryStrongPercent => self::VERY_STRONG,
            $drop < -$this->criticalPercent => self::CRITICAL,
            $drop <= -$this->highPercent => self::HIGH,
            default => self::WATCH,
        };
    }

    /**
     * Le radar donne un signal sur l’équipe : alerte haute ou plus.
     *
     * @param  array{level?: string}|null  $reading
     */
    public static function signals(?array $reading): bool
    {
        return in_array($reading['level'] ?? null, [self::HIGH, self::CRITICAL, self::VERY_STRONG], true);
    }

    /**
     * Pari ciblé autorisé malgré un écart supérieur à 0.50 : « très forte » ou « baisse continue ×2 » (v6, point 2).
     *
     * @param  array{level?: string, streak?: int}|null  $reading
     */
    public static function allowsWideGap(?array $reading): bool
    {
        return ($reading['level'] ?? null) === self::VERY_STRONG || (int) ($reading['streak'] ?? 0) >= 2;
    }

    /**
     * Rôle du radar après un verrou F162-Bis, par équipe : « renforce » pour l’équipe verrouillée qui continue de baisser
     * (signal et au moins une lecture de suite en baisse), « contre_verrou » pour l’adversaire qui baisse de 30 % ou plus,
     * ou qui continue de baisser (×2) avec la pression de son côté.
     *
     * @param  array{home?: array<string, mixed>|null, away?: array<string, mixed>|null}  $readings
     * @param  list<string>  $excluded  Équipes à dix (carton rouge) : aucun rôle.
     * @return array{home: string|null, away: string|null}
     */
    public static function roles(?string $locked, array $readings, ?string $pressureSide, array $excluded = []): array
    {
        $roles = ['home' => null, 'away' => null];
        if (! in_array($locked, ['home', 'away'], true)) {
            return $roles;
        }

        $other = $locked === 'home' ? 'away' : 'home';
        // Profil v6.1 : une équipe à dix n’est ni contre-verrou ni renfort du verrou.
        if (in_array($other, $excluded, true)) {
            $readings[$other] = null;
        }
        if (in_array($locked, $excluded, true)) {
            $readings[$locked] = null;
        }
        $lockedReading = $readings[$locked] ?? null;
        $otherReading = $readings[$other] ?? null;
        if (($otherReading['level'] ?? null) === self::VERY_STRONG
            || (self::signals($otherReading) && (int) ($otherReading['streak'] ?? 0) >= 2 && $pressureSide === $other)) {
            $roles[$other] = self::COUNTER_LOCK;

            return $roles;
        }

        if (self::signals($lockedReading) && (int) ($lockedReading['streak'] ?? 0) >= 1) {
            $roles[$locked] = self::REINFORCE;
        }

        return $roles;
    }

    /**
     * Équipe qui a la pression sur les 10 dernières minutes (F124, définition provisoire reprise du bilan F162-Bis) : plus
     * de tirs + corners que l’adversaire. Null si égalité ou statistiques absentes.
     *
     * @param  array{home?: array<string, int|null>, away?: array<string, int|null>}|null  $pressure
     */
    public static function pressureSide(?array $pressure): ?string
    {
        $total = function (string $side) use ($pressure): ?int {
            $values = $pressure[$side] ?? null;

            return is_array($values) && is_numeric($values['shots'] ?? null) && is_numeric($values['corners'] ?? null)
                ? (int) $values['shots'] + (int) $values['corners']
                : null;
        };
        $home = $total('home');
        $away = $total('away');

        return match (true) {
            $home === null || $away === null || $home === $away => null,
            $home > $away => 'home',
            default => 'away',
        };
    }
}
