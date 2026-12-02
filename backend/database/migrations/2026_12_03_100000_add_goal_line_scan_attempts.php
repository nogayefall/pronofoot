<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scans Plancher et Plancher+ qui ne peuvent pas se faire (pas de cotes de score exact, cotes suspendues, lignes
 * Over/Under indisponibles) : réessai espacé (2 minutes), 3 essais au plus, puis « tenté sans résultat » au Journal.
 * Avant ce correctif, les lignes Over/Under étaient redemandées à chaque relecture des cotes (toutes les 30 secondes)
 * tant que le scan restait dû. Essais gardés par match et par scan.
 */
return new class extends Migration
{
    private const SETTINGS = [
        'scan.goal_lines_retry_seconds' => ['120', 'Plancher et Plancher+ : délai entre deux essais d’un scan qui n’a pas pu se faire (secondes).'],
        'scan.goal_lines_max_attempts' => ['3', 'Plancher et Plancher+ : nombre d’essais d’un scan avant de le marquer « tenté sans résultat ».'],
    ];

    public function up(): void
    {
        Schema::table('tracked_matches', function (Blueprint $table): void {
            $table->json('scan_attempts')->nullable()->after('plancher_plus');
        });

        foreach (self::SETTINGS as $key => [$value, $description]) {
            DB::table('settings')->updateOrInsert(['key' => $key], [
                'value' => $value,
                'type' => 'integer',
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
            $table->dropColumn('scan_attempts');
        });
    }
};
