<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Annexe client « Quoi coder v3 », sections 6 à 9 (28 novembre 2026) :
 *  - section 8 : le réglage « F162-Bis exige un écart » devient la règle du pari ciblé (écart <= F121-G ET confiance >= seuil) ;
 *  - section 6 : verrou F162-Bis après un but (état par match, seuil de baisse inclus) ;
 *  - section 9 : journal F162-Bis par lecture et par but.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->where('key', 'rules.strong_drop_requires_gap')->update([
            'key' => 'rules.targeted_requires_gap_and_confidence',
            'description' => 'Pari ciblé seulement si écart <= seuil F121-G ET score de confiance >= seuil du profil ; sinon pari neutre seul, affiché seulement si sa cote existe ; aucun des deux : abstention (annexe v3, section 8).',
            'updated_at' => now(),
        ]);
        DB::table('setting_changes')->where('setting_key', 'rules.strong_drop_requires_gap')->update(['setting_key' => 'rules.targeted_requires_gap_and_confidence']);
        DB::table('settings')->updateOrInsert(['key' => 'rules.f162_post_goal_drop_percent'], [
            'value' => '5',
            'type' => 'decimal',
            'description' => 'Verrou F162-Bis après un but : baisse minimale (en %, incluse) de la cote « prochain but » depuis la première cote après le but.',
            'needs_confirmation' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('tracked_matches', function (Blueprint $table): void {
            $table->json('f162_lock')->nullable()->after('plancher_scans');
        });

        Schema::create('f162_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tracked_match_id')->constrained()->cascadeOnDelete();
            $table->foreignId('match_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 16);
            $table->unsignedSmallInteger('minute')->nullable();
            $table->unsignedTinyInteger('home_score');
            $table->unsignedTinyInteger('away_score');
            $table->string('scorer', 8)->nullable();
            $table->decimal('home_odds', 8, 3)->nullable();
            $table->decimal('away_odds', 8, 3)->nullable();
            $table->decimal('home_change', 8, 2)->nullable();
            $table->decimal('away_change', 8, 2)->nullable();
            $table->decimal('home_gap', 8, 3)->nullable();
            $table->decimal('away_gap', 8, 3)->nullable();
            $table->string('status', 24)->nullable();
            $table->string('locked_side', 8)->nullable();
            $table->unsignedSmallInteger('confirmations')->default(0);
            $table->string('label', 255)->nullable();
            $table->json('pressure')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();
            $table->index(['tracked_match_id', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('f162_readings');
        Schema::table('tracked_matches', function (Blueprint $table): void {
            $table->dropColumn('f162_lock');
        });
        DB::table('settings')->where('key', 'rules.f162_post_goal_drop_percent')->delete();
        DB::table('setting_changes')->where('setting_key', 'rules.targeted_requires_gap_and_confidence')->update(['setting_key' => 'rules.strong_drop_requires_gap']);
        DB::table('settings')->where('key', 'rules.targeted_requires_gap_and_confidence')->update([
            'key' => 'rules.strong_drop_requires_gap',
            'description' => 'F162-Bis exige un écart <= seuil F121-G : quand une seule équipe est en signal, une baisse de cote seule ne déclenche pas d’alerte si l’écart dépasse le seuil. Sans effet si les deux équipes sont en signal, ni dans les 2 minutes après un but.',
        ]);
    }
};
