<?php

namespace Tests\Unit;

use App\Rules\F162Lock;
use PHPUnit\Framework\TestCase;

/**
 * Verrou F162-Bis après un but (annexe « Quoi coder v3 », section 6), sur les deux séries de lectures du document.
 * Variation = depuis la première cote après la réouverture ; les chiffres sont ceux du tableau du document.
 */
class F162LockTest extends TestCase
{
    public function test_manchester_napoli_locks_napoli_and_keeps_it_against_an_opposition(): void
    {
        // 68' (après 1-1) : domicile 3.10 · 0 %, extérieur 9.00 · −10 % → première suggestion : extérieur.
        $first = F162Lock::read(null, ['home' => 0.0, 'away' => -10.0], ['home' => 3.10, 'away' => 9.00]);
        $this->assertSame([F162Lock::FIRST_SUGGESTION, 'away', 'away'], [$first['status'], $first['signal'], $first['state']['locked']]);

        // 70' : domicile 2.88 · −7.3 %, extérieur 11.00 · +22.2 % → opposition, on garde l’extérieur, aucun signal.
        $second = F162Lock::read($first['state'], ['home' => -7.3, 'away' => 22.2], ['home' => 2.88, 'away' => 11.00]);
        $this->assertSame([F162Lock::OPPOSITION, null, 'away'], [$second['status'], $second['signal'], $second['state']['locked']]);
        $this->assertStringContainsString('opposition : domicile baisse (−7.3 %), notée sans remplacement ; on garde extérieur', $second['label']);
    }

    public function test_leipzig_lens_locks_leipzig_then_opposition_then_confirmation_times_two(): void
    {
        // 60' (après 2-1) : domicile 3.75 · −6.3 %, extérieur 8.00 · 0 % → première suggestion : domicile.
        $first = F162Lock::read(null, ['home' => -6.3, 'away' => 0.0], ['home' => 3.75, 'away' => 8.00]);
        $this->assertSame([F162Lock::FIRST_SUGGESTION, 'home'], [$first['status'], $first['signal']]);

        // 75' : domicile 3.40 · +4.6 %, extérieur 6.50 · −7.1 % → opposition : on garde domicile.
        $second = F162Lock::read($first['state'], ['home' => 4.6, 'away' => -7.1], ['home' => 3.40, 'away' => 6.50]);
        $this->assertSame([F162Lock::OPPOSITION, null, 'home'], [$second['status'], $second['signal'], $second['state']['locked']]);

        // 77' : domicile 3.20 · −5.9 %, extérieur 7.50 · +15.4 % → confirmation ×2 (3.75 → 3.20).
        $third = F162Lock::read($second['state'], ['home' => -5.9, 'away' => 15.4], ['home' => 3.20, 'away' => 7.50]);
        $this->assertSame([F162Lock::CONFIRMATION, 'home', 1], [$third['status'], $third['signal'], $third['state']['confirmations']]);
        $this->assertStringStartsWith('confirmation ×2 : domicile', $third['label']);

        // Nouvelle baisse sous 3.20 : confirmation ×3.
        $fourth = F162Lock::read($third['state'], ['home' => -12.0, 'away' => 0.0], ['home' => 3.00, 'away' => 7.50]);
        $this->assertStringStartsWith('confirmation ×3 : domicile', $fourth['label']);
    }

    public function test_first_useful_reading_rules(): void
    {
        $this->assertSame(F162Lock::ABSTENTION, F162Lock::read(null, ['home' => 0.0, 'away' => -4.9], ['home' => 3.0, 'away' => 5.0])['status'], 'Aucune baisse d’au moins 5 %.');
        $this->assertSame('away', F162Lock::read(null, ['home' => 0.0, 'away' => -5.0], ['home' => 3.0, 'away' => 5.0])['signal'], '5 % inclus.');
        $this->assertSame('home', F162Lock::read(null, ['home' => -9.0, 'away' => -6.0], ['home' => 3.0, 'away' => 5.0])['signal'], 'Les deux baissent : la plus forte.');
        $this->assertSame(F162Lock::ABSTENTION, F162Lock::read(null, ['home' => -6.0, 'away' => -6.0], ['home' => 3.0, 'away' => 5.0])['status'], 'Baisses identiques.');
        $this->assertSame(F162Lock::ABSTENTION, F162Lock::read(null, ['home' => null, 'away' => null], ['home' => null, 'away' => null])['status'], 'Cotes absentes.');
        $this->assertSame(F162Lock::ABSTENTION, F162Lock::read(null, ['home' => -4.0, 'away' => 0.0], ['home' => 3.0, 'away' => 5.0])['status'], 'Seuil par défaut 5 %.');
        $this->assertSame(F162Lock::FIRST_SUGGESTION, F162Lock::read(null, ['home' => -4.0, 'away' => 0.0], ['home' => 3.0, 'away' => 5.0], 3.5)['status'], 'Seuil en paramètre (3.5 %).');
    }

    public function test_the_lock_never_moves_and_a_confirmation_needs_a_new_low(): void
    {
        $locked = F162Lock::read(null, ['home' => -6.0, 'away' => 0.0], ['home' => 3.0, 'away' => 5.0])['state'];

        $sameOdds = F162Lock::read($locked, ['home' => -6.0, 'away' => 0.0], ['home' => 3.0, 'away' => 5.0]);
        $this->assertSame([F162Lock::STABLE, null], [$sameOdds['status'], $sameOdds['signal']], 'Même cote qu’à la suggestion : pas de nouvelle confirmation.');

        $otherStronger = F162Lock::read($locked, ['home' => 0.0, 'away' => -30.0], ['home' => 3.2, 'away' => 3.5]);
        $this->assertSame([F162Lock::OPPOSITION, 'home'], [$otherStronger['status'], $otherStronger['state']['locked']], 'Jamais de remplacement.');
    }
}
