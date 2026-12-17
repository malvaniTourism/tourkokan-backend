# Tourkokan backlog

One ticket per item from the "Tourkokan Bug + Features" note (tablet Notes, 16 Dec 2026), plus work left open from earlier sessions. Update a ticket's status here when it moves.

Last updated: 17 Dec 2026.

**Statuses:** `Built` = coded, tested and merged into `test`, not yet released · `Kept aside` = decided not to do now · `Needs decision` = waiting on a choice · `To do` = agreed, not started.

**Where the built work lives**

| Repo | Branch | State |
|---|---|---|
| `tourkokan-v2` (app) | `feat/map-polish` | merged into `test` (17 Dec), not on api-test or in a build yet |
| `tourkokan-backend` | `fix/note-items` | merged into `test` (17 Dec), not deployed to api-test yet |

---

## From the note

### TK-01 · Share a place with a link — `Built`
- **Note item 1.** A place's Share button sends `https://tourkokan.com/destinations/{id}`; tapping the link opens that place in the app.
- **Where:** app (`placeLinks.js`, `deepLinks.js`, `SiteDetailPage.js`, Android manifest).
- **Left out, see TK-21:** city pages and cards, events, the About screen, iPhone.

### TK-02 · Loading skeletons across the app — `To do`
- **Note item 2.** About 20 screens have skeletons in several styles; 62 screen files still use spinners.
- **Plan:** one shared shimmer component with presets (list row, card, place page, trip day). Show the look on two screens first, then roll out: Home, lists, place page, trip screens.
- **Size:** large (several days).

### TK-03 · Maps held to Sindhudurg — `Built`
- **Note item 3.** Pick places, place search, full trip and day maps stop zooming out once the district fills the map, and stop dragging at its edge.
- **Notes:** place search is only held when every result is inside the district; the day map is released while navigating; on iPhone with Apple Maps only the zoom limit applies.

### TK-04 · Trip detail card under the map — `Built`
- **Note item 4.** On the full-trip and day maps the card sits below the map instead of floating over it.
- **Open:** the card for a tapped pin on Pick places still floats over that map.

### TK-05 · Satellite button without the shadow — `Built`
- **Note item 5.** Shadow removed, thin outline instead.

### TK-06 · Sign-in lasts a week — `Built` (needs a server step)
- **Note item 6, "Automatic logout".** Likely cause: the sign-in token's default life was 60 minutes, and the app signs out on the first refused request because it never renews the token.
- **Done:** the backend default is now 7 days (`JWT_TTL=10080`), renewable for 30 days (`JWT_REFRESH_TTL=43200`); both are in `env.example`.
- **Server step:** on api-test and prod, check `.env`. If `JWT_TTL` is set there it overrides the default, so set it to `10080`, then `config:cache` and restart Octane.
- **Side effect:** the admin panel uses the same setting, so admin sign-ins also last a week.
- **Not done:** silent renewal in the app (the backend's `refresh` endpoint exists and is unused). With it, an active user would never be signed out.
- **Not confirmed:** nobody has watched a sign-out happen; the token life on the servers has not been read.

### TK-07 · Login redesign: guest first — `Kept aside`
- **Note item 7.** Open the app as a guest by default, as the website does; ask for Google sign-in only at major features; MSRTC timetable open to everyone.
- **Size:** large. It changes the app's entry flow and which screens ask for sign-in.

### TK-08 · Trip planner follows real routes and starts where the traveller starts — `Kept aside`
- **Note item 8.** Plan along bus routes between places; allow a nearby town (10–15 km) when it is on the way; a trip arriving at Kankavli began at Devgad.
- **Why it is not small:** the order of days and towns is chosen by the AI model. The only instruction about the start is a soft one ("nearest the arrival first"), and arrival points (stations, depots) carry no coordinates, so the model has nothing to measure "nearest" with.
- **Plan:**
  1. Give each arrival point a position (from its town).
  2. Work out the town order in code (nearest first from the arrival point) and send it to the model as a rule.
  3. Let a place within 10–15 km of the route between two chosen towns into the candidates.
  4. Try it with real plans on api-test; the model's obedience cannot be unit-tested.
- **Size:** medium to large. Step 2 alone is small but cannot be checked without paid model runs.

### TK-09 · Home search as an AI chat filter — `Kept aside`
- **Note item 9.** The note itself says it would do the same as the trip planner. Needs a decision on what it adds before any work.

### TK-10 · Bus routes list starts at the current time — `Built`
- **Note item 10.** The routes list (`v2/routes`) takes the phone's date and time, as Home does. Buses still to leave today come first; those already gone follow, tagged "Tomorrow"; nothing is left out.
- **Where:** backend `RouteController@routes` (optional `datetime`, a `tomorrow` flag per route); app bus routes list and routes search send the time and show the tag.
- **Compatibility:** without `datetime` the list is ordered as before, so the website and older app versions are unaffected.
- **Deploy order:** backend first. The new app against an old backend simply gets the old order.

### TK-11 · MSRTC timetable on the device — `Kept aside`
- **Note item 11.** Keep the timetable in SQLite on the phone so it works offline.
- **Needs:** a compact timetable export from the backend, a version number so the app knows when to re-download, and local search by stop.
- **Size:** large.

### TK-12 · Route page opens at the boarding stop — `Built`
- **Note item 12.** Opened for a ride between two stops (or from Home's next buses), the stops page scrolls to the stop the traveller boards at.

### TK-13 · Language dropdown matches the theme — `Built`
- **Note item 13.** The onboarding language dropdown was a square box in the old blue. It is now a rounded teal field with a teal-tinted list, and the intro's buttons, dots and checkbox use the same teal. Checked on the emulator.
- Settings already switches language with two buttons, not a dropdown, so it was left as it is.

### TK-14 · Home bus timetable icon — `Built`
- **Note item 14.** The "Next buses" board on Home carries the old bus picture again in place of the plain bus glyph.

### TK-15 · Maps show places only, routes in Google Maps — `Kept aside`
- **Note, "Optional ignored" 1.** Drop the in-app road lines and send travellers to Google Maps for directions. Would remove the Google Routes calls (free at today's volume).

### TK-16 · "New designs are not UI friendly" — `Needs decision`
- **Note, "Optional ignored" 2.** Needs specifics: which screens, and what feels wrong. Screenshots would help most.

### TK-17 · Paid trip plans — `Needs decision`
- **Note, "Business earning".** Trips are already limited by credits (3 free on sign-up; one plan costs under ₹1 to generate; edits use no AI).
- **Suggested:** 2 free trips (a settings change), edits stay free, packs such as 1 for ₹29, 3 for ₹69, 10 for ₹199.
- **Main work:** Google Play Billing in the app with server-side purchase checks (about 1–2 weeks), Apple In-App Purchase after (about 1 week).

---

## Open from earlier work

### TK-18 · Release the note fixes — `To do`
- Both branches are merged into `test`. Next: deploy the backend to api-test, test on a device, then release to prod and build a new app version.
- The tablet has the Play Store app; a test build can only go on after uninstalling it (different signing key).

### TK-19 · Place positions: review rows — `To do`
- Google matched and fixed 1,266 places on api-test and 1,227 on prod. Left for review: about 2,800 rows on each, mostly bus stops, plus placeholder points such as Shiroda, Katta, Madkhol, Adari, Parabwadi and Manche.
- Sheets on the servers: `storage/app/audits/google-match-*.csv`.

### TK-20 · Bus stops: positions and wrong village links — `To do`
- About 4,200 stops on api-test and 2,660 on prod have no position; some routes link to a same-named village in another taluka (Thakurwadi, Bhandarwada, Tembwadi, Wargaon, Pimpalwadi).
- **Plan:** place each stop between its route neighbours; re-link stops to the right village.

### TK-21 · Sharing and referral gaps — `Needs decision`
- City page and city cards share a dead link; events and the About screen share no link.
- Referral code is lost when a new user installs from the invite page (the app never reads the Play install referrer), when onboarding saves its empty field over a stored code, and on email sign-up.
- iPhone opens links in the website: needs an Apple association file on the site and the Apple team ID.

### TK-22 · Trip plan shows "Stop site_id -1 …" to travellers — `To do`
- An internal note leaks into the plan text.

### TK-23 · Places count on the town picker — `To do`
- The count can fall when a quiet town is added, because each town gets an equal share of the 60-place cap and an unused share is not passed on. Also label a capped count as "60+".

### TK-24 · Rameshwar Temple (Malvan) placed near Oros on api-test — `To do`
- Check with `/tmp/two-temples.php` on the server (also covers Datta Mandir, Kankavli), then fix the position.

### TK-25 · Housekeeping — `To do`
- Confirm `GOOGLE_ROUTES_KEY` and `GOOGLE_PLACES_KEY` are in the prod `.env` (no road lines or nightly position refresh without them).
- Upgrade the Google Cloud free trial before it ends, or the API calls stop.
- Remove `excels/match-full-4.csv` from the backend repo: a local sheet with Google coordinates that fits neither server.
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

### TK-29 · Search Console, Cloudflare redirects and tourkonkan.com — `In progress` (you)
- Done 2026-12-17: Search Console verified, sitemap submitted (Success, 912 pages), indexing requested for the homepage, Destinations, key places and `/konkan-tour`.
- To do: Cloudflare "Always use HTTPS", and a 301 from `www.tourkokan.com` to `tourkokan.com` (both still answer 200).
- To do: buy `tourkonkan.com`; in Cloudflare, 301 it and `www.` to `https://tourkokan.com` with the path kept. No copy of the site on it, no "Change of address".
- In a week: read Indexing → Pages for anything not indexed.
- Also live: `/konkan-tour`, a free plan-your-own guide (2/3/5-day routes; says Tourkokan sells no tours), and the site's other names Tour Kokan, TourKokan, Tour Konkan, TourKonkan.

### TK-30 · Place content — `To do`
- Only 3 places have a photo; many descriptions are one line (the district's reads "this is disctrict known tal kokan"). Photos and a few real sentences per place are what make the pages rank.
- The homepage shows "4.8 Rating" and "10K+ Downloads": change them to the real Play Store figures if they differ.
