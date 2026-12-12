<?php

namespace App\Services\Community;

use App\Models\BonusTypes;
use App\Models\User;
use App\Models\Wallet;
use RuntimeException;

/**
 * Reward points for shared places, on the existing `wallets` ledger.
 *
 * Two kinds, by role: `added` (the person who shared the place) and
 * `confirmed` (each person who confirmed it). The amounts are the
 * `place_contributed` / `place_confirmed` rows in `bonus_types`, read at the
 * moment of payment, so an admin can change them as data.
 *
 * Each payment's `description` is its idempotency key —
 * `community:added:{site_id}` or `community:confirmed:{site_id}` — and
 * `pay()` checks for it before writing. Callers hold the place's row lock
 * (see CommunityReview::approve), so two approvals of the same place run one
 * after the other and the second finds every key already written.
 */
class CommunityRewards
{
    /** @var array<string,?BonusTypes> per instance, like CreditLedger: a static would outlive a test's refresh */
    private array $types = [];

    public const ROLES = ['added', 'confirmed'];

    public function key(string $role, int $siteId): string
    {
        return "community:{$role}:{$siteId}";
    }

    /** What approval pays someone in this role, now. 0 if the bonus type is missing. */
    public function amount(string $role): int
    {
        return (int) ($this->type($role)?->amount ?? 0);
    }

    /** The bonus type ids of both rewards, for ledger queries. */
    public function bonusIds(): array
    {
        return array_values(array_filter(array_map(fn ($role) => $this->type($role)?->id, self::ROLES)));
    }

    /**
     * Pay one person for one place, once.
     *
     * @return int|null the amount paid now; null when this key was already
     *                  paid or the person no longer exists
     */
    public function pay(int $userId, string $role, int $siteId): ?int
    {
        $type = $this->type($role);

        if (!$type) {
            // Approval and payment share a transaction, so failing here
            // rolls the approval back instead of approving a place whose
            // rewards were never booked.
            throw new RuntimeException("Bonus type for '{$role}' is missing — run the migrations.");
        }

        $key = $this->key($role, $siteId);

        $already = Wallet::where('user_id', $userId)
            ->where('bonus_id', $type->id)
            ->where('description', $key)
            ->exists();

        // A deleted account has nobody to pay.
        if ($already || !User::whereKey($userId)->exists()) {
            return null;
        }

        $amount = (int) $type->amount;

        Wallet::create([
            'user_id'     => $userId,
            'bonus_id'    => $type->id,
            'amount'      => $amount,
            'description' => $key,
        ]);

        return $amount;
    }

    /**
     * Everything one person has been paid for shared places, keyed by the
     * payment's description.
     *
     * @return array<string,int>
     */
    public function paidTo(int $userId): array
    {
        $ids = $this->bonusIds();

        if ($ids === []) {
            return [];
        }

        return Wallet::where('user_id', $userId)
            ->whereIn('bonus_id', $ids)
            ->where('description', 'like', 'community:%')
            ->get(['description', 'amount'])
            ->groupBy('description')
            ->map(fn ($rows) => (int) $rows->sum('amount'))
            ->all();
    }

    private function type(string $role): ?BonusTypes
    {
        if (!array_key_exists($role, $this->types)) {
            $code = config("community.bonus.{$role}");

            $this->types[$role] = $code ? BonusTypes::where('code', $code)->first() : null;
        }

        return $this->types[$role];
    }
}
