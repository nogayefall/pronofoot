<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Décision du client (28 novembre 2026) : la section 8 n’utilise plus le seuil du profil mais deux seuils de score de
 * confiance : pari neutre à partir de 20 %, pari ciblé à partir de 30 %. Le seuil du profil (55 %) ne sert plus qu’à
 * l’étiquette « confiance élevée / faible » ; il est remis à 55 % sur les profils v11 et V11.9.
 */
return new class extends Migration
{
    private const SETTINGS = [
        'rules.targeted_min_confidence' => ['30', 'Seuil du pari ciblé : score de confiance minimal (inclus) pour proposer le pari ciblé (avec écart <= seuil F121-G).'],
        'rules.neutral_min_confidence' => ['20', 'Seuil du pari neutre : sous ce score de confiance, abstention ; de ce seuil (inclus) au seuil du pari ciblé, pari neutre seul.'],
    ];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => [$value, $description]) {
            DB::table('settings')->updateOrInsert(['key' => $key], [
                'value' => $value,
                'type' => 'decimal',
                'description' => $description,
                'needs_confirmation' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('settings')->where('key', 'rules.targeted_requires_gap_and_confidence')->update([
            'description' => 'Section 8 : sous le seuil du pari neutre, abstention ; jusqu’au seuil du pari ciblé, neutre seul ; au-delà, ciblé (si écart <= seuil F121-G) + neutre. Le neutre n’est affiché que si sa cote existe.',
            'updated_at' => now(),
        ]);

        foreach (DB::table('rule_profiles')->whereIn('name', ['v11', 'V11.9'])->get() as $profile) {
            $settings = json_decode((string) $profile->settings, true) ?: [];
            $settings['validation_threshold'] = 55;
            DB::table('rule_profiles')->where('id', $profile->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
    }
};
