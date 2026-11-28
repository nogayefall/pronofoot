<?php

namespace App\Console\Commands;

use App\Models\F162Reading;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Bilan du verrou F162-Bis (annexe v3, section 9) à partir du journal : pour chaque but suivi d’une première suggestion,
 * l’équipe verrouillée a-t-elle marqué le but suivant ? Par confirmation, par pression et par tranche d’écart.
 * Pression « en faveur » de l’équipe verrouillée (définition provisoire) : plus de tirs + corners qu’elle n’en a concédé
 * pendant les 10 dernières minutes, au moment de la première suggestion.
 */
final class F162Bilan extends Command
{
    protected $signature = 'f162:bilan';

    protected $description = 'Bilan du verrou F162-Bis après un but (première suggestion juste ou fausse).';

    public function handle(): int
    {
        $rows = [];
        foreach (F162Reading::query()->with('trackedMatch:id,home_team,away_team')->orderBy('tracked_match_id')->orderBy('captured_at')->orderBy('id')->get()->groupBy('tracked_match_id') as $readings) {
            $rows = [...$rows, ...$this->periods($readings)];
        }

        if ($rows === []) {
            $this->info('Aucune première suggestion F162-Bis dans le journal.');

            return self::SUCCESS;
        }

        $this->table(['Match', 'But', 'Suggestion', 'Écart', 'Confirmations', 'Pression', 'But suivant', 'Résultat'], array_map(fn (array $row): array => [
            $row['match'], $row['goal'], $row['side'], $row['gap'] === null ? 'n.c.' : number_format($row['gap'], 2, '.', ''),
            $row['confirmations'], $row['pressure'] ?? 'n.c.', $row['next'] ?? 'aucun', $row['result'],
        ], $rows));

        $decided = array_values(array_filter($rows, fn (array $row): bool => in_array($row['result'], ['juste', 'fausse'], true)));
        $groups = [
            'Toutes' => $decided,
            'Avec confirmation (×2 ou plus)' => array_filter($decided, fn (array $row): bool => $row['confirmations'] > 0),
            'Sans confirmation' => array_filter($decided, fn (array $row): bool => $row['confirmations'] === 0),
            'Avec pression' => array_filter($decided, fn (array $row): bool => $row['pressure'] === 'oui'),
            'Sans pression' => array_filter($decided, fn (array $row): bool => $row['pressure'] === 'non'),
            'Écart ≤ 0.50' => array_filter($decided, fn (array $row): bool => $row['gap'] !== null && $row['gap'] <= 0.5),
            'Écart 0.50 à 1.50' => array_filter($decided, fn (array $row): bool => $row['gap'] !== null && $row['gap'] > 0.5 && $row['gap'] <= 1.5),
            'Écart > 1.50' => array_filter($decided, fn (array $row): bool => $row['gap'] !== null && $row['gap'] > 1.5),
        ];
        $this->table(['Groupe', 'Justes', 'Fausses', 'Taux'], array_map(function (string $label) use ($groups): array {
            $good = count(array_filter($groups[$label], fn (array $row): bool => $row['result'] === 'juste'));
            $total = count($groups[$label]);

            return [$label, $good, $total - $good, $total === 0 ? '—' : number_format($good / $total * 100, 1, ',', '').' %'];
        }, array_keys($groups)));

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, F162Reading>  $readings
     * @return list<array<string, mixed>>
     */
    private function periods(Collection $readings): array
    {
        $rows = [];
        $current = null;
        foreach ($readings as $reading) {
            if ($reading->event === F162Reading::GOAL) {
                if ($current !== null) {
                    $current['next'] = $reading->scorer;
                    $current['result'] = $reading->scorer === $current['locked'] ? 'juste' : 'fausse';
                    $rows[] = $current;
                }
                $current = null;
                $goal = $reading;

                continue;
            }

            if ($reading->status === 'premiere_suggestion') {
                $locked = $reading->locked_side;
                $other = $locked === 'home' ? 'away' : 'home';
                $pressure = $reading->pressure;
                $favour = fn (string $side): ?int => is_array($pressure[$side] ?? null) && is_numeric($pressure[$side]['shots'] ?? null) && is_numeric($pressure[$side]['corners'] ?? null)
                    ? (int) $pressure[$side]['shots'] + (int) $pressure[$side]['corners']
                    : null;
                $current = [
                    'match' => $reading->trackedMatch?->home_team.' - '.$reading->trackedMatch?->away_team,
                    'goal' => isset($goal) ? "{$goal->home_score}-{$goal->away_score} ({$goal->minute}')" : '?',
                    'locked' => $locked,
                    'side' => $locked === 'home' ? 'domicile' : 'extérieur',
                    'gap' => $locked === 'home' ? $reading->home_gap : $reading->away_gap,
                    'confirmations' => 0,
                    'pressure' => $favour($locked) === null || $favour($other) === null ? null : ($favour($locked) > $favour($other) ? 'oui' : 'non'),
                    'next' => null,
                    'result' => 'aucun but',
                ];
            } elseif ($current !== null) {
                $current['confirmations'] = max($current['confirmations'], $reading->confirmations);
            }
        }

        if ($current !== null) {
            $rows[] = $current;
        }

        return $rows;
    }
}
