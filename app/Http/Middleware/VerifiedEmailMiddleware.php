<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

/**
 * Generation requires an identity, not merely a token.
 *
 * This is easy to get wrong, because the app issues guests a working JWT:
 * `/register` with `is_guest` creates an email-less account that
 * `users:soft-delete-guests` removes after 48 hours. `auth:api` alone would
 * happily let one of those generate.
 *
 * Two reasons a guest must convert first, and the second is the one that
 * matters: free credits are granted against an identity, so without an email
 * there is nothing to grant them to and nothing to stop the same person
 * starting over; and a guest costs nothing to create, so an ungated endpoint
 * is an uncapped spend endpoint.
 *
 * Browsing, the cart and the sample trip stay open to guests. Only generation
 * is gated — and `googleAuth` sets `email_verified_at` itself, so that path
 * satisfies this in one tap with no code to type.
 */
class VerifiedEmailMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (self::refuses($user)) {
            // HTTP 200 with the envelope, like every other logical refusal in
            // this API. The app maps `verification_required` to the
            // save-your-trip screen, which keeps the cart the guest built.
            return response()->json([
                'success' => false,
                'message' => 'Confirm your email to plan a trip. Your places are saved.',
                'data'    => ['reason' => 'verification_required'],
            ], 200);
        }

        return $next($request);
    }

    /**
     * Whether this account would be turned away from generation.
     *
     * The one statement of the rule. `handle()` refuses on it, and the cart
     * and the plan form send it as `needs_account`, so the app can say "sign
     * in to get your plan" before the traveller has walked through every step
     * rather than after they press the button. Two copies of the condition
     * would drift, and the screen would promise a plan the gate then refuses.
     */
    public static function refuses(User $user): bool
    {
        return $user->email_verified_at === null;
    }
}
