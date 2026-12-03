<?php

namespace Tests\Feature;

use App\Models\F162Reading;
use App\Models\RadarReading;
use App\Models\Setting;
use App\Models\TrackedMatch;
use App\Models\User;
use App\Rules\PressureRadar;
use App\Services\ScanService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Journal et bilan du radar F122 (profil V11.9 v6, section 7), et cadence de 30 s seulement quand le radar est actif.
 */
class RadarBilanTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_bilan_counts_whether_the_designated_team_scored_the_next_goal(): void
    {
        $match = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '1', 'home_team' => 'Leipzig', 'away_team' => 'Lens', 'is_active' => false, 'ended_at' => '2026-12-02 19:00:00']);
        $at = CarbonImmutable::parse('2026-12-02 18:00:00');
        // Avant le 1er but : domicile alerte haute (60') puis critique ×2 (62') ; l’extérieur haute sans pression (61').
        $this->reading($match, 'home', 60, PressureRadar::HIGH, -9.33, 1, 1.20, $at, ['home' => ['shots' => 4, 'corners' => 2], 'away' => ['shots' => 1, 'corners' => 0]]);
        $this->reading($match, 'away', 61, PressureRadar::HIGH, -6.0, 0, 0.40, $at->addMinute(), ['home' => ['shots' => 4, 'corners' => 2], 'away' => ['shots' => 1, 'corners' => 0]]);
        $this->reading($match, 'home', 62, PressureRadar::CRITICAL, -14.67, 2, 1.20, $at->addMinutes(2), null);
        $this->reading($match, 'home', 63, PressureRadar::CRITICAL, -15.0, 3, 1.10, $at->addMinutes(3), null);
        F162Reading::query()->create(['tracked_match_id' => $match->id, 'event' => F162Reading::GOAL, 'minute' => 64, 'home_score' => 3, 'away_score' => 1, 'scorer' => 'home', 'captured_at' => $at->addMinutes(4)]);
        // Après le but : extérieur très forte, pas d’autre but jusqu’à la fin du match.
        $this->reading($match, 'away', 70, PressureRadar::VERY_STRONG, -31.0, 0, 3.90, $at->addMinutes(10), null);
        $this->reading($match, 'away', 71, PressureRadar::WATCH, -2.0, 0, 3.90, $at->addMinutes(11), null);

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->getJson(route('admin.api.statistics'))->assertOk();

        $signals = collect($response->json('radar.signals'));
        $this->assertCount(4, $signals, 'Première lecture de chaque niveau, par équipe et entre deux buts (la surveillance n’est pas un signal).');
        $this->assertSame(['aucun but', 'juste', 'fausse', 'juste'], $signals->pluck('result')->all());
        $groups = collect($response->json('radar.groups'))->keyBy('label');
        $this->assertSame(['good' => 2, 'bad' => 1, 'rate' => 66.7], array_intersect_key($groups['Tous les signaux'], ['good' => 1, 'bad' => 1, 'rate' => 1]));
        $this->assertSame([1, 1], [$groups['Alerte haute']['good'], $groups['Alerte haute']['bad']]);
        $this->assertSame([1, 0], [$groups['Avec baisse continue (×2 ou plus)']['good'], $groups['Avec baisse continue (×2 ou plus)']['bad']]);
        $this->assertSame([1, 0], [$groups['Avec pression de son côté']['good'], $groups['Avec pression de son côté']['bad']]);
        $this->assertSame([0, 1], [$groups['Sans pression de son côté']['good'], $groups['Sans pression de son côté']['bad']]);
        $this->assertSame([0, 1], [$groups['Écart ≤ 0.50']['good'], $groups['Écart ≤ 0.50']['bad']]);
        $this->assertSame([2, 0], [$groups['Écart > 0.50']['good'], $groups['Écart > 0.50']['bad']]);

        $this->artisan('radar:bilan')->assertSuccessful();
    }

    public function test_thirty_seconds_only_when_the_radar_is_on_with_a_hot_match_and_under_the_daily_cap(): void
    {
        $scan = app(ScanService::class);
        $hot = new \ReflectionProperty(ScanService::class, 'hotMatchSeen');
        $fast = new \ReflectionMethod(ScanService::class, 'radarFastMode');
        $settings = ['radar.enabled' => true];
        $now = CarbonImmutable::parse('2026-12-03 19:00:00');

        $hot->setValue($scan, true);
        $this->assertFalse($fast->invoke($scan, ['radar.enabled' => false], $now), 'Radar désactivé (défaut) : aucune requête de plus.');
        $this->assertSame('0', Setting::query()->where('key', 'radar.enabled')->value('value'));
        $this->assertTrue($fast->invoke($scan, $settings, $now));
        $hot->setValue($scan, false);
        $this->assertFalse($fast->invoke($scan, $settings, $now), 'Aucun match chaud : intervalle normal.');

        $hot->setValue($scan, true);
        Cache::put('pronofoot.provider_status', ['football' => ['requestsLimit' => 7500]]);
        DB::table('api_request_counts')->insert(['day' => '2026-12-03', 'type' => 'odds/live bet=23', 'requests' => 6000, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertFalse($fast->invoke($scan, $settings, $now), '80 % du quota journalier atteint : retour à l’intervalle normal.');
    }

    /**
     * @param  array<string, mixed>|null  $pressure
     */
    private function reading(TrackedMatch $match, string $side, int $minute, string $level, float $drop, int $streak, float $gap, CarbonImmutable $at, ?array $pressure): void
    {
        RadarReading::query()->create([
            'tracked_match_id' => $match->id, 'side' => $side, 'minute' => $minute, 'home_score' => 2, 'away_score' => 1,
            'odds' => 3.2, 'reference' => 3.75, 'drop_percent' => $drop, 'step_percent' => null, 'level' => $level,
            'streak' => $streak, 'gap' => $gap, 'pressure' => $pressure, 'captured_at' => $at,
        ]);
    }
}
