<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pari ciblé : cote du marché « prochain but » de l’équipe (API-Football, « Which team will score the Nth goal? »),
 * relevée à la création de l’alerte. La colonne odds garde la cote du score exact suivant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_options', function (Blueprint $table): void {
            $table->decimal('next_goal_odds', 8, 3)->nullable()->after('odds');
        });
    }

    public function down(): void
    {
        Schema::table('alert_options', function (Blueprint $table): void {
            $table->dropColumn('next_goal_odds');
        });
    }
};
