<?php

namespace App\Console\Commands;

use App\Services\RadarBilan;
use Illuminate\Console\Command;

/**
 * Bilan du radar F122 (profil V11.9 v6, section 7), aussi affiché dans Statistiques.
 */
final class RadarBilanCommand extends Command
{
    protected $signature = 'radar:bilan';

    protected $description = 'Bilan du radar F122 : l’équipe désignée a-t-elle marqué le but suivant ?';

    public function handle(RadarBilan $bilan): int
    {
        $data = $bilan->build();
        if ($data['signals'] === []) {
            $this->info('Aucun signal du radar F122 dans le journal.');

            return self::SUCCESS;
        }

        $this->table(['Match', 'Minute', 'Score', 'Équipe', 'Niveau', 'Baisse', '×n', 'Écart', 'Pression', 'Résultat'], array_map(fn (array $signal): array => [
            $signal['match'], $signal['minute'], $signal['score'], $signal['team'], $signal['level'],
            number_format((float) $signal['drop'], 2, ',', '').' %', $signal['streak'],
            $signal['gap'] === null ? 'n.c.' : number_format((float) $signal['gap'], 2, '.', ''),
            $signal['pressureKnown'] ? ($signal['pressure'] ? 'oui' : 'non') : 'n.c.', $signal['result'],
        ], $data['signals']));
        $this->table(['Groupe', 'Justes', 'Fausses', 'Taux'], array_map(fn (array $row): array => [
            $row['label'], $row['good'], $row['bad'], $row['rate'] === null ? '—' : number_format($row['rate'], 1, ',', '').' %',
        ], $data['groups']));

        return self::SUCCESS;
    }
}
