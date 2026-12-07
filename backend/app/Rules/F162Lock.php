<?php

namespace App\Rules;

/**
 * Verrou F162-Bis après un but (annexe « Quoi coder v3 », section 6). Classe pure : l’état est gardé par le scan et
 * remis à zéro à chaque but. Variation = cote « prochain but » de chaque équipe comparée à la première cote relevée
 * après la réouverture des cotes (la base).
 *
 *  - Pas encore de verrou : une équipe baisse d’au moins le seuil (5 %, inclus) et l’autre non → première suggestion ;
 *    les deux baissent → la plus forte baisse ; aucune baisse ou baisses identiques → abstention.
 *  - Verrou posé : il reste jusqu’au but suivant. L’équipe verrouillée baisse encore (sous le seuil et sous sa cote de la
 *    dernière suggestion ou confirmation) → confirmation ×2, ×3… L’autre équipe baisse → opposition, notée seulement,
 *    jamais un remplacement. Sinon : stable.
 *
 * Seules la première suggestion et les confirmations donnent un signal F162-Bis (pour l’équipe verrouillée).
 *
 * Carton rouge (profil v6.1) : une équipe à dix n’est jamais verrouillée. Sa baisse ne compte pas pour la première
 * suggestion, et un verrou posé sur elle est levé dès que le carton est connu (l’autre équipe peut alors être verrouillée).
 */
final class F162Lock
{
    public const ABSTENTION = 'abstention';

    public const FIRST_SUGGESTION = 'premiere_suggestion';

    public const CONFIRMATION = 'confirmation';

    public const OPPOSITION = 'opposition';

    public const STABLE = 'stable';

    /**
     * @param  array{locked?: string|null, confirmations?: int, low?: float|null}|null  $state  État après la lecture précédente.
     * @param  array{home: float|null, away: float|null}  $changes  Variation (%) de chaque équipe depuis la base.
     * @param  array{home: float|null, away: float|null}  $odds  Cote « prochain but » actuelle de chaque équipe.
     * @param  list<string>  $excluded  Équipes à dix (carton rouge) : jamais verrouillées.
     * @return array{state: array{locked: string|null, confirmations: int, low: float|null}, status: string, signal: string|null, label: string}
     */
    public static function read(?array $state, array $changes, array $odds, float $dropPercent = 5.0, array $excluded = []): array
    {
        $locked = $state['locked'] ?? null;
        $confirmations = (int) ($state['confirmations'] ?? 0);
        $low = $state['low'] ?? null;
        $released = null;
        if ($locked !== null && in_array($locked, $excluded, true)) {
            $released = $locked;
            [$locked, $confirmations, $low] = [null, 0, null];
        }
        $drop = fn (string $side): bool => ! in_array($side, $excluded, true) && is_numeric($changes[$side] ?? null) && (float) $changes[$side] <= -$dropPercent;
        $percent = fn (string $side): string => SideOutcome::signed((float) $changes[$side], 1, true).' %';
        $name = fn (string $side): string => $side === SideOutcome::HOME ? 'domicile' : 'extérieur';

        if ($locked === null) {
            $prefix = $released === null ? '' : 'verrou levé ('.$name($released).' à dix, carton rouge) ; ';
            $home = $drop(SideOutcome::HOME);
            $away = $drop(SideOutcome::AWAY);
            if (! $home && ! $away) {
                return self::result(null, 0, null, self::ABSTENTION, null, $prefix.'aucune baisse d’au moins '.self::number($dropPercent).' % depuis la première cote après le but'.($excluded === [] ? '' : ' (équipe à dix exclue)'));
            }

            if ($home && $away && (float) $changes['home'] === (float) $changes['away']) {
                return self::result(null, 0, null, self::ABSTENTION, null, 'baisses identiques des deux équipes : pas de choix possible');
            }

            $side = match (true) {
                $home && $away => (float) $changes['home'] < (float) $changes['away'] ? SideOutcome::HOME : SideOutcome::AWAY,
                $home => SideOutcome::HOME,
                default => SideOutcome::AWAY,
            };

            return self::result($side, 0, self::odds($odds[$side] ?? null), self::FIRST_SUGGESTION, $side, $prefix."première suggestion : {$name($side)} ({$percent($side)}), verrouillée jusqu’au but suivant");
        }

        $other = $locked === SideOutcome::HOME ? SideOutcome::AWAY : SideOutcome::HOME;
        $current = self::odds($odds[$locked] ?? null);
        // Même fonction que la « baisse continue » du radar F122 (profil v6) : cote strictement plus basse que la dernière.
        if ($drop($locked) && $current !== null && ($low === null || DropStreak::continues($low, $current))) {
            $confirmations++;

            return self::result($locked, $confirmations, $current, self::CONFIRMATION, $locked, 'confirmation ×'.($confirmations + 1)." : {$name($locked)} ({$percent($locked)})");
        }

        if ($drop($other)) {
            return self::result($locked, $confirmations, $low, self::OPPOSITION, null, "opposition : {$name($other)} baisse ({$percent($other)}), notée sans remplacement ; on garde {$name($locked)}");
        }

        return self::result($locked, $confirmations, $low, self::STABLE, null, "stable : on garde {$name($locked)}");
    }

    /**
     * @return array{state: array{locked: string|null, confirmations: int, low: float|null}, status: string, signal: string|null, label: string}
     */
    private static function result(?string $locked, int $confirmations, ?float $low, string $status, ?string $signal, string $label): array
    {
        return ['state' => ['locked' => $locked, 'confirmations' => $confirmations, 'low' => $low], 'status' => $status, 'signal' => $signal, 'label' => $label];
    }

    private static function odds(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
