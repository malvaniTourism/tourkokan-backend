<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController;
use App\Http\Middleware\VerifiedEmailMiddleware;
use App\Http\Requests\Trip\AddToCartRequest;
use App\Http\Requests\Trip\ClaimTripRequest;
use App\Http\Requests\Trip\RemoveCustomStopRequest;
use App\Http\Requests\Trip\RemoveFromCartRequest;
use App\Http\Requests\Trip\ReorderCartRequest;
use App\Http\Requests\Trip\ShowCartRequest;
use App\Http\Requests\Trip\UpdateCartRequest;
use App\Models\AiConfig;
use App\Models\Favourite;
use App\Models\SavedTrip;
use App\Models\User;
use App\Services\Credits\CreditLedger;
use App\Services\Trip\MapLinkResolver;
use App\Services\Trip\CandidateFetcher;
use App\Services\Trip\TripCart;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;
use RuntimeException;

/**
 * The cart — places a traveller has ticked while browsing.
 *
 * Useful on its own with no AI involved, which is why it ships before
 * generation exists: a saved list of places grouped into a trip is a feature
 * in itself, and it is what the planner later reads.
 */
class TripCartController extends BaseController
{
    public function __construct(
        private TripCart $cart,
        private CandidateFetcher $candidates,
        private CreditLedger $credits,
    ) {
    }

    /** The open cart, or the one named by trip_id. */
    public function cart(ShowCartRequest $request)
    {
        $trip = $this->cart->resolve(auth()->user(), $request->integer('trip_id') ?: null);

        if (!$trip) {
            return $this->sendError('Trip not found.', '', 404);
        }

        return $this->sendResponse($this->present($trip), 'Cart fetched.');
    }

    /** Tick a place while browsing. */
    public function addToCart(AddToCartRequest $request)
    {
        try {
            $trip = $this->cart->add(
                auth()->user(),
                $request->integer('site_id'),
                $request->integer('trip_id') ?: null,
            );
        } catch (RuntimeException $e) {
            return $this->refusal($e);
        }

        return $this->sendResponse($this->present($trip), 'Added to your trip.');
    }

    public function removeFromCart(RemoveFromCartRequest $request)
    {
        try {
            $this->cart->remove(
                auth()->user(),
                $request->integer('trip_id'),
                $request->integer('site_id'),
            );
        } catch (RuntimeException $e) {
            return $this->refusal($e);
        }

        $trip = $this->cart->resolve(auth()->user(), $request->integer('trip_id'), create: false);

        return $this->sendResponse($this->present($trip), 'Removed from your trip.');
    }

    /** Apply the order the traveller dragged the places into. */
    public function reorderCart(ReorderCartRequest $request)
    {
        try {
            $trip = $this->cart->reorder(
                auth()->user(),
                $request->integer('trip_id'),
                $request->input('site_ids', []),
            );
        } catch (RuntimeException $e) {
            return $this->refusal($e);
        }

        return $this->sendResponse($this->present($trip), 'Order saved.');
    }

    /** Days, base town and title — the rest of the cart screen. */
    /**
     * Resolve a Google Maps link the traveller pasted.
     *
     * Read-only and spends nothing, so it sits with the rest of the cart
     * operations rather than behind the generation gates. It answers one
     * question — can we plan around this point — and when the answer is no it
     * returns the nearest places we do cover, so the refusal offers a choice.
     */
    public function resolveMapLink(Request $request, MapLinkResolver $resolver)
    {
        $request->validate([
            'url' => 'required|string|max:2048|url',
        ]);

        $result = $resolver->resolve($request->input('url'));

        if (!$result['ok']) {
            return $this->sendError(
                match ($result['reason']) {
                    'no_coordinates' => 'That link does not point at a place we can read. Use Share, then Copy link.',
                    'no_coverage'    => 'We could not check that link against our map just now.',
                    default          => 'We could not open that link. Check it and try again.',
                },
                ['reason' => $result['reason']],
                200
            );
        }

        return $this->sendResponse($result, 'Link resolved.');
    }

    /**
     * Keep a place the traveller found themselves.
     *
     * Stored on the trip's `custom_stops`, NOT as a site: it has no owner, no
     * verification and no contact details, and writing it into `sites` would
     * put an unverified point into everyone else's search results.
     */
    public function addCustomStop(Request $request)
    {
        $data = $request->validate([
            'trip_id'   => 'nullable|integer',
            'name'      => 'required|string|max:120',
            'latitude'  => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'kind'      => 'nullable|string|max:32',
        ]);

        $trip = $this->cart->resolve($request->user(), $data['trip_id'] ?? null);
        if (!$trip) {
            return $this->sendError('No trip to add that to.', [], 200);
        }

        $stops = $trip->custom_stops ?? [];
        $max   = (int) AiConfig::get('max_custom_stops', 10);

        // Every pin is a MANDATORY pick — the assembler fails a plan that
        // leaves one out — so an unbounded list is a trip that can never be
        // planned. The ceiling is here rather than in the request rules
        // because it depends on the trip, and an admin can move it.
        if (count($stops) >= $max) {
            return $this->sendError(
                "You can add up to {$max} of your own places to one trip.",
                ['reason' => 'too_many_custom_stops', 'max' => $max],
                200
            );
        }

        $stops[] = [
            // A uuid, not the position and not the negative id the app sees:
            // both renumber whenever the list changes, so a screen one step
            // stale would delete the wrong place. Written once, stable for ever.
            'key'       => (string) Str::uuid(),
            'name'      => $data['name'],
            'latitude'  => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'kind'      => $data['kind'] ?? null,
            'added_at'  => now()->toIso8601String(),
        ];

        $trip->custom_stops = $stops;
        $trip->save();

        // The whole cart, like every other cart endpoint: the counter and the
        // new row then move at the moment of saving instead of waiting for
        // some other screen to refresh on focus.
        return $this->sendResponse($this->present($trip->fresh()), 'Added to your trip.');
    }

    /**
     * Take a pasted pin back off the trip.
     *
     * Keyed on the uuid written at add time, never on the negative id the app
     * draws the row with: that id is a position in a filtered list and
     * renumbers on every change, so removing by it can take out a different
     * place than the one tapped. Idempotent, so a stale client sees the cart
     * rather than an error.
     */
    public function removeCustomStop(RemoveCustomStopRequest $request)
    {
        $trip = $this->cart->resolve(auth()->user(), $request->integer('trip_id'), create: false);

        if (!$trip) {
            return $this->sendError('Trip not found.', '', 404);
        }

        $trip = $this->cart->removeCustomStop($trip, (string) $request->input('key'));

        return $this->sendResponse($this->present($trip), 'Removed from your trip.');
    }

    /**
     * Move a trip built while browsing onto the account that just signed in.
     *
     * The guest gate promises "nothing you picked is lost", and until this
     * existed nothing kept that promise: a guest is an ordinary user row with
     * `isVerified` false, signing in with Google creates a *different* row,
     * and the trip stayed behind on the first one. The traveller was told
     * their picks were safe and then watched them disappear.
     *
     * PROOF, NOT AN ID. The body carries the token the traveller was browsing
     * under, not the trip id. Trip ids are sequential integers, so an id
     * alone would let anyone claim anyone else's cart by counting. Holding
     * the guest's token is the only evidence that the guest was you.
     *
     * The source must still be unverified. A stolen token for a real account
     * therefore buys nothing here, which keeps the blast radius of this
     * endpoint to carts that were anonymous anyway.
     */
    public function claim(ClaimTripRequest $request)
    {
        $user = auth()->user();

        try {
            // Cast, not `$request->string()`: that hands back a Stringable,
            // which setToken() accepted without complaint and then read as
            // the wrong subject — a silent miss rather than an exception.
            $guestId = (int) JWTAuth::setToken((string) $request->input('guest_token'))
                ->getPayload()
                ->get('sub');
        } catch (\Throwable $e) {
            // An expired or malformed token is not an error worth showing:
            // they are signed in, and there was simply nothing to carry over.
            Log::info('[trip] claim: unreadable guest token', ['message' => $e->getMessage()]);

            return $this->sendResponse(['claimed' => 0], 'Nothing to carry over.');
        }

        $guest = User::find($guestId);

        if (!$guest || $guest->id === $user->id || !$guest->isGuest()) {
            return $this->sendResponse(['claimed' => 0], 'Nothing to carry over.');
        }

        // Drafts only. A generated trip has been paid for out of the guest's
        // own credits and has its own life in their saved list; moving it
        // would be taking something rather than rescuing it.
        $trips = SavedTrip::where('user_id', $guest->id)->drafts()->get();

        if ($trips->isEmpty()) {
            return $this->sendResponse(['claimed' => 0], 'Nothing to carry over.');
        }

        DB::transaction(function () use ($trips, $user) {
            foreach ($trips as $trip) {
                // The favourites rows carry their own user_id, so moving the
                // trip without them would leave the picks owned by a user who
                // can no longer reach them.
                Favourite::withoutGlobalScopes()
                    ->where('trip_id', $trip->id)
                    ->update(['user_id' => $user->id]);

                $trip->forceFill(['user_id' => $user->id])->save();
            }
        });

        $open = $this->cart->resolve($user, null, create: false);

        return $this->sendResponse(
            [
                'claimed' => $trips->count(),
                'cart'    => $open ? $this->present($open) : null,
            ],
            'Your trip came with you.'
        );
    }

    public function updateCart(UpdateCartRequest $request)
    {
        $trip = $this->cart->resolve(auth()->user(), $request->integer('trip_id'), create: false);

        if (!$trip) {
            return $this->sendError('Trip not found.', '', 404);
        }

        $trip->fill($request->only(['days', 'base_site_id', 'title']));

        // Merged, not replaced. The stepper saves step 1 and step 2 in
        // separate calls, so a replace would have the second wipe the first.
        //
        // Merged on the KEYS THE CLIENT SENT, not on which values happen to
        // be non-null. The two look equivalent and are not: Laravel's
        // `ConvertEmptyStringsToNull` runs before any of this, so a field
        // the traveller cleared arrives as null, a null-stripping merge
        // skips it, and the value they just deleted is written straight
        // back. No string filter could be cleared at all — a trip type
        // stayed set once chosen, and a deleted note would still have been
        // read out to the model.
        //
        // A key the client leaves out is still left alone, which is the
        // whole point of merging here, so the two-call stepper is unchanged.
        if ($request->has('filters')) {
            $trip->filters = array_replace(
                (array) $trip->filters,
                (array) $request->input('filters')
            );
        }

        $trip->save();

        return $this->sendResponse($this->present($trip->fresh()), 'Trip updated.');
    }

    /**
     * One shape for every cart response, so the app never has to guess which
     * endpoint returned what.
     */
    private function present(SavedTrip $trip): array
    {
        $sites   = $this->cart->contents($trip);
        $minimum = (int) AiConfig::get('min_cart_places', 3);

        // Pasted pins, after the DB rows — the same order `planFromCart`
        // concatenates them in, so what the review screen lists is exactly
        // what the model is asked to plan. Until this was here, "Added to your
        // trip" was followed by a cart that had never heard of the place.
        $custom = $this->cart->customSites($trip);
        $all    = $sites->concat($custom);

        // A place the traveller ticked that can no longer be planned around:
        // unapproved since, soft-deleted, retagged as a bus stop, or stripped
        // of its coordinates. `contents()` filters those out, so without this
        // the row simply disappears and nobody is told why.
        $unavailable = max(0, $this->cart->count($trip) - $sites->count());

        return [
            'trip_id'       => (int) $trip->id,
            'title'         => $trip->title,
            'status'        => $trip->status,
            'days'          => (int) $trip->days,
            // The step-1 answers, so a traveller who walks back to the first
            // step finds their towns and interests still ticked rather than an
            // empty form. Without this the stepper cannot be resumed.
            'filters'       => (array) $trip->filters,
            'base_site_id'  => $trip->base_site_id ? (int) $trip->base_site_id : null,
            'count'         => $all->count(),
            'minimum'       => $minimum,
            // Carried here because the review screen shows it right before
            // the traveller spends one. It used to read whatever the LAST
            // other request happened to leave in the store — the step-1
            // options call, usually — so the number beside "Make my plan"
            // belonged to a different moment.
            'credits'       => $this->credits->available(auth()->user()),
            // True for an account planFromCart will refuse (a guest), from the
            // gate's own rule — so this screen can say "sign in to get your
            // plan" instead of "this plan is free" followed by a refusal.
            'needs_account' => VerifiedEmailMiddleware::refuses(auth()->user()),
            // Zero almost always. When it is not, the app says so rather than
            // letting a place vanish from the list in silence.
            'unavailable'   => $unavailable,
            // What the Plan button binds to, so the rule lives in one place.
            // It must agree with `TripPlanner::planFromCart`'s own gate, which
            // counts pins as well: a button that offers a trip the planner
            // then refuses is worse than a disabled one.
            'can_plan'      => $all->count() >= $minimum,
            'places'        => $this->places($all),
        ];
    }

    /**
     * Shared with the browse endpoint, so a cart row and a pick-list row are
     * the same object to the app.
     */
    private function places(Collection $sites): array
    {
        return $this->candidates->present($sites);
    }

    private function refusal(RuntimeException $e)
    {
        return match ($e->getMessage()) {
            'not_a_destination' => $this->sendError(
                'That place cannot be added to a trip.',
                ['reason' => 'not_a_destination'],
                200
            ),
            'trip_not_found' => $this->sendError('Trip not found.', '', 404),
            default          => throw $e,
        };
    }
}
