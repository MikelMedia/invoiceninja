<?php

namespace App\MikelMedia\Models;

use App\Models\Invoice;
use App\Models\Quote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentPlan extends Model
{
    protected $table = 'mm_payment_plans';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'company_id',
        'invoice_id',
        'quote_id',
        'name',
        'template',
        'total_amount',
        'installments_count',
        'status',
    ];

    protected $casts = [
        'total_amount' => 'float',
    ];

    public function installments(): HasMany
    {
        return $this->hasMany(PaymentPlanInstallment::class, 'payment_plan_id')->orderBy('sequence');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function quote()
    {
        return $this->belongsTo(Quote::class, 'quote_id');
    }

    public function paidAmount(): float
    {
        return (float) $this->installments->where('status', PaymentPlanInstallment::STATUS_PAID)->sum('amount');
    }

    public function nextInstallment(): ?PaymentPlanInstallment
    {
        return $this->installments->first(fn ($i) => $i->status !== PaymentPlanInstallment::STATUS_PAID);
    }
}
