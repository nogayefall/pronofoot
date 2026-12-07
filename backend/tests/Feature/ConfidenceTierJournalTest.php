<?php

namespace Tests\Feature;

use App\Models\OpportunityLog;
use App\Models\Setting;
use App\Models\TrackedMatch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Profil v6.1 : le Journal donne le niveau de chaque alerte (enregistré, sinon recalculé avec les seuils actuels).
 */
class ConfidenceTierJournalTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_journal_returns_the_stored_tier_or_recomputes_it_for_older_alerts(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $match = TrackedMatch::query()->create(['provider' => 'real', 'provider_match_id' => '1', 'home_team' => 'A', 'away_team' => 'B', 'is_active' => true]);
        $log = fn (array $confidence, int $minutes) => OpportunityLog::query()->create([
            'tracked_match_id' => $match->id, 'event_type' => 'evaluation', 'decision' => 'alert', 'confidence' => $confidence,
            'evaluated_at' => CarbonImmutable::now()->subMinutes($minutes),
        ]);
        $log(['score' => 62.0, 'threshold' => 55], 3);
        $log(['score' => 62.0, 'tier' => 'neutre_cible'], 2);
        $log(['score' => 25.0], 1);

        $tiers = array_column($this->getJson(route('admin.api.journal.index'))->assertOk()->json('data'), 'confidenceTier');
        $this->assertSame(['neutre_seul', 'neutre_cible', 'alerte_forte'], $tiers);

        Setting::query()->where('key', 'rules.strong_alert_min_confidence')->update(['value' => '70']);
        $this->assertSame('neutre_cible', $this->getJson(route('admin.api.journal.index'))->json('data.2.confidenceTier'), 'Seuil réglable.');
    }
}
