# OPENSPEC-004: Garmin TCX & Strava Route Sync

## Metadata
- **Spec ID**: OPENSPEC-004
- **Title**: Garmin TCX & Strava Route Sync
- **Status**: Proposed
- **Target Batch Size**: <100 LOC per phase
- **Key Components**: `api/export-tcx.php`, `api/strava-auth.php`, `assets/js/app.js`

---

## 1. Overview & Motivation
Currently, runners download a `.gpx` file and manually upload to their watch or fitness app. This spec introduces **direct synchronization** with Strava Routes and **Garmin TCX export** with embedded course points (turn cues).

Key features:
1. **Garmin TCX 2.0 XML** generator with `<CoursePoint>` turn cues.
2. **Strava OAuth 2.0** direct route sync — appears on Garmin/Wahoo/Apple Watch automatically.
3. **One-click watch upload** integration from the route drawer.
4. **Cross-track error algorithm** reuse from OPENSPEC-003 for off-route detection.
5. **Automatic waypoint cue progression** within 20m.

---

## 2. Technical Specifications

### 2.1 Garmin TCX Export (`POST /api/export-tcx`)
TCX 2.0 supports native `<CoursePoint>` definitions with turn directions:

```xml
<CoursePoint>
  <Name>Turn left</Name>
  <Time>2026-08-18T03:50:00Z</Time>
  <Position>
    <LatitudeDegrees>50.0755</LatitudeDegrees>
    <LongitudeDegrees>14.4378</LongitudeDegrees>
  </Position>
  <PointType>Left</PointType>
  <Notes>Turn left on Korunní</Notes>
</CoursePoint>
```

### 2.2 Strava Routes API Integration
1. **OAuth Flow**:
   - `GET /api/strava/connect`: redirects to Strava OAuth (`activity:write`, `read`).
   - `GET /api/strava/callback`: exchanges auth code for refresh token, stores in HTTP-only cookie.
2. **Direct Route Creation**:
   - `POST /api/strava/create-route`: uploads polyline to Strava `/api/v3/routes`.

---

## 3. Phased Atomic Implementation Plan

### Phase 1: Garmin TCX Generator (`includes/tcx.php`) — ~55 LOC
```
- generate_tcx_xml(string $name, array $coords, array $waypoints): string
- Builds TCX 2.0 XML with <Course> root, <Lap>, <Track>, <Trackpoint> per coordinate.
- Embeds <CoursePoint> per waypoint with PointType (Left/Right/Straight/Generic).
- Uses SimpleXMLElement for construction.
- Returns XML string.
```

### Phase 2: TCX API Endpoint (`api/export-tcx.php`) — ~25 LOC
```
- Accepts POST with { name, coordinates, waypoints }.
- Calls generate_tcx_xml().
- Content-Type: application/vnd.garmin.tcx+xml.
- Content-Disposition: attachment; filename="route.tcx".
- Outputs XML directly.
```

### Phase 3: Strava OAuth Controller (`api/strava-auth.php`) — ~60 LOC
```
- connect(): builds Strava OAuth URL with client_id, redirect_uri, scope.
- callback(): exchanges code for token, stores access+refresh in HTTP-only cookie.
- refresh(): uses refresh_token to get new access_token when expired.
- create-route(): POST to Strava /api/v3/routes with polyline, name, description.
- Error handling: 401 re-auth, 429 rate limit, 502 Strava unavailable.
```

### Phase 4: UI Sync Modal (`templates/app.php` & `assets/js/app.js`) — ~45 LOC
```
- Route drawer: add "Send to Garmin" and "Upload to Strava" buttons.
- Garmin: triggers POST /api/export-tcx → downloads .tcx file.
- Strava: opens OAuth popup → on success, POST /api/strava/create-route.
- Success toast: "Route synced to Strava!" with link.
- Token status indicator: shows connected/disconnected state.
```

---

## 4. Verification & Test Plan

| Test | Input | Expected |
| :--- | :--- | :--- |
| TCX XML validity | Route with 5 waypoints | Valid TCX 2.0, all CoursePoints present |
| TCX download | POST export-tcx | File downloads with .tcx extension |
| OAuth redirect | GET /api/strava/connect | Redirects to Strava authorize URL |
| Token exchange | Valid auth code | Access+refresh tokens stored |
| Route upload | Valid polyline | Strava route created, ID returned |
| Token expiry | Expired access_token | Auto-refresh via refresh_token |
| UI buttons | Route loaded | Both buttons visible, clickable |

- Unit tests in `tests/test_tcx_export.php`: XML schema validation, waypoint mapping.
- Mock Strava API responses for OAuth and route creation tests.
- Manual: connect Strava account → upload route → verify appears in Strava dashboard.
