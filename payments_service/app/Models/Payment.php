<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Realtime\AnnouncePayment;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** The live preview shows nothing that changes without the status. */
    protected static function booted(): void
    {
        static::created(fn (self $payment) => AnnouncePayment::send($payment));
        static::updated(function (self $payment): void {
            if ($payment->wasChanged('status')) {
                AnnouncePayment::send($payment);
            }
        });
    }

    protected function casts(): array
    {
        return ['status' => PaymentStatus::class, 'amount_cents' => 'integer'];
    }

    /** @return HasMany<PaymentAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class);
    }
}
