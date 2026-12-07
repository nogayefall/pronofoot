<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Profil V11.9 v6.1 : 4 niveaux du score de confiance (abstention < 20 %, neutre seul 20–30 %, neutre + ciblé 30–55 %,
 * alerte forte ≥ 55 %). Les deux premiers seuils existent déjà (rules.neutral_min_confidence, rules.targeted_min_confidence) ;
 * ce réglage ajoute le seuil de l’alerte forte, à la valeur en place (55 %, seuil du profil V11.9).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'rules.strong_alert_min_confidence'], [
            'value' => '55',
            'type' => 'decimal',
            'description' => 'Profil v6.1 : score de confiance à partir duquel l’alerte est « alerte forte » (inclus), affichée distinctement dans le Journal et Telegram. Ne change pas les options proposées.',
            'needs_confirmation' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'rules.strong_alert_min_confidence')->delete();
    }
};
