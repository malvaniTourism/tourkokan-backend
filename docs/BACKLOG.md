# Tourkokan backlog

One ticket per item from the "Tourkokan Bug + Features" note (tablet Notes, 16 Dec 2026), plus work left open from earlier sessions. Update a ticket's status here when it moves.

Last updated: 1 Jan 2027.

**Statuses:** `Released` = on `master` (prod) · `Later` = agreed, after the current work · `Not now` = parked · `Built` = coded, tested and merged into `test`, not yet on `master` · `On a branch` = coded and tested, not merged into `test` · `Kept aside` = decided not to do now · `Needs decision` = waiting on a choice · `To do` = agreed, not started.

**Where the built work lives** (1 Jan 2027)

Everything merged into `test` up to the 19 Dec release is on `master`. What is not:

| Repo | Branch | State |
|---|---|---|
| `tourkokan-backend` | `test` | TK-20, TK-34, TK-37, TK-38, TK-41, TK-45, TK-47; TK-41 deployed to api-test with its migrations; TK-45 and TK-47 need a deploy (and `php artisan sites:import-emergency`); not on `master` |
| `tourkokan-backend` | `release/public-endpoints` | TK-37 and TK-38 endpoints only, cut from `master`, pushed; merge into `master` to ship them alone |
| `tourkokan` (website) | `test` | TK-37, TK-38, TK-39, TK-41 and the SEO fixes, deployed to test.tourkokan.com, not on `master` |
| `tourkokan-v2` (app) | `test` | TK-34, TK-39, TK-41, TK-43 to TK-48; in test builds only, not on `master` or in a store build |
| `admin-panel` | `test` | TK-20, TK-41, not on `master` |

---

## Order of work (updated 1 Jan 2027)

**Released 19 Dec** (on `master`): TK-01 to TK-08, TK-10 to TK-15, TK-21 a–c, TK-22, TK-23, TK-31, TK-32, TK-33. TK-18 is done with it.

**Now**
1. **TK-37 + TK-38 · Website bus and event pages**: on test.tourkokan.com. Ship: merge `release/public-endpoints` into backend `master`, deploy, then build the website for prod.
2. **TK-43 · Kokan Budy**: on app `test`. Check it on a phone or tablet; a Malvani speaker checks the Malvani lines; decide on a real male Marathi voice.
3. **TK-20, TK-34, TK-39, TK-41, TK-44 to TK-48**: on `test`; next full release and app build (TK-39 needs the build to work). Deploy api-test for TK-45 and TK-47 and run `php artisan sites:import-emergency` there.
4. **TK-49 · Weekly or monthly email to users**: plan it next (note item 20).

**Waiting on your look**
- **TK-40 · Tour packages rail on the home screen**: design shown 24 Dec; build once approved.

**Later, in this order**
5. **TK-09 · Home search as an AI chat filter**.
6. **TK-36 · Android 16 Live Update for the bus ride** (after TK-34 ships).
7. **TK-42 · Marathi website pages with their own URLs**: needs a plan first.

**Server steps for you:** TK-19 place and stop position review; TK-25 housekeeping. **Not now:** TK-30 place content, TK-35 live bus position. **Removed:** TK-16, TK-17.

---

## From the note

### TK-01 · Share a place with a link — `Released` (19 Dec)
- **Note item 1.** A place's Share button sends `https://tourkokan.com/destinations/{id}`; tapping the link opens that place in the app.
- **Where:** app (`placeLinks.js`, `deepLinks.js`, `SiteDetailPage.js`, Android manifest).
- **Left out, see TK-21:** city pages and cards, events, the About screen, iPhone.

### TK-02 · Loading skeletons across the app — `Released` (19 Dec)
- **Note item 2.** About 20 screens have skeletons in several styles; 62 screen files still use spinners.
- **Plan:** one shared shimmer component with presets (list row, card, place page, trip day). Show the look on two screens first, then roll out: Home, lists, place page, trip screens.
- **Size:** large (several days).

- **Rolled out 19 Dec:** every in-use skeleton now draws with the shared look (`Common/Skeleton.js`: grey-teal shapes, one sweep per screen). Old ones moved onto it: CityCard, PackageCard, SearchPanel, Map, SkeletonBox, HomeScreen skeletons, and the inline ones in Profile, Inbox, My submissions, Search, MSRTC search, Gallery, Events, bus search, route page, Categories, Questions, place search and town page.
- **New skeletons in place of a first-load spinner:** My trips, Build my own trip, My events, Emergency, Trip place pick, Trip "where" step, Town list.
- **Left with a spinner on purpose:** buttons, load-more footers, pull-to-refresh, the trip build button, sign-in screens, Submit a place, and the dark header placeholder.
- **Gallery fix:** its cache check ended the loading state while the first request was still out, so "No photos yet" flashed before the photos.

### TK-03 · Maps held to Sindhudurg — `Released` (19 Dec)
- **Note item 3.** Pick places, place search, full trip and day maps stop zooming out once the district fills the map, and stop dragging at its edge.
- **Notes:** place search is only held when every result is inside the district; the day map is released while navigating; on iPhone with Apple Maps only the zoom limit applies.

### TK-04 · Trip detail card under the map — `Released` (19 Dec)
- **Note item 4.** On the full-trip and day maps the card sits below the map instead of floating over it.
- **Open:** the card for a tapped pin on Pick places still floats over that map.

### TK-05 · Satellite button without the shadow — `Released` (19 Dec)
- **Note item 5.** Shadow removed, thin outline instead.

### TK-06 · Sign-in lasts a week — `Released` (19 Dec; check the prod `.env` step below was done)
- **Note item 6, "Automatic logout".** Likely cause: the sign-in token's default life was 60 minutes, and the app signs out on the first refused request because it never renews the token.
- **Done:** the backend default is now 7 days (`JWT_TTL=10080`), renewable for 30 days (`JWT_REFRESH_TTL=43200`); both are in `env.example`.
- **Server step:** on api-test and prod, check `.env`. If `JWT_TTL` is set there it overrides the default, so set it to `10080`, then `config:cache` and restart Octane.
- **Side effect:** the admin panel uses the same setting, so admin sign-ins also last a week.
- **Silent renewal (19 Dec, `feat/token-renewal` in backend and app):**
  - Backend: `auth/refresh` now accepts a token that has run out (it sat behind the same check as every request, so it never could). Still refused after 30 days, when blacklisted, or with no token. Old token keeps working 30 s after renewal (`JWT_BLACKLIST_GRACE_PERIOD`, default now 30). Tests: `TokenRefreshTest`.
  - App: renews when the app opens or comes back to the front and the token is 3+ days old; a request refused with 401 renews once (shared by requests refused together) and is sent again. Only a refused renewal signs out; no network keeps the session. Tests: `__tests__/tokenRenewal.test.js`.
  - Result: anyone who opens the app at least once a month stays signed in.
- **Not confirmed:** nobody has watched a sign-out happen; the token life on the servers has not been read.

### TK-07 · Login redesign — `Released` (19 Dec)
**Guest first was tried and reverted (19 Dec):** with the app opening straight onto Home as a guest, people could not tell whether they were signed in. Now, on `feat/depot-contact`, not committed:
- **Start-up as before:** after the intro, the sign-in screen. "Continue as guest" makes the guest account, then Home asks "online or offline?" once.
- **New sign-in screen:** the beach photo fills the screen; under "Explore Sindhudurg your way" a table shows what a guest gets against an account (browse places ✓/✓, bus timings 2 pages/✓, save places, AI trip plans and referral rewards ✕/✓), then Continue with Google (white) and Continue as guest (outlined), and the sample trip link. On a tablet the choices keep a phone's width, centred.
- **Guests get 2 pages of bus routes**, then the "Sign in to see more bus routes" popup: the server's page wall on `routes` and `listroutes` is back, and both bus lists (and the phone's offline list) stop at 2 pages for a guest.
- **Kept from guest first:** guests can page through bus stop search, towns and the gallery, share places and events, and search buses any number of times; Profile shows the "You're browsing as a guest" card with Login / Register.
- **Not done:** a lighter sign-in sheet in place of sending people to the full sign-in screen.

- **Note item 7.** Open the app as a guest by default, as the website does; ask for Google sign-in only at major features; MSRTC timetable open to everyone.
- **Size:** large. It changes the app's entry flow and which screens ask for sign-in.

### TK-08 · Trip planner follows real routes and starts where the traveller starts — `Released` (19 Dec)
**Built (2026-12-19), on `feat/depot-contact` with TK-32 and TK-33, not merged yet (backend only, no app change):**
- **Where they arrive:** `TownOrder::positionOf` places a station or depot by its own pin, else the city in its name ("Kankavli Railway Station" → Kankavli), else the placed stop next to it on its buses. Locally: Kankavli station, both Kudal stands and "Railway Station" (beside Katta, from its buses) get a position; **Domestic Airport and Rajapur Bus Stand don't**, so those trips keep the old behaviour. Entering their real latitude/longitude in the admin panel fixes them, and a real pin always wins.
- **Town order:** the chosen towns go in the shortest order from there (every order tried; nearest-first zigzagged Kankavli → Vengurla → back to Devgad). The prompt gets the towns with `order` and a rule to follow it.
- **Held in code:** the assembler puts the days back into town order (nights move with their day) and starts a day that spans two towns in the earlier one, keeping the clock running forwards. Only when there's an arrival with a position and more than one town.
- **On the way:** up to 8 places within 12 km of the straight line between consecutive towns are added to the suggestions (`on_the_way_km` in ai_config, default 12).
- **Tests:** 10 in `TripTownOrderTest`; all 273 trip tests pass.
- **Still to do (step 4):** try real plans on api-test after deploy, e.g. arrive at Kankavli station with Devgad + Malvan, and check day 1. The model's obedience can't be unit-tested.
- **Not done:** following actual bus routes between towns (the order uses straight-line distance).

- **Note item 8.** Plan along bus routes between places; allow a nearby town (10–15 km) when it is on the way; a trip arriving at Kankavli began at Devgad.
- **Why it is not small:** the order of days and towns is chosen by the AI model. The only instruction about the start is a soft one ("nearest the arrival first"), and arrival points (stations, depots) carry no coordinates, so the model has nothing to measure "nearest" with.
- **Plan:**
  1. Give each arrival point a position (from its town).
  2. Work out the town order in code (nearest first from the arrival point) and send it to the model as a rule.
  3. Let a place within 10–15 km of the route between two chosen towns into the candidates.
  4. Try it with real plans on api-test; the model's obedience cannot be unit-tested.
- **Size:** medium to large. Step 2 alone is small but cannot be checked without paid model runs.

### TK-09 · Home search as an AI chat filter — `Later`
- **Note item 9.** The note itself says it would do the same as the trip planner. Needs a decision on what it adds before any work.

### TK-10 · Bus routes list starts at the current time — `Released` (19 Dec)
- **Note item 10.** The routes list (`v2/routes`) takes the phone's date and time, as Home does. Buses still to leave today come first; those already gone follow, tagged "Tomorrow"; nothing is left out.
- **Where:** backend `RouteController@routes` (optional `datetime`, a `tomorrow` flag per route); app bus routes list and routes search send the time and show the tag.
- **Compatibility:** without `datetime` the list is ordered as before, so the website and older app versions are unaffected.
- **Deploy order:** backend first. The new app against an old backend simply gets the old order.

### TK-11 · MSRTC timetable on the device — `Released` (19 Dec)
**Built (2026-12-19), backend and app, on `feat/depot-contact`, not merged yet:**
- **Backend:** `timetableVersion` (cheap) and `timetable` (the whole timetable as compact rows: 2,890 stops, 1,389 routes, 32,400 stop times; about 1.4 MB, 390 KB compressed, built once per version and cached). The version changes when a route, a stop time or a stop's name changes. Open to guests. 7 tests.
- **App:** keeps it in SQLite (`react-native-sqlite-storage`, already in the app; no new native install). Checked on start, after the intro and on return to the app, at most every 6 hours; downloaded only when the version changed, written in one transaction.
- **Offline (no connection, or offline mode), or the server can't be reached:** the bus search (from–to, with the traveller's own ride, today's buses first), the full timetable, a route's stops and the stop picker all answer from the phone, with "You're offline. Showing the bus timetable saved on your phone." Home's Next buses, Full timetable, the Bus tile and the search panel no longer stop at "Internet required" once the timetable is on the phone.
- **Checked on the emulator:** downloaded in full; with the network off, the search Kankavli → Malvan gave the same 16 routes, times and stop counts as the server (and Sawantwadi → Kankavli the same 18); full timetable and a route's 39 stops shown offline. Search on the phone takes under 5 ms.
- **Route cards (2026-12-19):** every bus list (full timetable, search, a route's own page; online and offline) now has the bus type as a full-width band across the top, in the bus type's MSRTC colour (red for Ordinary Express), with dark text on the pale AC colours. The phone's copy carries each route's colour (export format 2; an older copy on the phone downloads again).
- **Not done:** the depot number isn't in the phone's copy (Call the depot needs a connection); Home's Next buses still come from the last landing page, not the phone's timetable.

### TK-12 · Route page opens at the boarding stop — `Released` (19 Dec)
- **Note item 12.** Opened for a ride between two stops (or from Home's next buses), the stops page scrolls to the stop the traveller boards at.

### TK-13 · Language dropdown matches the theme — `Released` (19 Dec)
- **Note item 13.** The onboarding language dropdown was a square box in the old blue. It is now a rounded teal field with a teal-tinted list, and the intro's buttons, dots and checkbox use the same teal. Checked on the emulator.
- Settings already switches language with two buttons, not a dropdown, so it was left as it is.

### TK-14 · Home bus timetable icon — `Released` (19 Dec)
- **Note item 14.** The "Next buses" board on Home carries the old bus picture again in place of the plain bus glyph.

### TK-15 · Road routes only on tap — `Released` (19 Dec)
- **Decided 19 Dec:** road route on tap everywhere (not removing it).
- **AI trip, a day's map:** places with straight lines first; **Show road route** asks Google once (then stored on the plan as before); **Open in Google Maps** hands the whole day to Google for directions. A road the plan already stores is drawn straight away, since it costs nothing.
- **AI trip, whole-trip map:** days without a stored road get **Show road routes**, which asks them one after another as before.
- Build my own trip already worked this way.
- App only (`TripDayMap` `roadOnTap`, `TripWholeMap` `onShowRoads`, ItineraryScreen). Text in en and mr.

---

## Open from earlier work

### TK-18 · Release the note fixes — `Done` (19 Dec release)
- Both branches are merged into `test`. Next: deploy the backend to api-test, test on a device, then release to prod and build a new app version.
- The tablet has the Play Store app; a test build can only go on after uninstalling it (different signing key).

### TK-19 · Place positions: review rows — `To do`
- Google matched and fixed 1,266 places on api-test and 1,227 on prod. Left for review: about 2,800 rows on each, mostly bus stops, plus placeholder points such as Shiroda, Katta, Madkhol, Adari, Parabwadi and Manche.
- Sheets on the servers: `storage/app/audits/google-match-*.csv`.
- **Far-off stops, ranked:** `php artisan routes:far-stops` (read only) writes `storage/app/audits/far-stops-<date>.csv`. Verdicts, in order: `move` (wrong, with the position its routes agree on and a map link), `wrong` (wrong, place it by hand), `check`, `neighbour_wrong` (fix the named neighbour instead). It also lists the neighbours that throw off the most stops; fix those first, then run it again.
- **Google stops the route vouches for (22 Dec):** `php artisan routes:google-stops <google-match sheet>` accepts a Google answer only when Google's name is ours, no stop of another name got the same place, and the point lies where the route's kilometres allow on most of its routes. No Google call: the positions come from the sheet and keep its date, and a sheet older than 28 days is refused. It yields little (16 stops on the local copy): for most stops Google answered with a nearby stand of another name, shared by up to 40 stops.
- **Stops along the real road (22 Dec):** `php artisan routes:road-place-stops` places stops with no position, or only an estimate, along the OpenStreetMap road between believable neighbours (`meta_data.position.source = road_distance`, still an estimate). Skips neighbours that are already wrong, roads more than 40 % / 3 km off the timetable, and stops whose routes disagree by more than 1 km. Free: OSRM's public demo at one request a second, each road saved under `storage/app/osrm/`. Use `--limit` to go in parts. Credit "© OpenStreetMap contributors" in the app's about page (ODbL).
- **Google free calls (22 Dec):** every Google call goes through `GoogleQuota`, with its own cap a month per SKU and server (Text Search Pro 2,000; Place Details, Routes and Geocoding 4,500 each), under half of Google's free calls so api-test and prod together stay inside them. The sign-in address lookup is saved for 25 days per rounded point, and the health check asks once an hour. Maps in the app use no map ID, so they're free without limit.

### TK-20 · Bus stops: positions and wrong village links — `Built` (on `test` 22 Dec, not on `master`)
- About 4,200 stops on api-test and 2,660 on prod have no position; some routes link to a same-named village in another taluka (Thakurwadi, Bhandarwada, Tembwadi, Wargaon, Pimpalwadi).
- **Plan:** place each stop between its route neighbours; re-link stops to the right village.

- **`php artisan routes:place-stops` (19 Dec):** puts a stop with no position on the line between its nearest positioned route neighbours, as far along as the route's kilometres say. A stop on several routes takes the middle, only when they agree within 3 km. A neighbour pair is used only if the straight line between them isn't longer than the road (+3 km) and they're at most 30 km of road apart, which drops placeholder points. A placed stop is marked `meta_data.position.source = route_neighbours` and never used as a neighbour, so re-running adds nothing built on estimates. Never changes a position already set.
- **Wrong village links:** a stop more than 15 km from where its neighbours put it is listed; when a same-named site lies within 5 km of that spot, `--relink` points the route stop at it.
- Dry run by default; `--force` writes positions, `--relink` the links; a sheet goes to `storage/app/audits/route-stops-<date>.csv`.
- **Local copy:** 637 of 2,631 stops placed; 235 left because routes disagree; 1,759 have no believable neighbours yet (mostly long stretches with nothing positioned, or placeholder neighbours); 551 route stops are far from their neighbours (Kasal, Katta, Danoli, Wargaon, Bagwadi most often), none with a nearby same-named site here.
- 7 tests (`PlaceRouteStopsTest`).
- **On each server:** run it without flags, look at the sheet, then `--force`. Then `sites:audit-locations` again. TK-19's review rows for bus stops shrink once these are placed; the placeholders (Shiroda, Katta, Madkhol, Adari, Parabwadi, Manche) still need fixing by hand, and fixing them lets the next run place more stops.

### TK-21 · Sharing and referral gaps — `Released` a–c (19 Dec); d dropped
- **a. Share links (19 Dec):** town page and town cards share the town's own link (`/destinations/{id}`; the old `awesomeapp://` link went nowhere, and the town page's Share failed outright on an undefined name). Events share `/events/{slug}`; About shares `/download`. Checked on the emulator: About's share ends with the link.
- **b. Referral code kept (19 Dec):** the intro screen no longer saves an untouched empty field over a code a link parked; email sign-up starts its field with the parked code and clears it once the account is made. Email sign-up called a `validateReferral` that did not exist, so any code broke its form check; now defined.
- **c. Code survives install (19 Dec):** on first launch the app reads the Play install referrer (`code=…`, which the website's invite page already sends) through `react-native-device-info`, already in the app; no new library. A code from a link or typed wins. Only testable with a Play-installed build.
- **d. iPhone links:** dropped 19 Dec. There's no Apple developer account, so there's no team ID for the association file.
- Tests: `__tests__/installReferrer.test.js`.

### TK-22 · Trip plan shows "Stop site_id -1 …" to travellers — `Released` (19 Dec)
- An internal note leaks into the plan text.
- Fixed: ids in the title, summary, day themes, notes and warnings become the place's name, or are dropped; the prompt also tells the model not to write them.

### TK-23 · Places count on the town picker — `Released` (19 Dec)
- The count can fall when a quiet town is added, because each town gets an equal share of the 60-place cap and an unused share is not passed on. Also label a capped count as "60+".

### TK-31 · Bus data notice on every visit — `Released` (19 Dec)
- The "Help us get this information more accurate" popup now shows once per route, and again on that route after 30 days.

### TK-24 · Rameshwar Temple (Malvan) placed near Oros on api-test — `Done` (prod, confirmed by you 19 Dec)
- Checked 2026-12-17 through the public API: "Shri Dev Rameshwar Temple" [Malvan] is at 16.0745, 73.6688 on both servers (api-test #2316, prod #64), about 21 km east of Malvan beside Oros. Datta Mandir, Kankavli is within 2 km of town on both, so fine.
- Fix: run `sites:google-match --ids=` for that id on each server, check the row, then `sites:google-apply`.

### TK-25 · Housekeeping — `Not now`
- Confirm `GOOGLE_ROUTES_KEY` and `GOOGLE_PLACES_KEY` are in the prod `.env` (no road lines or nightly position refresh without them).
- Upgrade the Google Cloud free trial before it ends, or the API calls stop.
- Android 3.0.0 is on the Play Store. Once it is live for everyone, add `android / 3.0.0` under App versions in the admin panel to make the update required; add `ios / 3.0.0` when the iPhone build is out.

## Website search (SEO)

### TK-26 · Homepage wording, share image, structured data, sitemap — `Live` (website `master` 7f86667, tourkokan.com 2026-12-17)
- Title and description now say Konkan, Sindhudurg, Malvan, Tarkarli; the hero says "Magic of Konkan", not "Tourkokan coast".
- Organization, WebSite and app structured data in the page HTML (was added after load, so crawlers never saw it), with `tour_kokan` on Instagram and Facebook and the real Play Store id (`com.tourkokan`).
- `og-image.png` existed nowhere (404): a 1200×630 share image is added.
- Footer and Contact link to `tour_kokan`.

### TK-27 · Public places API — `Live` (backend `master` c48b02b, api.tourkokan.com 2026-12-17)
- `GET /api/v2/publicPlaces?per_page=500&page=N`, no sign-in, 30 a minute per IP. Approved places only, no bus stops, public fields only.

### TK-28 · A page for every place, built at deploy — `Live` (901 place pages on tourkokan.com 2026-12-17)
- `scripts/fetch-places.mjs` saves the list before each build; each place gets its own page, title, description and structured data; Destinations links to every place; the sitemap lists about 900 places.
- Served from Workers static assets (`open-next.config.ts`); the deploy scripts now run `populateCache` before `wrangler deploy`.
- A place added after a deploy opens the old browser-loaded page until the next deploy. **Redeploy the website after adding places.**
- Gram panchayats, the district entry and places with a description under 40 characters get a page but stay out of Google.
- The test site sends `X-Robots-Tag: noindex` on every page (`SITE_NOINDEX=1` in `deploy:test`), so it never competes with tourkokan.com.
- Prod had no test places at release. Any place approved on prod gets a public page at the next website deploy, so keep test entries off prod.

### TK-29 · Search Console, Cloudflare redirects and tourkonkan.com — `Done` (confirmed by you 19 Dec)
- Done 2026-12-17: Search Console verified, sitemap submitted (Success, 912 pages), indexing requested for the homepage, Destinations, key places and `/konkan-tour`.
- To do: Cloudflare "Always use HTTPS", and a 301 from `www.tourkokan.com` to `tourkokan.com` (both still answer 200).
- To do: buy `tourkonkan.com`; in Cloudflare, 301 it and `www.` to `https://tourkokan.com` with the path kept. No copy of the site on it, no "Change of address".
- In a week: read Indexing → Pages for anything not indexed.
- Also live: `/konkan-tour`, a free plan-your-own guide (2/3/5-day routes; says Tourkokan sells no tours), and the site's other names Tour Kokan, TourKokan, Tour Konkan, TourKonkan.

### TK-30 · Place content — `Not now`
- Only 3 places have a photo; many descriptions are one line (the district's reads "this is disctrict known tal kokan"). Photos and a few real sentences per place are what make the pages rank.
- The homepage shows "4.8 Rating" and "10K+ Downloads": change them to the real Play Store figures if they differ.

## Trip planner

### TK-32 · Build my own trip, no AI — `Released` (19 Dec)
**Built (2026-12-19), on the `feat/depot-contact` branches with TK-33, not merged yet:**
- **Backend:** `trip/startOwn`, `trip/getOwn`, `trip/saveOwn`, `trip/markContacted` (`OwnTripController`, `Services/Trip/OwnTrip.php`). A `saved_trips` row with `filters.self_built`, `filters.contacted`, `filters.town_site_ids`; no migration. The AI edit (`updatePlan`) refuses a self-built trip. 9 tests in `OwnTripTest`.
- **App:** new `OwnTripScreen` with two tabs:
  - *Shortlist:* the towns being visited (picker), "Find places to add" near them (the sheet stays open to add several), Call / WhatsApp from the place's own numbers (either marks it contacted), a Contacted toggle, and "Add to my trip". The first add shows the availability note once, then asks for the day.
  - *My trip:* days with straight-line km, per-stop menu (move up/down, move to another day, take out), add/remove a day (up to 14), "Map" and "Google Maps" per day.
- **Map:** straight dashed lines by default, which cost nothing; the road route (`dayRoute`) only after "Show road route" is tapped.
- **Entries:** "Build my own trip" on My trips (starts straight away), and "Or build it myself, no AI" on the trip review step. Self-built trips show "Built by you" in My trips and open in this screen.
- **Checked on the emulator against the local backend:** the full flow above. The Contacted mark from enquiry records (`product_leads`) wasn't done; the mark is set by the traveller or by tapping Call / WhatsApp.
- **Left for later:** drag to reorder (the menu's move up/down does it for now), "Fill the gaps with AI", sharing a self-built trip.

The traveller builds the whole trip by hand: shortlist places, contact the vendors, and add each place to the trip only once it's confirmed. No AI, no free plan used.

- **How it differs from today:** "I'll pick them myself" (step 7) still sends the picks to the AI, which writes the days. Here nothing is generated: the trip is exactly what the traveller put in, in their order.
- **Two lists:**
  - *Shortlist*: places they like. This is today's trip cart (`favourites` rows with `trip_id` and `sort_order`), reused as it is.
  - *My trip*: confirmed places, put on Day 1…N and ordered by drag. "Add to my trip" on a shortlisted place asks which day.
- **Vendors:** the place card keeps Call / WhatsApp. A "Contacted" mark can come from the existing enquiry records (`product_leads`), so the traveller sees who they've already called.
- **Saved trips:** stored as a `saved_trips` row like an AI plan (`days` and `itinerary` JSON, `custom_stops` for their own pins), marked as self-built in `filters`. No new table or column. It shows in My trips with a "Built by you" label, and can be shared the same way.
- **Map, keeping Google costs down:**
  - All places as numbered pins, coloured by day. Map loads in the app's Maps SDK cost nothing.
  - Straight dotted lines between stops, with straight-line km: free.
  - "Open Day N in Google Maps" sends the day's stops as waypoints to the Google Maps app, which works out the road route itself: free to us. A URL takes up to 9 stops.
  - The road route drawn in-app (`DayRoute`, Routes API) only when they tap "Show road route", and it's cached by the stops' coordinates as today. That's the only paid call.
- **Not included:** times of day, opening hours, suggested order. The AI plan does those; a self-built trip can later offer "Fill the gaps with AI", which would use a free plan.
- **Effort (solo, with AI help):** about 1½–2 weeks.
  - Backend 2–3 days: add / move / remove a stop on a day, reorder, save as a trip. Reuses the cart and saved-trip code, no migration.
  - App 5–7 days: the "Plan it myself" entry, the shortlist → day flow, the day editor with drag, the pins map, the Google Maps hand-off. Strings in English and Marathi.
  - Website: none at first (trips are in the app only).
- **Decided (2026-12-18):**
  1. **Entry:** its own "Build my own trip" button. Where it sits (My trips, home, or both) is decided at build time.
  2. **AI later:** a self-built trip can be refined by the AI afterwards. That follows the normal plan rules: it uses a free plan, and needs one left.
  3. **Confirming:** the traveller marks a place confirmed themselves; there are no vendors on the app yet. Before the first confirm, show a note in English and Marathi, along the lines of: "Tourkokan doesn't check availability. Contact the place yourself to confirm it's open and has room for you before you mark it confirmed."

## Bus timetable

### TK-33 · Contact the depot from a route — `Released` (19 Dec)

- `php artisan routes:link-depots` (dry run; `--force` writes) reads `excels/Routes/Final/*_prod_routes.csv`, makes one site per depot in the MSRTC category under its town (Kudal reuses "Kudal St Depot"), and writes `meta_data.depot_site_id` on each route. A route number in two files is settled by its departure time. Locally: 1,381 routes linked, 8 in no file left alone.
- `getRouteStops` returns a `depot` object (name, mr_name, phone) beside `data`.
- App: the route screen's header has a ⋮ menu with Share this route, Call the depot (only when it has a number, with the note "MSRTC depot enquiry. Tourkokan isn't part of MSRTC.") and Report a correction. The route card stays fixed while the stops scroll. The "help us get this accurate" notice now shows only on the first route ever opened.
- Admin panel: the site form now has a Phone field.
- **Depot numbers (19 Dec):** `routes:link-depots --force` also fills each depot site's empty `phone` with its landline from MSRTC's Sindhudurg division contact list (msrtc.maharashtra.gov.in, matched by a copy of the same list): Devgad 02364 242203, Kankavli 02367 232043, Kudal 02362 222560, Malvan 02365 252228, Sawantwadi 02363 272060, Vengurla 02366 262178, Vijaydurg 02364 245235. A phone already entered in the admin panel is kept. The official site didn't load from here, and the list dates from about 2018, so a test call to each is worth doing. Depot managers' mobiles found online couldn't be confirmed, so they're not used.
- Deploy: run `routes:link-depots` (dry run, then `--force`) on each server after pulling.
- Side issue found: Devgad's town site is marked `Depo`, which keeps it off publicPlaces and the website. **Fixed 21 Dec** (backend `94d03b7`, on api-test): towns (city or district) are listed even when they're a stop or depot. Devgad must stay `Depo`, because the bus From/To search only lists Stop and Depo sites. Note: the depot sites ("Devgad ST Depot" and the others) have no stop type, so they're in publicPlaces too and get a bare website page.

### TK-34 · Alert me before my stop, and where am I on this route — `Built` (on `test` 24 Dec, not on `master` or in an app build)

**Built 24 Dec 2026** (backend and app branches `feat/stop-alert`, merged into `test`):
- Backend: each stop's position and whether it's an estimate, in the offline timetable and on the route page (`REVISION` 1, so phones download the timetable again).
- App: Alert me on the route page, early and final alarms, arrived, missed-stop and wrong-bus warnings, timetable fallback when GPS is lost or a stop has no position, carries on after Android stops the app (on next open), a delivery-style notification (progress bar, next stop, stops to come) and a live card on the home screen.
- Tested on the emulator along route 1551 (Kalsuli Post → Halwal Giran). Still to do: a real ride with a QA build (locked, on silent), the Play Console foreground-service declaration and video, and the add-ons in the spec. Tapping the notification opens the home screen, not the route page.

A traveller new to the area marks their stop instead of asking the conductor, and the phone warns them before it comes.

- **Use:** on a route's stops, tap a stop → "Alert me before this stop". A notification stays visible while it's on ("Going to Malvan · 3 stops left · 8 km"). First alert, loud and vibrating, about 2 stops before ("Malvan is next-but-one, get ready"). Second alert about 500 m before ("Get off at the next stop"). Turns itself off on arrival or with Stop.
- **When to alert:** from the route's kilometres. The straight-line distance to the stop is compared with the road distance from the stop two before it, kept between 1 and 5 km.
- **Where am I:** while the alert is on, the route page shows "You're between Kasal and Oros · 4 stops to Malvan · about 15 min".
- **Offline:** GPS needs no data, the route and stops come from the offline timetable, and the check runs on the phone. No server or Google cost.
- **Android:** a location foreground service (the visible notification), so no background-location permission. Declare the foreground service type in the Play Console, with a short video. Checks every 20–30 s, more often near the stop.
- **Stops with no position** (about 2,000 on prod): offered only on stops with a position; otherwise the traveller drops a pin once. Fixing stop positions (TK-19) makes it work on more stops.
- **Needs:** stop positions in the offline timetable data. English and Marathi text. Test on real rides.
- **iPhone:** works the same way, but waits for an Apple developer account. Android first.
- **Effort:** about 5–7 days, app only.
- **Full spec:** [docs/features/stop-alert.md](features/stop-alert.md): build options, alert maths, states, add-ons, edge cases, testing and rollout.

### TK-35 · Live position of a bus — `Not now` (idea, 21 Dec 2026)

"Where is the 6:00 Kankavli → Malvan bus now?", for someone waiting at a stop.

- MSRTC tracks its buses by GPS and shows them in its own app, but has no public API.
- Option: crowdsource. Travellers using TK-34 choose to share "I'm on this bus", and others on that route see it. Needs many riders first, opt-in and privacy care, a server endpoint for the positions, and handling of wrong data (someone on the wrong bus, or getting off).
- Revisit once TK-34 has regular users.

### TK-36 · Bus ride as an Android 16 Live Update — `Later` (24 Dec 2026)

The newest form of a delivery-tracker update, for a running TK-34 stop alert: a small chip in the status bar ("🚌 9 min") outside the notification shade, and the ride promoted on the lock screen.

- TK-34 already shows the ride in its notification on every Android phone: stop and minutes left, a progress bar, the next stop, and the stops to come with their times. It also shows a live card on the home screen. This ticket adds only the Android 16 extras.
- Needs `Notification.ProgressStyle` with promoted-ongoing set, plus the `POST_PROMOTED_NOTIFICATIONS` permission. Notifee doesn't support these yet, so it needs a small native Android module that posts the ride notification itself. The foreground service stays on notifee.
- Works only on Android 16 phones (recent Pixels, Samsung One UI 8). Older phones keep TK-34's notification.
- Android decides whether a notification may be promoted (no custom colours or views, the ongoing flag, a title), so the ride notification has to meet its rules.
- iPhone's equivalent (Live Activities) needs an Apple developer account; not planned.
- Effort: about 1–2 days, plus testing on an Android 16 phone.

## Website bus and event pages, and vendor gaps (24 Dec 2026)

### TK-37 · Bus route and bus stand pages on the website — `Built` (test.tourkokan.com, 24 Dec)
- Backend: public timetable `GET v2/publicRoutes`, at most 100 trips a page (a 300-trip page ran the api-test worker out of memory). Website: about 1,017 route pages, 420 bus stand pages, the `/bus-routes` directory, all in the sitemap, with trip, station and FAQ markup.
- Each page has a "Get the app" prompt whose Play link names the route (`utm_campaign`), so Play Console shows which routes bring installs.
- Ship: merge `release/public-endpoints` into backend `master` and deploy; check `publicRoutes?per_page=1` answers `success:true`; then the website's prod build with `NEXT_PUBLIC_CF_BEACON_TOKEN`; purge the Cloudflare cache.

### TK-38 · Event pages on the website — `Built` (24 Dec)
- Backend: public events `GET v2/publicEvents` (approved, not older than 60 days, no phones or emails). Website: a page per event with Event markup, in the sitemap. None show until prod has approved events.

### TK-39 · The app opens on the website's route — `Built` (merged into `test`, web and app, 24 Dec)
- Installed: on Android the button is an intent link that opens `tourkokan://route?from=…&to=…`, falling back to Play. Fresh install: the route travels in the Play install referrer and opens once the traveller is past the intro and sign-in (kept 24 hours).
- Not tried on a phone or a real Play install yet. Needs a new app build; the website part is safe to ship first.

### TK-40 · Tour packages rail on the home screen — `Needs decision` (design shown 24 Dec)
- Under "Trending in Sindhudurg": title, "See all" (Experiences, tours only) and cards with photo, duration badge (3D / 2N, Day trip), Featured pill, name, operator with a verified tick, departure days, start point and "from ₹ / person". Featured tours first. Hidden when there are none.

### TK-41 · Tour gaps: Marathi choices, per dozen, business categories — `Built` (merged into `test` in all four repos, on api-test, 24 Dec)
- A tour's choices (departure days, what's included, guide languages, difficulty) carry Marathi names (`mr_options` in the schema); the app shows them in Marathi, stored values stay English. Admin's schema builder keeps them and has a box for them. Migration `2026_12_24_000001`.
- `per_dozen` is a product unit (migration `2026_12_24_000002`); the website's product form offers it too.
- A business registers only under a category the business picker offers; the app's form now uses that list (it listed every category). A listing keeps the categories it already has when edited.
- Note: the picker offers Kokan View's children (beach, fort, temple…) as business categories, because they are flagged `is_business`. Unflag them in admin if beaches should not be registrable.

### TK-42 · Marathi website pages with their own URLs — `Later`
- Today the language switch is in the browser only, so Marathi searches can't land on a Marathi page. Needs a plan: it changes how the site is built on Cloudflare.

### TK-43 · Kokan Budy: a translator and ready phrases for travellers — `Built` (app `test`, 31 Dec)
- For travellers who don't know Marathi. Side menu → Kokan Budy, and an "Ask Kokan Budy" button on the bus timetable, route results, place and business pages and product pages (opens the ready phrases for that page, destination filled in).
- **Translate tab (first):** speak or type in one of 24 languages and get the Marathi, with Play, Show (full-screen card) and the Marathi read back into the traveller's language to check the meaning; swap for the other person's Marathi reply. On the phone with Google ML Kit, offline once the language packs (about 30 MB each) are downloaded. Speech needs the phone's speech service. Android only: the library has no working iPhone side, so iPhone shows the ready phrases only.
- **Ready phrases tab:** 113 phrases in eight categories, in Marathi or Malvani, each shown in the traveller's language (translated on the phone once and kept). Fare and time questions go through a check screen and a full-screen card the other person answers with हो / नाही; the last 15 cards are kept on the phone (Recent).
- **Voice:** fixed, no settings: Google's male Hindi voice 1 (`hi-in-x-hid`, then voice 2 `hie`) at 0.8 speed, because phones ship only a female Marathi voice. Without them, the Marathi or Hindi voice a little deeper.
- **1 Jan:** on place pages "Ask Kokan Budy" is in the footer (gold button beside Directions; a gold icon on business and government pages) instead of floating over it, with a "Going to {place}?" card after About whose three questions open with the place filled in. The home card reads "Can't speak Marathi?" in English in every app language. A phrase with an empty blank can't be played until the blank is filled. Checked on the tablet.
- **Open:** the Malvani lines are drafts for a native speaker to check; a true male Marathi voice needs recorded or cloud audio (Google Chirp 3 HD, Azure Manohar, Sarvam, or AI4Bharat's free "Sanjay" to pre-record the phrases); the latest build is checked on the emulator only; the APK grows about 16 MB per device type for the translator.

### TK-44 · Test or local tag on the home screen — `Built` (app `test`, 24 Dec)
- The home screen's top bar shows an amber TEST pill when the build talks to api-test and a purple LOCAL pill for a local backend. A prod build shows nothing.

### TK-45 · Emergency screen has data — `Built` (backend and app `test`, 1 Jan)
- **Note item 17.** The screen lists places in the "emergency" category, and prod had none, so it said "No contacts available".
- **Backend:** `php artisan sites:import-emergency` loads 86 official Sindhudurg emergency contacts (police stations, hospitals, fire, district control rooms) as approved places. Run it on api-test and prod after the deploy.
- **App:** the helplines tab always shows, led by 112; wrong numbers fixed (Elderline 14567, district disaster control 1077); contacts on the first page can be called and get directions; labels translated.

### TK-46 · Maps open faster — `Built` (app `test`, 1 Jan)
- **Note item 16.** Drawer map is up at once with the towns the phone kept; the place search map stays up while searching and frames the places in Sindhudurg; List / Map switches keep the map instead of building a new one; maps that can't be moved (place page) are drawn as a picture on Android; trip maps open on their stops; a map opens in the stored Map / Satellite look.
- **Not checked:** the trip place picker and trip maps on a device, satellite kept after a restart, iPhone.

### TK-47 · Next buses on place pages — `Built` (backend and app `test`, 1 Jan)
- `getSite` takes the phone's time (`datetime`), as the landing page does, and then answers with `routes`: the next buses leaving that place, in the home board's shape (shared `NextDepartures::query()`). Without a time it answers as before.
- The app shows the home screen's departures board on town, attraction and government pages, after the Kokan Budy card, without "Change". A place with no bus of its own shows no board. Checked on the tablet against a local backend (Kudal); the test app shows it once api-test has the backend.

### TK-48 · App polish, 1 Jan — `Built` (app `test`, 1 Jan)
- The launcher icon is round again: the Android icons had been stretched from the 382×415 logo, so the badge looked squashed (note: "app icon compressed").
- The full-screen splash ad fits a narrow or split-screen window, and its close button is always on screen and closes it.
- The home search box has no drop shadow (note item 10); the Kokan Budy mic button is flat.
- Sign-in screen: "Sun, Sand & Serenity" is the animated coral script again (as before the 19 Dec redesign), and the table's "Guest" / "Signed in" are no longer in capitals.
- The side menu leaves out My trips, Share a place, Stays & Experiences and Kokan Budy: Home's Get around tiles and Kokan Budy card already open them.
- Home's Upcoming Events banner is now a row of date cards for the next five approved events (day and month, a multi-day span, the place), with See all; the row hides itself when there are none, as on api-test today. Trending and the Share card are unchanged. The backend's `upcoming` filter keeps an event until its last day, so one already under way stays on the row (listed first, as it started earliest); this also applies to the Events tab's Upcoming filter.

### TK-49 · Weekly or monthly email to users — `To do` (plan first)
- **Note item 20.** New places, events and greetings by email. Needs a plan: who gets it and how they opt out, what goes in it, how it is sent and scheduled.
