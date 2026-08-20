# Ghost Tracks — Vanilla PHP + Alpine.js Specification

## Overview
Ghost Tracks is a GPS route planner that treats city maps as art. Users discover
hidden shapes (hearts, stars, letters, animals) formed by real street networks,
then run them and share.

This is a complete reimplementation using **vanilla PHP** (backend), **Alpine.js**
(reactivity), **UnoCSS + Tachyons** (styling), and **jQuery** (AJAX/DOM) —
mimicking the fast-development ethos of levels.io.

## Architecture

```
ghost-tracks-vanilla-alpine-php/
├── index.php              ← Front controller (router)
├── .htaccess              ← URL rewriting
├── composer.json          ← PHP project metadata
├── includes/
│   ├── bootstrap.php      ← Config, helpers, shape math, Mapbox proxy, GPX gen
│   └── shapes.php         ← Shape templates, description→shape mapping
├── api/
│   ├── generate.php       ← POST — generate shape ideas for an area
│   ├── describe.php       ← POST — describe a shape → routed route + contract
│   ├── area-check.php     ← POST — street density gate via Mapbox Tilequery
│   ├── geocode.php        ← GET — forward geocoding proxy
│   ├── reverse-geocode.php← GET — reverse geocoding proxy
│   ├── plan.php           ← POST — workout plan validation + multi-run routing
│   ├── billing.php        ← GET — billing status (demo: always licensed)
│   └── export-gpx.php     ← POST — GPX file generation & download
├── assets/
│   ├── css/app.css        ← Custom styles (glass morphism, markers, etc.)
│   └── js/app.js          ← Alpine.js component (map, state, routing, contract)
├── templates/
│   └── app.php            ← Single-page app shell
└── openspec/
    └── SPEC.md            ← This file
```

## Key Design Decisions

### D1: Vanilla PHP, zero framework
- Front controller pattern: all requests route through `index.php`
- API endpoints are standalone PHP files that echo JSON
- No Composer dependencies — uses only `SimpleXMLElement` for GPX generation
- `bootstrap.php` holds all shared logic: haversine, resampling, shape geometry,
  Mapbox API proxying, route contract computation, GPX generation

### D2: Shape generation is template-based (deterministic)
The original used an LLM (Cerebras Gemma) for text→shape. This version uses:
- Keyword matching: `description_to_shape_key()` maps descriptions to shape templates
- 6 shape templates: heart, star, circle, letter-m, cat, spiral
- Each is generated procedurally as control points using parametric equations
- Control points are resampled to ≤20 waypoints (Mapbox limit) and routed via
  the Mapbox Directions API (walking profile)

### D3: Route contract — the map logic validator
Ported directly from `route-contract.ts`:
- **Loop closure**: `is_loop` checks if the route returns to start (within 5% of total distance)
- **Distance target**: `best_effort` flagged when actual distance >15% off target
- **Repeat ratio**: fraction of segments retracing prior ground (haversine proximity)
- **Shape closed flag**: distinguishes "meant to be open" (letter M) from "failed loop" (circle)
- Badges rendered with tones: good/warn/bad/neutral

### D4: Alpine.js for state + reactivity
- Single `x-data="ghostTracks()"` component on the root
- `x-show` / `x-transition` for panels and toasts
- `x-model` for form inputs (search, description, distance slider)
- `x-for` / `<template>` for lists (ideas, waypoints, badges, toasts)
- `x-init` for map initialization and route restoration

### D5: jQuery for AJAX + DOM
- `$.ajax()` for all API calls (cleaner than fetch for this use case)
- `$.get()` for geocoding endpoints
- `$(document).on('click')` for outside-click dismissal
- Debounced search via `$.get` in `@input.debounce.300ms`

### D6: UnoCSS + Tachyons
- UnoCSS runtime via CDN for utility classes
- Tachyons CSS for the full design system (spacing, colors, typography)
- Custom CSS only for: glass morphism, waypoint markers, area pin, safe areas,
  scrollbar styling, and UnoCSS custom property overrides

## API Contract

### POST /api/generate
```
Request:  { center: {lng, lat}, area_name?, target_distance_km?, count? }
Response: { ideas: ShapeIdea[], neighborhood: string, bbox: {min_lng, min_lat, max_lng, max_lat} }
```

### POST /api/describe
```
Request:  { description: string, center?, area_name?, target_distance_km? }
Response: DescribeResponse (shape, neighborhood, bbox, similarity_score,
          routed_coordinates, distance_km, duration_minutes, waypoints,
          alternative_neighborhoods, + RouteContract fields)
```

### POST /api/area/check
```
Request:  { center: {lng, lat}, target_distance_km }
Response: { ok: bool, bbox, way_count, message }
```

### POST /api/plan
```
Request:  PlanSpec { name?, anchor: {lng,lat,label}, runs: [{theme, target_distance_km?, target_pace_min_per_km?, target_elevation_gain_m?}] }
Response: PlanResponse { name?, anchor, runs: PlannedRun[], failed: FailedRun[] }
```

### GET /api/geocode?q=...
```
Response: { results: [{lng, lat, label}] }
```

### GET /api/reverse-geocode?lng=...&lat=...
```
Response: { label: string }
```

### POST /api/export-gpx
```
Request:  { name: string, coordinates: [[lng,lat],...] }
Response: GPX 1.1 XML file (binary download)
```

### GET /api/billing/status
```
Response: { licensed: true, remaining: 99 }
```

## Map Logic Validation

### Shape Geometry
Each shape is defined parametrically:
- **Heart**: `x = 16sin³(t)`, `y = 13cos(t) - 5cos(2t) - 2cos(3t) - cos(4t)`
- **Star**: 10-point alternating radius (100% / 38%) at 36° intervals
- **Circle**: uniform radius at 2π/n intervals
- **Letter M**: 7 hand-placed control points forming the letter
- **Cat**: radius modulated by `cos(3t)` for ear-like protrusions
- **Spiral**: radius increases linearly over 4π rotation

### Control Point Pipeline
1. Generate N=64 parametric points centered at (lng, lat)
2. Scale to target radius: `radiusKm = targetDistance / (2π)`
3. Resample to ≤20 evenly-spaced points (arc-length parameterization)
4. Route through Mapbox Directions API (mapbox/walking profile)
5. If Mapbox fails, fall back to raw control points

### Route Contract Grading
```
repeat_ratio = count(points within 50m of a prior point) / (total - 2)
is_loop      = haversine(first, last) < distance_km * 0.05
best_effort  = |actual - target| / target > 0.15
```

### Distance Computation
Haversine formula on each polyline segment:
```
R = 6371 km
a = sin²(Δlat/2) + cos(lat₁)·cos(lat₂)·sin²(Δlng/2)
d = 2R·atan2(√a, √(1−a))
```

## Running Locally

```bash
cd ~/Desktop/ghost-tracks-vanilla-alpine-php
php -S localhost:8080
# Open http://localhost:8080
```

Or with Composer:
```bash
composer start
```

## Dependencies (CDN, zero install)
- Mapbox GL JS 3.18.1 (maps)
- jQuery 3.7.1 (AJAX/DOM)
- Alpine.js 3.14.3 (reactivity)
- UnoCSS Runtime 0.62.3 (utility CSS)
- Tachyons 4.12.0 (design system)

## Session Persistence
- Last generated route saved to `sessionStorage`
- Restored on page reload (with contract fields validated before restore)
- No backend session needed — fully stateless API
