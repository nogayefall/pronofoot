<?php

namespace Tests\Unit;

use App\Notifications\AlertMessageFormatter;
use App\Rules\ConfidenceTier;
use App\Rules\EngineResult;
use App\Rules\F162Lock;
use App\Rules\PressureRadar;
use App\Rules\RuleConfiguration;
use App\Rules\RuleEngine;
use App\Rules\RuleInput;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Profil V11.9 v6.1 : les 4 niveaux du score de confiance (alerte forte) et le carton rouge étendu (verrou F162-Bis,
 * radar, contre-verrou ; deux équipes à dix).
 */
class ProfileV61Test extends TestCase
{
    private const WEIGHTS = ['F121-E1' => 25, 'F121-C' => 20, 'F162-Bis' => 20, 'F121-D' => 15, 'F121-E2' => 10, 'F121-C.2' => 10];

    public function test_the_four_tiers_include_their_lower_bound_and_follow_the_settings(): void
    {
        $tiers = array_map(fn (float $score): ?string => ConfidenceTier::of($score, 20, 30, 55), [19.9, 20.0, 29.9, 30.0, 54.9, 55.0, 87.5]);

        $this->assertSame(['abstention', 'neutre_seul', 'neutre_seul', 'neutre_cible', 'neutre_cible', 'alerte_forte', 'alerte_forte'], $tiers);
        $this->assertNull(ConfidenceTier::of(null, 20, 30, 55));
        $this->assertSame('neutre_cible', ConfidenceTier::of(62.0, 20, 30, 70), 'Seuil de l’alerte forte réglable.');
        $this->assertSame('alerte_forte', ConfidenceTier::forConfiguration(55.0, new RuleConfiguration));
    }

    public function test_the_engine_stores_the_tier_with_the_confidence_score(): void
    {
        // Leipzig – Lens (section 1) : E1 −0.75, l’équipe qui mène est favorite, baisse de 6.3 % → au-dessus de 55 %.
        $result = $this->decide(2, 1, ['2-1' => 4.00, '3-1' => 3.25, '2-2' => 9.00], ['home' => -6.3, 'away' => 1.0]);

        $this->assertGreaterThanOrEqual(55, $result->confidence['score']);
        $this->assertSame('alerte_forte', $result->confidence['tier']);
        $this->assertSame(['neutral' => 20.0, 'targeted' => 30.0, 'strong' => 55.0], $result->confidence['tiers']);
    }

    public function test_telegram_announces_a_strong_alert_first_and_names_the_other_tiers(): void
    {
        $message = fn (?string $tier, float $confidence): string => (new AlertMessageFormatter)->opportunity(
            'Leipzig', 'Lens', 2, 1, 60, 'Critique', 'F121-E1', 'Leipzig', null, [], -0.75, 70, -6.3,
            CarbonImmutable::parse('2026-12-07 21:15:00'), $confidence, confidenceTier: $tier, strongThreshold: 55,
        );

        $strong = explode("\n", $message('alerte_forte', 68.75));
        $this->assertSame('>>> ALERTE FORTE · confiance 69 % (seuil 55 %) <<<', $strong[0]);
        $this->assertStringContainsString('Confiance : 69 % · niveau : alerte forte', implode("\n", $strong));

        $other = $message('neutre_cible', 45.5);
        $this->assertStringNotContainsString('ALERTE FORTE', $other);
        $this->assertStringContainsString('Confiance : 46 % · niveau : neutre + ciblé', $other);
    }

    public function test_a_team_down_to_ten_is_never_locked_and_a_lock_on_it_is_released(): void
    {
        $odds = ['home' => 3.40, 'away' => 4.10];

        $first = F162Lock::read(null, ['home' => -8.0, 'away' => -6.0], $odds, 5.0, ['home']);
        $this->assertSame([F162Lock::FIRST_SUGGESTION, 'away'], [$first['status'], $first['state']['locked']], 'La plus forte baisse est à dix : l’autre équipe est verrouillée.');

        $none = F162Lock::read(null, ['home' => -8.0, 'away' => 1.0], $odds, 5.0, ['home']);
        $this->assertSame([F162Lock::ABSTENTION, null], [$none['status'], $none['state']['locked']]);
        $this->assertStringContainsString('équipe à dix exclue', $none['label']);

        $released = F162Lock::read(['locked' => 'home', 'confirmations' => 1, 'low' => 3.5], ['home' => -12.0, 'away' => -5.0], $odds, 5.0, ['home']);
        $this->assertSame([F162Lock::FIRST_SUGGESTION, 'away', 'away'], [$released['status'], $released['state']['locked'], $released['signal']]);
        $this->assertStringStartsWith('verrou levé (domicile à dix, carton rouge) ; première suggestion : extérieur', $released['label']);
    }

    public function test_a_team_down_to_ten_gets_no_radar_role(): void
    {
        $veryStrong = ['level' => PressureRadar::VERY_STRONG, 'drop' => -36.8, 'streak' => 0];
        $falling = ['level' => PressureRadar::HIGH, 'drop' => -6.0, 'streak' => 2];

        $this->assertSame(['home' => PressureRadar::COUNTER_LOCK, 'away' => null], PressureRadar::roles('away', ['home' => $veryStrong, 'away' => $falling], null));
        $this->assertSame(['home' => null, 'away' => PressureRadar::REINFORCE], PressureRadar::roles('away', ['home' => $veryStrong, 'away' => $falling], null, ['home']));
        $this->assertSame(['home' => null, 'away' => null], PressureRadar::roles('away', ['home' => null, 'away' => $falling], null, ['away']));
    }

    public function test_the_radar_and_the_counter_lock_never_designate_a_team_down_to_ten(): void
    {
        $odds = ['1-0' => 2.80, '2-0' => 2.30, '1-1' => 9.00];
        $high = ['level' => PressureRadar::HIGH, 'drop' => -6.25, 'reference' => 4.00, 'streak' => 4, 'role' => null];
        $rulesOnly = new RuleConfiguration(crossGapTrapEnabled: true, radarAlerts: true);

        $eleven = $this->decide(1, 0, $odds, ['home' => -2.6, 'away' => 0.0], $rulesOnly, ['home' => $high, 'away' => null]);
        $ten = $this->decide(1, 0, $odds, ['home' => -2.6, 'away' => 0.0], $rulesOnly, ['home' => $high, 'away' => null], redCards: ['home' => 1, 'away' => 0]);
        $this->assertSame('F122', $eleven->decisiveRule);
        $this->assertNotSame('F122', $ten->decisiveRule, 'À dix : pas de signal radar, la règle suivante décide.');
        $this->assertNotContains('targeted', array_column($ten->options, 'type'), 'Jamais de pari ciblé sur l’équipe à dix.');

        // Contre-verrou par une équipe à dix : il ne retire pas l’équipe verrouillée.
        $lock = ['status' => F162Lock::STABLE, 'signal' => null, 'label' => 'stable : on garde extérieur', 'locked' => 'away'];
        $counter = ['level' => PressureRadar::VERY_STRONG, 'drop' => -36.8, 'reference' => 6.0, 'streak' => 0, 'role' => PressureRadar::COUNTER_LOCK];
        $result = $this->decide(1, 0, ['1-0' => 2.40, '2-0' => 6.30, '1-1' => 3.00], ['home' => 0.0, 'away' => 0.0], $rulesOnly, ['home' => $counter, 'away' => null], $lock, ['home' => 1, 'away' => 0]);
        $this->assertStringNotContainsString('contre-verrou du radar F122', $result->reason);
        $this->assertNotSame('home', $result->selection);
    }

    public function test_a_lock_signal_on_a_team_down_to_ten_is_ignored(): void
    {
        $lock = ['status' => F162Lock::CONFIRMATION, 'signal' => 'home', 'label' => 'confirmation ×2 : domicile (−12.0 %)', 'locked' => 'home'];
        $odds = ['2-1' => 4.40, '3-1' => 5.20, '2-2' => 9.00];

        $eleven = $this->decide(2, 1, $odds, ['home' => 0.0, 'away' => 0.0], new RuleConfiguration, null, $lock);
        $ten = $this->decide(2, 1, $odds, ['home' => 0.0, 'away' => 0.0], new RuleConfiguration, null, $lock, ['home' => 1, 'away' => 0]);

        $this->assertSame('F162-Bis', $eleven->decisiveRule);
        $this->assertNotSame('F162-Bis', $ten->decisiveRule);
    }

    public function test_with_both_teams_down_to_ten_only_the_neutral_bet_remains(): void
    {
        // E1 sur l’équipe à domicile (écart −0.66, Match B de F121-K), mais les deux équipes sont à dix.
        $odds = ['0-0' => 3.66, '1-0' => 3.00, '0-1' => 10.00];
        $both = $this->decide(0, 0, $odds, ['home' => 0.0, 'away' => 0.0], new RuleConfiguration(crossGapTrapEnabled: true), redCards: ['home' => 1, 'away' => 1]);

        $this->assertTrue($both->shouldAlert);
        $this->assertNull($both->selection);
        $this->assertSame(['neutral'], array_column($both->options, 'type'));
        $this->assertStringContainsString('carton rouge', $both->reason);
    }

    /**
     * @param  array<string, float>  $odds
     * @param  array{home: float|null, away: float|null}  $changes
     * @param  array{home: int, away: int}|null  $redCards
     */
    private function decide(int $home, int $away, array $odds, array $changes, ?RuleConfiguration $configuration = null, ?array $radar = null, ?array $lock = null, ?array $redCards = null): EngineResult
    {
        return (new RuleEngine)->evaluate(
            new RuleInput(homeScore: $home, awayScore: $away, exactScoreOdds: $odds, vitalityScore: 70, sideOddsChangePercent: $changes, redCards: $redCards, f162Lock: $lock, radar: $radar),
            $configuration ?? new RuleConfiguration(methodWeights: self::WEIGHTS, targetedRequiresGapAndConfidence: true, crossGapTrapEnabled: true),
        );
    }
}
