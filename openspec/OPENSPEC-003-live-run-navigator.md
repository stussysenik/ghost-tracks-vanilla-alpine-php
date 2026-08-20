# OPENSPEC-003: Live GPS Turn-by-Turn Run Navigator

## Metadata
- **Spec ID**: OPENSPEC-003
- **Title**: Live GPS Turn-by-Turn Run Navigator
- **Status**: Proposed
- **Target Batch Size**: <100 LOC per phase
- **Key Components**: `assets/js/app.js`, `templates/app.php`, `assets/css/app.css`

---

## 1. Overview & Motivation
When runners take their phone on a run to execute a Ghost Track shape, they need real-time navigation. Wrong turns compromise shape integrity.

This spec introduces **Live Run Mode**:
1. **High-accuracy GPS tracking** via `navigator.geolocation.watchPosition`.
2. **Real-time runner marker** with compass heading puck on Mapbox.
3. **Off-route detection**: cross-track error to route polyline. If >35m off, triggers visual + haptic alert.
4. **Turn-by-turn waypoint cues**: auto-advances within 20m of each waypoint.
5. **Fullscreen HUD**: elapsed time, distance covered, remaining distance, average pace.
6. **Live breadcrumb trail**: records runner's actual GPS path alongside target shape.

---

## 2. Mathematical Design

### 2.1 Cross-Track Error (Off-Route Detection)
Given runner position `P = [lng, lat]` and route segment `A → B`:

1. Project `P` onto segment `AB`:
```
t = max(0, min(1, ((P−A)·(B−A)) / ‖B−A‖²))
Q = A + t(B−A)
```

2. Cross-track distance:
```
dist_off-route = min_i haversine_m(P, Q_i)
```

If `dist_off-route > 35m` → `isOffRoute = true`.

### 2.2 Waypoint Proximity Detection
For each waypoint `W_i`, advance cue index when:
```
haversine_m(runner_pos, W_i) < 20m
```

### 2.3 Pace Calculation
```
pace_min_km = elapsed_minutes / distance_covered_km
```

---

## 3. UI Layout

```
+-------------------------------------------------------------+
| [◀ Exit]           RUNNING: HEART SHAPE (5.2 km)      [⚙️]   |
+-------------------------------------------------------------+
|                                                             |
|   🧭 [ 120m → Turn Left on Na Švihance ]                    |
|                                                             |
|                        ▲ (You)                              |
|                       /                                     |
|                      / (Route Line)                         |
|                                                             |
+-------------------------------------------------------------+
| ⏱️ 14:32        📏 2.4 / 5.2 km       ⚡ 5:18 /km          |
+-------------------------------------------------------------+
```

---

## 4. Phased Atomic Implementation Plan

### Phase 1: Geolocation Watcher & Math Utilities (`assets/js/app.js`) — ~65 LOC
```
- startLiveTracking(): navigator.geolocation.watchPosition with enableHighAccuracy.
- stopLiveTracking(): clears watch handle.
- crossTrackDistance(point, segments): projects point onto polyline, returns min distance.
- waypointProximityIndex(pos, waypoints, currentIndex): returns next index if within 20m.
- haversine_m(a, b): returns meters between two [lng,lat] points.
```

### Phase 2: Live Navigation HUD (`templates/app.php`) — ~60 LOC
```
- Fullscreen overlay: x-show="isLiveRunning" with glass-morphism styling.
- Turn banner: current instruction + distance to next waypoint.
- Bottom stats dock: elapsed timer (mm:ss), distance (covered/total km), pace (min/km).
- Progress bar: covered/total distance visual indicator.
- Off-route warning banner: red pulse animation when isOffRoute.
```

### Phase 3: Mapbox Follow-Me Camera (`assets/js/app.js`) — ~45 LOC
```
- Dynamic camera: map.easeTo({ center: userPos, zoom: 17, bearing: heading }).
- Runner marker: custom HTML element with compass rotation.
- Breadcrumb trail: 'breadcrumb' LineString source updated with GPS fixes.
- Route dimming: reduce route line opacity when off-route for contrast.
```

### Phase 4: CSS & Haptic Feedback (`assets/css/app.css`) — ~30 LOC
```
- Fullscreen HUD overlay with safe-area insets.
- Off-route pulse animation (@keyframes pulse-red).
- HUD glass backdrop-blur, responsive layout for landscape orientation.
- navigator.vibrate([200, 100, 200]) on off-route event.
```

---

## 5. Verification & Test Plan

| Test | Input | Expected |
| :--- | :--- | :--- |
| Off-route trigger | GPS fix 40m from route | isOffRoute = true, warning displayed |
| On-route state | GPS fix 10m from route | isOffRoute = false |
| Waypoint advance | Runner within 20m of waypoint | Cue index increments, instruction updates |
| Pace calculation | 14:32 elapsed, 2.4 km | Pace = 5:57/km displayed |
| Timer accuracy | 65 seconds elapsed | Display shows 01:05 |
| Breadcrumb trail | Stream of GPS fixes | LineString grows on map |

- Unit tests in `tests/test_live_navigator.php` with mock GPS coordinate streams.
- E2E: simulate GPS walk along a shape → verify all cues fire → verify off-route on deliberate detour.
