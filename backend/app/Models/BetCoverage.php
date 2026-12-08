<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Couverture proposée à l’admin : cases (équipe ou score exact) avec cote, mise et gain net si la case gagne. Décision
 * Joué / Ignoré comme les options ; résultat à la fin du match : case gagnante, « aucun_but », « hors_liste ».
 * Rien n’est misé automatiquement, aucun portefeuille (Compte Trader : Phase 2).
 */
class BetCoverage extends Model
{
    public const KINDS = ['prochain_but', 'scores_mi_temps', 'scores_fin'];

    public const KIND_LABELS = [
        'prochain_but' => 'Prochain but',
        'scores_mi_temps' => 'Scores, mi-temps 0-0',
        'scores_fin' => 'Scores, fin de match',
    ];

    public const DECISIONS = ['unset', 'played', 'ignored'];

    protected $fillable = [
        'tracked_match_id',
        'opportunity_log_id',
        'alert_id',
        'match_snapshot_id',
        'kind',
        'mode',
        'budget',
        'rounding',
        'legs',
        'no_goal_odds',
        'sum_probabilities',
        'minute',
        'home_score',
        'away_score',
        'total',
        'decision',
        'outcome',
        'winning_leg',
        'net_result',
        'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'legs' => 'array',
            'budget' => 'integer',
            'rounding' => 'integer',
            'no_goal_odds' => 'float',
            'sum_probabilities' => 'float',
            'minute' => 'integer',
            'home_score' => 'integer',
            'away_score' => 'integer',
            'total' => 'integer',
            'net_result' => 'integer',
            'settled_at' => 'datetime',
        ];
    }

    public function trackedMatch(): BelongsTo
    {
        return $this->belongsTo(TrackedMatch::class);
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(Alert::class);
    }

    public function opportunityLog(): BelongsTo
    {
        return $this->belongsTo(OpportunityLog::class);
    }
}
