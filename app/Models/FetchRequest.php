<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class FetchRequest extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'item_name',
        'details',
        'budget',
        'delivery_location',
        'expires_at',
        'delivery_deadline',
        'status',
        'accepted_by_id',
        'accepted_at',
        'delivered_at',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'budget' => 'decimal:2',
            'expires_at' => 'datetime',
            'delivery_deadline' => 'datetime',
            'accepted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by_id');
    }

    public function claimedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by_id');
    }

    public function claimBy(User $user): bool
    {
        $claimedAt = now();
        $claimed = static::query()
            ->live()
            ->whereKey($this->getKey())
            ->where('user_id', '!=', $user->id)
            ->whereNull('accepted_by_id')
            ->whereNull('claimed_by_id')
            ->update([
                'claimed_by_id' => $user->id,
                'updated_at' => $claimedAt,
            ]);

        if ($claimed === 1) {
            $this->claimed_by_id = $user->id;
            $this->updated_at = $claimedAt;
        }

        return $claimed === 1;
    }

    public function markDeliveredBy(User $user): bool
    {
        $deliveredAt = now();
        $updated = static::query()
            ->whereKey($this->getKey())
            ->where('claimed_by_id', $user->id)
            ->whereNull('delivered_at')
            ->whereNull('received_at')
            ->update([
                'delivered_at' => $deliveredAt,
                'updated_at' => $deliveredAt,
            ]);

        if ($updated === 1) {
            $this->delivered_at = $deliveredAt;
            $this->updated_at = $deliveredAt;
        }

        return $updated === 1;
    }

    public function markReceivedBy(User $user): bool
    {
        $receivedAt = now();
        $updated = static::query()
            ->whereKey($this->getKey())
            ->where('user_id', $user->id)
            ->whereNotNull('claimed_by_id')
            ->whereNotNull('delivered_at')
            ->whereNull('received_at')
            ->update([
                'received_at' => $receivedAt,
                'updated_at' => $receivedAt,
            ]);

        if ($updated === 1) {
            $this->received_at = $receivedAt;
            $this->updated_at = $receivedAt;
        }

        return $updated === 1;
    }

    #[Scope]
    protected function live(Builder $query): void
    {
        $now = now();

        $query->whereNull('received_at')
            ->where(function (Builder $query) use ($now): void {
                $query->where(function (Builder $query) use ($now): void {
                    $query->where('status', self::STATUS_OPEN)
                        ->where(function (Builder $query) use ($now): void {
                            $query->where('expires_at', '>', $now)
                                ->orWhere(function (Builder $query) use ($now): void {
                                    $query->whereNull('expires_at')
                                        ->where('created_at', '>', $now->copy()->subDay());
                                });
                        });
                })->orWhereNotNull('claimed_by_id');
            });
    }

    public function effectiveExpiresAt(): Carbon
    {
        return $this->expires_at ?? $this->created_at->copy()->addDay();
    }

    public function effectiveDeliveryDeadline(): Carbon
    {
        return $this->delivery_deadline ?? $this->effectiveExpiresAt();
    }
}
