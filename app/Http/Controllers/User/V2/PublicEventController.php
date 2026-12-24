<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController as BaseController;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Events anyone may read, without signing in: the website builds a page for
 * each, so festivals and jatras can be found in Google with their dates.
 *
 * Approved events that have not ended more than RECENT_DAYS ago. Each is
 * written out field by field: the organiser's name stays (it is on the
 * poster), but no phone numbers, emails, admin notes or who approved it.
 */
class PublicEventController extends BaseController
{
    private const MAX_PER_PAGE = 300;

    /** A finished event keeps its page this long, for people looking it up after. */
    private const RECENT_DAYS = 60;

    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:' . self::MAX_PER_PAGE,
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $since = now()->subDays(self::RECENT_DAYS)->toDateString();

        $page = Event::approved()
            ->where(fn ($q) => $q->where('end_date', '>=', $since)
                ->orWhere(fn ($q) => $q->whereNull('end_date')->where('start_date', '>=', $since)))
            ->with(['site:id,name,mr_name', 'eventType:id,name'])
            ->orderBy('start_date')
            ->orderBy('id')
            ->paginate((int) $request->input('per_page', 100));

        return $this->sendResponse([
            'data' => $page->getCollection()->map(fn (Event $e) => $this->present($e))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ], 'Events');
    }

    private function present(Event $e): array
    {
        $time = fn ($t) => $t ? substr((string) $t, 0, 5) : null;

        return [
            'id' => $e->id,
            'slug' => $e->slug,
            'title' => $e->title,
            'description' => $e->description,
            'type' => $e->eventType?->name,
            'start_date' => $e->start_date?->toDateString(),
            'end_date' => $e->end_date?->toDateString(),
            'start_time' => $time($e->start_time),
            'end_time' => $time($e->end_time),
            'venue' => $e->venue_name,
            'address' => $e->address,
            'taluka' => $e->taluka,
            'latitude' => $e->latitude !== null ? (float) $e->latitude : null,
            'longitude' => $e->longitude !== null ? (float) $e->longitude : null,
            'image' => $e->getRawOriginal('banner_image') ?: null,
            'is_free' => (bool) $e->is_free,
            'entry_fee' => $e->entry_fee !== null ? (float) $e->entry_fee : null,
            'registration_link' => $e->registration_link ?: null,
            'organizer' => $e->organizer_name ?: null,
            'site' => $e->site ? ['id' => $e->site->id, 'name' => $e->site->name] : null,
            'updated_at' => $e->updated_at?->toIso8601String(),
        ];
    }
}
