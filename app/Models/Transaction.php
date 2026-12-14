<?php

namespace App\Models;

use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class Transaction extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'customer_id',
        'transaction_code',
        'type',
        'amount',
        'processed_by',
    ];

    protected $casts = [
        'type' => TransactionType::class,
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function deleter()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function balanceIfChangedTo(TransactionType $newType, int $newAmount): int
    {
        $balance = (int) $this->customer->balance;

        $balance -= $this->signedAmount();
        $balance += $newType->isCredit() ? $newAmount : -$newAmount;

        return $balance;
    }

    public function balanceAfterRemoval(): int
    {
        return (int) $this->customer->balance - $this->signedAmount();
    }

    public function balanceAfterRestore(): int
    {
        return (int) $this->customer->balance + $this->signedAmount();
    }

    private function signedAmount(): int
    {
        return $this->type->isCredit() ? (int) $this->amount : -(int) $this->amount;
    }

    protected static function booted(): void
    {
        static::creating(function (Transaction $transaction) {
            if (empty($transaction->transaction_code)) {
                $prefix = 'TRX' . ($transaction->created_at ?? now())->format('ymd');

                $lastNumber = static::withTrashed()
                    ->where('transaction_code', 'like', $prefix . '%')
                    ->orderByDesc('transaction_code')
                    ->value('transaction_code');

                $sequence = $lastNumber
                    ? ((int) substr($lastNumber, strlen($prefix)) + 1)
                    : 1;

                $transaction->transaction_code = $prefix . str_pad($sequence, 3, '0', STR_PAD_LEFT);
            }
        });

        static::created(function (Transaction $transaction) {
            $customer = $transaction->customer;

            if ($transaction->type->isCredit()) {
                $customer->increment('balance', $transaction->amount);
            } else {
                $customer->decrement('balance', $transaction->amount);
            }
        });

        static::updated(function (Transaction $transaction) {
            if (! $transaction->wasChanged(['customer_id', 'type', 'amount'])) {
                return;
            }

            $oldType = $transaction->getOriginal('type');
            $oldType = $oldType instanceof TransactionType ? $oldType : TransactionType::from($oldType);
            $oldAmount = (int) $transaction->getOriginal('amount');

            DB::transaction(function () use ($transaction, $oldType, $oldAmount) {
                Customer::whereKey($transaction->getOriginal('customer_id'))
                    ->increment('balance', $oldType->isCredit() ? -$oldAmount : $oldAmount);

                $newAmount = (int) $transaction->amount;

                Customer::whereKey($transaction->customer_id)
                    ->increment('balance', $transaction->type->isCredit() ? $newAmount : -$newAmount);
            });
        });

        static::deleting(function (Transaction $transaction) {
            $user = Auth::user();

            if ($transaction->isForceDeleting()) {
                return $user?->role === 'teller' ? false : null;
            }

            if ($user?->role === 'teller' && ! $transaction->created_at->isToday()) {
                return false;
            }

            $transaction->forceFill(['deleted_by' => $user?->id])->saveQuietly();
        });

        static::deleted(function (Transaction $transaction) {
            if ($transaction->isForceDeleting()) {
                return;
            }

            $amount = (int) $transaction->amount;

            Customer::whereKey($transaction->customer_id)
                ->increment('balance', $transaction->type->isCredit() ? -$amount : $amount);
        });

        static::restoring(function (Transaction $transaction) {
            $transaction->deleted_by = null;
        });

        static::restored(function (Transaction $transaction) {
            $amount = (int) $transaction->amount;

            Customer::whereKey($transaction->customer_id)
                ->increment('balance', $transaction->type->isCredit() ? $amount : -$amount);
        });
    }
}
