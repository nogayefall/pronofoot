<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Plancher+ (annexe client « Quoi coder v3 », sections 1 à 5, 29 novembre 2026), séparé du Plancher : scans de
 * départ, de suivi (toutes les 5 minutes de jeu) et de la pause. Réglages modifiables ; les échelles Under A et B et le
 * choix du pari (central ou prudent) sont provisoires, à recalibrer avec le Journal. État du module par match suivi
 * (scans faits, minute du dernier scan, N de référence).
 */
return new class extends Migration
{
    private const SETTINGS = [
        'plancher_plus.enabled' => ['1', 'boolean', 'Module Plancher+ (annexe v3) : consensus N = min(T_P, T_U), séparé du Plancher.'],
        'plancher_plus.depart_minute_from' => ['3', 'integer', 'Plancher+ : scan de départ, première minute de la fenêtre (incluse).'],
        'plancher_plus.depart_minute_to' => ['11', 'integer', 'Plancher+ : scan de départ, dernière minute de la fenêtre (incluse).'],
        'plancher_plus.scan_suivi_enabled' => ['1', 'boolean', 'Plancher+ : scans de suivi après le départ, en 1re et 2e mi-temps.'],
        'plancher_plus.suivi_interval_minutes' => ['5', 'integer', 'Plancher+ : minutes de jeu entre deux scans de suivi.'],
        'plancher_plus.scan_pause_enabled' => ['1', 'boolean', 'Plancher+ : scan de la pause (statut mi-temps), indépendant de F121-E2.'],
        'plancher_plus.notify' => ['1', 'boolean', 'Plancher+ : alerte Telegram quand un pari est proposé (sinon Journal seulement).'],
        'plancher_plus.bet_line' => ['central', 'string', 'Plancher+ : pari proposé, central Over (N − 0.5) ou prudent Over (N − 1.5). Provisoire (point ouvert 6 du document).'],
        'plancher_plus.score_odds_limit' => ['8.00', 'decimal', 'Plancher+ : T_P retient les scores exacts atteignables de cote inférieure ou égale à ce seuil (8.00 inclus).'],
        'plancher_plus.low_value_odds' => ['1.25', 'decimal', 'Plancher+ : un pari dont la cote est sous ce seuil est marqué « valeur faible », sans être bloqué.'],
        'plancher_plus.reading_gap_max' => ['1', 'integer', 'Plancher+ : écart entre T_P et T_U au-delà duquel le scan est marqué « confiance faible » (affiché, pas bloqué).'],
        'plancher_plus.wide_score_odds_limit' => ['9.00', 'decimal', 'Plancher+ : Plancher élargi, colonne de test du Journal (sans décider).'],
        'plancher_plus.under25_scale' => ['[1.4,2.5,3.5,4.5]', 'json', 'Plancher+ : échelle A, provisoire. Under 2.5 à 0-0 → buts.'],
        'plancher_plus.under45_scale' => ['[1.35,2,3]', 'json', 'Plancher+ : échelle B, provisoire. Under 4.5 → buts de plus.'],
    ];

    public function up(): void
    {
        Schema::table('tracked_matches', function (Blueprint $table): void {
            $table->json('plancher_plus')->nullable()->after('f162_lock');
        });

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
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
        Schema::table('tracked_matches', function (Blueprint $table): void {
            $table->dropColumn('plancher_plus');
        });
    }
};
