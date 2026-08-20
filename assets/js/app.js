/**
 * Ghost Tracks — Refined Application
 * Vanilla JS + Alpine.js + jQuery + Mapbox GL JS
 * 
 * Optimized for: readability, generation flow, micro-interactions
 * Stack: PHP backend, Alpine.js reactivity, UnoCSS/Tachyons styling
 */

// Mapbox access token
const MAPBOX_TOKEN = 'pk.eyJ1IjoiaXRzbXh6b3UiLCJhIjoiY21xNnBqeWZ3MDNxNjJ0cTRvMTI5cDNsayJ9.SsE5jqYiC8n2k5Id5GTlkQ';

// Route contract thresholds
const REPEAT_WARN = 25;
const REPEAT_BAD = 40;

/**
 * Main Alpine.js component
 */
function ghostTracks() {
    return {
        // ── Core State ──────────────────────────────
        map: null,
        mapLoading: true,
        mode: 'generate',
        
        // ── Area State ──────────────────────────────
        area: null,
        areaQuery: '',
        areaResults: [],
        areaSearching: false,
        showAreaResults: false,
        densityStatus: 'idle',
        densityMessage: '',
        wayCount: null,
        
        // ── Generate State ──────────────────────────
        ideas: [],
        isGenerating: false,
        generateError: '',
        
        // ── Describe State ──────────────────────────
        description: '',
        isDescribing: false,
        describeError: '',
        describeStep: 0,
        useTargetDistance: false,
        targetDistanceKm: 5,
        describeSteps: [
            'Placing your shape on the map…',
            'Generating shape control points…',
            'Routing through real streets…',
            'Validating shape similarity…'
        ],
        suggestChips: ['a heart', 'a star', 'letter M', 'a cat', 'a spiral'],
        
        // ── Route Display ───────────────────────────
        route: null,
        isRoutingIdea: false,
        showDirections: false,
        showMarkers: true,
        waypointMarkers: [],
        areaMarker: null,
        
        // ── UI State ────────────────────────────────
        toasts: [],
        
        // ── Map Layers ──────────────────────────────
        routeSourceId: 'generated-route-source',
        routeLayerId: 'generated-route',

        // ═══════════════════════════════════════════
        // INITIALIZATION
        // ═══════════════════════════════════════════

        init() {
            this.initMap();
            this.restoreRoute();
            this.bindOutsideClick();
        },

        bindOutsideClick() {
            $(document).on('click', (e) => {
                if (!$(e.target).closest('.relative').length) {
                    this.showAreaResults = false;
                }
            });
        },

        // ═══════════════════════════════════════════
        // MAP
        // ═══════════════════════════════════════════

        initMap() {
            mapboxgl.accessToken = MAPBOX_TOKEN;
            
            this.map = new mapboxgl.Map({
                container: 'map-container',
                style: 'mapbox://styles/mapbox/light-v11',
                center: [14.4378, 50.0755],
                zoom: 13,
                minZoom: 10,
                maxZoom: 18,
                attributionControl: true,
                touchZoomRotate: true,
                touchPitch: false,
                dragRotate: false,
                antialias: true,
            });
            
            this.map.addControl(new mapboxgl.NavigationControl({ showCompass: false }), 'top-right');
            this.map.addControl(new mapboxgl.ScaleControl({ maxWidth: 100 }), 'bottom-left');
            
            this.map.on('load', () => {
                this.mapLoading = false;
                this.initRouteLayer();
            });
            
            // Click to drop pin
            this.map.on('click', async (e) => {
                const { lng, lat } = e.lngLat;
                await this.reverseGeocodeAndSelect(lng, lat);
            });
        },

        initRouteLayer() {
            this.map.addSource(this.routeSourceId, {
                type: 'geojson',
                data: { type: 'FeatureCollection', features: [] }
            });
            
            this.map.addLayer({
                id: this.routeLayerId,
                type: 'line',
                source: this.routeSourceId,
                paint: {
                    'line-color': '#3b82f6',
                    'line-width': 5,
                    'line-opacity': 0.9
                },
                layout: {
                    'line-cap': 'round',
                    'line-join': 'round'
                }
            });
        },

        async reverseGeocodeAndSelect(lng, lat) {
            const label = `Pin (${lat.toFixed(3)}, ${lng.toFixed(3)})`;
            this.selectArea({ lng, lat, label }, false);
            
            try {
                const res = await $.get('/api/reverse-geocode', { lng, lat });
                if (res.label) {
                    this.area.label = res.label;
                }
            } catch (err) {
                // keep fallback label
            }
        },

        // ═══════════════════════════════════════════
        // AREA MANAGEMENT
        // ═══════════════════════════════════════════

        searchArea() {
            if (!this.areaQuery.trim()) {
                this.areaResults = [];
                return;
            }
            this.areaSearching = true;
            $.get('/api/geocode', { q: this.areaQuery, limit: 5 })
                .done((data) => {
                    this.areaResults = data.results || [];
                    this.showAreaResults = true;
                })
                .fail(() => {
                    this.areaResults = [];
                })
                .always(() => {
                    this.areaSearching = false;
                });
        },

        selectArea(result, fly = true) {
            this.area = { lng: result.lng, lat: result.lat, label: result.label };
            this.areaQuery = '';
            this.areaResults = [];
            this.showAreaResults = false;
            this.densityStatus = 'checking';
            this.densityMessage = '';
            this.wayCount = null;
            
            this.updateAreaPin();
            
            if (fly && this.map) {
                this.map.flyTo({ center: [result.lng, result.lat], zoom: 14, duration: 1200 });
            }
            
            this.checkDensity();
        },

        clearArea() {
            this.area = null;
            this.densityStatus = 'idle';
            this.densityMessage = '';
            this.wayCount = null;
            if (this.areaMarker) {
                this.areaMarker.remove();
                this.areaMarker = null;
            }
        },

        updateAreaPin() {
            if (!this.area || !this.map) return;
            
            if (this.areaMarker) {
                this.areaMarker.setLngLat([this.area.lng, this.area.lat]);
            } else {
                const el = document.createElement('div');
                el.className = 'area-pin';
                this.areaMarker = new mapboxgl.Marker({ element: el, anchor: 'bottom' })
                    .setLngLat([this.area.lng, this.area.lat])
                    .addTo(this.map);
            }
        },

        async checkDensity() {
            if (!this.area) return;
            
            try {
                const res = await $.ajax({
                    url: '/api/area/check',
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify({
                        center: { lng: this.area.lng, lat: this.area.lat },
                        target_distance_km: 5
                    })
                });
                
                this.densityStatus = res.ok ? 'ok' : 'sparse';
                this.densityMessage = res.message;
                this.wayCount = res.way_count;
            } catch (err) {
                this.densityStatus = 'error';
                this.densityMessage = 'Could not verify this area';
            }
        },

        isAreaBlocked() {
            return !this.area || this.densityStatus === 'checking' || this.densityStatus === 'sparse';
        },

        // ═══════════════════════════════════════════
        // MODE SWITCHING
        // ═══════════════════════════════════════════

        setMode(newMode) {
            if (this.mode === newMode) return;
            this.mode = newMode;
            this.route = null;
            this.showMarkers = true;
            this.clearRouteFromMap();
        },

        // ═══════════════════════════════════════════
        // GENERATE FLOW
        // ═══════════════════════════════════════════

        async generateIdeas() {
            if (!this.area || this.isAreaBlocked()) return;
            
            this.isGenerating = true;
            this.generateError = '';
            this.ideas = [];
            
            try {
                const res = await $.ajax({
                    url: '/api/generate',
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify({
                        center: { lng: this.area.lng, lat: this.area.lat },
                        area_name: this.area.label,
                        target_distance_km: 5,
                        count: 3
                    })
                });
                
                // Stagger the reveal
                this.ideas = [];
                const ideas = res.ideas || [];
                for (let i = 0; i < ideas.length; i++) {
                    await this.delay(150);
                    this.ideas.push(ideas[i]);
                }
                
            } catch (err) {
                this.generateError = err.responseJSON?.error || 'Generation failed';
            } finally {
                this.isGenerating = false;
            }
        },

        async selectIdea(idea) {
            this.isRoutingIdea = true;
            
            try {
                const body = { description: idea.name };
                if (this.area) {
                    body.center = { lng: this.area.lng, lat: this.area.lat };
                    body.area_name = this.area.label;
                }
                
                const res = await $.ajax({
                    url: '/api/describe',
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify(body)
                });
                
                this.setRoute(res);
                this.showToast(res.similarity_score >= 70 ? 'success' : 'info',
                    `${Math.round(res.similarity_score)}% match — ${res.distance_km} km`);
            } catch (err) {
                this.showToast('error', 'Failed to generate route. Please try again.');
            } finally {
                this.isRoutingIdea = false;
            }
        },

        // ═══════════════════════════════════════════
        // DESCRIBE FLOW
        // ═══════════════════════════════════════════

        async handleDescribe() {
            if (!this.description.trim() || this.isAreaBlocked()) return;
            
            this.isDescribing = true;
            this.describeError = '';
            this.describeStep = 0;
            
            // Animate progress steps
            const stepInterval = setInterval(() => {
                if (this.describeStep < this.describeSteps.length - 1) {
                    this.describeStep++;
                }
            }, 2500);
            
            try {
                const body = { description: this.description.trim() };
                if (this.area) {
                    body.center = { lng: this.area.lng, lat: this.area.lat };
                    body.area_name = this.area.label;
                }
                if (this.useTargetDistance) {
                    body.target_distance_km = parseFloat(this.targetDistanceKm);
                }
                
                const res = await $.ajax({
                    url: '/api/describe',
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify(body)
                });
                
                this.setRoute(res);
                this.showToast(res.similarity_score >= 70 ? 'success' : 'info',
                    `${Math.round(res.similarity_score)}% match — ${res.distance_km} km`);
            } catch (err) {
                this.describeError = err.responseJSON?.error || 'Generation failed';
            } finally {
                clearInterval(stepInterval);
                this.isDescribing = false;
            }
        },

        // ═══════════════════════════════════════════
        // ROUTE DISPLAY
        // ═══════════════════════════════════════════

        setRoute(data) {
            this.route = {
                shape: data.shape,
                routed_coordinates: data.routed_coordinates,
                distance_km: data.distance_km,
                duration_minutes: data.duration_minutes,
                waypoints: data.waypoints,
                similarity_score: data.similarity_score,
                neighborhood: data.neighborhood,
                bbox: [data.bbox.min_lng, data.bbox.min_lat, data.bbox.max_lng, data.bbox.max_lat],
                alternative_neighborhoods: data.alternative_neighborhoods,
                target_distance_km: data.target_distance_km,
                best_effort: data.best_effort,
                repeat_ratio: data.repeat_ratio,
                is_loop: data.is_loop,
                shape_is_closed: data.shape_is_closed,
            };
            
            this.updateRouteOnMap(data.routed_coordinates);
            this.updateWaypoints(data.waypoints);
            
            if (this.map && this.route.bbox) {
                this.map.fitBounds(this.route.bbox, { padding: 80, duration: 1200 });
            }
            
            this.persistRoute();
        },

        updateRouteOnMap(coordinates) {
            if (!this.map) return;
            const source = this.map.getSource(this.routeSourceId);
            if (!source) return;
            
            if (!coordinates || coordinates.length === 0) {
                source.setData({ type: 'FeatureCollection', features: [] });
                return;
            }
            
            source.setData({
                type: 'FeatureCollection',
                features: [{
                    type: 'Feature',
                    properties: {},
                    geometry: { type: 'LineString', coordinates: coordinates }
                }]
            });
        },

        updateWaypoints(waypoints) {
            this.waypointMarkers.forEach(m => m.remove());
            this.waypointMarkers = [];
            
            if (!this.map || !waypoints || !this.showMarkers) return;
            
            for (const wp of waypoints) {
                const el = document.createElement('div');
                el.className = 'waypoint-marker';
                el.textContent = String(wp.index);
                
                const popup = new mapboxgl.Popup({ offset: 25, closeButton: false })
                    .setText(wp.instruction);
                
                const marker = new mapboxgl.Marker({ element: el })
                    .setLngLat([wp.lng, wp.lat])
                    .setPopup(popup)
                    .addTo(this.map);
                
                this.waypointMarkers.push(marker);
            }
        },

        toggleWaypoints(show) {
            this.waypointMarkers.forEach(m => {
                m.getElement().style.display = show ? '' : 'none';
            });
        },

        clearRouteFromMap() {
            this.updateRouteOnMap([]);
            this.waypointMarkers.forEach(m => m.remove());
            this.waypointMarkers = [];
        },

        closeRoute() {
            this.route = null;
            this.showMarkers = true;
            this.clearRouteFromMap();
            try { sessionStorage.removeItem('ghost-tracks-last-route'); } catch (e) {}
        },

        // ═══════════════════════════════════════════
        // RETRY & EXPORT
        // ═══════════════════════════════════════════

        async retryNeighborhood(neighborhood) {
            if (!this.route) return;
            
            this.isRoutingIdea = true;
            
            try {
                // Try geocoding the neighborhood to get its center
                let center = null;
                try {
                    const geo = await $.get('/api/geocode', { q: neighborhood, limit: 1 });
                    if (geo.results && geo.results.length) {
                        center = { lng: geo.results[0].lng, lat: geo.results[0].lat };
                        this.area = { lng: center.lng, lat: center.lat, label: geo.results[0].label };
                        this.updateAreaPin();
                    }
                } catch (e) {
                    // Fall back to current area if geocode fails
                    if (this.area) center = { lng: this.area.lng, lat: this.area.lat };
                }

                const body = {
                    description: this.route.shape.name,
                    area_name: neighborhood,
                    neighborhood: neighborhood
                };
                if (center) body.center = center;
                if (this.useTargetDistance && this.targetDistanceKm) {
                    body.target_distance_km = parseFloat(this.targetDistanceKm);
                }
                
                const res = await $.ajax({
                    url: '/api/describe',
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify(body)
                });
                
                this.setRoute(res);
                this.showToast('info', `Regenerated in ${neighborhood}`);
            } catch (err) {
                this.showToast('error', `Failed to generate route in ${neighborhood}`);
            } finally {
                this.isRoutingIdea = false;
            }
        },

        async exportGPX() {
            if (!this.route) return;
            
            try {
                const response = await fetch('/api/export-gpx', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        name: this.route.shape.name,
                        coordinates: this.route.routed_coordinates
                    })
                });
                
                if (!response.ok) throw new Error('GPX export failed');
                
                const blob = await response.blob();
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                const safeName = (this.route.shape.name || 'route').toLowerCase()
                    .replace(/\s+/g, '-').replace(/[^a-z0-9-]/g, '').slice(0, 50);
                a.download = `ghost-tracks-${safeName || 'track'}.gpx`;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
                
                this.showToast('success', 'GPX downloaded');
            } catch (err) {
                this.showToast('error', 'Failed to export GPX');
            }
        },

        // ═══════════════════════════════════════════
        // ROUTE CONTRACT BADGES
        // ═══════════════════════════════════════════

        routeBadges() {
            if (!this.route) return [];
            const r = this.route;
            const out = [];
            
            // Loop badge
            if (r.shape_is_closed) {
                out.push(r.is_loop
                    ? { testid: 'badge-loop', label: 'Loop closed', tone: 'good', title: 'The route returns to its start.' }
                    : { testid: 'badge-loop', label: 'Loop open', tone: 'bad', title: 'This shape is a loop, but the route did not close.' }
                );
            } else {
                out.push({ testid: 'badge-loop', label: 'Point to point', tone: 'neutral', title: 'This shape is not a loop.' });
            }
            
            // Distance badge
            if (r.target_distance_km != null) {
                const delta = r.distance_km - r.target_distance_km;
                const off = `${delta >= 0 ? '+' : '−'}${Math.abs(delta).toFixed(1)} km`;
                out.push(r.best_effort
                    ? { testid: 'badge-distance', label: `${off} off`, tone: 'warn', title: `Closest achievable route.` }
                    : { testid: 'badge-distance', label: `${r.target_distance_km} km ✓`, tone: 'good', title: `On target (${off}).` }
                );
            }
            
            // Repeat badge
            const repeat = Math.round(r.repeat_ratio * 100);
            const repeatTone = repeat <= REPEAT_WARN ? 'good' : repeat <= REPEAT_BAD ? 'warn' : 'bad';
            out.push({ testid: 'badge-repeat', label: `${repeat}% retraced`, tone: repeatTone, title: 'Share of the route that covers ground it already walked.' });
            
            return out;
        },

        badgeClass(tone) {
            return {
                good: 'badge-good',
                warn: 'badge-warn',
                bad: 'badge-bad',
                neutral: 'badge-neutral'
            }[tone] || 'badge-neutral';
        },

        // ═══════════════════════════════════════════
        // TOASTS
        // ═══════════════════════════════════════════

        toastClass(type) {
            return {
                success: 'bg-green-100 dark-green',
                info: 'bg-blue-100 dark-blue',
                warning: 'bg-yellow-100 dark-yellow',
                error: 'bg-red-100 dark-red'
            }[type] || 'bg-light-gray gray';
        },

        showToast(type, message) {
            const id = Date.now() + Math.random();
            this.toasts.push({ id, type, message });
            setTimeout(() => {
                this.toasts = this.toasts.filter(t => t.id !== id);
            }, 4000);
        },

        // ═══════════════════════════════════════════
        // PERSISTENCE
        // ═══════════════════════════════════════════

        persistRoute() {
            try {
                sessionStorage.setItem('ghost-tracks-last-route', JSON.stringify(this.route));
            } catch (e) {}
        },

        restoreRoute() {
            try {
                const saved = sessionStorage.getItem('ghost-tracks-last-route');
                if (!saved) return;
                const route = JSON.parse(saved);
                if (route && route.repeat_ratio != null && route.shape) {
                    this.route = route;
                    this.mode = 'describe';
                    
                    setTimeout(() => {
                        if (this.map) {
                            this.updateRouteOnMap(route.routed_coordinates);
                            this.updateWaypoints(route.waypoints);
                            if (route.bbox) {
                                this.map.fitBounds(route.bbox, { padding: 80, duration: 1000 });
                            }
                        }
                    }, 1500);
                }
            } catch (e) {}
        },

        // ═══════════════════════════════════════════
        // UTILITIES
        // ═══════════════════════════════════════════

        delay(ms) {
            return new Promise(resolve => setTimeout(resolve, ms));
        }
    };
}
