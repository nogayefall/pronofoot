<?php

namespace App\Services;

use App\Models\TrackedMatch;
use Carbon\CarbonImmutable;

/**
 * Essais des scans Plancher et Plancher+ qui demandent les lignes Over/Under (clé « plancher.pause »,
 * « plancher_plus.depart »…), gardés dans tracked_matches.scan_attempts. Un scan dû qui ne peut pas se faire n’est
 * retenté qu’après le délai (2 minutes par défaut) ; au dernier essai (3 par défaut), il est marqué « tenté sans
 * résultat » par le service du module. Les lignes Over/Under ne sont demandées que pour un scan prêt à être tenté.
 */
final class GoalLineScanAttempts
{
    public function __construct(
        public readonly int $retrySeconds = 120,
        public readonly int $maxAttempts = 3,
    ) {}

    /**
     * Le scan peut être tenté à ce passage : aucun essai, ou délai écoulé depuis le dernier.
     */
    public function ready(TrackedMatch $trackedMatch, string $key, CarbonImmutable $now): bool
    {
        $last = $this->attempts($trackedMatch)[$key]['last'] ?? null;

        return ! is_string($last) || CarbonImmutable::parse($last)->addSeconds($this->retrySeconds)->lessThanOrEqualTo($now);
    }

    /**
     * Enregistre un essai sans résultat et rend le nombre d’essais faits.
     */
    public function record(TrackedMatch $trackedMatch, string $key, string $reason, CarbonImmutable $now): int
    {
        $attempts = $this->attempts($trackedMatch);
        $count = (int) ($attempts[$key]['count'] ?? 0) + 1;
        $attempts[$key] = ['count' => $count, 'last' => $now->toIso8601String(), 'reason' => $reason];
        $trackedMatch->forceFill(['scan_attempts' => $attempts])->save();

        return $count;
    }

    public function exhausted(int $count): bool
    {
        return $count >= $this->maxAttempts;
    }

    /**
     * Scan fait ou abandonné : ses essais sont effacés.
     */
    public function clear(TrackedMatch $trackedMatch, string $key): void
    {
        $attempts = $this->attempts($trackedMatch);
        if (! array_key_exists($key, $attempts)) {
            return;
        }

        unset($attempts[$key]);
        $trackedMatch->forceFill(['scan_attempts' => $attempts === [] ? null : $attempts])->save();
    }

    /**
     * @return array<string, array{count?: int, last?: string, reason?: string}>
     */
    private function attempts(TrackedMatch $trackedMatch): array
    {
        return is_array($trackedMatch->scan_attempts) ? $trackedMatch->scan_attempts : [];
    }
}
