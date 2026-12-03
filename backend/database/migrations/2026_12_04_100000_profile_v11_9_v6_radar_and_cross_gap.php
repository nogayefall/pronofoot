<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Formules du profil V11.9 (v6, 3 décembre 2026) :
 *  - « minutes restantes » : 5 minutes (abstention à partir de 85'), décision du client ;
 *  - F121-K (fausse favori) : écart croisé |cote prochain but domicile − cote prochain but extérieur| < 1.00 → pas de pari
 *    ciblé, le neutre reste proposé ; pari inversé non activé ;
 *  - F122 (radar de baisse) : désactivé tant que le client n’a pas validé son coût en requêtes ; journal du radar (avec la
 *    pression F124 des 10 dernières minutes) dans radar_readings, état par match dans tracked_matches.radar_state.
 */
return new class extends Migration
{
    private const SETTINGS = [
        'rules.f121k_enabled' => ['1', 'boolean', 'F121-K (fausse favori, v6) : écart croisé sous le seuil → pas de pari ciblé, le neutre reste proposé. Pari inversé non activé.', false],
        'rules.f121k_cross_gap_min' => ['1.00', 'decimal', 'F121-K : écart croisé |cote prochain but domicile − cote prochain but extérieur| sous lequel le pari ciblé est retiré (piège).', false],
        'radar.enabled' => ['0', 'boolean', 'F122, radar de baisse (v6) : lecture et journal à chaque relevé ; passages et cotes toutes les 30 s s’il y a un match chaud (+1 300 à +2 300 requêtes par jour, plafond 80 % du quota). Coût à valider avant activation.', true],
        'radar.alerts_enabled' => ['0', 'boolean', 'F122 : le radar agit sur les alertes (signal dès l’alerte haute, rôle après un verrou F162-Bis, pari ciblé avec écart > 0.50 si « très forte » ou « baisse continue ×2 »).', true],
        'radar.window_minutes' => ['20', 'integer', 'F122 : référence = cote la plus haute des N dernières minutes (à tester).', true],
        'radar.high_percent' => ['5', 'decimal', 'F122 : baisse depuis la référence à partir de laquelle le niveau est « alerte haute » (inclus).', true],
        'radar.critical_percent' => ['10', 'decimal', 'F122 : baisse au-delà de laquelle le niveau est « alerte critique » (« plus de 10 % »).', true],
        'radar.very_strong_percent' => ['30', 'decimal', 'F122 : baisse à partir de laquelle le niveau est « très forte » (inclus).', true],
        'radar.step_percent' => ['1', 'decimal', 'F122 : baisse minimale d’une lecture sur la précédente pour compter dans la « baisse continue ×n ».', true],
        'radar.hot_odds_interval_seconds' => ['30', 'integer', 'F122 : relecture des cotes (une requête bet 23 pour tous les matchs) quand un match chaud est suivi et le radar actif.', true],
    ];

    public function up(): void
    {
        Schema::table('tracked_matches', function (Blueprint $table): void {
            $table->json('radar_state')->nullable()->after('scan_attempts');
        });

        Schema::create('radar_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tracked_match_id')->constrained()->cascadeOnDelete();
            $table->foreignId('match_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('side', 8);
            $table->unsignedSmallInteger('minute')->nullable();
            $table->unsignedTinyInteger('home_score');
            $table->unsignedTinyInteger('away_score');
            $table->decimal('odds', 8, 3);
            $table->decimal('reference', 8, 3);
            $table->decimal('drop_percent', 7, 2);
            $table->decimal('step_percent', 7, 2)->nullable();
            $table->string('level', 24);
            $table->unsignedSmallInteger('streak')->default(0);
            $table->decimal('gap', 8, 3)->nullable();
            $table->string('role', 24)->nullable();
            $table->json('pressure')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();
            $table->index(['tracked_match_id', 'captured_at']);
            $table->index(['level', 'captured_at']);
        });

        DB::table('settings')->where('key', 'rules.minutes_remaining_min')->update([
            'value' => '5',
            'description' => 'N minutes de jeu restantes (sur 90) : abstention dès qu’il en reste N ou moins (5 → à partir de 85’, décision du client du 3 décembre 2026).',
            'needs_confirmation' => false,
            'updated_at' => now(),
        ]);

        foreach (self::SETTINGS as $key => [$value, $type, $description, $provisional]) {
            DB::table('settings')->updateOrInsert(['key' => $key], [
                'value' => $value,
                'type' => $type,
                'description' => $description,
                'needs_confirmation' => $provisional,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
        DB::table('settings')->where('key', 'rules.minutes_remaining_min')->update(['value' => '10', 'updated_at' => now()]);
        Schema::dropIfExists('radar_readings');
        Schema::table('tracked_matches', function (Blueprint $table): void {
            $table->dropColumn('radar_state');
        });
    }
};
