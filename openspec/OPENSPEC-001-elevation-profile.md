# OPENSPEC-001: Elevation Profile & Grade Heatmap

## Metadata
- **Spec ID**: OPENSPEC-001
- **Title**: Elevation Profile & Grade Heatmap
- **Status**: Proposed
- **Target Batch Size**: <100 LOC per phase
- **Key Components**: `includes/elevation.php`, `api/elevation.php`, `assets/js/app.js`, `templates/app.php`

---

## 1. Overview & Motivation
Ghost Tracks currently generates 2D GPS street routes with distance and duration. Running through hilly neighborhoods (Prague Vinohrady, San Francisco) involves significant climbs that affect pacing and effort.

This spec introduces:
1. **Mapbox Terrain-RGB elevation queries** along any polyline.
2. **Key metrics**: total elevation gain (+Δz m), total descent (−Δz m), min/max altitude, segment slope gradients (%).
3. **Interactive SVG elevation graph** rendered inside the route drawer.
4. **Incline heatmap polyline** on Mapbox GL JS (green = flat <3%, yellow = moderate 3–7%, red = steep >7%).

---

## 2. API Contract

### `POST /api/elevation`
Enriches an array of `[lng, lat]` coordinates with elevation heights in meters.

#### Request Body
```json
{
  "coordinates": [
    [14.4378, 50.0755],
    [14.4382, 50.0760]
  ]
}
```

#### Response Body
```json
{
  "elevation_profile": [
    { "distance_km": 0.0, "elevation_m": 235.4, "grade_pct": 0.0 },
    { "distance_km": 0.35, "elevation_m": 252.1, "grade_pct": 4.77 }
  ],
  "gain_m": 48.5,
  "loss_m": 48.2,
  "min_m": 220.0,
  "max_m": 268.5,
  "max_grade_pct": 8.4,
  "avg_grade_pct": 3.2
}
```

---

## 3. Mathematical & Algorithmic Design

### 3.1 Elevation Query & Smoothing
For each coordinate `P_i = [lng_i, lat_i]`, query elevation `z_i` from Mapbox Tilequery:

```
URL = MAPBOX_BASE + "/v4/mapbox.mapbox-terrain-v2/tilequery/" + lng + "," + lat + ".json?layers=contour"
```

Apply a **3-point moving average** to remove high-frequency noise:

```
z_i^smooth = (z_{i-1} + 2*z_i + z_{i+1}) / 4
```

### 3.2 Grade & Gradient Calculation
For segment `i → i+1` with horizontal distance `d_i = haversine_km(P_i, P_{i+1})`:

```
grade_pct_i = (z_{i+1} - z_i) / (d_i × 1000) × 100
```

### 3.3 Heatmap Color Mapping
```
grade_pct < 3%    → #22c55e (green)   — flat / descending
3% ≤ grade < 7%   → #eab308 (yellow)  — moderate
grade_pct ≥ 7%    → #ef4444 (red)     — steep
```

---

## 4. Phased Atomic Implementation Plan

### Phase 1: Backend Service (`includes/elevation.php`) — ~55 LOC
```
- sample_elevation_profile(array $coords): array
- Batch tilequery with file-based caching (24h TTL).
- 3-point moving average smoothing.
- Computes gain_m, loss_m, min_m, max_m, grade_pct per segment.
- Returns structured elevation_profile array + summary metrics.
```

### Phase 2: Endpoint Controller (`api/elevation.php`) — ~25 LOC
```
- Validates request payload (coordinates array, max 200 points).
- Calls sample_elevation_profile().
- Returns structured JSON response.
- Error handling: 400 invalid, 502 Mapbox failure.
```

### Phase 3: Frontend SVG Elevation Component (`templates/app.php`) — ~45 LOC
```
- Inline SVG area chart bound to route.elevation_profile.
- Polyline path generated from distance_km × elevation_m scaled to viewBox.
- Hover tooltip: elevation (m) and distance along route (km).
- Badges: "+X m Gain" / "−Y m Loss" / "Max Z%".
```

### Phase 4: Mapbox Incline Heatmap Layer (`assets/js/app.js`) — ~35 LOC
```
- Transforms route GeoJSON into gradient LineString segments.
- Segments colored by grade_pct using case expressions.
- Adds 'incline-heatmap' layer to map with line-width 6.
- Visibility toggle in route drawer.
```

---

## 5. Verification & Test Plan

| Test | Input | Expected |
| :--- | :--- | :--- |
| Monotonically uphill polyline | Ascending coords | gain_m > 0, loss_m = 0 |
| Flat loop verification | Level coords | gain_m ≈ 0, loss_m ≈ 0 |
| Max gradient bounds | Steep coords | max_grade_pct within physical limits |
| SVG renders correctly | Valid profile data | Polyline path non-empty, viewBox correct |
| Heatmap color mapping | grade_pct = [2, 5, 9] | Colors = [green, yellow, red] |

- Unit tests in `tests/test_elevation.php`.
- Manual: load a hilly route (e.g., Prague Vinohrady) → verify SVG graph + heatmap render.
