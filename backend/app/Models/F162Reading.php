<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Journal F162-Bis (annexe v3, section 9) : une ligne par lecture après un but (event « lecture ») et une par but
 * (event « but », avec l’équipe qui a marqué). Pression = tirs, tirs cadrés et corners des 10 dernières minutes par équipe,
 * calculés à partir des statistiques déjà relevées.
 */
class F162Reading extends Model
{
    public const READING = 'lecture';

    public const GOAL = 'but';

    protected $fillable = [
        'tracked_match_id', 'match_snapshot_id', 'event', 'minute', 'home_score', 'away_score', 'scorer',
        'home_odds', 'away_odds', 'home_change', 'away_change', 'home_gap', 'away_gap',
        'status', 'locked_side', 'confirmations', 'label', 'pressure', 'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'minute' => 'integer',
            'home_score' => 'integer',
            'away_score' => 'integer',
            'home_odds' => 'float',
            'away_odds' => 'float',
            'home_change' => 'float',
            'away_change' => 'float',
            'home_gap' => 'float',
            'away_gap' => 'float',
            'confirmations' => 'integer',
            'pressure' => 'array',
            'captured_at' => 'datetime',
        ];
    }

    public function trackedMatch(): BelongsTo
    {
        return $this->belongsTo(TrackedMatch::class);
    }
}
