<?php

namespace Tests\Unit;

use App\Rules\DropStreak;
use App\Rules\EngineResult;
use App\Rules\F162Lock;
use App\Rules\PressureRadar;
use App\Rules\RuleConfiguration;
use App\Rules\RuleEngine;
use App\Rules\RuleInput;
use PHPUnit\Framework\TestCase;

/**
 * Formules du profil V11.9 (v6, 3 décembre 2026) : radar F122 (exemples de la section 4, sortie exacte du code testé
 * radar.py), F121-K (fausse favori, section 3), pari neutre F121-X (section 2) et rôle du radar sur les alertes.
 */
class ProfileV6Test extends TestCase
{
    private const WEIGHTS = ['F121-E1' => 25, 'F121-C' => 20, 'F162-Bis' => 20, 'F121-D' => 15, 'F121-E2' => 10, 'F121-C.2' => 10];

    public function test_radar_deventer_telstar_continuous_drop_seen_before_the_two_minute_rules(): void
    {
        // Cockpit 17:28 à 17:32 : 4.00 → 3.90 → 3.85 → 3.80 → 3.75.
        $readings = $this->readings([[28, 4.00], [29, 3.90], [30, 3.85], [31, 3.80], [32, 3.75]]);

        $this->assertSame([0.0, -2.5, -3.75, -5.0, -6.25], array_column($readings, 'drop'));
        $this->assertSame([PressureRadar::WATCH, PressureRadar::WATCH, PressureRadar::WATCH, PressureRadar::HIGH, PressureRadar::HIGH], array_column($readings, 'level'));
        $this->assertSame([0, 1, 2, 3, 4], array_column($readings, 'streak'), '3.80 : alerte haute, baisse continue ×3 ; 3.75 : ×4.');
    }

    public function test_radar_leipzig_lens_critical_with_continuous_drop_times_two(): void
    {
        $readings = $this->readings([[60, 3.75], [75, 3.40], [77, 3.20]]);

        $this->assertSame([-9.33, -14.67], [$readings[1]['drop'], $readings[2]['drop']]);
        $this->assertSame([PressureRadar::HIGH, PressureRadar::CRITICAL], [$readings[1]['level'], $readings[2]['level']]);
        $this->assertSame([-9.33, -5.88], [$readings[1]['step'], $readings[2]['step']], '−9.3 % puis −5.9 %.');
        $this->assertSame(2, $readings[2]['streak']);
        $this->assertTrue(PressureRadar::allowsWideGap($readings[2]));
    }

    public function test_radar_levels_follow_the_established_thresholds(): void
    {
        // Manchester City – Napoli : 10.00 → 9.00, −10.0 % = alerte haute (critique = « plus de 10 % »).
        $city = $this->readings([[67, 10.00], [68, 9.00]]);
        $this->assertSame([-10.0, PressureRadar::HIGH], [$city[1]['drop'], $city[1]['level']]);

        $radar = new PressureRadar;
        $this->assertSame(PressureRadar::VERY_STRONG, $radar->level(-36.8), 'Manchester United – Brentford : très forte.');
        $this->assertSame(PressureRadar::VERY_STRONG, $radar->level(-30.0), '30 % inclus.');
        $this->assertSame(PressureRadar::CRITICAL, $radar->level(-10.01));
        $this->assertSame(PressureRadar::HIGH, $radar->level(-5.0), '5 % inclus.');
        $this->assertSame(PressureRadar::WATCH, $radar->level(-4.99));
        $this->assertTrue(PressureRadar::allowsWideGap(['level' => PressureRadar::VERY_STRONG, 'streak' => 0]));
        $this->assertFalse(PressureRadar::allowsWideGap(['level' => PressureRadar::CRITICAL, 'streak' => 1]));
    }

    public function test_radar_reference_is_the_highest_odds_of_the_window_and_resets_with_a_null_state(): void
    {
        $radar = new PressureRadar(windowMinutes: 20);
        $state = $radar->read(null, 10, 5.00)['state'];
        $state = $radar->read($state, 20, 4.00)['state'];
        $late = $radar->read($state, 31, 4.00)['reading'];
        $this->assertSame([4.0, 0.0], [$late['reference'], $late['drop']], 'La cote de la 10e sort de la fenêtre de 20 minutes à la 31e.');

        $afterGoal = $radar->read(null, 33, 3.50)['reading'];
        $this->assertSame([3.5, 0.0, null, 0], [$afterGoal['reference'], $afterGoal['drop'], $afterGoal['step'], $afterGoal['streak']], 'Remise à zéro à chaque but : la première cote devient la référence.');
    }

    public function test_one_function_for_the_lock_confirmation_and_the_continuous_drop(): void
    {
        $this->assertTrue(DropStreak::continues(3.40, 3.20, 1.0));
        $this->assertFalse(DropStreak::continues(3.85, 3.84, 1.0), '−0.26 % : la baisse ne continue pas pour le radar.');
        $this->assertTrue(DropStreak::continues(3.85, 3.84), 'Sans minimum (verrou F162-Bis) : une cote plus basse suffit.');
        $this->assertFalse(DropStreak::continues(3.40, 3.40));

        $locked = F162Lock::read(null, ['home' => -6.0, 'away' => 0.0], ['home' => 3.40, 'away' => 9.0]);
        $confirmed = F162Lock::read($locked['state'], ['home' => -7.0, 'away' => 0.0], ['home' => 3.39, 'away' => 9.0]);
        $this->assertSame(F162Lock::CONFIRMATION, $confirmed['status'], 'Le verrou garde sa confirmation ×2 dès que la cote baisse encore.');
    }

    public function test_radar_roles_after_a_lock(): void
    {
        $falling = ['level' => PressureRadar::CRITICAL, 'streak' => 2];
        $this->assertSame(['home' => PressureRadar::REINFORCE, 'away' => null], PressureRadar::roles('home', ['home' => $falling, 'away' => null], null), 'Cas Leipzig : la verrouillée continue de baisser.');
        $this->assertSame(['home' => null, 'away' => PressureRadar::COUNTER_LOCK], PressureRadar::roles('home', ['home' => null, 'away' => ['level' => PressureRadar::VERY_STRONG, 'streak' => 0]], null), 'Adversaire à 30 % ou plus.');
        $this->assertSame(['home' => null, 'away' => PressureRadar::COUNTER_LOCK], PressureRadar::roles('home', ['home' => null, 'away' => $falling], 'away'), 'Adversaire en baisse continue avec la pression de son côté.');
        $this->assertSame(['home' => null, 'away' => null], PressureRadar::roles('home', ['home' => null, 'away' => $falling], 'home'), 'Sans la pression de son côté : pas de contre-verrou.');
        $this->assertSame('home', PressureRadar::pressureSide(['home' => ['shots' => 4, 'corners' => 2], 'away' => ['shots' => 1, 'corners' => 1]]));
        $this->assertNull(PressureRadar::pressureSide(['home' => ['shots' => 2, 'corners' => 0], 'away' => ['shots' => 1, 'corners' => 1]]));
    }

    public function test_f121_k_cross_gap_under_one_withholds_the_targeted_bet_and_keeps_the_neutral(): void
    {
        // Match A, 0-0, 23' : 1-0 à 4.00 ; 0-1 à 4.75 ; écart croisé 0.75 < 1.00 → piège, neutre Over 0.5. Cote du 0-0
        // non relevée (4.20 ici) ; seuil du pari ciblé à 25 % pour que seul F121-K retire le ciblé (score 28.5 %).
        $trap = $this->decide(0, 0, ['0-0' => 4.20, '1-0' => 4.00, '0-1' => 4.75], ['home' => -12.0, 'away' => 0.0], $this->configuration(targeted: 25.0));
        $this->assertSame(28.5, $trap->convergenceScore);
        $this->assertTrue($trap->shouldAlert);
        $this->assertNull($trap->selection, 'Pas de pari ciblé.');
        $this->assertSame([['neutral', 'Over 0.5']], array_map(fn (array $option): array => [$option['type'], $option['line']], $trap->options));
        $this->assertStringContainsString('Pari ciblé retiré : écart croisé 0.75 inférieur à 1.00 : fausse favori (F121-K). Pari neutre seul', $trap->reason);
        $this->assertSame(['crossGap' => 0.75, 'trap' => true], array_intersect_key($trap->rules['F121-K']->details, ['crossGap' => 1, 'trap' => 1]));

        // Match B, 0-0, 22' : 1-0 à 3.00 ; 0-1 à 10.00 ; 0-0 à 3.66 → pas de piège ; E1 3.00 − 3.66 = −0.66 → critique domicile.
        $clear = $this->decide(0, 0, ['0-0' => 3.66, '1-0' => 3.00, '0-1' => 10.00], ['home' => 0.0, 'away' => 0.0], $this->configuration(targeted: 20.0));
        $this->assertSame(['home', 'F121-E1', 'Critique'], [$clear->selection, $clear->decisiveRule, $clear->level]);
        $this->assertSame(['targeted', 'neutral'], array_column($clear->options, 'type'));
        $this->assertFalse($clear->rules['F121-K']->details['trap']);

        $off = $this->decide(0, 0, ['0-0' => 4.20, '1-0' => 4.00, '0-1' => 4.75], ['home' => -12.0, 'away' => 0.0], new RuleConfiguration(methodWeights: self::WEIGHTS, targetedRequiresGapAndConfidence: true, targetedMinimumConfidence: 25.0));
        $this->assertSame('home', $off->selection, 'F121-K désactivée : ciblé gardé (pari inversé jamais activé).');
    }

    public function test_neutral_bet_is_over_goals_plus_half_whatever_the_cross_gap(): void
    {
        // Espagne – Angleterre, 0-1, 51' : 1-1 à 4.50 ; 0-2 à 6.00 ; 0-1 à 4.79 ; écart croisé 1.50 → E1 sur l’Espagne
        // (signal faible : règle seule, sans le seuil de confiance).
        $result = $this->decide(0, 1, ['0-1' => 4.79, '1-1' => 4.50, '0-2' => 6.00], ['home' => 0.0, 'away' => 0.0], new RuleConfiguration(crossGapTrapEnabled: true));
        $this->assertSame(['home', 'F121-E1'], [$result->selection, $result->decisiveRule]);
        $this->assertSame('Over 1.5', $result->options[1]['line'], 'Neutre : 1 but + 0.5.');
        $this->assertFalse($result->rules['F121-K']->details['trap']);
    }

    public function test_radar_allows_the_targeted_bet_with_a_wide_gap_only_when_very_strong_or_falling_twice(): void
    {
        // Leipzig 77' : écart +1.20 ; sans radar, neutre seul (section 8).
        $odds = ['2-1' => 2.00, '3-1' => 3.20, '2-2' => 7.50];
        $changes = ['home' => -17.0, 'away' => 15.4];
        $critical = ['level' => PressureRadar::CRITICAL, 'drop' => -14.67, 'reference' => 3.75, 'streak' => 2, 'role' => null];

        $journalOnly = $this->decide(2, 1, $odds, $changes, radar: ['home' => $critical, 'away' => null]);
        $this->assertSame(['neutral'], array_column($journalOnly->options, 'type'), 'Radar en journal seulement : rien ne change.');
        $this->assertSame('Radar en journal seulement (n’agit pas sur les alertes).', $journalOnly->rules['F122']->reason);

        $active = $this->decide(2, 1, $odds, $changes, $this->configuration(radarAlerts: true), ['home' => $critical, 'away' => null]);
        $this->assertSame('home', $active->selection, 'Alerte critique, baisse continue ×2 : ciblé autorisé malgré l’écart +1.20.');
        $this->assertSame(['targeted', 'neutral'], array_column($active->options, 'type'));

        $once = $this->decide(2, 1, $odds, $changes, $this->configuration(radarAlerts: true), ['home' => [...$critical, 'streak' => 1], 'away' => null]);
        $this->assertSame(['neutral'], array_column($once->options, 'type'), 'Baisse continue ×1 seulement : neutre seul.');

        $lowConfidence = $this->decide(2, 1, $odds, $changes, $this->configuration(targeted: 99.0, radarAlerts: true), ['home' => $critical, 'away' => null]);
        $this->assertNull($lowConfidence->selection, 'Le seuil du pari ciblé s’applique toujours.');
    }

    public function test_radar_signal_and_counter_lock_when_it_acts_on_alerts(): void
    {
        // Sans verrou : baisse de 6.25 % depuis la référence (Deventer) → signal F122 alerte haute sur l’équipe.
        $odds = ['1-0' => 2.80, '2-0' => 2.30, '1-1' => 9.00];
        $high = ['level' => PressureRadar::HIGH, 'drop' => -6.25, 'reference' => 4.00, 'streak' => 4, 'role' => null];
        $signal = $this->decide(1, 0, $odds, ['home' => -2.6, 'away' => 0.0], $this->configuration(radarAlerts: true), ['home' => $high, 'away' => null]);
        $this->assertSame(['F122', 'home', 'Haute'], [$signal->decisiveRule, $signal->selection, $signal->level]);
        $this->assertStringContainsString('radar F122, la cote du prochain but baisse : alerte haute (baisse de 6,25 % depuis la référence 4.00, baisse continue ×4)', $signal->reason);
        $this->assertSame('F121-E1', $this->decide(1, 0, $odds, ['home' => -2.6, 'away' => 0.0], radar: ['home' => $high, 'away' => null])->decisiveRule, 'Radar en journal seulement : −2.6 % sur 2 minutes, la règle suivante décide.');

        // Verrou sur l’extérieur, l’équipe à domicile baisse de 36.8 % (Manchester United – Brentford) : contre-verrou.
        $lock = ['status' => F162Lock::STABLE, 'signal' => null, 'label' => 'stable : on garde extérieur', 'locked' => 'away'];
        $veryStrong = ['level' => PressureRadar::VERY_STRONG, 'drop' => -36.8, 'reference' => 6.0, 'streak' => 0, 'role' => PressureRadar::COUNTER_LOCK];
        // Règle seule (sans le seuil de confiance : 27 % dans le relevé, sous les 30 % du pari ciblé).
        $rulesOnly = new RuleConfiguration(crossGapTrapEnabled: true, radarAlerts: true);
        $counter = $this->decide(1, 0, ['1-0' => 2.40, '2-0' => 6.30, '1-1' => 3.00], ['home' => 0.0, 'away' => 0.0], $rulesOnly, ['home' => $veryStrong, 'away' => null], $lock);
        $this->assertSame(['F122', 'home', 'Critique'], [$counter->decisiveRule, $counter->selection, $counter->level]);
        $this->assertStringContainsString('contre-verrou du radar F122', $counter->reason);
        $this->assertStringContainsString('contre-verrou du radar F122 en faveur de l’adversaire', $counter->reason, 'L’équipe verrouillée n’est plus désignée.');
    }

    /**
     * @param  list<array{0: int, 1: float}>  $points
     * @return list<array<string, mixed>>
     */
    private function readings(array $points): array
    {
        $radar = new PressureRadar;
        $state = null;
        $readings = [];
        foreach ($points as [$minute, $odds]) {
            $read = $radar->read($state, $minute, $odds);
            $state = $read['state'];
            $readings[] = $read['reading'];
        }

        return $readings;
    }

    /**
     * @param  array<string, float>  $odds
     * @param  array{home: float|null, away: float|null}  $changes
     */
    private function decide(int $home, int $away, array $odds, array $changes, ?RuleConfiguration $configuration = null, ?array $radar = null, ?array $lock = null): EngineResult
    {
        return (new RuleEngine)->evaluate(
            new RuleInput(homeScore: $home, awayScore: $away, exactScoreOdds: $odds, vitalityScore: 70, sideOddsChangePercent: $changes, f162Lock: $lock, radar: $radar),
            $configuration ?? $this->configuration(),
        );
    }

    private function configuration(float $targeted = 30.0, bool $radarAlerts = false): RuleConfiguration
    {
        return new RuleConfiguration(
            methodWeights: self::WEIGHTS,
            targetedRequiresGapAndConfidence: true,
            targetedMinimumConfidence: $targeted,
            crossGapTrapEnabled: true,
            radarAlerts: $radarAlerts,
        );
    }
}
