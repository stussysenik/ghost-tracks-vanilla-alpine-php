# 👻 Ghost Tracks

**Discover hidden shapes in city streets. Run art.**

Ghost Tracks is a GPS route planner that treats city maps as a canvas. You describe a shape — a heart, a star, a letter, a cat — and Ghost Tracks routes you through real streets to trace it. Then you run it, share it, and export it as GPX.

Built with **vanilla PHP**, **Alpine.js**, **UnoCSS + Tachyons**, and **jQuery** — zero frameworks, zero build step, zero npm install. Just open it and run.

---

## The Idea

Every city has shapes hiding in its street grid. A loop that looks like a heart. A zigzag that forms a star. A winding path that spells a letter. Ghost Tracks finds them.

You pick an area. You say *"a heart shape"* or *"letter M"* or *"a cat"*. The app generates control points for that shape, routes them through real streets via the Mapbox Directions API, grades the result with a **route contract** (loop closed? distance on target? how much did you retrace?), and drops it on the map ready to run.

No AI subscription. No heavyweight stack. Just fast, deterministic shape math and clean map logic.

---

## Tech Stack

| Layer | Choice | Why |
|-------|--------|-----|
| **Backend** | Vanilla PHP 8.1+ | Front-controller pattern, no framework overhead. One `index.php` routes everything. |
| **Reactivity** | Alpine.js 3.14 | `x-data`, `x-show`, `x-model`, `x-for` — declarative state in HTML. No build step. |
| **Styling** | UnoCSS Runtime + Tachyons 4.12 | Utility-first design system. UnoCSS for arbitrary values, Tachyons for the full spacing/color/typography scale. |
| **AJAX/DOM** | jQuery 3.7 | Cleaner than fetch for this use case. Debounced search, outside-click dismissal, blob downloads. |
| **Maps** | Mapbox GL JS 3.18 | Vector tiles, fly-to animations, custom markers, GeoJSON line layers. |
| **Build** | None | All dependencies load from CDN. `composer start` and you're live. |

### Why No Build Step?

This project is optimized for **speed of development** and **ease of deployment**. The entire app runs on any PHP 8.1+ host with URL rewriting. No `node_modules`, no webpack, no Vite. The "build" is just opening a browser.

---

## Quick Start

```bash
cd ~/Desktop/ghost-tracks-vanilla-alpine-php
composer start
# → http://localhost:8080
```

Or with PHP directly:

```bash
php -S localhost:8080
```

That's it. No `.env`, no migrations, no `npm install`.

---

## Architecture

```
ghost-tracks-vanilla-alpine-php/
├── index.php                  ← Front controller (router + SPA shell)
├── .htaccess                  ← URL rewriting to index.php
├── composer.json              ← PHP metadata, start script
├── includes/
│   ├── bootstrap.php          ← Config, helpers, shape math, Mapbox proxy, GPX gen, route contract
│   └── shapes.php             ← Shape templates, description→shape mapping, idea generation
├── api/
│   ├── generate.php           ← POST — generate shape ideas for an area
│   ├── describe.php           ← POST — describe a shape → routed route + contract
│   ├── area-check.php         ← POST — street density gate via Mapbox Tilequery
│   ├── geocode.php            ← GET — forward geocoding proxy
│   ├── reverse-geocode.php    ← GET — reverse geocoding proxy
│   ├── plan.php               ← POST — multi-run workout plan validation + routing
│   ├── billing.php            ← GET — billing status (demo: always licensed)
│   └── export-gpx.php         ← POST — GPX file generation & download
├── assets/
│   ├── css/app.css            ← Glass morphism, markers, safe areas, scrollbar
│   └── js/app.js              ← Alpine.js component (map, state, routing, contract)
├── templates/
│   └── app.php                ← Single-page app shell
└── openspec/
    └── SPEC.md                ← Full specification document
```

### Request Flow

```
Browser → index.php → /api/*.php → Mapbox API → JSON response
                  ↘ templates/app.php (SPA shell for non-API routes)
```

All API endpoints are standalone PHP files that echo JSON. The front controller routes `/api/*` requests to the matching file, and everything else renders the Alpine.js SPA.

---

## Shape Generation Pipeline

The core of Ghost Tracks. Here's how a description becomes a runnable route:

```
"a heart shape"
    ↓
description_to_shape_key() — keyword matching
    ↓
shape_control_points() — parametric equations (64 points)
    ↓
resample_polyline() — arc-length parameterization to ≤20 waypoints
    ↓
mapbox_directions() — route through real streets (walking profile)
    ↓
compute_route_contract() — grade the result
    ↓
JSON response with coordinates, distance, duration, waypoints, badges
```

### Shape Templates

Each shape is defined parametrically — no LLM needed:

| Shape | Equation | Closed? |
|-------|----------|---------|
| **Heart** | `x = 16sin³(t)`, `y = 13cos(t) - 5cos(2t) - 2cos(3t) - cos(4t)` | ✅ |
| **Star** | 10-point alternating radius (100% / 38%) at 36° intervals | ✅ |
| **Circle** | Uniform radius at 2π/n intervals | ✅ |
| **Letter M** | 7 hand-placed control points forming the letter | ❌ |
| **Cat** | Radius modulated by `cos(3t)` for ear-like protrusions | ✅ |
| **Spiral** | Radius increases linearly over 4π rotation | ❌ |

### Control Point Pipeline

1. **Generate** 64 parametric points centered at the selected coordinate
2. **Scale** to target radius: `radiusKm = targetDistance / (2π)`
3. **Resample** to ≤20 evenly-spaced points using arc-length parameterization (Mapbox Directions API limit is 25 waypoints)
4. **Route** through Mapbox Directions API (`mapbox/walking` profile)
5. **Fallback** to raw control points if Mapbox fails

### Why Deterministic Templates?

The original concept used an LLM (Cerebras Gemma) for text→shape mapping. This version replaces that with keyword matching and parametric equations. The result is:

- **Zero API cost** — no LLM calls, no API keys to manage
- **Instant generation** — shape math is microseconds, not seconds
- **Deterministic** — same input always produces same output
- **Offline-capable** — the shape generation works without internet (only Mapbox routing needs connectivity)

The `description_to_shape_key()` function in `shapes.php` is the "LLM-lite" — a keyword map that routes descriptions to shape templates. It's intentionally simple and easy to extend.

---

## Route Contract

The route contract is the **map logic validator** — it grades whether the routed shape is actually runnable. Ported from `route-contract.ts`:

```php
compute_route_contract(float $distanceKm, ?float $targetDistanceKm, array $coords, bool $shapeIsClosed): array
```

### Grading Criteria

| Field | Logic | Badge Tone |
|-------|-------|------------|
| **`is_loop`** | `haversine(first, last) < distance_km * 0.05` — route returns to start within 5% of total distance | good / bad |
| **`best_effort`** | `|actual - target| / target > 0.15` — actual distance >15% off target | warn |
| **`repeat_ratio`** | Fraction of segments retracing prior ground (within 50m threshold) | good ≤25% / warn ≤40% / bad >40% |
| **`shape_is_closed`** | Whether the shape is *meant* to be a loop (heart, star, circle, cat) vs. open (letter M, spiral) | neutral |

### Badge Rendering

Badges are rendered in the route panel with color-coded tones:

- **good** (green) — loop closed, on target, low retrace
- **warn** (yellow) — best effort distance, moderate retrace
- **bad** (red) — loop failed, high retrace
- **neutral** — informational (point-to-point shapes)

---

## API Reference

### POST `/api/generate`
Generate shape route ideas for a selected area.

```json
// Request
{ "center": { "lng": 14.4378, "lat": 50.0755 }, "area_name": "Prague", "count": 3 }

// Response
{ "ideas": [/* ShapeIdea */], "neighborhood": "Prague", "bbox": {/*...*/} }
```

### POST `/api/describe`
Generate a routed shape from a text description.

```json
// Request
{ "description": "a heart shape", "center": { "lng": 14.4378, "lat": 50.0755 }, "target_distance_km": 5 }

// Response
{ "shape": {/*...*/}, "routed_coordinates": [[lng,lat],...], "distance_km": 5.2, "duration_minutes": 62, "waypoints": [{ "index": 1, "lng": 14.43, "lat": 50.07, "instruction": "Start here" }], "similarity_score": 82, "target_distance_km": 5, "best_effort": false, "repeat_ratio": 0.12, "is_loop": true, "shape_is_closed": true, "neighborhood": "Prague", "bbox": {/*...*/}, "alternative_neighborhoods": ["Vinohrady", "Karlín", "Smíchov"] }
```

### POST `/api/area/check`
Check street density for a dropped pin via Mapbox Tilequery.

```json
// Request
{ "center": { "lng": 14.4378, "lat": 50.0755 }, "target_distance_km": 5 }

// Response
{ "ok": true, "bbox": {/*...*/}, "way_count": 47, "message": "Good street density (47 roads nearby)" }
```

### POST `/api/plan`
Validate a workout plan and route each run.

```json
// Request
{ "name": "Morning Shapes", "anchor": { "lng": 14.4378, "lat": 50.0755, "label": "Prague" }, "runs": [{ "theme": "a heart", "target_distance_km": 5 }, { "theme": "a star", "target_distance_km": 4 }] }

// Response
{ "name": "Morning Shapes", "anchor": {/*...*/}, "runs": [/* PlannedRun */], "failed": [] }
```

### GET `/api/geocode?q=...&limit=5`
Forward geocoding via Mapbox.

### GET `/api/reverse-geocode?lng=...&lat=...`
Reverse geocoding via Mapbox.

### POST `/api/export-gpx`
Generate and download a GPX 1.1 file.

```json
// Request
{ "name": "Heart of the City", "coordinates": [[14.43, 50.07], [14.44, 50.08]] }

// Response
// GPX 1.1 XML file (binary download)
```

### GET `/api/billing/status`
Billing status. Demo mode — always returns licensed.

```json
{ "licensed": true, "remaining": 99 }
```

---

## Session Persistence

The last generated route is saved to `sessionStorage` and restored on page reload. No backend session needed — the API is fully stateless. The route contract fields are validated before restoration to ensure data integrity.

---

## Key Design Decisions

### D1: Vanilla PHP, Zero Framework
Front controller pattern. All requests route through `index.php`. API endpoints are standalone PHP files. No Composer dependencies — uses only `SimpleXMLElement` for GPX generation. `bootstrap.php` holds all shared logic.

### D2: Shape Generation is Template-Based
No LLM. Keyword matching maps descriptions to parametric shape templates. Six shapes, each generated procedurally. Deterministic, instant, free.

### D3: Route Contract as Map Logic Validator
Every route is graded. Loop closure, distance target, repeat ratio — all computed and surfaced as badges. This is the difference between a pretty line on a map and a *runnable* route.

### D4: Alpine.js for State + Reactivity
Single `x-data="ghostTracks()"` component. `x-show`/`x-transition` for panels, `x-model` for inputs, `x-for` for lists, `x-init` for map initialization. Declarative, no virtual DOM, no build.

### D5: jQuery for AJAX + DOM
`$.ajax()` for all API calls. `$.get()` for geocoding. `$(document).on('click')` for outside-click dismissal. Debounced search via `@input.debounce.300ms`.

### D6: UnoCSS + Tachyons
UnoCSS runtime via CDN for arbitrary utility classes. Tachyons for the full design system. Custom CSS only for glass morphism, markers, safe areas, and Mapbox popup overrides.

---

## Dependencies (CDN, Zero Install)

| Library | Version | Purpose |
|---------|---------|---------|
| Mapbox GL JS | 3.18.1 | Interactive maps |
| jQuery | 3.7.1 | AJAX + DOM manipulation |
| Alpine.js | 3.14.3 | Reactive state |
| UnoCSS Runtime | 0.62.3 | Utility CSS |
| Tachyons | 4.12.0 | Design system |

---

## Configuration

The Mapbox access token is defined in two places (they must match):

- `includes/bootstrap.php` — `define('MAPBOX_TOKEN', '...')` (PHP backend)
- `assets/js/app.js` — `const MAPBOX_TOKEN = '...'` (frontend Mapbox GL JS)

To use your own token, replace both. Get a free token at [mapbox.com](https://mapbox.com).

---

## Deployment

Any PHP 8.1+ host with URL rewriting:

```bash
# Upload the entire directory to your host
# Ensure .htaccess is respected (Apache) or configure equivalent rewriting

# For Apache: works out of the box with mod_rewrite
# For Nginx: try_files $uri $uri/ /index.php?$query_string
```

Or run locally:

```bash
composer start
```

---

## Development Ethos

This project is built in the spirit of **levels.io** — ship fast, validate map logic, optimize for the kinds of generations that matter. The stack is intentionally minimal:

- No build step means no build step problems
- No framework means no framework upgrades
- No LLM means no LLM costs
- Vanilla everything means anyone can read and modify the entire codebase in an afternoon

The product is there. The shapes route. The contract validates. The GPX exports. Ship it.

---

## License

MIT — run anywhere, build anything.
