<?php

namespace App\Services\Community;

use App\Models\AdminMessage;
use App\Models\Site;
use App\Services\FirebaseService;
use Illuminate\Support\Facades\Log;

/**
 * Tells people what became of a place they shared or confirmed.
 *
 * The same mechanism as VendorNotifier: an `admin_messages` inbox row, which
 * the app already reads, and a best-effort push on top. Kept separate so the
 * vendor wording is never touched by this feature.
 *
 * **Nothing here may break its caller.** A failed notification must never
 * undo an approval or a payment, so every path is wrapped and logged.
 */
class CommunityNotifier
{
    public function __construct(private FirebaseService $firebase)
    {
    }

    public function addedApproved(int $userId, Site $site, int $points): void
    {
        $name = $site->getRawOriginal('name');

        $this->send(
            $userId,
            'community_place_approved',
            'Your place is on Tourkokan',
            "Your place \"{$name}\" is now on Tourkokan — you earned {$points} points.",
            ['site_id' => $site->id, 'points' => $points]
        );
    }

    public function confirmedApproved(int $userId, Site $site, int $points): void
    {
        $name = $site->getRawOriginal('name');

        $this->send(
            $userId,
            'community_place_confirmed',
            'A place you confirmed is on Tourkokan',
            "\"{$name}\", which you confirmed, is now on Tourkokan — you earned {$points} points.",
            ['site_id' => $site->id, 'points' => $points]
        );
    }

    public function rejected(int $userId, Site $site, string $reason): void
    {
        $name = $site->getRawOriginal('name');

        $this->send(
            $userId,
            'community_place_rejected',
            'Your place was not added',
            "\"{$name}\" was not added to Tourkokan. Reason: {$reason}",
            ['site_id' => $site->id]
        );
    }

    /**
     * The place was a duplicate of another.
     *
     * @param  string  $outcome  confirming — the other place is waiting for
     *                           review and they now count as confirming it;
     *                           own — they had shared the other one too;
     *                           listed — the other place is already live;
     *                           duplicate — anything else
     */
    public function merged(int $userId, Site $site, Site $into, string $outcome, int $points): void
    {
        $name   = $site->getRawOriginal('name');
        $target = $into->getRawOriginal('name');

        $body = match ($outcome) {
            'confirming' => "\"{$name}\" had already been shared as \"{$target}\", so we counted you as confirming it. You will get {$points} points when it is approved.",
            'own'        => "\"{$name}\" is the same place as \"{$target}\", which you also shared, so we kept that one.",
            'listed'     => "\"{$name}\" is already on Tourkokan as \"{$target}\", so it was not added again.",
            default      => "\"{$name}\" had already been shared as \"{$target}\", so it was not added again.",
        };

        $this->send(
            $userId,
            'community_place_merged',
            'Your place was already shared',
            $body,
            ['site_id' => $site->id, 'into_site_id' => $into->id]
        );
    }

    /**
     * Inbox row first, push second — the record must survive a push failure.
     */
    private function send(int $userId, string $type, string $subject, string $body, array $data): void
    {
        try {
            AdminMessage::create([
                'user_id'   => $userId,
                'admin_id'  => null,          // system-generated
                'type'      => $type,
                'subject'   => $subject,
                'message'   => $body,
                'meta_data' => $data,
                'is_read'   => false,
            ]);
        } catch (\Throwable $e) {
            Log::warning('CommunityNotifier: inbox write failed', ['user' => $userId, 'type' => $type, 'error' => $e->getMessage()]);
        }

        try {
            $this->firebase->sendToUser(
                $userId,
                ['title' => $subject, 'body' => $body],
                ['type' => $type] + array_map('strval', $data)
            );
        } catch (\Throwable $e) {
            // No device token, Firebase misconfigured, network down — all survivable.
            Log::info('CommunityNotifier: push skipped', ['user' => $userId, 'type' => $type, 'error' => $e->getMessage()]);
        }
    }
}
