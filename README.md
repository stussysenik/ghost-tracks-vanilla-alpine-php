# Ghost Tracks (vanilla Alpine + PHP)

Framework-free Ghost Tracks turns a typed shape into a street-routed, runnable GPX.

**Reviewed 2026-11-27** · 2026-08-20 → 2026-08-20 · 1 commit

- **What it is** — PHP front controller with Alpine.js state, parametric shape templates, Mapbox routing, and GPX download
- **Focus** — Prove the shape-to-route logic without npm, a bundler, or an LLM bill
- **Learning outcome** — Read the whole pipeline — keywords, equations, waypoints, badges — in a single pass
- **Innovation** — Six parametric equations replace the text generator, so a description maps to a shape deterministically at zero cost
- **Build** — one-day build, 1 commit

## Screenshots / evidence

No captured visual surface — CDN-only PHP app with no committed screenshots

## Run

```bash
cd ~/Desktop/ghost-tracks-vanilla-alpine-php
composer start
php -S localhost:8080
```

## Details

Route contract checks loop closure within 5% of distance, flags a >15% target miss, and scores retraced segments; the Mapbox token must match in `includes/bootstrap.php` and `assets/js/app.js`
