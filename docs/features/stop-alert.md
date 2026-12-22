# Stop alert: "wake me before my stop"

Spec for backlog tickets TK-34 (the stop alert and "where am I") and TK-35 (live bus position). Written 21 Dec 2026. Nothing here is built yet.

**The problem.** A tourist on an ST bus doesn't know the area. Today they ask the conductor to tell them when their stop comes, then watch every stop. With this feature they pick their stop in the app, put the phone away, and the phone warns them twice before the stop.

---

## 1. What the traveller sees

1. They open a bus in the timetable (online or offline) and tap their stop, for example **Malvan**. The stop sheet has a new button: **Alert me before this stop**.
2. The first time, the app explains why it needs location and asks for it, along with permission for notifications (Android 13+).
3. The alert starts. A notification stays in the status bar:
   **Going to Malvan · 3 stops left · 8 km** with a **Stop alert** button.
4. The route page shows a live strip at the top:
   **You're between Kasal and Oros · 4 stops to Malvan · about 15 min**, with the bus's position drawn on the stop line.
5. **First alert**, about 2 stops before: a loud sound and vibration, even when the phone is locked or on silent (alarm channel).
   **"Malvan is next-but-one. Get your bags ready."**
6. **Second alert**, about 500 m before: **"Get off at the next stop: Malvan."** It repeats until the traveller taps **I'm off**, or the phone is shaken.
7. **On arrival** (within about 150 m, or past the stop), the alert turns itself off: **"You've reached Malvan."** It offers **Explore Malvan** (places nearby) and **Plan your return bus**.

Any time: **Stop alert** in the notification or on the route page ends it.

---

## 2. Ways to build it

Every option below works offline and costs nothing per use. They differ in how the phone knows where it is.

### Option A: GPS checks in a foreground service (recommended)

The app runs a small location service while the alert is on, shown by the status-bar notification above.

- **How it knows the position:** it reads GPS every 20–30 s when far away, and every 5–10 s within 3 km.
- **Accuracy:** 10–50 m, plenty for a 500 m warning.
- **Permissions:** location "while using the app" and notifications. The foreground service counts as using the app, so there's **no background-location permission** and no extra Play review for it.
- **Play Console:** declare the `location` foreground service type with a short video of the feature. It's routine.
- **Battery:** about 3–6 % an hour with GPS checks spaced out like this. A typical ST ride is 30–90 min.
- **Libraries:**
  - `@react-native-community/geolocation` (already in the app) or `react-native-geolocation-service` for reading GPS.
  - `@notifee/react-native` for the foreground service, the ongoing notification, and alarm-style alerts with full-screen intent.

### Option B: The phone's own geofencing (Android Geofencing API / iOS region monitoring)

The app registers two circles around the stop (the warning distance, and 500 m), and the system wakes the app on entry.

- **For:** lowest battery use, and it fires even if the app was closed.
- **Against:**
  - It needs the **background location** permission. That's a harder permission prompt for users and a stricter Play review.
  - Android can delay entry events by 2–5 min, and a bus covers 2–3 km in that time. The first alert could come late.
  - It can't drive the "where am I" strip.
- **Verdict:** good as a backup layer under Option A, not as the main method.

### Option C: Time only, no GPS

The app schedules the alerts from the timetable: if the bus leaves Kankavli at 06:00 and reaches Malvan at 07:10, it alerts at 06:58 and 07:06.

- **For:** no location permission, almost no battery, and it works on stops with no position.
- **Against:** ST buses often run 10–30 min late, so the alert would be wrong too often to trust on its own.
- **Verdict:** use it as the **fallback** for stops with no position, worded honestly: "Malvan should be in about 10 min, by the timetable."

### Option D: Hybrid (what we ship)

Option A is the main method. Option C is the fallback for stops with no position, or when GPS is off. Option B is optional later, as a safety net if Android kills the service.

| | A: GPS service | B: Geofence | C: Time only | D: Hybrid |
|---|---|---|---|---|
| Accuracy | High | Medium (delays) | Low (bus delays) | High, with a fallback |
| Battery | Low–medium | Very low | None | Low–medium |
| Permission | While using | Background | None | While using |
| Works with no stop position | No | No | Yes | Yes (time mode) |
| "Where am I" strip | Yes | No | Rough guess | Yes |
| Offline | Yes | Yes | Yes | Yes |

---

## 3. How the alert decides when to fire

### Data it uses

Everything is on the phone, from the offline timetable:

- The route's stops in order (`serial_no`), with each stop's `distance` (road km from the start), `arr_time` and `dept_time`.
- **Missing today:** each stop's **latitude and longitude**. The offline timetable has to start carrying these (see section 5).

### Choosing the warning distance

For destination stop **D**:

- `roadKm(X)` = the route's distance at stop X.
- **Early alert:** about 2 stops before D:
  `early = roadKm(D) − roadKm(D − 2 stops)`, kept between **1 km and 5 km**.
  - On close village stops (0.4 km apart) that gives 1 km.
  - On long highway gaps it's capped at 5 km, so the alert isn't 20 minutes early.
- **Final alert:** **500 m**, or half the gap to the stop before D if that gap is shorter than 1 km.
- **Arrived:** within **150 m**.

Road km is longer than the straight line, so comparing straight-line distance with these numbers errs early, which is the safe side.

### On each GPS reading

```
reading = { lat, lng, accuracy, speed, time }
if accuracy > 100 m: ignore it (keep the last good one)
d = straight-line distance from reading to D

if state == WATCHING and d <= early:  fire EARLY, state = EARLY_SENT
if state <= EARLY_SENT and d <= final: fire FINAL, state = FINAL_SENT
if d <= 150 m:                         state = ARRIVED, show "You've reached", stop in 2 min
if passed D (see below):               fire MISSED, state = MISSED

update the notification: stops left, km left, minutes left
choose the next check: d > 3 km → 25 s, d > 1 km → 10 s, else 5 s
```

If the first reading is already inside `early` (the traveller set the alert late), fire EARLY at once.

### Working out "between Kasal and Oros"

Project the reading onto the route's stop line: take the two stops whose segment is nearest to the reading, then use the fraction along that segment to estimate the road km travelled.

- **Stops left** = stops after that segment, up to D.
- **Km left** = `roadKm(D) −` the estimated km travelled.
- **Minutes left** = km left ÷ the bus's average speed over the last 5 min. Until there's enough movement, use the timetable's speed for that stretch.

### Detecting a missed stop

D counts as passed when both are true:

- The traveller came within 400 m of D.
- They are now moving away, more than 600 m past it, and nearer the stop after D than D itself.

Then: **"You may have passed Malvan. The next stop is Kumbharmath, 1.2 km back by road."** It also offers **Find a bus back**.

### When the alert stops on its own

- On arrival, after 2 minutes.
- After 4 hours, whatever happens, so it never drains the battery forever.
- If the phone hasn't moved for 45 minutes. It asks first: "Still on the bus?"

---

## 4. States

```
OFF ──tap Alert me──▶ STARTING (permissions, first GPS fix)
STARTING ──fix ok──▶ WATCHING        STARTING ──no GPS / no position──▶ TIME_MODE
WATCHING ──d ≤ early──▶ EARLY_SENT ──d ≤ final──▶ FINAL_SENT ──d ≤ 150 m──▶ ARRIVED ──2 min──▶ OFF
any ──passed D──▶ MISSED ──dismiss──▶ OFF
any ──Stop alert / 4 h──▶ OFF
TIME_MODE ──GPS returns and the stop has a position──▶ WATCHING
```

Saved in AsyncStorage (`stopAlert.active`), so the alert survives the app being swiped away or the phone restarting. The service picks it up again from the saved state.

---

## 5. What has to be built

### Backend (small)

- **Stop positions in the timetable payload.** The offline timetable endpoint and `routeStops` should return `latitude` and `longitude` for each stop's site. It's one more pair of fields in the existing response, with no new table.
- **Position quality.** Also return `meta_data.position.source` (google, manual, route_neighbours), so the app can say "approximate stop position" for estimated stops and widen the final alert to 800 m.
- **Optional, anonymous usage count:** `POST /api/v2/stopAlerts/usage` with route id, stop id and outcome (arrived, missed, cancelled), and no positions. It shows which stops travellers use most, so their positions get fixed first. It could reuse the existing reports table instead.

### App

| Piece | What it does |
|---|---|
| `src/Services/stopAlert/engine.js` | The calculations above: warning distances, projecting onto the route, stops/km/minutes left, missed-stop check. Pure functions, unit-tested. |
| `src/Services/stopAlert/service.js` | Starts and stops the foreground service, schedules GPS reads, runs the state machine, saves state. |
| `src/Services/stopAlert/notify.js` | Notification channels: **ongoing** (silent), **alert** (alarm sound, vibration, full-screen on the lock screen). |
| Redux slice `stopAlert` | The active alert, state, last position, stops/km/minutes left, for the UI. |
| Route page (`RoutesList.js`) | An **Alert me before this stop** button on each stop, the live strip at the top, a marker on the stop line, **Stop alert**. |
| Bus search results | Optional: "Alert me at <your To stop>" right from the result card. |
| `AndroidManifest.xml` | `FOREGROUND_SERVICE`, `FOREGROUND_SERVICE_LOCATION`, `POST_NOTIFICATIONS`, `USE_FULL_SCREEN_INTENT`, `VIBRATE`, and the notifee service with `foregroundServiceType="location"`. |
| Translations | All text in `en.json` and `mr.json`. |

### Play Store

- Declare the location foreground service in **App content → Foreground service permissions**, with a 30-second screen recording.
- Update the Data safety form: location is used on the device only and not collected. If the usage count in section 5 is added, it collects no positions.
- Full-screen alerts: Android 14 limits `USE_FULL_SCREEN_INTENT` to alarm and calling apps. If Play refuses it, fall back to a high-priority heads-up notification on the alarm channel, which still sounds on silent.

---

## 6. Add-ons, smallest first

Each can ship separately once the core alert works.

1. **"You've reached" card.** On arrival, show places near the stop and **Plan your return bus** (the reverse route from the timetable). It turns a utility into discovery, which is Tourkokan's strength.
2. **Alert from the search result.** Searching Kankavli → Malvan already knows the destination, so one tap on the result starts the alert. No need to open the stop list.
3. **Spoken alerts in Marathi and English.** Text-to-speech says "मालवण पुढचा थांबा आहे" through earphones, for travellers who don't look at the phone.
4. **Missed-stop help.** See section 3: the next stop back, and buses back from the timetable.
5. **Share my ride with family.** "Pranav is on the 06:00 Kankavli → Malvan bus, 4 stops away." It sends a WhatsApp or SMS text with the bus and the expected arrival time. No live link at first, so no server is needed. A later version could use a live link (needs the backend and opt-in).
6. **Battery saver.** If the phone is below 20 %, check less often, and switch to time mode for long gaps.
7. **Help us fix this stop.** Stop positions improve with use (ties into TK-19).
   - If GPS shows the traveller stopped for 20 s or more within 300 m of a stop's saved position, but the saved position looks wrong, ask: "Is Malvan bus stand here?" A yes becomes a position suggestion in the admin review queue.
   - For stops with no position, it lets the traveller pin them by riding past them.
8. **Delay reports.** Compare the actual arrival with the timetable. Over many rides that shows typical delays per route and time of day. Show them as "usually 15 min late" on the timetable, and use them to make time mode (Option C) better.
9. **Wake-up for overnight buses.** Long-distance buses (Pune → Kudal) get an extra alert 30 min before, with a gentler sound.
10. **Wear OS / smartwatch.** Notifications already reach paired watches, so only vibration patterns need tuning.
11. **iPhone.** The same engine works on iOS. It needs location "while using" plus the background location mode and Live Activities for the strip. It waits for an Apple developer account.

### TK-35: live bus position (later)

This builds on the stop alert.

- **Opt-in.** Travellers with an active stop alert can choose **Share this bus's position anonymously**.
- **What's sent.** Every 60 s: route id, trip date, and a rounded position (100 m) with speed. No user id; a random ride id that changes each ride.
- **Backend.**
  - A `bus_positions` cache (Redis or a short-lived table) keyed by route and departure time, keeping only the last 10 minutes.
  - `GET /api/v2/routes/{id}/live`.
- **What others see.** On the route page and at a stop: **"Live: about 6 min from Kasal (2 riders sharing)"**. The bus is shown only when 2 or more riders agree within 1 km, which protects privacy and filters out someone who marked the wrong bus.
- **Cost.** Tiny at current scale: small POSTs and a cache. No Google cost.
- **Prerequisite.** Enough regular users of the stop alert, otherwise it's empty most of the time.

---

## 7. Edge cases

| Case | What happens |
|---|---|
| Stop has no position | Time mode, with honest wording. Or "Drop a pin for your stop" on the map. |
| Estimated position (`route_neighbours`) | The final alert widens to 800 m, and the text says "approximately". |
| GPS off, or no fix for 2 min | Notification says "Waiting for GPS…". It switches to time mode after 5 min, and back when GPS returns. |
| Indoors or in a tunnel | Readings over 100 m accuracy are ignored, and the last good one is kept. |
| Wrong bus or wrong direction | If the distance to D keeps growing for 3 km, show "You seem to be going away from Malvan. Check you're on the right bus." |
| Two stops with the same name on the route | The alert is tied to the stop's id and serial number, not its name. |
| Battery saver kills the service | It restarts from the saved state when the app opens, and Option B could catch it later. On first use, show a one-time hint to allow the app in battery settings (Xiaomi, Oppo, Vivo). |
| Phone restarts | A boot receiver restarts the alert if it's still within its 4 hours. |
| Traveller sets the alert after passing the stop | Detected on the first reading: "You may have already passed Malvan." |
| Guest (not signed in) | Allowed. It uses no server, and it's a good reason to keep the app. |

---

## 8. Testing

- **Unit tests** for `engine.js`: warning distances on short and long gaps, projection onto the route, missed-stop detection, accuracy filtering.
- **Replaying recorded rides.** Record GPS traces on 3–4 real ST rides (a highway route, a village route, a ghat road), and replay them on the emulator with `adb emu geo fix` or a GPX file. Check that each alert fires at the right stop.
- **Real rides on the tablet or a phone**, with the screen locked and the phone on silent:
  - Kankavli → Malvan (long gaps).
  - Kudal → village stops (short gaps).
  - One ride where the stop has no position.
- **Phones known to kill services:** at least one Xiaomi or Oppo device.
- **Battery measurement** on a 1-hour ride.

---

## 9. Rollout and effort

| Phase | What | Effort |
|---|---|---|
| 1 | Backend: stop positions and position quality in the timetable payload | 0.5 day |
| 2 | Core alert: engine, foreground service, two alerts, arrival, Stop alert, saved state | 3 days |
| 3 | Route page live strip, "where am I", minutes left | 1 day |
| 4 | Time mode fallback, missed stop, wrong direction | 1 day |
| 5 | Translations, Play declaration video, real-ride testing | 1–1.5 days |
| **Core total** | | **about 6.5–7 days** |
| Add-ons 1–4 | Arrival card, alert from search, spoken alerts, missed-stop help | 2–3 days |
| Add-ons 5–8 | Share my ride, battery saver, fix this stop, delay reports | 4–6 days (7 and 8 need small backend parts) |
| TK-35 | Live bus position | 5–7 days, once there are riders |

**Measuring success:** alerts started per week, the share that end in "arrived" against "missed" or "cancelled", and the stops used most (to prioritise fixing their positions).
