<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AllocationSwapRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_WITHDRAWN = 'withdrawn';
    public const STATUS_INVALIDATED = 'invalidated';
    public const STATUS_OWNER_REMOVED = 'owner_removed';

    protected $fillable = [
        'season_id', 'proposer_id', 'recipient_id', 'proposer_allocation_id', 'recipient_allocation_id',
        'proposer_snapshot', 'recipient_snapshot', 'status',
    ];

    protected function casts(): array
    {
        return ['proposer_snapshot' => 'array', 'recipient_snapshot' => 'array'];
    }

    public function proposerAllocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class, 'proposer_allocation_id');
    }

    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposer_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function recipientAllocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class, 'recipient_allocation_id');
    }
}
