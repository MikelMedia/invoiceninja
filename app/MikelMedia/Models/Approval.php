<?php

namespace App\MikelMedia\Models;

use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class Approval extends Model
{
    protected $table = 'mm_approvals';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending_approval';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'company_id',
        'approvable_type',
        'approvable_id',
        'status',
        'source',
        'crm_reference',
        'meeting_notes',
        'ai_rationale',
        'ai_recommendations',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
    ];

    protected $casts = [
        'ai_recommendations' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function resolveEntity(): Quote|Invoice|null
    {
        return match ($this->approvable_type) {
            'quote' => Quote::withoutGlobalScopes()->with('client')->find($this->approvable_id),
            'invoice' => Invoice::withoutGlobalScopes()->with('client')->find($this->approvable_id),
            default => null,
        };
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }
}
