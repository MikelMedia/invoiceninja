<?php

namespace App\MikelMedia\Models;

use App\Models\Invoice;
use App\Models\Quote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SplitBill extends Model
{
    protected $table = 'mm_split_bills';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'company_id',
        'source_invoice_id',
        'source_quote_id',
        'title',
        'total_amount',
        'split_mode',
        'status',
    ];

    protected $casts = [
        'total_amount' => 'float',
    ];

    public function allocations(): HasMany
    {
        return $this->hasMany(SplitBillAllocation::class, 'split_bill_id');
    }

    public function sourceInvoice()
    {
        return $this->belongsTo(Invoice::class, 'source_invoice_id');
    }

    public function sourceQuote()
    {
        return $this->belongsTo(Quote::class, 'source_quote_id');
    }
}
