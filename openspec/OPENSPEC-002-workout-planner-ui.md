# OPENSPEC-002: Multi-Run Weekly Training Plan UI

## Metadata
- **Spec ID**: OPENSPEC-002
- **Title**: Multi-Run Weekly Training Plan UI
- **Status**: Proposed
- **Target Batch Size**: <100 LOC per phase
- **Key Components**: `templates/app.php`, `assets/js/app.js`, `api/plan.php`

---

## 1. Overview & Motivation
The backend endpoint `POST /api/plan` already supports multi-run training plan generation (1–7 runs with per-run shape themes, distances, target paces). The frontend currently only renders single-run panels.

This spec defines the **Workout Plan Builder** frontend:
1. A new `📅 Plan` mode tab in the top switcher bar.
2. **Weekly schedule builder**: Monday–Sunday with toggleable runs, per-run shape, distance, and pace.
3. **Multi-route map rendering**: all planned runs displayed simultaneously with hue color-coding.
4. **Summary card**: weekly total volume (km), estimated training hours, and one-click calendar export (.ics).

---

## 2. Component Hierarchy

```
📅 Plan Mode Tab
├── Plan Config Card
│   ├── Anchor Location Picker
│   ├── Day Run List (Mon–Sun)
│   │   ├── Run Theme (heart, star, cat, etc.)
│   │   ├── Target Distance (km) slider
│   │   └── Target Pace (min/km) input
│   └── Generate Weekly Plan Button
│       └── POST /api/plan
└── Plan Overview Panel
    ├── Multi-layer Map Rendering
    ├── Weekly Volume Totals
    └── Export All (.ics)
```

---

## 3. Alpine.js State Additions

```javascript
// Plan Mode State (added to ghostTracks())
planName: 'My Weekly Route Art',
planDays: [
    { day: 'Mon', theme: 'heart', distance_km: 5, pace: 5.5, active: true },
    { day: 'Wed', theme: 'star', distance_km: 6, pace: 5.0, active: true },
    { day: 'Sat', theme: 'cat', distance_km: 10, pace: 5.5, active: true }
],
isPlanning: false,
planResponse: null,
activePlanRunIndex: 0
```

---

## 4. Phased Atomic Implementation Plan

### Phase 1: Mode Switcher & Plan Builder Form (`templates/app.php`) — ~75 LOC
```
- Add '📅 Plan' tab to #mode-switcher with x-show="mode === 'plan'".
- Render day selector list (Mon–Sun) with toggle checkbox per day.
- Per active day: theme dropdown, distance slider (1–21 km), pace input (3–8 min/km).
- Generate button: disabled if no active days or missing anchor.
- Plan name text input.
```

### Phase 2: Client-side Planner Controller (`assets/js/app.js`) — ~65 LOC
```
- generatePlan(): constructs PlanSpec payload from planDays.
- Calls POST /api/plan with { name, anchor, runs: [...] }.
- Handles 422 validation errors, maps issues to day inputs.
- On success: stores response in planResponse, switches to overview.
- Persists to sessionStorage['ghost-tracks-plan'].
```

### Phase 3: Multi-Route Mapbox Layering (`assets/js/app.js`) — ~55 LOC
```
- Adds 'plan-routes' source: FeatureCollection of LineStrings.
- Each run gets a distinctive hue: [#3b82f6, #8b5cf6, #ec4899, #f59e0b, #10b981, #06b6d4, #f97316].
- 'plan-routes-line' layer: line-width 4, color from feature property.
- Click day card → highlight corresponding polyline (line-width 7, others dimmed).
```

### Phase 4: Weekly Summary & Calendar Export (`api/export-plan-ics.php`) — ~45 LOC
```
- Accepts planResponse JSON with run dates, distances, paces.
- Generates RFC 5545 .ics file with VEVENT per run.
- Each event: SUMMARY, DTSTART, DTEND, DESCRIPTION with deep link.
- Content-Type: text/calendar; Content-Disposition: attachment.
```

---

## 5. Verification & Test Plan

| Test | Input | Expected |
| :--- | :--- | :--- |
| Plan serialization | 3 active days | POST payload matches PlanSpec schema |
| Missing anchor | No location set | Validation error, prevent submit |
| Multi-route rendering | 3+ runs | All polylines visible, no WebGL context loss |
| Weekly volume calc | 5+6+10 km runs | Total = 21 km displayed |
| Calendar export | Valid plan | .ics file downloads with correct events |
| Session restore | Page reload | planDays and planResponse restored from sessionStorage |

- E2E: create 3-run plan → verify map layers → export .ics → reopen in calendar app.
