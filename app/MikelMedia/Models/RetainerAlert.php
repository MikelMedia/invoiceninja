<?php

namespace App\MikelMedia\Models;

use App\Models\Client;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RetainerAlert extends Model
{
    protected $table = 'mm_retainer_alerts';

    protected $fillable = [
        'company_id',
        'client_id',
        'min_balance',
        'is_active',
        'last_alerted_at',
    ];

    protected $casts = [
        'min_balance' => 'float',
        'is_active' => 'boolean',
        'last_alerted_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }
}
