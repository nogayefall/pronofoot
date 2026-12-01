<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustements du Plancher+ du 1er décembre 2026, en attendant la réponse du client :
 *  - à partir de 3 buts marqués, T_U ne décide plus (N = T_P seul) ; seuil réglable et provisoire ;
 *  - scans de suivi toutes les 5 minutes désactivés (réglage conservé) : il reste le départ et la pause.
 * Compteur de requêtes API-Football par jour (UTC) et par type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_request_counts', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('type', 96);
            $table->unsignedInteger('requests')->default(0);
            $table->timestamps();
            $table->unique(['day', 'type']);
        });

        DB::table('settings')->updateOrInsert(['key' => 'plancher_plus.under_ignored_from_goals'], [
            'value' => '3',
            'type' => 'integer',
            'description' => 'Plancher+ : à partir de ce nombre de buts marqués, T_U est ignoré et N = T_P seul. Provisoire.',
            'needs_confirmation' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $follow = DB::table('settings')->where('key', 'plancher_plus.scan_suivi_enabled')->first();
        if ($follow !== null && $follow->value !== '0') {
            DB::table('setting_changes')->insert([
                'user_id' => null,
                'setting_key' => 'plancher_plus.scan_suivi_enabled',
                'old_value' => $follow->value,
                'new_value' => '0',
                'changed_at' => now(),
            ]);
        }
        DB::table('settings')->where('key', 'plancher_plus.scan_suivi_enabled')->update([
            'value' => '0',
            'description' => 'Plancher+ : scans de suivi toutes les N minutes après le départ. Désactivés depuis le 1er décembre 2026 : départ et pause seulement.',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'plancher_plus.scan_suivi_enabled')->update(['value' => '1', 'updated_at' => now()]);
        DB::table('settings')->where('key', 'plancher_plus.under_ignored_from_goals')->delete();
        Schema::dropIfExists('api_request_counts');
    }
};
