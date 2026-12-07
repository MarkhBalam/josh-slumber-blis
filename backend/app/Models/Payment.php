<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    public const SAFE_INITIALIZATION_REJECTION_CODES = [];

    protected $fillable = [
        'order_id',
        'method',
        'payment_phone_number',
        'amount',
        'transaction_reference',
        'status',
        'paid_at',
        'provider',
        'provider_transaction_id',
        'initialization_rejection_code',
        'currency',
        'verified_at',
        'checkout_url',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function isDefinitivelyRejected(): bool
    {
        return $this->provider === 'marzpay'
            && $this->status === 'failed'
            && $this->provider_transaction_id === null
            && $this->paid_at === null
            && $this->initialization_rejection_code !== null
            && in_array(
                $this->initialization_rejection_code,
                self::SAFE_INITIALIZATION_REJECTION_CODES,
                true
            );
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}