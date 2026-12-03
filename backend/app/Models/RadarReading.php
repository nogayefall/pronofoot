<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Journal du radar F122 (profil V11.9 v6, section 7) : une ligne par équipe et par lecture (cote « prochain but »,
 * référence, baisse, pas, niveau, baisse continue ×n, écart, rôle après un verrou F162-Bis) avec la pression F124 des
 * 10 dernières minutes. Les buts (équipe et minute) sont ceux du journal F162-Bis (F162Reading, event « but »).
 */
class RadarReading extends Model
{
    protected $fillable = [
        'tracked_match_id', 'match_snapshot_id', 'side', 'minute', 'home_score', 'away_score', 'odds', 'reference',
        'drop_percent', 'step_percent', 'level', 'streak', 'gap', 'role', 'pressure', 'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'minute' => 'integer',
            'home_score' => 'integer',
            'away_score' => 'integer',
            'odds' => 'float',
            'reference' => 'float',
            'drop_percent' => 'float',
            'step_percent' => 'float',
            'streak' => 'integer',
            'gap' => 'float',
            'pressure' => 'array',
            'captured_at' => 'datetime',
        ];
    }

    public function trackedMatch(): BelongsTo
    {
        return $this->belongsTo(TrackedMatch::class);
    }
}
