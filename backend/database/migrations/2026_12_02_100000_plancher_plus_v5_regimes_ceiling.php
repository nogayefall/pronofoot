<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plancher+ selon l’annexe client « Quoi coder v5 » (2 décembre 2026) : régimes d’après l’Over 2.5, plafond de buts
 * fixé au départ (lignes Under validées à 80 % et Totaux d’équipe), T_P soutenu par au moins 2 scores, T_U à 0-0 au
 * premier chiffre de l’Under 2.5. Tous ces réglages sont provisoires. L’ancienne échelle A et l’ajustement « T_U
 * ignoré à partir de 3 buts » sont retirés (le plafond le remplace). Le suivi toutes les 5 minutes reste désactivé.
 */
return new class extends Migration
{
    private const SETTINGS = [
        'plancher_plus.tp_min_scores' => ['2', 'integer', 'Plancher+ : un total ne compte dans T_P que s’il est soutenu par au moins ce nombre de scores ≤ 8.00. Provisoire.'],
        'plancher_plus.regime_festival_below' => ['1.40', 'decimal', 'Plancher+ : Over 2.5 sous cette cote, régime « festival » (aucun plafond). Provisoire.'],
        'plancher_plus.regime_controlled_up_to' => ['1.60', 'decimal', 'Plancher+ : Over 2.5 jusqu’à cette cote incluse, régime « maîtrisé ». Provisoire.'],
        'plancher_plus.regime_closed_above' => ['1.70', 'decimal', 'Plancher+ : Over 2.5 au-dessus de cette cote, régime « fermé » ; entre les deux, zone grise. Provisoire.'],
        'plancher_plus.ceiling_validated_percent' => ['80', 'decimal', 'Plancher+ : une ligne Under est validée pour le plafond quand 1/cote atteint ce pourcentage. Provisoire.'],
        'plancher_plus.team_totals_enabled' => ['1', 'boolean', 'Plancher+ : contrôle des Totaux d’équipe au départ (Under 2.5 de chaque équipe, 2 requêtes). Provisoire.'],
        'plancher_plus.team_total_scale' => ['[1.4,1.6,2]', 'json', 'Plancher+ : table des Totaux d’équipe, Under 2.5 d’une équipe → buts max. Provisoire.'],
    ];

    private const REMOVED = [
        'plancher_plus.under25_scale' => ['[1.4,2.5,3.5,4.5]', 'json', 'Plancher+ : échelle A, provisoire. Under 2.5 à 0-0 → buts.'],
        'plancher_plus.under_ignored_from_goals' => ['3', 'integer', 'Plancher+ : à partir de ce nombre de buts marqués, T_U est ignoré et N = T_P seul. Provisoire.'],
    ];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => [$value, $type, $description]) {
            DB::table('settings')->updateOrInsert(['key' => $key], [
                'value' => $value,
                'type' => $type,
                'description' => $description,
                'needs_confirmation' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('settings')->whereIn('key', array_keys(self::REMOVED))->delete();
        DB::table('settings')->where('key', 'plancher_plus.under45_scale')->update([
            'description' => 'Plancher+ : échelle B, provisoire. Under 4.5 → buts de plus, ajoutés aux buts marqués.',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
        foreach (self::REMOVED as $key => [$value, $type, $description]) {
            DB::table('settings')->updateOrInsert(['key' => $key], [
                'value' => $value,
                'type' => $type,
                'description' => $description,
                'needs_confirmation' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
