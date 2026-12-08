<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Couverture (document « Quoi coder : couverture du prochain but », v2 du 7 décembre 2026) : un montant sur plusieurs
 * issues en même temps, proposé à l’admin (cockpit), jamais placé automatiquement, sans portefeuille.
 *  - prochain_but : alerte ciblée, marché « prochain but » (équipe 1, équipe 2, et « Pas de but » pour le risque) ;
 *  - scores_mi_temps : 0-0 à la pause, total du Plancher+ de 1 ou 2 buts, scores exacts ≤ 8.00 de ce total ;
 *  - scores_fin : F121-D déclenchée, ou buts marqués = plafond − 1 : scores exacts ≤ 8.00 du total buts + 1.
 */
return new class extends Migration
{
    private const SETTINGS = [
        'coverage.enabled' => ['1', 'boolean', 'Couverture : proposer un montant sur plusieurs issues (prochain but ; scores à la pause 0-0 et en fin de match). Jamais placée automatiquement.', false],
        'coverage.budget' => ['10000', 'integer', 'Couverture : budget total réparti entre les cases (FCFA), saisi par l’administrateur.', false],
        'coverage.rounding' => ['50', 'integer', 'Couverture : arrondi des mises (FCFA). Le plus gros pari absorbe l’écart pour que la somme fasse le budget.', true],
        'coverage.mode' => ['equilibre', 'string', 'Couverture prochain but : « equilibre » (même gain si l’une ou l’autre équipe marque) ou « pondere » (part du budget sur l’équipe choisie).', true],
        'coverage.weighted_share' => ['0.70', 'decimal', 'Couverture en mode pondéré : part du budget sur l’équipe choisie par le système (entre 0 et 1, exclus).', true],
        'coverage.halftime_max_total' => ['2', 'integer', 'Couverture à la pause (0-0) : seulement si le Plancher+ voit au plus ce nombre de buts (1 ou 2 selon le document).', true],
        'coverage.end_of_match_enabled' => ['1', 'boolean', 'Couverture de fin de match : F121-D déclenchée, ou buts marqués = plafond − 1 (scores exacts du total suivant).', true],
    ];

    public function up(): void
    {
        Schema::create('bet_coverages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tracked_match_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_log_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('alert_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('match_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('mode', 10);
            $table->unsignedInteger('budget');
            $table->unsignedSmallInteger('rounding');
            $table->json('legs');
            $table->decimal('no_goal_odds', 8, 3)->nullable();
            $table->decimal('sum_probabilities', 8, 4);
            $table->unsignedSmallInteger('minute')->nullable();
            $table->unsignedTinyInteger('home_score');
            $table->unsignedTinyInteger('away_score');
            $table->unsignedTinyInteger('total')->nullable();
            $table->string('decision', 10)->default('unset');
            $table->string('outcome', 10)->default('pending');
            $table->string('winning_leg', 20)->nullable();
            $table->integer('net_result')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->index(['tracked_match_id', 'kind']);
            $table->index(['outcome', 'created_at']);
        });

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
        Schema::dropIfExists('bet_coverages');
    }
};
