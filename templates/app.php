<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Ghost Tracks — Run Art</title>
    <meta name="description" content="Discover hidden shapes in city streets. A GPS route planner that treats city maps as art.">
    
    <!-- Mapbox GL JS -->
    <link href="https://api.mapbox.com/mapbox-gl-js/v3.18.1/mapbox-gl.css" rel="stylesheet">
    <script src="https://api.mapbox.com/mapbox-gl-js/v3.18.1/mapbox-gl.js"></script>
    
    <!-- jQuery -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    
    <!-- Alpine.js -->
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.3/dist/cdn.min.js"></script>
    
    <!-- UnoCSS (play CDN for dev) -->
    <script src="https://cdn.jsdelivr.net/npm/@unocss/runtime@0.62.3/uno.global.js"></script>
    
    <!-- Tachyons CSS -->
    <link rel="stylesheet" href="https://unpkg.com/tachyons@4.12.0/css/tachyons.min.css">
    
    <!-- Custom styles -->
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="sans-serif bg-slate-100 overflow-hidden h-screen w-screen">

<div x-data="ghostTracks()" x-init="init()" class="relative h-full w-full">

    <!-- ═══════════ MAP LAYER ═══════════ -->
    <div id="map-container" class="absolute inset-0 w-full h-full"></div>
    
    <!-- Map loading overlay -->
    <div x-show="mapLoading" x-transition.opacity.duration.500ms
         class="absolute inset-0 flex items-center justify-center bg-gradient-to-br from-slate-50 to-slate-100 z-[1]">
        <div class="tc">
            <div class="f-subheadline mb3 animate-float">👻</div>
            <p class="f6 text-secondary fw5">Summoning streets…</p>
        </div>
    </div>

    <!-- ═══════════ TOP CONTROL BAR ═══════════ -->
    <div class="absolute top-0 left-0 right-0 z-20 pointer-events-none pt-safe">
        <div class="pa3 pointer-events-auto mw70 center">
            
            <!-- Brand Row -->
            <div class="flex items-center justify-between mb3">
                <div class="flex items-center gap2">
                    <div class="bg-ghost white br3 ph2.5 pv1.5 shadow-ghost f4 fw7 animate-float">👻</div>
                    <div>
                        <h1 class="f5 fw7 near-black lh-title">Ghost Tracks</h1>
                        <p class="f7 text-tertiary lh-copy">Run art in your streets</p>
                    </div>
                </div>
                
                <!-- Mode Switcher -->
                <div class="flex bg-white-900 br3 p1 shadow-card" data-testid="mode-switcher">
                    <button @click="setMode('generate')" 
                            :class="mode === 'generate' ? 'bg-ghost white shadow-ghost' : 'text-secondary hover-text-primary'"
                            class="br2 ph3 pv1.5 f6 fw6 transition-all mode-tab"
                            :class="mode === 'generate' ? 'active' : ''"
                            data-testid="mode-generate">
                        ✨ Generate
                    </button>
                    <button @click="setMode('describe')"
                            :class="mode === 'describe' ? 'bg-ghost white shadow-ghost' : 'text-secondary hover-text-primary'"
                            class="br2 ph3 pv1.5 f6 fw6 transition-all mode-tab"
                            :class="mode === 'describe' ? 'active' : ''"
                            data-testid="mode-describe">
                        ✏️ Describe
                    </button>
                </div>
            </div>

            <!-- Search Card -->
            <div class="bg-white-900 br4 pa3 shadow-panel">
                <!-- Area Picker -->
                <div class="relative">
                    <div class="relative">
                        <input type="text" x-model="areaQuery" 
                               @input.debounce.300ms="searchArea()"
                               @focus="showAreaResults = true"
                               @keydown.escape="showAreaResults = false"
                               @keydown.enter.prevent="areaResults.length && selectArea(areaResults[0])"
                               placeholder="Search a city or neighborhood…"
                               autocomplete="off"
                               class="bg-slate-50 br3 ph3 pv2.5 pr10 f6 near-black placeholder-text-tertiary focus-ring-ghost w-100 ba b--transparent transition-all">
                        <div class="absolute right-3 top-1/2 -translate-y-1/2">
                            <span x-show="areaSearching" class="animate-spin inline-block text-ghost">◌</span>
                            <span x-show="!areaSearching" class="text-tertiary">🔍</span>
                        </div>
                        
                        <!-- Search results dropdown -->
                        <ul x-show="showAreaResults && areaResults.length" 
                            x-transition:enter="transition ease-out duration-200"
                            x-transition:enter-start="opacity-0 translate-y--2"
                            x-transition:enter-end="opacity-100 translate-y-0"
                            class="bg-white-900 absolute z-30 mt2 w-100 overflow-hidden br3 shadow-panel"
                            data-testid="area-results">
                            <template x-for="(result, idx) in areaResults" :key="result.label">
                                <li>
                                    <button @click="selectArea(result)" 
                                            class="flex items-center gap3 ph3 pv2.5 f6 near-black hover-bg-ghost-05 w-100 tl transition-fast">
                                        <span class="w2 h2 br-100 bg-ghost-10 ghost f7 fw7 flex items-center justify-center shrink-0" x-text="idx + 1"></span>
                                        <span class="truncate" x-text="result.label"></span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </div>

                    <!-- Selected area chip -->
                    <div x-show="area" x-transition
                         class="flex items-center gap2 mt2">
                        <div class="flex items-center gap2 bg-ghost-05 br3 ph2.5 pv1.5 f6 flex-1">
                            <span class="ghost">📍</span>
                            <span class="truncate fw6 ghost" x-text="area?.label" data-testid="selected-area-label"></span>
                        </div>
                        <button @click="clearArea()" 
                                class="br-100 bg-slate-100 hover-bg-slate-200 w2.5 h2.5 f7 text-secondary flex items-center justify-center transition-fast"
                                data-testid="clear-area" aria-label="Clear area">✕</button>
                    </div>

                    <!-- Density status -->
                    <div x-show="area" class="mt2 ml1">
                        <div x-show="densityStatus === 'checking'" class="f7 text-tertiary flex items-center gap1.5">
                            <span class="animate-spin inline-block text-ghost">◌</span>
                            <span>Checking street density…</span>
                        </div>
                        <div x-show="densityStatus === 'ok'" class="f7 flex items-center gap1.5">
                            <span class="w1.5 h1.5 br-100 bg-green"></span>
                            <span class="green fw5">Good street density</span>
                            <span x-show="wayCount" class="text-tertiary">(<span x-text="wayCount"></span> streets)</span>
                        </div>
                        <div x-show="densityStatus === 'sparse'" class="f7 flex items-center gap1.5">
                            <span class="w1.5 h1.5 br-100 bg-orange"></span>
                            <span class="dark-yellow fw5" x-text="densityMessage"></span>
                        </div>
                    </div>

                    <p x-show="!area" class="f7 text-tertiary mt2 ml1 lh-copy">
                        Search above, or tap anywhere on the map to drop a pin.
                    </p>
                </div>
            </div>

            <!-- ═══════════ GENERATE PANEL ═══════════ -->
            <div x-show="mode === 'generate'" x-transition class="mt3">
                <div class="bg-white-900 br4 pa3 shadow-panel">
                    <!-- Generate Button -->
                    <button @click="generateIdeas()" 
                            :disabled="!area || isAreaBlocked() || isGenerating"
                            class="w-100 br3 bg-gradient-to-r bg-ghost pv3 f6 fw7 white shadow-ghost hover-shadow-ghost transition-all disabled-o-40 disabled-cursor-not-allowed flex items-center justify-center gap2"
                            data-testid="generate-button">
                        <span x-show="isGenerating" class="animate-spin">✨</span>
                        <span x-show="!isGenerating && !area" class="o-70">Pick an area to start</span>
                        <span x-show="!isGenerating && area && isAreaBlocked()" class="o-70">Checking area…</span>
                        <span x-show="!isGenerating && area && !isAreaBlocked()">Generate Route Ideas</span>
                    </button>

                    <!-- Error -->
                    <div x-show="generateError" x-transition 
                         class="mt2 bg-error-bg br3 ph3 pv2.5 f6 dark-red flex items-center justify-between">
                        <span class="flex items-center gap2">
                            <span>⚠️</span>
                            <span x-text="generateError"></span>
                        </span>
                        <button @click="generateIdeas()" class="underline fw6 hover-ghost">Retry</button>
                    </div>

                    <!-- Skeleton loaders -->
                    <div x-show="isGenerating" class="mt3 space-y-2">
                        <template x-for="i in 3" :key="i">
                            <div class="br3 pv3 flex items-center gap3 fade-in" :style="`animation-delay: ${i * 100}ms`">
                                <div class="w3 h3 br-100 skeleton shrink-0"></div>
                                <div class="flex-1 space-y-2">
                                    <div class="skeleton h2.5 w-3-4"></div>
                                    <div class="skeleton h2 w-1-2"></div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <!-- Ideas list -->
                    <div x-show="ideas.length" class="mt3 space-y-2 stagger-children" data-testid="ideas-list">
                        <p class="f7 text-tertiary fw5 ttu tracked mb2">Route Ideas</p>
                        <template x-for="idea in ideas" :key="idea.name">
                            <button @click="selectIdea(idea)"
                                    class="idea-card bg-white-900 br3 pa3 w-100 tl">
                                <div class="flex items-center gap3">
                                    <div class="w3.5 h3.5 br-100 bg-ghost-10 flex items-center justify-center f2 shrink-0">
                                        <span x-text="idea.emoji"></span>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="f6 fw7 near-black" x-text="idea.name"></div>
                                        <div class="f7 text-secondary mt0.5" x-text="idea.description"></div>
                                        <div class="flex items-center gap2 mt1.5">
                                            <span class="f7 text-tertiary">
                                                <span class="fw6 near-black" x-text="idea.estimated_distance_km + ' km'"></span>
                                            </span>
                                            <span class="text-tertiary">·</span>
                                            <span class="f7 fw5 ghost capitalize" x-text="idea.difficulty"></span>
                                        </div>
                                    </div>
                                    <span class="text-tertiary f4">→</span>
                                </div>
                            </button>
                        </template>
                    </div>
                </div>
            </div>

            <!-- ═══════════ DESCRIBE PANEL ═══════════ -->
            <div x-show="mode === 'describe'" x-transition class="mt3">
                <div class="bg-white-900 br4 pa3 shadow-panel space-y-3">
                    <!-- Description Input -->
                    <div class="relative">
                        <input type="text" x-model="description"
                               @keydown.enter.prevent="handleDescribe()"
                               @keydown.escape="description = ''"
                               :disabled="isDescribing"
                               placeholder="Describe your shape…"
                               class="bg-slate-50 br3 ph3 pv3 pr10 f6 near-black placeholder-text-tertiary focus-ring-ghost w-100 ba b--transparent transition-all disabled-o-50"
                               data-testid="describe-input">
                        <div x-show="isDescribing" class="absolute right-3 top-1/2 -translate-y-1/2 animate-spin text-ghost">✨</div>
                    </div>

                    <!-- Quick suggestions -->
                    <div class="flex flex-wrap gap1.5">
                        <span class="f7 text-tertiary">Try:</span>
                        <template x-for="suggestion in suggestChips" :key="suggestion">
                            <button @click="description = suggestion; handleDescribe()"
                                    :disabled="isDescribing || isAreaBlocked()"
                                    class="bg-ghost-05 ghost br2 ph2 pv1 f7 fw5 hover-bg-ghost-10 transition-fast disabled-o-40"
                                    x-text="suggestion"></button>
                        </template>
                    </div>

                    <!-- Target distance toggle -->
                    <div x-show="!isDescribing">
                        <button @click="useTargetDistance = !useTargetDistance"
                                :class="useTargetDistance ? 'bg-ghost-05 ghost' : 'bg-slate-50 text-secondary'"
                                class="flex w-100 items-center justify-between br3 ph3 pv2 f6 fw5 transition-colors ba b--transparent">
                            <span class="flex items-center gap2">
                                <span>🎯</span>
                                <span>Target distance</span>
                            </span>
                            <span class="f7" :class="useTargetDistance ? 'ghost fw7' : 'text-tertiary'" x-text="useTargetDistance ? targetDistanceKm + ' km' : 'Auto-fit'"></span>
                        </button>

                        <div x-show="useTargetDistance" x-transition class="mt2 ph1">
                            <input type="range" min="1" max="30" step="0.5" x-model="targetDistanceKm"
                                   :style="`--progress: ${(targetDistanceKm - 1) / 29 * 100}%`"
                                   class="w-100" data-testid="target-distance-slider">
                            <div class="flex justify-between f7 text-tertiary mt1">
                                <span>1 km</span>
                                <span class="fw7 ghost f6" x-text="targetDistanceKm + ' km'"></span>
                                <span>30 km</span>
                            </div>
                        </div>
                    </div>

                    <!-- Create Button -->
                    <button @click="handleDescribe()"
                            :disabled="!description.trim() || isAreaBlocked() || isDescribing"
                            class="w-100 br3 bg-ghost pv3 f6 fw7 white shadow-ghost hover-shadow-ghost transition-all disabled-o-40 disabled-cursor-not-allowed flex items-center justify-center gap2"
                            data-testid="describe-button">
                        <span x-show="!isDescribing">Create Route</span>
                        <span x-show="isDescribing" class="flex items-center gap2">
                            <span class="animate-spin">✨</span>
                            <span x-text="describeSteps[describeStep]"></span>
                        </span>
                    </button>

                    <!-- Progress steps -->
                    <div x-show="isDescribing" class="bg-slate-50 br3 pa3">
                        <template x-for="(step, i) in describeSteps" :key="i">
                            <div class="flex items-center gap3 f6 pv1"
                                 :class="i <= describeStep ? 'near-black' : 'text-tertiary'">
                                <div class="progress-dot"
                                     :class="i < describeStep ? 'done' : (i === describeStep ? 'active' : 'pending')"></div>
                                <span :class="i === describeStep ? 'fw6' : ''" x-text="step"></span>
                                <span x-show="i < describeStep" class="ghost f7 ml-auto">✓</span>
                            </div>
                        </template>
                    </div>

                    <!-- Error -->
                    <div x-show="describeError" x-transition 
                         class="bg-error-bg br3 ph3 pv2.5 f6 dark-red flex items-center justify-between">
                        <span class="flex items-center gap2">
                            <span>⚠️</span>
                            <span x-text="describeError"></span>
                        </span>
                        <button @click="handleDescribe()" class="underline fw6 hover-ghost">Retry</button>
                    </div>

                    <!-- Context hint -->
                    <p class="f7 text-tertiary lh-copy">
                        <span x-show="area">Routing through <span class="fw6 ghost" x-text="area?.label"></span></span>
                        <span x-show="!area">We'll pick the best area for your shape</span>
                    </p>
                </div>
            </div>

            <!-- Routing overlay -->
            <div x-show="isRoutingIdea" x-transition 
                 class="mt3 bg-white-900 br4 pa3 shadow-panel f6 near-black flex items-center gap3 fade-in">
                <div class="w2.5 h2.5 br-100 bg-ghost-10 flex items-center justify-center animate-spin text-ghost">✨</div>
                <div>
                    <span class="fw6">Routing through real streets…</span>
                    <p class="f7 text-tertiary mt0.5">Tracing your shape on the map</p>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════ ROUTE DISPLAY PANEL ═══════════ -->
    <div x-show="route" x-transition:enter="transition transform duration-500" 
         x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0"
         x-transition:leave="transition transform duration-300"
         x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full"
         class="absolute bottom-0 left-0 right-0 z-30 pb-safe"
         data-testid="route-display">
        <div class="bg-white-900 br--top-2xl shadow-panel mw60 center panel-slide-up">
            
            <!-- Handle bar -->
            <div class="flex justify-center pt2 pb1">
                <div class="w10 h1 bg-slate-200 br-pill"></div>
            </div>

            <!-- Route Header -->
            <div class="px4 pb3">
                <div class="flex items-start justify-between gap3">
                    <div class="flex items-center gap3">
                        <div class="w4 h4 br-100 bg-ghost-10 flex items-center justify-center f1 shrink-0">
                            <span x-text="route?.shape?.emoji"></span>
                        </div>
                        <div>
                            <h3 class="fw7 near-black f4 lh-title" x-text="route?.shape?.name"></h3>
                            <p class="f7 text-secondary mt0.5" x-text="route?.shape?.description"></p>
                        </div>
                    </div>
                    <button @click="closeRoute()" 
                            class="br-100 bg-slate-100 hover-bg-slate-200 w3 h3 f5 text-secondary flex items-center justify-center transition-fast shrink-0"
                            aria-label="Close route">×</button>
                </div>

                <!-- Stats row -->
                <div class="flex items-center gap3 mt3">
                    <div class="flex items-center gap1.5 bg-slate-50 br2 ph2.5 pv1.5">
                        <span class="text-tertiary">📏</span>
                        <span class="f6 fw7 near-black" x-text="route?.distance_km + ' km'"></span>
                    </div>
                    <div class="flex items-center gap1.5 bg-slate-50 br2 ph2.5 pv1.5">
                        <span class="text-tertiary">⏱️</span>
                        <span class="f6 fw7 near-black" x-text="route?.duration_minutes + ' min'"></span>
                    </div>
                    <div class="flex items-center gap1.5 bg-slate-50 br2 ph2.5 pv1.5">
                        <span class="text-tertiary">📍</span>
                        <span class="f6 fw7 near-black truncate" x-text="route?.neighborhood"></span>
                    </div>
                </div>

                <!-- Similarity score -->
                <div x-show="route?.similarity_score > 0" class="mt3 flex items-center gap2">
                    <div class="flex items-center gap2 br3 ph2.5 pv1.5 f6 fw7"
                         :class="route?.similarity_score >= 70 ? 'badge-good' : (route?.similarity_score >= 45 ? 'badge-warn' : 'badge-bad')"
                         data-testid="similarity-score">
                        <span x-text="route?.similarity_score >= 70 ? '✓' : (route?.similarity_score >= 45 ? '~' : '!')"></span>
                        <span x-text="Math.round(route?.similarity_score) + '% match'"></span>
                    </div>
                    <div class="flex items-center gap1.5 f7 text-secondary">
                        <span class="w1.5 h1.5 br-100 bg-light-gray"></span>
                        <span class="capitalize" x-text="route?.shape?.difficulty"></span>
                    </div>
                </div>

                <!-- Route Contract Badges -->
                <div class="mt3 flex flex-wrap items-center gap1.5" data-testid="route-contract">
                    <template x-for="badge in routeBadges()" :key="badge.testid">
                        <div class="flex items-center gap1 br2 ph2 pv1 f7 fw6"
                             :class="badgeClass(badge.tone)"
                             :title="badge.title"
                             :data-testid="badge.testid">
                            <span x-show="badge.tone === 'good'">✓</span>
                            <span x-show="badge.tone === 'warn'">~</span>
                            <span x-show="badge.tone === 'bad'">✗</span>
                            <span x-show="badge.tone === 'neutral'">→</span>
                            <span x-text="badge.label"></span>
                        </div>
                    </template>
                </div>

                <!-- Alternative neighborhoods -->
                <div x-show="route?.alternative_neighborhoods?.length" class="mt3">
                    <p class="f7 text-tertiary fw5 mb1.5">Also try in</p>
                    <div class="flex flex-wrap gap1.5">
                        <template x-for="alt in route?.alternative_neighborhoods" :key="alt">
                            <button @click="retryNeighborhood(alt)"
                                    class="br2 ph2.5 pv1 f7 fw5 bg-slate-50 text-secondary hover-bg-ghost-10 hover-ghost transition-fast ba b--transparent hover-ba--ghost-light"
                                    x-text="alt"></button>
                        </template>
                    </div>
                </div>

                <!-- Action buttons -->
                <div class="flex gap2 mt4">
                    <button @click="exportGPX()"
                            class="flex-1 br3 bg-track pv2.5 f6 fw7 white hover-bg-track-dark transition-all flex items-center justify-center gap2"
                            data-testid="export-gpx">
                        <span>📥</span> Export GPX
                    </button>
                    <button @click="showDirections = !showDirections"
                            class="flex-1 br3 bg-slate-50 pv2.5 f6 fw6 near-black hover-bg-slate-100 transition-all flex items-center justify-center gap2">
                        <span x-text="showDirections ? '🗺️' : '🧭'"></span>
                        <span x-text="showDirections ? 'Map' : 'Directions'"></span>
                    </button>
                </div>
            </div>

            <!-- Waypoint list -->
            <div x-show="showDirections" x-transition class="overflow-y-auto mh40 border-top border-slate-100">
                <div class="px4 pb4">
                    <p class="f7 text-tertiary fw5 ttu tracked pt3 pb2">Turn-by-turn</p>
                    <div class="space-y-1">
                        <template x-for="wp in route?.waypoints" :key="wp.index">
                            <div class="flex items-start gap3 pv2 fade-in">
                                <span class="shrink-0 w2.5 h2.5 br-100 bg-ghost white f7 fw7 flex items-center justify-center"
                                      x-text="wp.index"></span>
                                <span class="near-black f6 lh-copy pt0.5" x-text="wp.instruction"></span>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════ TOAST NOTIFICATIONS ═══════════ -->
    <div class="absolute top-4 right-4 z-40 space-y-2 pointer-events-none">
        <template x-for="toast in toasts" :key="toast.id">
            <div class="toast-enter br3 ph3 pv2.5 f6 shadow-panel pointer-events-auto flex items-center gap2"
                 :class="toastClass(toast.type)">
                <span x-show="toast.type === 'success'">✓</span>
                <span x-show="toast.type === 'info'">ℹ️</span>
                <span x-show="toast.type === 'warning'">⚠️</span>
                <span x-show="toast.type === 'error'">✗</span>
                <span x-text="toast.message"></span>
            </div>
        </template>
    </div>

    <!-- ═══════════ EMPTY STATE (bottom center) ═══════════ -->
    <div x-show="!route && !area && !mapLoading" 
         class="absolute bottom-8 left-1/2 -translate-x-1/2 z-10 pointer-events-none">
        <div class="bg-white-800 br3 ph4 pv2.5 f6 text-secondary shadow-card tc animate-float">
            <span class="ghost fw6">👆</span> Search or tap the map to begin
        </div>
    </div>
</div>

<script src="/assets/js/app.js"></script>
</body>
</html>
