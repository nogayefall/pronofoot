<?php

namespace Tests\Unit;

use App\Providers\Real\ApiFootballMapper;
use PHPUnit\Framework\TestCase;

/**
 * Marché « prochain but » d’API-Football : « Which team will score the Nth goal? » (relevé en direct le 7 décembre 2026,
 * Venezia – Sassuolo à 1-1 : 3e but, 1 = 1.533, No goal = 4, 2 = 5).
 */
class NextGoalOddsMapperTest extends TestCase
{
    public function test_the_market_of_the_next_goal_rank_is_read_for_each_team(): void
    {
        $mapper = new ApiFootballMapper;
        $body = $this->payload([
            ['id' => 162, 'name' => 'Which team will score the 3rd goal in extra time?', 'values' => [['value' => '1', 'odd' => '9', 'suspended' => false]]],
            ['id' => 85, 'name' => 'Which team will score the 2nd goal?', 'values' => [['value' => '1', 'odd' => '1.9', 'suspended' => false]]],
            ['id' => 92, 'name' => 'Which team will score the 3rd goal?', 'values' => [
                ['value' => '1', 'odd' => '1.533', 'suspended' => false],
                ['value' => 'No goal', 'odd' => '4', 'suspended' => false],
                ['value' => '2', 'odd' => '5', 'suspended' => false],
            ]],
        ]);

        $this->assertSame(['home' => 1.533, 'away' => 5.0, 'none' => 4.0], $mapper->mapNextGoalOdds($body, 3));
        $this->assertSame(['home' => 1.9, 'away' => null, 'none' => null], $mapper->mapNextGoalOdds($body, 2));
        $this->assertNull($mapper->mapNextGoalOdds($body, 4), 'Rang absent : pas de cote.');
        $this->assertNull($mapper->mapNextGoalOdds('pas du json', 1));
    }

    public function test_suspended_values_are_ignored(): void
    {
        $body = $this->payload([['id' => 73, 'name' => 'Which team will score the 1st goal?', 'values' => [
            ['value' => '1', 'odd' => '1.363', 'suspended' => true],
            ['value' => '2', 'odd' => '4', 'suspended' => true],
        ]]]);

        $this->assertNull((new ApiFootballMapper)->mapNextGoalOdds($body, 1));
    }

    /**
     * @param  list<array<string, mixed>>  $markets
     */
    private function payload(array $markets): string
    {
        return json_encode(['response' => [['fixture' => ['id' => 901], 'odds' => $markets]]], JSON_THROW_ON_ERROR);
    }
}
