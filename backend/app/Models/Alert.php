<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Alert extends Model
{
    protected $fillable = [
        'opportunity_log_id',
        'channel',
        'status',
        'message',
        'sent_at',
        'fallback_used',
        'failure_reason',
        'expires_at',
        'goal_detected_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'fallback_used' => 'boolean',
            'expires_at' => 'datetime',
            'goal_detected_at' => 'datetime',
        ];
    }

    public function opportunityLog(): BelongsTo
    {
        return $this->belongsTo(OpportunityLog::class);
    }

    /**
     * Couverture proposée avec cette alerte (document v2), s’il y en a une.
     */
    public function coverage(): HasOne
    {
        return $this->hasOne(BetCoverage::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(AlertOption::class)->orderBy('position');
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'sent'], true)
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
