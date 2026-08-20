/**
 * Phase 6: Frontend Alpine.js Component & State Machine Tests
 * Evaluates frontend reactive state, badge computation, and persistence logic.
 */

const fs = require('fs');
const path = require('path');

let passed = 0;
let failed = 0;

function assert_test(name, condition, details) {
    if (condition) {
        console.log(`  \x1b[32m✔\x1b[0m ${name}`);
        passed++;
    } else {
        console.log(`  \x1b[31m✖\x1b[0m ${name}${details ? ` - ${details}` : ''}`);
        failed++;
    }
}

console.log('\n\x1b[1;34m=== Phase 6: Frontend Alpine.js & Contract Badges Tests ===\x1b[0m');

// Load app.js into sandbox environment
const appJsPath = path.resolve(__dirname, '../assets/js/app.js');
const appJsCode = fs.readFileSync(appJsPath, 'utf8');

// Mock browser globals
const mockStorage = {};
global.sessionStorage = {
    getItem: (k) => mockStorage[k] || null,
    setItem: (k, v) => { mockStorage[k] = String(v); },
    removeItem: (k) => { delete mockStorage[k]; }
};

global.document = {
    createElement: () => ({ style: {}, appendChild: () => {}, removeChild: () => {} }),
    body: { appendChild: () => {}, removeChild: () => {} }
};

global.URL = {
    createObjectURL: () => 'blob:mock-url',
    revokeObjectURL: () => {}
};

global.$ = () => ({
    closest: () => ({ length: 0 }),
    length: 0
});

global.mapboxgl = {
    accessToken: '',
    Map: function() {
        this.addControl = () => {};
        this.on = () => {};
        this.getSource = () => null;
        this.addSource = () => {};
        this.addLayer = () => {};
        this.flyTo = () => {};
        this.fitBounds = () => {};
    },
    NavigationControl: function() {},
    ScaleControl: function() {},
    Marker: function() {
        this.setLngLat = () => this;
        this.setPopup = () => this;
        this.addTo = () => this;
        this.remove = () => {};
    },
    Popup: function() {
        this.setText = () => this;
    }
};

// Evaluate app.js
eval(appJsCode);

// 1. Instantiation
const app = ghostTracks();
assert_test("Alpine ghostTracks() component instantiates with initial state", typeof app === 'object' && app.mode === 'generate');
assert_test("Default suggest chips are present", Array.isArray(app.suggestChips) && app.suggestChips.length >= 5);

// 2. Mode switching
app.setMode('describe');
assert_test("setMode('describe') changes active mode", app.mode === 'describe');
app.setMode('generate');
assert_test("setMode('generate') switches back", app.mode === 'generate');

// 3. Route Badges Logic - Closed Loop on target
app.route = {
    shape_is_closed: true,
    is_loop: true,
    target_distance_km: 5.0,
    distance_km: 5.1,
    best_effort: false,
    repeat_ratio: 0.05
};
let badges = app.routeBadges();
assert_test("Generates 3 contract badges for closed route", badges.length === 3);

let loopBadge = badges.find(b => b.testid === 'badge-loop');
assert_test("Closed loop badge has tone='good' and label='Loop closed'", loopBadge && loopBadge.tone === 'good' && loopBadge.label === 'Loop closed');

let distBadge = badges.find(b => b.testid === 'badge-distance');
assert_test("On-target distance badge has tone='good'", distBadge && distBadge.tone === 'good');

let repeatBadge = badges.find(b => b.testid === 'badge-repeat');
assert_test("Low repeat ratio (<25%) has tone='good'", repeatBadge && repeatBadge.tone === 'good');

// 4. Route Badges Logic - Open Shape (Point to Point) with High Repeat Ratio
app.route = {
    shape_is_closed: false,
    is_loop: false,
    target_distance_km: 10.0,
    distance_km: 14.0,
    best_effort: true,
    repeat_ratio: 0.45
};
badges = app.routeBadges();
loopBadge = badges.find(b => b.testid === 'badge-loop');
assert_test("Open shape produces 'Point to point' with neutral tone", loopBadge && loopBadge.tone === 'neutral' && loopBadge.label === 'Point to point');

distBadge = badges.find(b => b.testid === 'badge-distance');
assert_test("Deviated distance produces best_effort warn badge", distBadge && distBadge.tone === 'warn');

repeatBadge = badges.find(b => b.testid === 'badge-repeat');
assert_test("High repeat ratio (>40%) produces bad tone", repeatBadge && repeatBadge.tone === 'bad');

// 5. Toast Notifications
app.showToast('success', 'Route successfully generated');
assert_test("showToast adds notification to active toasts array", app.toasts.length === 1 && app.toasts[0].type === 'success');

// 6. Route Persistence & Hydration
const mockRoute = {
    shape: { name: 'Star Runner', emoji: '⭐' },
    routed_coordinates: [[14.4, 50.0], [14.41, 50.01]],
    distance_km: 4.8,
    duration_minutes: 58,
    repeat_ratio: 0.02,
    is_loop: true,
    shape_is_closed: true,
    waypoints: []
};
app.route = mockRoute;
app.persistRoute();
assert_test("persistRoute saves route JSON to sessionStorage", sessionStorage.getItem('ghost-tracks-last-route') !== null);

app.route = null;
app.restoreRoute();
assert_test("restoreRoute hydrates route from sessionStorage", app.route !== null && app.route.shape.name === 'Star Runner');

console.log(`\nPhase 6 Frontend Tests: ${passed} passed, ${failed} failed.`);
if (failed > 0) process.exit(1);
