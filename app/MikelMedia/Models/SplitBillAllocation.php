<?php

namespace App\MikelMedia\Models;

use App\Models\Client;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SplitBillAllocation extends Model
{
    protected $table = 'mm_split_bill_allocations';

    public const STATUS_PENDING = 'pending';
    public const STATUS_INVOICED = 'invoiced';
    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'split_bill_id',
        'client_id',
        'child_invoice_id',
        'percentage',
        'amount',
        'status',
    ];

    protected $casts = [
        'percentage' => 'float',
        'amount' => 'float',
    ];

    public function splitBill(): BelongsTo
    {
        return $this->belongsTo(SplitBill::class, 'split_bill_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function childInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'child_invoice_id');
    }
}
