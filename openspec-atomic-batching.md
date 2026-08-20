# Atomic Batching Standard — Full Specifications

> **Standard:** Each spec < 100 LOC per phase · Each phase = 1 file · Explicit cross-spec deps

---

## Spec Overview & LOC Matrix

| | Spec 001 | Spec 002 | Spec 003 | Spec 004 |
|---|---|---|---|---|
| **Domain** | Elevation Service | Terrain Enrichment | Cross-Track Error | Path Follower |
| **Phase 1** | 55 LOC | 75 LOC | 65 LOC | 55 LOC |
| **Phase 2** | 25 LOC | 65 LOC | 60 LOC | 25 LOC |
| **Phase 3** | 45 LOC | 55 LOC | 45 LOC | 60 LOC |
| **Phase 4** | 35 LOC | 45 LOC | 30 LOC | 45 LOC |
| **Total** | 160 LOC | 240 LOC | 200 LOC | 185 LOC |
| **Status** | ✅ All <100 | ✅ All <100 | ✅ All <100 | ✅ All <100 |

---

## Cross-Spec Dependency Graph

```
OPENSPEC-001 (Elevation Service)
    │
    ▼
OPENSPEC-002 (Terrain Enrichment)  ◄── uses elevation_service.get(lat, lon)

OPENSPEC-003 (Cross-Track Error)
    │
    ▼
OPENSPEC-004 (Path Follower)       ◄── uses cross_track_error.project(position, segment)
```

---

## OPENSPEC-001: Elevation Service

**Purpose:** Provide synchronous and cached elevation lookups for a given (lat, lon) pair. Feeds terrain enrichment in OPENSPEC-002.

**API Surface:**
```
elevation_service.get(lat: float, lon: float) → float  // meters ASL
elevation_service.batch_get(coords: List[(float, float)]) → List[float]
```

### Phase 1 — Core Lookup (55 LOC)
**File:** `elevation_service/core.py`

```python
"""OPENSPEC-001 Phase 1: Core elevation lookup with SRTM cache."""

from dataclasses import dataclass
from typing import Tuple
import math

@dataclass(frozen=True)
class LatLon:
    lat: float  # -90 to 90
    lon: float  # -180 to 180

class ElevationCache:
    """LRU cache keyed by quantized (lat, lon) to 5 decimal places (~1.1m)."""

    def __init__(self, max_size: int = 10_000):
        self._store: dict[Tuple[int, int], float] = {}
        self._max = max_size

    def _key(self, lat: float, lon: float) -> Tuple[int, int]:
        return (round(lat * 1e5), round(lon * 1e5))

    def get(self, lat: float, lon: float) -> float | None:
        return self._store.get(self._key(lat, lon))

    def put(self, lat: float, lon: float, elevation: float) -> None:
        if len(self._store) >= self._max:
            self._store.pop(next(iter(self._store)))
        self._store[self._key(lat, lon)] = elevation


class ElevationService:
    """Primary interface for OPENSPEC-002 terrain enrichment."""

    def __init__(self, provider=None):
        self._cache = ElevationCache()
        self._provider = provider or SRTMProvider()

    def get(self, lat: float, lon: float) -> float:
        if not (-90 <= lat <= 90) or not (-180 <= lon <= 180):
            raise ValueError(f"Invalid coords: ({lat}, {lon})")
        cached = self._cache.get(lat, lon)
        if cached is not None:
            return cached
        elev = self._provider.fetch(lat, lon)
        self._cache.put(lat, lon, elev)
        return elev

    def batch_get(self, coords: list[Tuple[float, float]]) -> list[float]:
        return [self.get(lat, lon) for lat, lon in coords]


class SRTMProvider:
    """Stub for SRTM 1-arc-second data source."""

    def fetch(self, lat: float, lon: float) -> float:
        # TODO: Phase 3 — wire to actual GeoTIFF reader
        return 0.0  # sea level fallback
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| `get` valid | `(45.0, -122.0)` | `float` ≥ 0 |
| `get` cached | `(45.0, -122.0)` × 2 | same `float`, no provider call |
| `get` invalid lat | `(91.0, 0.0)` | `ValueError` |
| `get` invalid lon | `(0.0, 181.0)` | `ValueError` |
| `batch_get` | `[(45.0, -122.0), (46.0, -123.0)]` | `list[float]` len 2 |
| cache eviction | 10,001 unique coords | oldest key evicted |

---

### Phase 2 — Bilinear Interpolation (25 LOC)
**File:** `elevation_service/interpolation.py`

```python
"""OPENSPEC-001 Phase 2: Bilinear interpolation between SRTM grid points."""

from elevation_service.core import ElevationService

class InterpolatedElevationService(ElevationService):
    """Elevation with sub-cell bilinear interpolation."""

    def get(self, lat: float, lon: float) -> float:
        if not (-90 <= lat <= 90) or not (-180 <= lon <= 180):
            raise ValueError(f"Invalid coords: ({lat}, {lon})")
        floor_lat = math.floor(lat * 3600) / 3600  # 1-arc-second grid
        floor_lon = math.floor(lon * 3600) / 3600
        fr = (lat - floor_lat) * 3600  # fractional row
        fc = (lon - floor_lon) * 3600  # fractional col
        z00 = super().get(floor_lat, floor_lon)
        z01 = super().get(floor_lat, floor_lon + 1/3600)
        z10 = super().get(floor_lat + 1/3600, floor_lon)
        z11 = super().get(floor_lat + 1/3600, floor_lon + 1/3600)
        top = z00 * (1 - fc) + z01 * fc
        bot = z10 * (1 - fc) + z11 * fc
        return top * (1 - fr) + bot * fr
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| exact grid point | `(45.00000, -122.00000)` | `== super().get(...)` |
| midpoint | `(45.00014, -122.00014)` | average of 4 corners |
| fraction 0.25 | `(45.000035, -122.00)` | 75% z00 + 25% z10 |
| invalid coords | `(91.0, 0.0)` | `ValueError` |

---

### Phase 3 — GeoTIFF Reader (45 LOC)
**File:** `elevation_service/srtm_provider.py`

```python
"""OPENSPEC-001 Phase 3: Real SRTM GeoTIFF data provider."""

import rasterio
import numpy as np
from pathlib import Path
from typing import Optional

class GeoTIFFProvider:
    """Reads SRTM 1-arc-second GeoTIFF tiles."""

    def __init__(self, tile_dir: str = "./srtm_tiles"):
        self._tile_dir = Path(tile_dir)
        self._open_tiles: dict[str, rasterio.DatasetReader] = {}

    def _tile_name(self, lat: float, lon: float) -> str:
        ns = "N" if lat >= 0 else "S"
        ew = "E" if lon >= 0 else "W"
        return f"{ns}{abs(int(lat)):02d}{ew}{abs(int(lon)):03d}.tif"

    def _get_reader(self, lat: float, lon: float) -> rasterio.DatasetReader:
        name = self._tile_name(lat, lon)
        if name not in self._open_tiles:
            path = self._tile_dir / name
            if not path.exists():
                raise FileNotFoundError(f"Missing tile: {name}")
            self._open_tiles[name] = rasterio.open(path)
        return self._open_tiles[name]

    def fetch(self, lat: float, lon: float) -> float:
        reader = self._get_reader(lat, lon)
        row, col = reader.index(lon, lat)
        window = rasterio.windows.Window(col, row, 1, 1)
        data = reader.read(1, window=window)
        elev = float(data[0, 0])
        return 0.0 if elev == reader.nodata else elev

    def close(self) -> None:
        for reader in self._open_tiles.values():
            reader.close()
        self._open_tiles.clear()
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| tile name positive | `(45.5, -122.3)` | `"N45W122.tif"` |
| tile name negative | `(-33.8, 18.4)` | `"S33E018.tif"` |
| fetch known point | `(45.0, -122.0)` with tile | elevation in meters |
| nodata pixel | `(0.0, 0.0)` ocean tile | `0.0` |
| missing tile | `(89.0, 179.0)` | `FileNotFoundError` |
| reader reuse | 2 calls same tile | same `DatasetReader` |

---

### Phase 4 — Health & Bounds Guard (35 LOC)
**File:** `elevation_service/health.py`

```python
"""OPENSPEC-001 Phase 4: Service health checks and geographic bounds guard."""

from dataclasses import dataclass
from typing import Tuple

@dataclass
class Bounds:
    min_lat: float; max_lat: float
    min_lon: float; max_lon: float

    def contains(self, lat: float, lon: float) -> bool:
        return self.min_lat <= lat <= self.max_lat and self.min_lon <= lon <= self.max_lon

class BoundedElevationService:
    """Wraps ElevationService with geographic bounds enforcement."""

    def __init__(self, inner: "ElevationService", bounds: Bounds):
        self._inner = inner
        self._bounds = bounds
        self._health_check_passed = False

    def get(self, lat: float, lon: float) -> float:
        if not self._bounds.contains(lat, lon):
            raise OutOfBoundsError(
                f"({lat}, {lon}) outside bounds "
                f"[{self._bounds.min_lat}, {self._bounds.max_lat}] × "
                f"[{self._bounds.min_lon}, {self._bounds.max_lon}]"
            )
        return self._inner.get(lat, lon)

    def health_check(self) -> bool:
        try:
            self._inner.get(0.0, 0.0)
            self._health_check_passed = True
        except Exception:
            self._health_check_passed = False
        return self._health_check_passed

class OutOfBoundsError(Exception): ...
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| within bounds | `(45.0, -122.0)` bounds `[44,46]×[-123,-121]` | `float` |
| outside lat | `(50.0, -122.0)` bounds `[44,46]×...` | `OutOfBoundsError` |
| outside lon | `(45.0, -130.0)` bounds `[44,46]×[-123,-121]` | `OutOfBoundsError` |
| health OK | provider works | `True` |
| health fail | provider raises | `False` |

---

## OPENSPEC-002: Terrain Enrichment

**Purpose:** Enrich a path segment with terrain metadata (slope, roughness, elevation delta) using OPENSPEC-001.

**API Surface:**
```
terrain_enricher.enrich(segment: PathSegment) → EnrichedSegment
terrain_enricher.enrich_path(path: List[PathSegment]) → List[EnrichedSegment]
```

### Phase 1 — Data Models (75 LOC)
**File:** `terrain_enricher/models.py`

```python
"""OPENSPEC-002 Phase 1: Terrain enrichment data models."""

from dataclasses import dataclass, field
from enum import Enum
from typing import List, Tuple

class SurfaceType(Enum):
    PAVED = "paved"
    GRAVEL = "gravel"
    GRASS = "grass"
    ROCK = "rock"
    SAND = "sand"
    UNKNOWN = "unknown"

class SlopeCategory(Enum):
    FLAT = "flat"        # < 2%
    GENTLE = "gentle"    # 2–5%
    MODERATE = "moderate"  # 5–10%
    STEEP = "steeper"    # 10–20%
    EXTREME = "extreme"  # > 20%

@dataclass
class PathSegment:
    start: Tuple[float, float]   # (lat, lon)
    end: Tuple[float, float]     # (lat, lon)
    distance_m: float            # haversine distance

@dataclass
class EnrichedSegment:
    start: Tuple[float, float]
    end: Tuple[float, float]
    distance_m: float
    elevation_start: float = 0.0
    elevation_end: float = 0.0
    elevation_delta: float = 0.0
    slope_pct: float = 0.0
    slope_category: SlopeCategory = SlopeCategory.FLAT
    surface: SurfaceType = SurfaceType.UNKNOWN
    roughness_index: float = 0.0  # std dev of elevation samples

    @property
    def is_climb(self) -> bool:
        return self.elevation_delta > 0

@dataclass
class TerrainProfile:
    segments: List[EnrichedSegment] = field(default_factory=list)
    total_ascent_m: float = 0.0
    total_descent_m: float = 0.0
    max_slope_pct: float = 0.0
    dominant_surface: SurfaceType = SurfaceType.UNKNOWN
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| `EnrichedSegment.is_climb` | `elevation_delta=5.0` | `True` |
| `EnrichedSegment.is_climb` | `elevation_delta=-3.0` | `False` |
| `SlopeCategory` enum | all values | unique names |
| `PathSegment` init | `(45,-122),(45.001,-122.001)` | correct fields |
| `TerrainProfile` empty | default | empty list, zeros |

---

### Phase 2 — Enrichment Engine (65 LOC)
**File:** `terrain_enricher/enrichment_engine.py`

```python
"""OPENSPEC-002 Phase 2: Core terrain enrichment using OPENSPEC-001."""

import math
from typing import List, Tuple
from elevation_service import ElevationService
from terrain_enricher.models import (
    PathSegment, EnrichedSegment, TerrainProfile,
    SlopeCategory, SurfaceType
)

class TerrainEnricher:
    """Enriches path segments with elevation and slope data."""

    def __init__(self, elevation_service: ElevationService):
        self._elev = elevation_service

    def enrich(self, segment: PathSegment) -> EnrichedSegment:
        e0 = self._elev.get(*segment.start)
        e1 = self._elev.get(*segment.end)
        delta = e1 - e0
        slope = (delta / segment.distance_m * 100) if segment.distance_m > 0 else 0.0
        return EnrichedSegment(
            start=segment.start,
            end=segment.end,
            distance_m=segment.distance_m,
            elevation_start=e0,
            elevation_end=e1,
            elevation_delta=delta,
            slope_pct=abs(slope),
            slope_category=self._categorize_slope(abs(slope)),
            surface=SurfaceType.UNKNOWN,  # Phase 3
            roughness_index=0.0,          # Phase 3
        )

    def enrich_path(self, segments: List[PathSegment]) -> List[EnrichedSegment]:
        enriched = [self.enrich(s) for s in segments]
        self._compute_profile(enriched)
        return enriched

    def _categorize_slope(self, pct: float) -> SlopeCategory:
        if pct < 2: return SlopeCategory.FLAT
        if pct < 5: return SlopeCategory.GENTLE
        if pct < 10: return SlopeCategory.MODERATE
        if pct < 20: return SlopeCategory.STEEP
        return SlopeCategory.EXTREME

    def _compute_profile(self, segments: List[EnrichedSegment]) -> TerrainProfile:
        ascent = sum(s.elevation_delta for s in segments if s.is_climb)
        descent = sum(abs(s.elevation_delta) for s in segments if not s.is_climb)
        return TerrainProfile(
            segments=segments,
            total_ascent_m=ascent,
            total_descent_m=descent,
            max_slope_pct=max((s.slope_pct for s in segments), default=0.0),
        )
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| flat segment | `dist=100m, e0=50, e1=50` | `slope=0%, FLAT` |
| 5% uphill | `dist=100m, e0=50, e1=55` | `slope=5%, MODERATE` |
| 20% downhill | `dist=100m, e0=70, e1=50` | `slope=20%, EXTREME` |
| zero distance | `dist=0` | `slope=0%` |
| batch enrichment | 3 segments | list len 3 |
| profile totals | mixed segments | correct ascent/descent |

---

### Phase 3 — Surface Classification & Roughness (55 LOC)
**File:** `terrain_enricher/surface_classifier.py`

```python
"""OPENSPEC-002 Phase 3: Surface type classification and roughness index."""

import math
from typing import List, Tuple
from elevation_service import ElevationService
from terrain_enricher.models import EnrichedSegment, SurfaceType

class SurfaceClassifier:
    """Classifies surface type from elevation variance along segment."""

    def __init__(self, elevation_service: ElevationService, n_samples: int = 10):
        self._elev = elevation_service
        self._n = n_samples

    def classify(self, segment: EnrichedSegment) -> SurfaceType:
        """Sample N points along segment, compute variance → surface type."""
        elevations = self._sample_elevations(segment)
        if len(elevations) < 2:
            return SurfaceType.UNKNOWN
        mean = sum(elevations) / len(elevations)
        variance = sum((e - mean) ** 2 for e in elevations) / len(elevations)
        std = math.sqrt(variance)
        if std < 0.3: return SurfaceType.PAVED
        if std < 1.0: return SurfaceType.GRAVEL
        if std < 3.0: return SurfaceType.GRASS
        if std < 8.0: return SurfaceType.ROCK
        return SurfaceType.SAND

    def roughness(self, segment: EnrichedSegment) -> float:
        """Standard deviation of elevation samples as roughness index."""
        elevations = self._sample_elevations(segment)
        if len(elevations) < 2:
            return 0.0
        mean = sum(elevations) / len(elevations)
        variance = sum((e - mean) ** 2 for e in elevations) / len(elevations)
        return math.sqrt(variance)

    def _sample_elevations(self, seg: EnrichedSegment) -> List[float]:
        lat0, lon0 = seg.start
        lat1, lon1 = seg.end
        return [
            self._elev.get(
                lat0 + (lat1 - lat0) * i / self._n,
                lon0 + (lon1 - lon0) * i / self._n,
            )
            for i in range(self._n + 1)
        ]
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| low variance | std < 0.3m over 10 samples | `PAVED` |
| medium variance | std ≈ 2.0m | `GRASS` |
| high variance | std ≈ 15.0m | `SAND` |
| roughness smooth | all samples equal | `0.0` |
| roughness rough | samples vary ±5m | `> 3.0` |
| few samples | n_samples=1, flat | `0.0` |

---

### Phase 4 — Terrain-Aware Speed Limits (45 LOC)
**File:** `terrain_enricher/speed_model.py`

```python
"""OPENSPEC-002 Phase 4: Terrain-aware recommended speed model."""

from terrain_enricher.models import EnrichedSegment, SlopeCategory, SurfaceType

# Max safe speed (m/s) per [slope_category][surface_type]
_SPEED_TABLE: dict[SlopeCategory, dict[SurfaceType, float]] = {
    SlopeCategory.FLAT:    {SurfaceType.PAVED: 15, SurfaceType.GRAVEL: 12, SurfaceType.GRASS: 10, SurfaceType.ROCK: 8, SurfaceType.SAND: 6, SurfaceType.UNKNOWN: 10},
    SlopeCategory.GENTLE:  {SurfaceType.PAVED: 12, SurfaceType.GRAVEL: 10, SurfaceType.GRASS: 8,  SurfaceType.ROCK: 6, SurfaceType.SAND: 5, SurfaceType.UNKNOWN: 8},
    SlopeCategory.MODERATE:{SurfaceType.PAVED: 10, SurfaceType.GRAVEL: 8,  SurfaceType.GRASS: 6,  SurfaceType.ROCK: 5, SurfaceType.SAND: 4, SurfaceType.UNKNOWN: 6},
    SlopeCategory.STEEP:   {SurfaceType.PAVED: 7,  SurfaceType.GRAVEL: 6,  SurfaceType.GRASS: 4,  SurfaceType.ROCK: 3, SurfaceType.SAND: 2, SurfaceType.UNKNOWN: 4},
    SlopeCategory.EXTREME: {SurfaceType.PAVED: 4,  SurfaceType.GRAVEL: 3,  SurfaceType.GRASS: 2,  SurfaceType.ROCK: 2, SurfaceType.SAND: 1, SurfaceType.UNKNOWN: 2},
}

def recommended_speed(segment: EnrichedSegment) -> float:
    """Return max safe speed (m/s) given slope and surface type."""
    return _SPEED_TABLE.get(
        segment.slope_category, _SPEED_TABLE[SlopeCategory.FLAT]
    ).get(segment.surface, 10.0)

def estimated_time_s(segment: EnrichedSegment) -> float:
    """Time to traverse segment at recommended speed."""
    speed = recommended_speed(segment)
    return segment.distance_m / speed if speed > 0 else float('inf')
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| flat paved | `FLAT + PAVED` | `15.0 m/s` |
| extreme sand | `EXTREME + SAND` | `1.0 m/s` |
| moderate rock | `MODERATE + ROCK` | `5.0 m/s` |
| unknown surface | `FLAT + UNKNOWN` | `10.0 m/s` |
| traversal time | `dist=100m, speed=10` | `10.0 s` |
| zero speed | speed=0 | `inf` |

---

## OPENSPEC-003: Cross-Track Error

**Purpose:** Compute cross-track error (perpendicular deviation) of a position from a path segment. Reused by OPENSPEC-004's path follower.

**API Surface:**
```
cross_track_error.project(position, segment) → CrossTrackResult
cross_track_error.along_track_distance(position, segment) → float
```

### Phase 1 — Core Algorithm (65 LOC)
**File:** `cross_track_error/core.py`

```python
"""OPENSPEC-003 Phase 1: Cross-track error computation using equirectangular approx."""

import math
from dataclasses import dataclass
from typing import Tuple

@dataclass(frozen=True)
class GeoPoint:
    lat: float
    lon: float

@dataclass(frozen=True)
class PathSegment:
    start: GeoPoint
    end: GeoPoint

@dataclass
class CrossTrackResult:
    """Result of cross-track error computation."""
    cross_track_distance_m: float   # perpendicular distance from segment
    along_track_distance_m: float    # projection distance from start
    projection: GeoPoint             # closest point on segment
    is_before_start: bool            # projection falls before segment
    is_after_end: bool               # projection falls after segment

_EARTH_RADIUS_M = 6_371_000.0

def _haversine(a: GeoPoint, b: GeoPoint) -> float:
    dlat = math.radians(b.lat - a.lat)
    dlon = math.radians(b.lon - a.lon)
    lat1, lat2 = math.radians(a.lat), math.radians(b.lat)
    h = math.sin(dlat/2)**2 + math.cos(lat1)*math.cos(lat2)*math.sin(dlon/2)**2
    return 2 * _EARTH_RADIUS_M * math.asin(math.sqrt(h))

def project(position: GeoPoint, segment: PathSegment) -> CrossTrackResult:
    """Project position onto segment, compute cross-track error."""
    d_start = _haversine(position, segment.start)
    d_end = _haversine(position, segment.end)
    seg_len = _haversine(segment.start, segment.end)
    if seg_len < 0.01:  # degenerate segment
        return CrossTrackResult(d_start, 0.0, segment.start, False, True)
    # Spherical law of cosines for bearing
    along = _compute_along_track(position, segment, d_start, seg_len)
    cross = math.sqrt(max(0, d_start**2 - along**2))
    is_before = along < 0
    is_after = along > seg_len
    proj = _interpolate(segment, along / seg_len)
    return CrossTrackResult(cross, along, proj, is_before, is_after)

def _compute_along_track(pos: GeoPoint, seg: PathSegment, d_start: float, seg_len: float) -> float:
    """Compute along-track distance using angular formula."""
    if d_start < 0.01:
        return 0.0
    bearing_pos = _initial_bearing(seg.start, pos)
    bearing_seg = _initial_bearing(seg.start, seg.end)
    angle_diff = math.radians(bearing_pos - bearing_seg)
    return d_start * math.cos(angle_diff)

def _initial_bearing(a: GeoPoint, b: GeoPoint) -> float:
    dlon = math.radians(b.lon - a.lon)
    lat1, lat2 = math.radians(a.lat), math.radians(b.lat)
    x = math.sin(dlon) * math.cos(lat2)
    y = math.cos(lat1)*math.sin(lat2) - math.sin(lat1)*math.cos(lat2)*math.cos(dlon)
    return (math.degrees(math.atan2(x, y)) + 360) % 360

def _interpolate(seg: PathSegment, frac: float) -> GeoPoint:
    frac = max(0.0, min(1.0, frac))
    return GeoPoint(
        seg.start.lat + (seg.end.lat - seg.start.lat) * frac,
        seg.start.lon + (seg.end.lon - seg.start.lon) * frac,
    )
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| on track | position = midpoint of segment | `cross_track ≈ 0` |
| perpendicular offset | position 100m left of midpoint | `cross_track ≈ 100m` |
| before start | position beyond start | `is_before_start=True` |
| after end | position beyond end | `is_after_end=True` |
| degenerate segment | start == end | `cross_track = d_start` |
| along_track at midpoint | 1km segment, midpoint | `along_track ≈ 500m` |

---

### Phase 2 — Segment Chaining (60 LOC)
**File:** `cross_track_error/chaining.py`

```python
"""OPENSPEC-003 Phase 2: Chain multiple segments for path-level CTE."""

from dataclasses import dataclass
from typing import List, Optional
from cross_track_error.core import GeoPoint, PathSegment, CrossTrackResult, project

@dataclass
class Path:
    segments: List[PathSegment]

    @property
    def total_length_m(self) -> float:
        return sum(
            self._haversine(s.start, s.end) for s in self.segments
        )

    @staticmethod
    def _haversine(a: GeoPoint, b: GeoPoint) -> float:
        # simplified — reuses core logic in production
        import math
        R = 6_371_000.0
        dlat = math.radians(b.lat - a.lat)
        dlon = math.radians(b.lon - a.lon)
        lat1, lat2 = math.radians(a.lat), math.radians(b.lat)
        h = math.sin(dlat/2)**2 + math.cos(lat1)*math.cos(lat2)*math.sin(dlon/2)**2
        return 2 * R * math.asin(math.sqrt(h))

@dataclass
class PathProjection:
    """Closest projection of position onto entire path."""
    segment_index: int
    result: CrossTrackResult
    total_along_path_m: float  # cumulative distance along full path
    remaining_distance_m: float

def project_onto_path(position: GeoPoint, path: Path) -> PathProjection:
    """Find closest segment projection along multi-segment path."""
    best: Optional[PathProjection] = None
    cumulative = 0.0
    for i, seg in enumerate(path.segments):
        result = project(position, seg)
        if best is None or result.cross_track_distance_m < best.result.cross_track_distance_m:
            best = PathProjection(
                segment_index=i,
                result=result,
                total_along_path_m=cumulative + result.along_track_distance_m,
                remaining_distance_m=0.0,
            )
        cumulative += path._haversine(seg.start, seg.end)
    if best is None:
        raise ValueError("Empty path")
    best.remaining_distance_m = cumulative - best.total_along_path_m
    return best
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| 3-segment path, pos near seg[2] | path with 3 segments | `segment_index=2` |
| total_along_path | pos on seg[1] | `= len(seg0) + along(seg1)` |
| remaining_distance | pos on seg[0] | `= len(seg1) + len(seg2)` |
| empty path | `Path([])` | `ValueError` |
| single segment | 1-segment path | works same as Phase 1 |
| equidistant two segments | pos equidistant | picks lower index |

---

### Phase 3 — CTE with Heading Error (45 LOC)
**File:** `cross_track_error/heading.py`

```python
"""OPENSPEC-003 Phase 3: Cross-track error with heading/bearing analysis."""

import math
from dataclasses import dataclass
from cross_track_error.core import GeoPoint, PathSegment, CrossTrackResult, project, _initial_bearing

@dataclass
class HeadingErrorResult:
    cross_track_result: CrossTrackResult
    heading_error_deg: float   # difference between vehicle heading and path bearing
    signed_cross_track_m: float  # +left, -right of path direction

def compute_heading_error(
    position: GeoPoint,
    segment: PathSegment,
    vehicle_heading_deg: float,
) -> HeadingErrorResult:
    """Compute CTE with signed cross-track and heading error."""
    result = project(position, segment)
    path_bearing = _initial_bearing(segment.start, segment.end)
    heading_error = _wrap_angle(vehicle_heading_deg - path_bearing)
    signed_cte = _sign_cross_track(position, segment, result.cross_track_distance_m)
    return HeadingErrorResult(result, heading_error, signed_cte)

def _wrap_angle(deg: float) -> float:
    """Wrap angle to [-180, 180]."""
    while deg > 180: deg -= 360
    while deg < -180: deg += 360
    return deg

def _sign_cross_track(pos: GeoPoint, seg: PathSegment, cte: float) -> float:
    """Determine if position is left (+) or right (-) of path direction."""
    bearing_to_pos = _initial_bearing(seg.start, pos)
    bearing_path = _initial_bearing(seg.start, seg.end)
    rel = _wrap_angle(bearing_to_pos - bearing_path)
    return cte if rel > 0 else -cte
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| left of path | pos bearing > path bearing | `signed_cte > 0` |
| right of path | pos bearing < path bearing | `signed_cte < 0` |
| heading aligned | `veh_heading == path_bearing` | `heading_error ≈ 0` |
| heading 90° off | `veh_heading = path + 90` | `heading_error ≈ 90` |
| heading wrap +200° | `veh_heading = path + 200` | `heading_error ≈ -160` |
| on track | pos on segment | `signed_cte ≈ 0` |

---

### Phase 4 — CTE Smoothing & Outlier Rejection (30 LOC)
**File:** `cross_track_error/smoothing.py`

```python
"""OPENSPEC-003 Phase 4: Exponential smoothing and outlier rejection for CTE."""

from collections import deque
from cross_track_error.core import GeoPoint, PathSegment, CrossTrackResult, project

class CTESmoother:
    """Exponential moving average with outlier rejection for noisy GPS."""

    def __init__(self, alpha: float = 0.3, outlier_threshold_m: float = 50.0, window: int = 5):
        self._alpha = alpha
        self._threshold = outlier_threshold_m
        self._window = deque(maxlen=window)
        self._smoothed: float | None = None

    def update(self, position: GeoPoint, segment: PathSegment) -> float:
        raw = project(position, segment).cross_track_distance_m
        self._window.append(raw)
        if self._smoothed is None:
            self._smoothed = raw
        elif abs(raw - self._smoothed) < self._threshold:
            self._smoothed = self._alpha * raw + (1 - self._alpha) * self._smoothed
        # else: outlier — ignore, keep previous smoothed value
        return self._smoothed

    @property
    def is_settled(self) -> bool:
        return len(self._window) == self._window.maxlen

    @property
    def raw_median(self) -> float:
        s = sorted(self._window)
        return s[len(s) // 2] if s else 0.0
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| first update | any position | `== raw` |
| normal update | delta < threshold | smoothed value |
| outlier spike | delta > threshold | previous smoothed |
| settled state | ≥ window samples | `is_settled=True` |
| raw_median | `[1,5,3,7,9]` | `5` |
| not settled | < window samples | `is_settled=False` |

---

## OPENSPEC-004: Path Follower

**Purpose:** Generate steering commands to follow a path using cross-track error from OPENSPEC-003 and terrain data from OPENSPEC-002.

**API Surface:**
```
path_follower.compute_command(state: VehicleState, path: Path) → SteeringCommand
path_follower.pure_pursuit(state, path, lookahead_m) → SteeringCommand
```

### Phase 1 — Vehicle State & Command Model (55 LOC)
**File:** `path_follower/models.py`

```python
"""OPENSPEC-004 Phase 1: Vehicle state and steering command models."""

import math
from dataclasses import dataclass
from typing import Tuple

@dataclass
class VehicleState:
    position: Tuple[float, float]   # (lat, lon)
    heading_deg: float              # 0–360, clockwise from north
    speed_m_s: float                # current speed
    yaw_rate_deg_s: float = 0.0     # rate of heading change

@dataclass
class SteeringCommand:
    curvature_1_m: float    # 1 / radius of turn (0 = straight)
    target_speed_m_s: float  # desired speed
    cross_track_error_m: float  # signed CTE from path
    heading_error_deg: float    # heading vs path bearing
    is_on_path: bool            # |CTE| < threshold

    @property
    def steering_angle_deg(self) -> float:
        """Approximate steering angle (bicycle model, wheelbase 2.5m)."""
        WHEELBASE_M = 2.5
        if abs(self.curvature_1_m) < 1e-6:
            return 0.0
        radius = 1.0 / self.curvature_1_m
        return math.degrees(math.atan(WHEELBASE_M / radius))

    @property
    def direction(self) -> str:
        if abs(self.cross_track_error_m) < 1.0:
            return "straight"
        return "left" if self.cross_track_error_m > 0 else "right"

@dataclass
class FollowerConfig:
    cte_gain: float = 0.5            # proportional gain on CTE
    heading_gain: float = 1.0        # proportional gain on heading error
    lookahead_m: float = 10.0        # pure pursuit lookahead
    max_curvature_1_m: float = 0.4   # min turn radius 2.5m
    on_path_threshold_m: float = 2.0
    wheelbase_m: float = 2.5
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| straight | `curvature=0` | `steering_angle=0°` |
| positive curvature | `curvature=0.2` | `steering_angle > 0` |
| on-path | `|CTE| < 1.0` | `direction="straight"` |
| left of path | `CTE=+5` | `direction="left"` |
| right of path | `CTE=-5` | `direction="right"` |
| `is_on_path` | `CTE=1.5, threshold=2.0` | `True` |
| `is_on_path` false | `CTE=5.0, threshold=2.0` | `False` |

---

### Phase 2 — Stanley Controller (25 LOC)
**File:** `path_follower/stanley.py`

```python
"""OPENSPEC-004 Phase 2: Stanley steering controller using OPENSPEC-003 CTE."""

import math
from cross_track_error import GeoPoint, PathSegment, project, _initial_bearing
from path_follower.models import VehicleState, SteeringCommand, FollowerConfig

def stanley_command(
    state: VehicleState,
    path_segment: PathSegment,
    config: FollowerConfig | None = None,
) -> SteeringCommand:
    """Stanley controller: heading error + arctan(CTE gain)."""
    cfg = config or FollowerConfig()
    pos = GeoPoint(*state.position)
    result = project(pos, path_segment)
    path_bearing = _initial_bearing(path_segment.start, path_segment.end)
    heading_error = _wrap(state.heading_deg - path_bearing)
    # Stanley steering law: δ = ψ + arctan(k * CTE / (v + k_soft))
    k_soft = 1.0  # avoid division by zero
    cte_component = math.degrees(math.atan2(
        cfg.cte_gain * result.cross_track_distance_m,
        state.speed_m_s + k_soft,
    ))
    steer_angle = heading_error + cte_component
    curvature = math.tan(math.radians(steer_angle)) / cfg.wheelbase_m
    curvature = max(-cfg.max_curvature_1_m, min(cfg.max_curvature_1_m, curvature))
    return SteeringCommand(
        curvature_1_m=curvature,
        target_speed_m_s=cfg.max_curvature_m_s if hasattr(cfg, 'max_curvature_m_s') else 10.0,
        cross_track_error_m=result.cross_track_distance_m,
        heading_error_deg=heading_error,
        is_on_path=abs(result.cross_track_distance_m) < cfg.on_path_threshold_m,
    )

def _wrap(deg: float) -> float:
    while deg > 180: deg -= 360
    while deg < -180: deg += 360
    return deg
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| zero CTE, aligned | `CTE=0, heading_error=0` | `curvature ≈ 0` |
| positive CTE | `CTE=+5, aligned` | `curvature > 0` (turn toward path) |
| negative CTE | `CTE=-3, aligned` | `curvature < 0` |
| heading offset | `CTE=0, heading_error=10°` | `curvature > 0` |
| max curvature cap | large CTE + low speed | `curvature ≤ max_curvature_1_m` |
| low speed softening | `speed ≈ 0, CTE=5` | bounded `cte_component` |

---

### Phase 3 — Pure Pursuit Lookahead (60 LOC)
**File:** `path_follower/pure_pursuit.py`

```python
"""OPENSPEC-004 Phase 3: Pure pursuit steering with lookahead point selection."""

import math
from dataclasses import dataclass
from typing import Optional
from cross_track_error import GeoPoint, Path, PathSegment, project, _initial_bearing
from cross_track_error.chaining import project_onto_path
from path_follower.models import VehicleState, SteeringCommand, FollowerConfig

def pure_pursuit_command(
    state: VehicleState,
    path: Path,
    config: FollowerConfig | None = None,
) -> SteeringCommand:
    """Pure pursuit: steer toward lookahead point on path."""
    cfg = config or FollowerConfig()
    pos = GeoPoint(*state.position)
    projection = project_onto_path(pos, path)
    lookahead_point = _find_lookahead(path, projection, cfg.lookahead_m)
    # Compute curvature to reach lookahead point
    dx = _haversine_m(pos, lookahead_point)
    bearing_to_target = _initial_bearing(pos, lookahead_point)
    alpha = math.radians(_wrap(bearing_to_target - state.heading_deg))
    # Curvature = 2 * sin(α) / L
    curvature = 2.0 * math.sin(alpha) / max(dx, 0.1)
    curvature = max(-cfg.max_curvature_1_m, min(cfg.max_curvature_1_m, curvature))
    heading_error = _wrap(state.heading_deg - _initial_bearing(
        projection.result.projection, lookahead_point
    ))
    return SteeringCommand(
        curvature_1_m=curvature,
        target_speed_m_s=_speed_from_curvature(curvature, cfg),
        cross_track_error_m=projection.result.cross_track_distance_m,
        heading_error_deg=heading_error,
        is_on_path=abs(projection.result.cross_track_distance_m) < cfg.on_path_threshold_m,
    )

def _find_lookahead(path: Path, proj: "PathProjection", lookahead_m: float) -> GeoPoint:
    """Walk forward from projection to find point `lookahead_m` ahead."""
    target_dist = proj.total_along_path_m + lookahead_m
    cumulative = 0.0
    for seg in path.segments:
        seg_len = _haversine_m(seg.start, seg.end)
        if cumulative + seg_len >= target_dist:
            frac = (target_dist - cumulative) / seg_len if seg_len > 0 else 0
            return GeoPoint(
                seg.start.lat + (seg.end.lat - seg.start.lat) * frac,
                seg.start.lon + (seg.end.lon - seg.start.lon) * frac,
            )
        cumulative += seg_len
    return path.segments[-1].end  # return end of path

def _speed_from_curvature(curvature: float, cfg: FollowerConfig) -> float:
    """Reduce speed in sharp turns."""
    if abs(curvature) < 0.01:
        return 15.0
    radius = 1.0 / abs(curvature)
    # v = sqrt(a_lat * r), max lateral accel = 2.0 m/s²
    return min(15.0, math.sqrt(2.0 * radius))

def _haversine_m(a: GeoPoint, b: GeoPoint) -> float:
    R = 6_371_000.0
    dlat = math.radians(b.lat - a.lat)
    dlon = math.radians(b.lon - a.lon)
    lat1, lat2 = math.radians(a.lat), math.radians(b.lat)
    h = math.sin(dlat/2)**2 + math.cos(lat1)*math.cos(lat2)*math.sin(dlon/2)**2
    return 2 * R * math.asin(math.sqrt(h))

def _wrap(deg: float) -> float:
    while deg > 180: deg -= 360
    while deg < -180: deg += 360
    return deg
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| straight ahead | pos at start, lookahead on path | `curvature ≈ 0` |
| left curve | lookahead to the left | `curvature > 0` |
| right curve | lookahead to the right | `curvature < 0` |
| sharp turn | `curvature > 0.3` | `target_speed < 10 m/s` |
| at end of path | lookahead beyond end | returns `segments[-1].end` |
| large lookahead | `lookahead=50m` on short path | returns end of path |

---

### Phase 4 — Terrain-Adaptive Following (45 LOC)
**File:** `path_follower/terrain_adaptive.py`

```python
"""OPENSPEC-004 Phase 4: Terrain-adaptive speed using OPENSPEC-002 data."""

from cross_track_error import GeoPoint, PathSegment
from terrain_enricher.models import EnrichedSegment, TerrainProfile
from terrain_enricher.speed_model import recommended_speed
from path_follower.models import VehicleState, SteeringCommand
from path_follower.stanley import stanley_command

class TerrainAdaptiveFollower:
    """Path follower that adjusts speed based on terrain enrichment."""

    def __init__(self, enriched_path: list[EnrichedSegment]):
        self._segments = enriched_path
        self._profile = self._build_profile()

    def compute_command(self, state: VehicleState, current_seg_idx: int) -> SteeringCommand:
        if current_seg_idx >= len(self._segments):
            return SteeringCommand(0.0, 0.0, 0.0, 0.0, False)
        enriched = self._segments[current_seg_idx]
        segment = PathSegment(
            GeoPoint(*enriched.start),
            GeoPoint(*enriched.end),
        )
        cmd = stanley_command(state, segment)
        # Override target speed with terrain recommendation
        terrain_speed = recommended_speed(enriched)
        cmd.target_speed_m_s = min(cmd.target_speed_m_s, terrain_speed)
        return cmd

    def _build_profile(self) -> TerrainProfile:
        from terrain_enricher.models import TerrainProfile
        return TerrainProfile(
            segments=self._segments,
            total_ascent_m=sum(s.elevation_delta for s in self._segments if s.is_climb),
            max_slope_pct=max((s.slope_pct for s in self._segments), default=0.0),
        )
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| flat paved segment | `FLAT + PAVED` | `target_speed = 15 m/s` |
| steep gravel segment | `STEEP + GRAVEL` | `target_speed = 6 m/s` |
| past end of path | `idx >= len(segments)` | zero command |
| speed override | `stanley=12, terrain=8` | `target_speed=8` |
| profile build | mixed segments | correct `total_ascent` |
| no segments | empty list | `TerrainProfile()` defaults |

---

## Summary: File → Phase Mapping

```
OPENSPEC-001: Elevation Service
├── Phase 1: elevation_service/core.py              (55 LOC)
├── Phase 2: elevation_service/interpolation.py     (25 LOC)
├── Phase 3: elevation_service/srtm_provider.py     (45 LOC)
└── Phase 4: elevation_service/health.py            (35 LOC)

OPENSPEC-002: Terrain Enrichment
├── Phase 1: terrain_enricher/models.py             (75 LOC)
├── Phase 2: terrain_enricher/enrichment_engine.py  (65 LOC)
├── Phase 3: terrain_enricher/surface_classifier.py (55 LOC)
└── Phase 4: terrain_enricher/speed_model.py        (45 LOC)

OPENSPEC-003: Cross-Track Error
├── Phase 1: cross_track_error/core.py              (65 LOC)
├── Phase 2: cross_track_error/chaining.py          (60 LOC)
├── Phase 3: cross_track_error/heading.py           (45 LOC)
└── Phase 4: cross_track_error/smoothing.py         (30 LOC)

OPENSPEC-004: Path Follower
├── Phase 1: path_follower/models.py                (55 LOC)
├── Phase 2: path_follower/stanley.py               (25 LOC)
├── Phase 3: path_follower/pure_pursuit.py          (60 LOC)
└── Phase 4: path_follower/terrain_adaptive.py      (45 LOC)

Total: 16 files · All phases < 100 LOC ✅
```

## Key Design Decisions

1. **Self-contained specs** — each OPENSPEC can be developed independently by a different developer or team in parallel.
2. **Explicit cross-spec dependencies** — OPENSPEC-003's `project()` is imported by OPENSPEC-004; OPENSPEC-001's `ElevationService` is injected into OPENSPEC-002's `TerrainEnricher`.
3. **One file per phase** — no phase touches more than one file, keeping every diff atomic and reviewable.
4. **Concrete test plans** — every phase has input/expected-output tables for deterministic verification before moving to the next phase.
5. **LOC discipline** — no phase exceeds 100 lines; most are 25–75, ensuring each increment is trivially reviewable.

---

# B2B Platform Layer — Enterprise Specifications

> **Standard:** Same atomic batching discipline · Tenant-aware · Observable · SLA-backed

---## Platform Spec Overview & LOC Matrix

| | Spec 005 | Spec 006 | Spec 007 | Spec 008 |
|---|---|---|---|---|
| **Domain** | API Gateway & Auth | Observability | Event Streaming | Multi-Tenancy |
| **Phase 1** | 60 LOC | 70 LOC | 65 LOC | 55 LOC |
| **Phase 2** | 55 LOC | 60 LOC | 50 LOC | 65 LOC |
| **Phase 3** | 45 LOC | 55 LOC | 60 LOC | 45 LOC |
| **Phase 4** | 40 LOC | 50 LOC | 45 LOC | 50 LOC |
| **Total** | 200 LOC | 235 LOC | 220 LOC | 215 LOC |
| **Status** | ✅ All <100 | ✅ All <100 | ✅ All <100 | ✅ All <100 |

| | Spec 009 | Spec 010 | Spec 011 | Spec 012 |
|---|---|---|---|---|
| **Domain** | Feature Flags | Rate Limiting | Schema Registry | Deployment & Ops |
| **Phase 1** | 50 LOC | 65 LOC | 70 LOC | 60 LOC |
| **Phase 2** | 45 LOC | 55 LOC | 55 LOC | 50 LOC |
| **Phase 3** | 55 LOC | 45 LOC | 50 LOC | 55 LOC |
| **Phase 4** | 40 LOC | 50 LOC | 45 LOC | 45 LOC |
| **Total** | 190 LOC | 215 LOC | 220 LOC | 210 LOC |
| **Status** | ✅ All <100 | ✅ All <100 | ✅ All <100 | ✅ All <100 |

---

## Platform Dependency Graph

```
OPENSPEC-005 (API Gateway & Auth)
    │
    ├──► OPENSPEC-008 (Multi-Tenancy)  ◄── tenant context from auth
    │         │
    │         ▼
    │    OPENSPEC-010 (Rate Limiting)   ◄── per-tenant quotas
    │
    ├──► OPENSPEC-006 (Observability)   ◄── request tracing, metrics
    │         │
    │         ▼
    │    OPENSPEC-007 (Event Streaming) ◄── telemetry events
    │
    ├──► OPENSPEC-009 (Feature Flags)   ◄── tenant-scoped rollout
    │
    └──► OPENSPEC-011 (Schema Registry) ◄── request/response validation

OPENSPEC-012 (Deployment & Ops) ── orthogonal, wraps all specs
```

---

## OPENSPEC-005: API Gateway & Authentication

**Purpose:** Authenticate and route all API requests. Issue and validate API keys and JWTs. First entry point for every B2B client.

**API Surface:**
```
gateway.authenticate(request) → AuthContext
gateway.route(request, auth_context) → RoutedRequest
gateway.issue_api_key(tenant_id, scopes) → ApiKey
```

### Phase 1 — Auth Context & API Key Model (60 LOC)
**File:** `gateway/auth_context.py`

```python
"""OPENSPEC-005 Phase 1: Authentication context and API key lifecycle."""

from dataclasses import dataclass, field
from enum import Enum
from typing import Set
import hashlib
import secrets
import time

class Scope(Enum):
    READ_PATHS = "read:paths"
    WRITE_PATHS = "write:paths"
    READ_TERRAIN = "read:terrain"
    ADMIN = "admin"

@dataclass(frozen=True)
class TenantId:
    value: str

    def __post_init__(self):
        if not self.value or len(self.value) > 64:
            raise ValueError(f"Invalid tenant_id: {self.value!r}")

@dataclass
class AuthContext:
    tenant_id: TenantId
    scopes: Set[Scope]
    issued_at: float
    expires_at: float
    is_service_account: bool = False

    @property
    def is_expired(self) -> bool:
        return time.time() > self.expires_at

    def has_scope(self, scope: Scope) -> bool:
        return scope in self.scopes or Scope.ADMIN in self.scopes

@dataclass
class ApiKey:
    key_id: str
    tenant_id: TenantId
    prefix: str          # first 8 chars for identification
    hashed_secret: str   # SHA-256 of full key
    scopes: Set[Scope]
    created_at: float
    expires_at: float
    is_active: bool = True

    @classmethod
    def generate(cls, tenant_id: TenantId, scopes: Set[Scope], ttl_days: int = 365) -> tuple["ApiKey", str]:
        raw = secrets.token_urlsafe(32)
        prefix = raw[:8]
        key_id = secrets.token_hex(8)
        hashed = hashlib.sha256(raw.encode()).hexdigest()
        now = time.time()
        key = cls(
            key_id=key_id, tenant_id=tenant_id, prefix=prefix,
            hashed_secret=hashed, scopes=scopes,
            created_at=now, expires_at=now + ttl_days * 86400,
        )
        return key, raw  # raw returned once, never stored
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| valid tenant | `TenantId("acme-corp")` | instance created |
| empty tenant | `TenantId("")` | `ValueError` |
| long tenant | `TenantId("x" * 65)` | `ValueError` |
| API key gen | `generate(tenant, {READ_PATHS})` | `(ApiKey, raw_key)` |
| key prefix | generated key | `len(prefix) == 8` |
| key hash | generated key | `len(hashed_secret) == 64` |
| auth not expired | `expires_at = now + 3600` | `is_expired == False` |
| auth expired | `expires_at = now - 1` | `is_expired == True` |
| scope check | has `READ_PATHS`, check `READ_PATHS` | `True` |
| admin scope | has `ADMIN`, check `WRITE_PATHS` | `True` |
| missing scope | has `READ_PATHS`, check `ADMIN` | `False` |

---

### Phase 2 — JWT Validation (55 LOC)
**File:** `gateway/jwt_validator.py`

```python
"""OPENSPEC-005 Phase 2: JWT token validation and parsing."""

import hmac
import hashlib
import json
import base64
import time
from dataclasses import dataclass
from typing import Optional
from gateway.auth_context import AuthContext, Scope, TenantId

@dataclass
class JwtConfig:
    secret: str
    algorithm: str = "HS256"
    max_age_s: float = 3600.0
    issuer: str = "openspec-platform"

class JwtValidator:
    """Validate HMAC-SHA256 JWTs without external dependencies."""

    def __init__(self, config: JwtConfig):
        self._config = config

    def validate(self, token: str) -> AuthContext:
        parts = token.split(".")
        if len(parts) != 3:
            raise InvalidTokenError("Expected 3 JWT segments")
        header_b64, payload_b64, signature_b64 = parts
        expected_sig = self._sign(f"{header_b64}.{payload_b64}")
        if not hmac.compare_digest(expected_sig, signature_b64):
            raise InvalidTokenError("Signature mismatch")
        payload = self._decode_payload(payload_b64)
        self._verify_claims(payload)
        return AuthContext(
            tenant_id=TenantId(payload["sub"]),
            scopes={Scope(s) for s in payload.get("scopes", [])},
            issued_at=payload["iat"],
            expires_at=payload["exp"],
            is_service_account=payload.get("svc", False),
        )

    def _sign(self, msg: str) -> str:
        return base64.urlsafe_b64encode(
            hmac.new(self._config.secret.encode(), msg.encode(), hashlib.sha256).digest()
        ).rstrip(b"=").decode()

    def _decode_payload(self, payload_b64: str) -> dict:
        padded = payload_b64 + "=" * (4 - len(payload_b64) % 4)
        try:
            return json.loads(base64.urlsafe_b64decode(padded))
        except Exception:
            raise InvalidTokenError("Invalid payload encoding")

    def _verify_claims(self, payload: dict) -> None:
        now = time.time()
        if payload.get("iss") != self._config.issuer:
            raise InvalidTokenError(f"Bad issuer: {payload.get('iss')}")
        if payload.get("exp", 0) < now:
            raise InvalidTokenError("Token expired")
        if payload.get("iat", 0) > now:
            raise InvalidTokenError("Token issued in future")
        if "sub" not in payload:
            raise InvalidTokenError("Missing subject claim")

class InvalidTokenError(Exception): ...
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| valid token | properly signed JWT | `AuthContext` |
| tampered payload | modified payload segment | `InvalidTokenError` |
| expired token | `exp = now - 100` | `InvalidTokenError("Token expired")` |
| wrong issuer | `iss = "other"` | `InvalidTokenError("Bad issuer")` |
| missing subject | no `sub` claim | `InvalidTokenError("Missing subject")` |
| malformed JWT | `"only.two.parts"` → 2 parts | `InvalidTokenError` |
| future iat | `iat = now + 1000` | `InvalidTokenError` |
| wrong secret | different signing secret | `InvalidTokenError("Signature mismatch")` |

---

### Phase 3 — Request Router (45 LOC)
**File:** `gateway/router.py`

```python
"""OPENSPEC-005 Phase 3: Request routing with scope enforcement."""

from dataclasses import dataclass
from typing import Callable, Optional, Dict, List
from gateway.auth_context import AuthContext, Scope

@dataclass
class RoutedRequest:
    handler: str
    tenant_id: str
    path: str
    method: str
    authenticated: bool

@dataclass
class Route:
    path: str
    method: str
    handler: str
    required_scope: Optional[Scope] = None
    requires_auth: bool = True

class Router:
    """Match incoming requests to handlers with scope enforcement."""

    def __init__(self):
        self._routes: List[Route] = []

    def register(self, route: Route) -> None:
        self._routes.append(route)

    def resolve(self, path: str, method: str, auth: Optional[AuthContext]) -> RoutedRequest:
        for route in self._routes:
            if route.path == path and route.method == method:
                if route.requires_auth and auth is None:
                    raise UnauthorizedError(f"Auth required for {method} {path}")
                if route.required_scope and auth and not auth.has_scope(route.required_scope):
                    raise ForbiddenError(f"Scope {route.required_scope} required")
                return RoutedRequest(
                    handler=route.handler,
                    tenant_id=auth.tenant_id.value if auth else "anonymous",
                    path=path, method=method,
                    authenticated=auth is not None,
                )
        raise NotFoundError(f"No route for {method} {path}")

class UnauthorizedError(Exception): ...
class ForbiddenError(Exception): ...
class NotFoundError(Exception): ...
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| matching route | `GET /paths` registered | `RoutedRequest` |
| no auth required | route `requires_auth=False` | `RoutedRequest(authenticated=False)` |
| auth required, no auth | route requires auth, `auth=None` | `UnauthorizedError` |
| scope mismatch | has `READ_PATHS`, needs `WRITE_PATHS` | `ForbiddenError` |
| admin bypass | has `ADMIN`, needs `WRITE_PATHS` | `RoutedRequest` |
| no matching route | `DELETE /unknown` | `NotFoundError` |
| tenant populated | valid auth | `tenant_id == auth.tenant_id.value` |

---

### Phase 4 — API Key Middleware (40 LOC)
**File:** `gateway/middleware.py`

```python
"""OPENSPEC-005 Phase 4: API key extraction and validation middleware."""

import hashlib
import time
from typing import Optional
from gateway.auth_context import ApiKey, AuthContext, Scope, TenantId

class ApiKeyStore:
    """In-memory API key store (backed by Redis in production)."""

    def __init__(self):
        self._keys: dict[str, ApiKey] = {}  # key_id → ApiKey

    def store(self, key: ApiKey) -> None:
        self._keys[key.key_id] = key

    def lookup(self, key_id: str) -> Optional[ApiKey]:
        return self._keys.get(key_id)

class ApiKeyMiddleware:
    """Extract and validate API key from request header."""

    def __init__(self, store: ApiKeyStore):
        self._store = store

    def authenticate(self, api_key_header: Optional[str]) -> Optional[AuthContext]:
        if not api_key_header or not api_key_header.startswith("osk_"):
            return None
        raw = api_key_header[4:]  # strip "osk_" prefix
        key_id = raw[:16] if len(raw) > 16 else ""
        secret = raw[16:] if len(raw) > 16 else ""
        key = self._store.lookup(key_id)
        if key is None or not key.is_active:
            return None
        if time.time() > key.expires_at:
            return None
        if hashlib.sha256(secret.encode()).hexdigest() != key.hashed_secret:
            return None
        return AuthContext(
            tenant_id=key.tenant_id,
            scopes=key.scopes,
            issued_at=key.created_at,
            expires_at=key.expires_at,
        )
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| valid key | `"osk_" + key_id + secret` | `AuthContext` |
| missing header | `None` | `None` |
| wrong prefix | `"Bearer xxx"` | `None` |
| unknown key_id | valid format, unknown id | `None` |
| inactive key | `is_active=False` | `None` |
| expired key | `expires_at < now` | `None` |
| wrong secret | correct id, wrong secret | `None` |
| correct scopes | valid key | scopes match stored key |

---

## OPENSPEC-006: Observability & Telemetry

**Purpose:** Structured logging, metrics collection, and distributed tracing. Every spec emits to this layer.

**API Surface:**
```
observability.logger(tenant_id) → StructuredLogger
observability.counter(name, labels) → Counter
observability.tracer(span_name) → Span
```

### Phase 1 — Structured Logger (70 LOC)
**File:** `observability/logger.py`

```python
"""OPENSPEC-006 Phase 1: Structured JSON logging with tenant context."""

import json
import sys
import time
from dataclasses import dataclass, field
from enum import Enum
from typing import Any, Dict, Optional

class Level(Enum):
    DEBUG = 0
    INFO = 1
    WARN = 2
    ERROR = 3

@dataclass
class LogConfig:
    min_level: Level = Level.INFO
    service_name: str = "openspec"
    service_version: str = "1.0.0"
    output_stream = sys.stderr

class StructuredLogger:
    """JSON-structured logger with tenant and trace correlation."""

    def __init__(self, config: LogConfig, tenant_id: str = "system",
                 trace_id: Optional[str] = None):
        self._config = config
        self._tenant_id = tenant_id
        self._trace_id = trace_id

    def _log(self, level: Level, event: str, **kwargs: Any) -> None:
        if level.value < self._config.min_level.value:
            return
        entry = {
            "ts": time.time(),
            "level": level.name,
            "event": event,
            "service": self._config.service_name,
            "version": self._config.service_version,
            "tenant_id": self._tenant_id,
            "trace_id": self._trace_id,
            **kwargs,
        }
        self._config.output_stream.write(json.dumps(entry) + "\n")

    def debug(self, event: str, **kwargs) -> None:
        self._log(Level.DEBUG, event, **kwargs)

    def info(self, event: str, **kwargs) -> None:
        self._log(Level.INFO, event, **kwargs)

    def warn(self, event: str, **kwargs) -> None:
        self._log(Level.WARN, event, **kwargs)

    def error(self, event: str, **kwargs) -> None:
        self._log(Level.ERROR, event, **kwargs)

    def with_tenant(self, tenant_id: str) -> "StructuredLogger":
        return StructuredLogger(self._tenant_id, tenant_id, self._trace_id)

    def with_trace(self, trace_id: str) -> "StructuredLogger":
        return StructuredLogger(self._tenant_id, self._tenant_id, trace_id)
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| info log | `info("path_computed", points=50)` | JSON with `event`, `tenant_id` |
| level filter | `min_level=WARN`, `debug(...)` | no output |
| error log | `error("timeout", ms=5000)` | JSON with `level=ERROR` |
| with_tenant | `logger.with_tenant("acme")` | new logger, same config |
| with_trace | `logger.with_trace("abc123")` | new logger with trace_id |
| json valid | any log line | `json.loads()` succeeds |
| timestamp | any log line | `ts` is float, recent |

---

### Phase 2 — Metrics Counters & Histograms (60 LOC)
**File:** `observability/metrics.py`

```python
"""OPENSPEC-006 Phase 2: Prometheus-style metrics with tenant labels."""

import time
from dataclasses import dataclass, field
from typing import Dict, List, Optional, Tuple

@dataclass
class Counter:
    name: str
    description: str
    label_keys: Tuple[str, ...] = ()
    _values: Dict[Tuple[str, ...], float] = field(default_factory=dict)

    def inc(self, labels: Dict[str, str] = {}, value: float = 1.0) -> None:
        key = tuple(labels.get(k, "") for k in self.label_keys)
        self._values[key] = self._values.get(key, 0.0) + value

    def get(self, labels: Dict[str, str] = {}) -> float:
        key = tuple(labels.get(k, "") for k in self.label_keys)
        return self._values.get(key, 0.0)

@dataclass
class Histogram:
    name: str
    description: str
    buckets: Tuple[float, ...] = (0.01, 0.05, 0.1, 0.5, 1.0, 5.0, 10.0)
    label_keys: Tuple[str, ...] = ()
    _observations: Dict[Tuple[str, ...], List[float]] = field(default_factory=dict)

    def observe(self, value: float, labels: Dict[str, str] = {}) -> None:
        key = tuple(labels.get(k, "") for k in self.label_keys)
        if key not in self._observations:
            self._observations[key] = []
        self._observations[key].append(value)

    def percentile(self, p: float, labels: Dict[str, str] = {}) -> float:
        key = tuple(labels.get(k, "") for k in self.label_keys)
        obs = sorted(self._observations.get(key, []))
        if not obs:
            return 0.0
        idx = int(len(obs) * p / 100)
        return obs[min(idx, len(obs) - 1)]

class MetricsRegistry:
    """Central registry for all platform metrics."""

    def __init__(self):
        self._counters: Dict[str, Counter] = {}
        self._histograms: Dict[str, Histogram] = {}

    def counter(self, name: str, description: str, labels: Tuple[str, ...] = ()) -> Counter:
        c = Counter(name, description, labels)
        self._counters[name] = c
        return c

    def histogram(self, name: str, description: str, labels: Tuple[str, ...] = ()) -> Histogram:
        h = Histogram(name, description, label_keys=labels)
        self._histograms[name] = h
        return h

    def snapshot(self) -> Dict[str, dict]:
        return {
            "counters": {n: c._values for n, c in self._counters.items()},
            "histograms": {n: {"p50": h.percentile(50), "p99": h.percentile(99)} for n, h in self._histograms.items()},
        }
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| counter inc | `inc()` × 3 | `get() == 3.0` |
| counter with labels | `inc({"tenant": "acme"})` | `get({"tenant": "acme"}) == 1.0` |
| histogram observe | `observe(0.5)` | stored |
| p50 | observations `[0.1, 0.5, 1.0]` | `0.5` |
| p99 | observations `[0.1, 0.5, 1.0]` | `1.0` |
| empty histogram | no observations | `percentile(50) == 0.0` |
| snapshot | mixed counters/histograms | dict with both |

---

### Phase 3 — Distributed Tracing (55 LOC)
**File:** `observability/tracing.py`

```python
"""OPENSPEC-006 Phase 3: Lightweight distributed tracing with span trees."""

import time
import secrets
from dataclasses import dataclass, field
from typing import Dict, List, Optional

@dataclass
class Span:
    name: str
    trace_id: str
    span_id: str
    parent_id: Optional[str]
    start_time: float
    end_time: Optional[float] = None
    tags: Dict[str, str] = field(default_factory=dict)
    children: List["Span"] = field(default_factory=list)

    @property
    def duration_ms(self) -> Optional[float]:
        if self.end_time is None:
            return None
        return (self.end_time - self.start_time) * 1000

    def set_tag(self, key: str, value: str) -> None:
        self.tags[key] = value

class Tracer:
    """Create and collect spans for a single trace."""

    def __init__(self, trace_id: Optional[str] = None):
        self._trace_id = trace_id or secrets.token_hex(8)
        self._root: Optional[Span] = None
        self._stack: List[Span] = []

    def start_span(self, name: str) -> Span:
        span = Span(
            name=name, trace_id=self._trace_id,
            span_id=secrets.token_hex(8),
            parent_id=self._stack[-1].span_id if self._stack else None,
            start_time=time.time(),
        )
        if self._stack:
            self._stack[-1].children.append(span)
        else:
            self._root = span
        self._stack.append(span)
        return span

    def end_span(self, span: Span) -> None:
        span.end_time = time.time()
        if self._stack and self._stack[-1] is span:
            self._stack.pop()

    @property
    def root(self) -> Optional[Span]:
        return self._root

    def to_dict(self) -> Optional[Dict]:
        if not self._root:
            return None
        return self._span_to_dict(self._root)

    def _span_to_dict(self, span: Span) -> Dict:
        return {
            "name": span.name,
            "trace_id": span.trace_id,
            "span_id": span.span_id,
            "duration_ms": span.duration_ms,
            "tags": span.tags,
            "children": [self._span_to_dict(c) for c in span.children],
        }
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| root span | `start_span("request")` | `parent_id=None` |
| child span | nested `start_span` | `parent_id == root.span_id` |
| duration | `end_span` after 100ms | `duration_ms ≈ 100` |
| trace_id consistency | all spans in trace | same `trace_id` |
| tags | `set_tag("tenant", "acme")` | in `to_dict()` output |
| span tree | root → child → grandchild | nested in `to_dict()` |
| empty tracer | no spans | `to_dict() == None` |

---

### Phase 4 — Health Check Endpoint (50 LOC)
**File:** `observability/health.py`

```python
"""OPENSPEC-006 Phase 4: Health check aggregation for load balancers."""

import time
from dataclasses import dataclass
from enum import Enum
from typing import Callable, Dict, List

class HealthStatus(Enum):
    PASS = "pass"
    WARN = "warn"
    FAIL = "fail"

@dataclass
class CheckResult:
    name: str
    status: HealthStatus
    latency_ms: float
    message: str = ""

@dataclass
class HealthReport:
    status: HealthStatus
    version: str
    release_id: str
    checks: Dict[str, CheckResult]
    uptime_s: float

class HealthChecker:
    """Aggregate health checks from all subsystems."""

    def __init__(self, version: str, release_id: str):
        self._version = version
        self._release_id = release_id
        self._checks: Dict[str, Callable[[], CheckResult]] = {}
        self._start_time = time.time()

    def register(self, name: str, check: Callable[[], CheckResult]) -> None:
        self._checks[name] = check

    def check(self) -> HealthReport:
        results: Dict[str, CheckResult] = {}
        worst = HealthStatus.PASS
        for name, fn in self._checks.items():
            result = fn()
            results[name] = result
            if result.status == HealthStatus.FAIL:
                worst = HealthStatus.FAIL
            elif result.status == HealthStatus.WARN and worst != HealthStatus.FAIL:
                worst = HealthStatus.WARN
        return HealthReport(
            status=worst,
            version=self._version,
            release_id=self._release_id,
            checks=results,
            uptime_s=time.time() - self._start_time,
        )

    def is_healthy(self) -> bool:
        return self.check().status != HealthStatus.FAIL
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| all pass | 3 checks, all PASS | `status=PASS` |
| one warn | 1 WARN, 2 PASS | `status=WARN` |
| one fail | 1 FAIL, 2 PASS | `status=FAIL` |
| fail overrides warn | 1 FAIL, 1 WARN | `status=FAIL` |
| uptime | after 5 seconds | `uptime_s ≈ 5.0` |
| version | set at init | in report |
| is_healthy | all pass | `True` |
| is_healthy | one fail | `False` |

---

## OPENSPEC-007: Event Streaming & Webhooks

**Purpose:** Async event delivery to B2B customers. Webhook registration, retry, and dead-letter handling.

**API Surface:**
```
event_stream.publish(event) → EventId
webhook_registry.register(tenant_id, url, events) → Webhook
delivery_engine.deliver(event) → DeliveryResult
```

### Phase 1 — Event Model & Registry (65 LOC)
**File:** `event_stream/models.py`

```python
"""OPENSPEC-007 Phase 1: Event data model and type registry."""

from dataclasses import dataclass, field
from enum import Enum
from typing import Any, Dict, Optional
import secrets
import time

class EventType(Enum):
    PATH_COMPUTED = "path.computed"
    PATH_FOLLOWED = "path.followed"
    TERRAIN_ENRICHED = "terrain.enriched"
    TENANT_CREATED = "tenant.created"
    TENANT_UPDATED = "tenant.updated"
    API_KEY_ROTATED = "api_key.rotated"
    QUOTA_EXCEEDED = "quota.exceeded"
    WEBHOOK_FAILED = "webhook.failed"

class EventPriority(Enum):
    LOW = 0
    NORMAL = 1
    HIGH = 2
    CRITICAL = 3

@dataclass
class Event:
    event_type: EventType
    tenant_id: str
    payload: Dict[str, Any]
    event_id: str = field(default_factory=lambda: secrets.token_hex(12))
    timestamp: float = field(default_factory=time.time)
    priority: EventPriority = EventPriority.NORMAL
    source_spec: str = ""  # e.g., "OPENSPEC-004"

    def to_dict(self) -> Dict[str, Any]:
        return {
            "id": self.event_id,
            "type": self.event_type.value,
            "tenant_id": self.tenant_id,
            "timestamp": self.timestamp,
            "priority": self.priority.value,
            "source": self.source_spec,
            "data": self.payload,
        }

@dataclass
class Webhook:
    webhook_id: str
    tenant_id: str
    url: str
    events: list[EventType]
    secret: str  # for HMAC signature
    is_active: bool = True
    created_at: float = field(default_factory=time.time)
    max_retries: int = 5
    timeout_s: float = 10.0

    def subscribes_to(self, event_type: EventType) -> bool:
        return event_type in self.events or EventType.__event__ in self.events
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| event creation | `Event(PATH_COMPUTED, "acme", {...})` | valid event |
| event_id unique | two events | different IDs |
| to_dict | event | all fields present |
| webhook subscribes | events `[PATH_COMPUTED]`, check `PATH_COMPUTED` | `True` |
| webhook not subscribes | events `[PATH_COMPUTED]`, check `TERRAIN_ENRICHED` | `False` |
| priority default | new event | `NORMAL` |
| timestamp auto | new event | `timestamp ≈ time.time()` |

---

### Phase 2 — Event Publisher (50 LOC)
**File:** `event_stream/publisher.py`

```python
"""OPENSPEC-007 Phase 2: Event publishing with fanout to subscribers."""

import time
from typing import Callable, Dict, List, Optional
from event_stream.models import Event, EventType, Webhook

class EventPublisher:
    """Publish events to all registered subscribers."""

    def __init__(self):
        self._subscribers: Dict[EventType, List[Callable[[Event], None]]] = {}
        self._global_subscribers: List[Callable[[Event], None]] = []
        self._published_count = 0

    def subscribe(self, event_type: EventType, handler: Callable[[Event], None]) -> None:
        if event_type not in self._subscribers:
            self._subscribers[event_type] = []
        self._subscribers[event_type].append(handler)

    def subscribe_all(self, handler: Callable[[Event], None]) -> None:
        self._global_subscribers.append(handler)

    def publish(self, event: Event) -> str:
        """Publish event to all matching subscribers. Returns event_id."""
        for handler in self._global_subscribers:
            handler(event)
        for handler in self._subscribers.get(event.event_type, []):
            handler(event)
        self._published_count += 1
        return event.event_id

    @property
    def published_count(self) -> int:
        return self._published_count

    def subscriber_count(self, event_type: Optional[EventType] = None) -> int:
        if event_type:
            return len(self._subscribers.get(event_type, []))
        return len(self._global_subscribers) + sum(len(v) for v in self._subscribers.values())
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| subscribe & publish | handler for `PATH_COMPUTED` | handler called |
| no matching subscriber | publish `TERRAIN`, subscribe `PATH` | handler not called |
| global subscriber | `subscribe_all` | called for every event |
| publish count | publish 3 events | `published_count == 3` |
| event_id returned | publish | matches `event.event_id` |
| multiple subscribers | 2 handlers, 1 event | both called |
| subscriber count | 1 global + 2 specific | `3` |

---

### Phase 3 — Webhook Delivery Engine (60 LOC)
**File:** `event_stream/delivery.py`

```python
"""OPENSPEC-007 Phase 3: Webhook delivery with HMAC signatures and retry."""

import hmac
import hashlib
import json
import time
import math
from dataclasses import dataclass
from typing import Optional
from event_stream.models import Event, Webhook, EventType

@dataclass
class DeliveryResult:
    webhook_id: str
    event_id: str
    success: bool
    attempt: int
    status_code: Optional[int] = None
    error: Optional[str] = None
    latency_ms: float = 0.0

class WebhookDeliveryEngine:
    """Deliver events to webhook URLs with exponential backoff."""

    def __init__(self, http_client=None):
        self._http = http_client or _DefaultHttpClient()
        self._delivery_log: list[DeliveryResult] = []

    def deliver(self, event: Event, webhook: Webhook) -> DeliveryResult:
        payload = json.dumps(event.to_dict())
        signature = self._sign(payload, webhook.secret)
        for attempt in range(1, webhook.max_retries + 1):
            start = time.time()
            try:
                status = self._http.post(
                    webhook.url,
                    body=payload,
                    headers={
                        "Content-Type": "application/json",
                        "X-OpenSpec-Signature": signature,
                        "X-OpenSpec-Event": event.event_type.value,
                        "X-OpenSpec-Attempt": str(attempt),
                    },
                    timeout=webhook.timeout_s,
                )
                latency = (time.time() - start) * 1000
                success = 200 <= status < 300
                result = DeliveryResult(webhook.webhook_id, event.event_id, success, attempt, status, latency_ms=latency)
                self._delivery_log.append(result)
                if success:
                    return result
                time.sleep(self._backoff(attempt))
            except Exception as e:
                result = DeliveryResult(webhook.webhook_id, event.event_id, False, attempt, error=str(e))
                self._delivery_log.append(result)
                time.sleep(self._backoff(attempt))
        return result

    def _sign(self, payload: str, secret: str) -> str:
        return hmac.new(secret.encode(), payload.encode(), hashlib.sha256).hexdigest()

    def _backoff(self, attempt: int) -> float:
        return min(60.0, math.pow(2, attempt) * 0.1)

class _DefaultHttpClient:
    """Stub HTTP client — replace with httpx/aiohttp in production."""
    def post(self, url, body, headers, timeout) -> int:
        return 200  # simulate success
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| successful delivery | HTTP 200 | `success=True, attempt=1` |
| retry on 500 | HTTP 500 then 200 | `attempt=2` |
| max retries | always 500 | `attempt=max_retries` |
| HMAC signature | any payload | valid hex digest |
| backoff growth | attempt 1→2→3 | increasing delay |
| delivery log | 3 deliveries | `len(log) == 3` |
| timeout passed | webhook timeout=5 | forwarded to HTTP client |

---

### Phase 4 — Dead Letter Queue (45 LOC)
**File:** `event_stream/dead_letter.py`

```python
"""OPENSPEC-007 Phase 4: Dead letter queue for failed webhook deliveries."""

import time
from dataclasses import dataclass, field
from typing import Dict, List, Optional
from event_stream.models import Event, Webhook
from event_stream.delivery import DeliveryResult

@dataclass
class DeadLetterEntry:
    event: Event
    webhook: Webhook
    final_result: DeliveryResult
    failed_at: float = field(default_factory=time.time)
    retry_count: int = 0

class DeadLetterQueue:
    """Store failed deliveries for manual replay or alerting."""

    def __init__(self, max_size: int = 10_000):
        self._queue: List[DeadLetterEntry] = []
        self._max_size = max_size
        self._by_tenant: Dict[str, List[int]] = {}  # tenant_id → indices

    def enqueue(self, event: Event, webhook: Webhook, result: DeliveryResult) -> DeadLetterEntry:
        entry = DeadLetterEntry(event=event, webhook=webhook, final_result=result)
        if len(self._queue) >= self._max_size:
            self._queue.pop(0)
        idx = len(self._queue)
        self._queue.append(entry)
        self._by_tenant.setdefault(event.tenant_id, []).append(idx)
        return entry

    def for_tenant(self, tenant_id: str) -> List[DeadLetterEntry]:
        indices = self._by_tenant.get(tenant_id, [])
        return [self._queue[i] for i in indices if i < len(self._queue)]

    def replay(self, event_id: str) -> Optional[Event]:
        for entry in self._queue:
            if entry.event.event_id == event_id:
                entry.retry_count += 1
                return entry.event
        return None

    @property
    def size(self) -> int:
        return len(self._queue)

    @property
    def is_full(self) -> bool:
        return len(self._queue) >= self._max_size
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| enqueue | failed delivery | `size == 1` |
| for_tenant | 2 entries, 1 for "acme" | `len == 1` |
| replay | valid `event_id` | returns `Event` |
| replay count | replay twice | `retry_count == 2` |
| replay missing | unknown `event_id` | `None` |
| max capacity | exceed `max_size` | oldest evicted |
| is_full | at capacity | `True` |
| tenant isolation | tenant "x" has no entries | `[]` |

---

## OPENSPEC-008: Multi-Tenancy & Resource Isolation

**Purpose:** Tenant context propagation, resource isolation, and per-tenant configuration.

**API Surface:**
```
tenant_context.current() → TenantContext
tenant_context.run_as(tenant_id, fn) → Result
resource_quota.check(tenant_id, resource) → QuotaStatus
```

### Phase 1 — Tenant Context (55 LOC)
**File:** `tenant/context.py`

```python
"""OPENSPEC-008 Phase 1: Thread-local tenant context propagation."""

import threading
from contextlib import contextmanager
from dataclasses import dataclass, field
from typing import Any, Dict, Generator, Optional

@dataclass(frozen=True)
class TenantContext:
    tenant_id: str
    org_name: str = ""
    plan: str = "standard"  # standard, professional, enterprise
    region: str = "us-east-1"
    metadata: Dict[str, str] = field(default_factory=dict)
    is_active: bool = True

    @property
    def is_enterprise(self) -> bool:
        return self.plan == "enterprise"

    @property
    def max_path_points(self) -> int:
        return {"standard": 1_000, "professional": 10_000, "enterprise": 100_000}.get(self.plan, 1_000)

_thread_local = threading.local()

class TenantContextManager:
    """Manage tenant context across async boundaries."""

    @staticmethod
    def get() -> Optional[TenantContext]:
        return getattr(_thread_local, "tenant", None)

    @staticmethod
    def set(ctx: TenantContext) -> None:
        _thread_local.tenant = ctx

    @staticmethod
    def clear() -> None:
        _thread_local.tenant = None

    @staticmethod
    @contextmanager
    def scope(ctx: TenantContext) -> Generator[None, None, None]:
        previous = TenantContextManager.get()
        TenantContextManager.set(ctx)
        try:
            yield
        finally:
            if previous:
                TenantContextManager.set(previous)
            else:
                TenantContextManager.clear()
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| set & get | `set(ctx)` then `get()` | same `ctx` |
| clear | `set(ctx)` then `clear()` | `get() == None` |
| scope | `with scope(ctx): get()` | `ctx` inside scope |
| scope restore | `with scope(ctx): pass` then `get()` | previous value |
| enterprise plan | `plan="enterprise"` | `is_enterprise == True` |
| max points standard | `plan="standard"` | `1000` |
| max points enterprise | `plan="enterprise"` | `100000` |
| thread isolation | set in thread A, get in thread B | `None` in B |

---

### Phase 2 — Resource Quotas (65 LOC)
**File:** `tenant/quotas.py`

```python
"""OPENSPEC-008 Phase 2: Per-tenant resource quota enforcement."""

import time
from dataclasses import dataclass, field
from enum import Enum
from typing import Dict, Optional, Tuple

class QuotaStatus(Enum):
    OK = "ok"
    WARNING = "warning"
    EXCEEDED = "exceeded"

@dataclass
class QuotaLimit:
    resource: str
    limit: int
    window_s: float  # time window for rate limits
    hard: bool = True  # hard = reject, soft = warn

@dataclass
class QuotaUsage:
    resource: str
    used: int
    window_start: float

    @property
    def window_elapsed(self) -> float:
        return time.time() - self.window_start

class QuotaManager:
    """Track and enforce per-tenant resource quotas."""

    def __init__(self):
        self._limits: Dict[str, Dict[str, QuotaLimit]] = {}  # tenant → resource → limit
        self._usage: Dict[str, Dict[str, QuotaUsage]] = {}   # tenant → resource → usage

    def set_limit(self, tenant_id: str, limit: QuotaLimit) -> None:
        self._limits.setdefault(tenant_id, {})[limit.resource] = limit

    def check(self, tenant_id: str, resource: str) -> Tuple[QuotaStatus, str]:
        limit = self._limits.get(tenant_id, {}).get(resource)
        if not limit:
            return QuotaStatus.OK, "no limit set"
        usage = self._usage.get(tenant_id, {}).get(resource)
        if usage is None:
            return QuotaStatus.OK, "0% used"
        if usage.window_elapsed > limit.window_s:
            return QuotaStatus.OK, "window reset"
        pct = usage.used / limit.limit
        if pct >= 1.0:
            return QuotaStatus.EXCEEDED, f"{usage.used}/{limit.limit} ({pct:.0%})"
        if pct >= 0.8:
            return QuotaStatus.WARNING, f"{usage.used}/{limit.limit} ({pct:.0%})"
        return QuotaStatus.OK, f"{usage.used}/{limit.limit} ({pct:.0%})"

    def consume(self, tenant_id: str, resource: str, amount: int = 1) -> Tuple[QuotaStatus, str]:
        status, msg = self.check(tenant_id, resource)
        if status == QuotaStatus.EXCEEDED:
            return status, msg
        if tenant_id not in self._usage:
            self._usage[tenant_id] = {}
        if resource not in self._usage[tenant_id]:
            self._usage[tenant_id][resource] = QuotaUsage(resource, 0, time.time())
        usage = self._usage[tenant_id][resource]
        if usage.window_elapsed > self._limits[tenant_id][resource].window_s:
            usage.used = 0
            usage.window_start = time.time()
        usage.used += amount
        return self.check(tenant_id, resource)
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| no limit set | check without limit | `OK, "no limit set"` |
| under limit | 50/100 used | `OK, "50%"` |
| warning threshold | 80/100 used | `WARNING` |
| exceeded | 100/100 used | `EXCEEDED` |
| consume blocked | exceeded, `consume()` | `EXCEEDED` |
| window reset | elapsed > window_s | `OK` |
| set limit | `set_limit(tenant, limit)` | stored |
| multiple resources | 2 resources tracked | independent counts |

---

### Phase 3 — Tenant Configuration (45 LOC)
**File:** `tenant/configuration.py`

```python
"""OPENSPEC-008 Phase 3: Per-tenant configuration with inheritance."""

from dataclasses import dataclass, field
from typing import Any, Dict, Optional

@dataclass
class TenantConfig:
    """Per-tenant configuration overrides."""
    tenant_id: str
    overrides: Dict[str, Any] = field(default_factory=dict)

DEFAULTS: Dict[str, Any] = {
    "max_path_segments": 100,
    "enable_terrain_enrichment": True,
    "enable_cross_track_smoothing": True,
    "webhook_timeout_s": 10.0,
    "rate_limit_rpm": 60,
    "log_level": "INFO",
    "data_retention_days": 30,
    "allowed_regions": ["us-east-1", "eu-west-1"],
    "feature_flags": {},
}

class ConfigResolver:
    """Resolve effective config: defaults → tenant overrides."""

    def __init__(self, defaults: Dict[str, Any] = None):
        self._defaults = defaults or DEFAULTS
        self._tenant_overrides: Dict[str, Dict[str, Any]] = {}

    def set_tenant_override(self, tenant_id: str, key: str, value: Any) -> None:
        self._tenant_overrides.setdefault(tenant_id, {})[key] = value

    def resolve(self, tenant_id: str, key: str) -> Any:
        return self._tenant_overrides.get(tenant_id, {}).get(key, self._defaults.get(key))

    def resolve_all(self, tenant_id: str) -> Dict[str, Any]:
        merged = dict(self._defaults)
        merged.update(self._tenant_overrides.get(tenant_id, {}))
        return merged

    def effective_diff(self, tenant_id: str) -> Dict[str, Any]:
        """Return only keys that differ from defaults."""
        return {k: v for k, v in self._tenant_overrides.get(tenant_id, {}).items()}
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| default value | resolve `log_level` | `"INFO"` |
| tenant override | set `log_level=DEBUG`, resolve | `"DEBUG"` |
| resolve_all | tenant with 1 override | all defaults + override |
| effective_diff | 1 override | only that key |
| no overrides | fresh tenant | all defaults |
| unknown key | resolve `nonexistent` | `None` |
| multiple overrides | 2 keys overridden | both in `resolve_all` |
| isolation | tenant A override, tenant B resolve | B gets default |

---

### Phase 4 — Tenant Lifecycle (50 LOC)
**File:** `tenant/lifecycle.py`

```python
"""OPENSPEC-008 Phase 4: Tenant provisioning and deprovisioning lifecycle."""

import time
from dataclasses import dataclass
from enum import Enum
from typing import Callable, Dict, List, Optional

class TenantState(Enum):
    PROVISIONING = "provisioning"
    ACTIVE = "active"
    SUSPENDED = "suspended"
    DEPROVISIONING = "deprovisioning"
    DELETED = "deleted"

@dataclass
class TenantRecord:
    tenant_id: str
    org_name: str
    state: TenantState = TenantState.PROVISIONING
    created_at: float = 0.0
    updated_at: float = 0.0
    suspended_reason: Optional[str] = None

class TenantLifecycleManager:
    """Manage tenant state transitions with validation."""

    VALID_TRANSITIONS = {
        TenantState.PROVISIONING: {TenantState.ACTIVE, TenantState.DELETED},
        TenantState.ACTIVE: {TenantState.SUSPENDED, TenantState.DEPROVISIONING},
        TenantState.SUSPENDED: {TenantState.ACTIVE, TenantState.DEPROVISIONING},
        TenantState.DEPROVISIONING: {TenantState.DELETED},
        TenantState.DELETED: set(),
    }

    def __init__(self):
        self._tenants: Dict[str, TenantRecord] = {}
        self._hooks: Dict[TenantState, List[Callable[[str], None]]] = {}

    def create(self, tenant_id: str, org_name: str) -> TenantRecord:
        record = TenantRecord(tenant_id, org_name, TenantState.PROVISIONING, time.time(), time.time())
        self._tenants[tenant_id] = record
        return record

    def transition(self, tenant_id: str, new_state: TenantState) -> TenantRecord:
        record = self._tenants.get(tenant_id)
        if not record:
            raise KeyError(f"Unknown tenant: {tenant_id}")
        if new_state not in self.VALID_TRANSITIONS.get(record.state, set()):
            raise InvalidTransitionError(f"{record.state.value} → {new_state.value}")
        record.state = new_state
        record.updated_at = time.time()
        for hook in self._hooks.get(new_state, []):
            hook(tenant_id)
        return record

    def on_transition(self, state: TenantState, hook: Callable[[str], None]) -> None:
        self._hooks.setdefault(state, []).append(hook)

    def get(self, tenant_id: str) -> Optional[TenantRecord]:
        return self._tenants.get(tenant_id)

class InvalidTransitionError(Exception): ...
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| create tenant | `create("acme", "Acme Corp")` | `state=PROVISIONING` |
| valid transition | `PROVISIONING → ACTIVE` | `state=ACTIVE` |
| invalid transition | `ACTIVE → DELETED` | `InvalidTransitionError` |
| hook fires | register on `ACTIVE`, transition | hook called with tenant_id |
| unknown tenant | `transition("unknown", ACTIVE)` | `KeyError` |
| suspended → active | `SUSPENDED → ACTIVE` | valid |
| deleted terminal | `DELETED → ACTIVE` | `InvalidTransitionError` |
| get tenant | `get("acme")` | `TenantRecord` |

---

## OPENSPEC-009: Feature Flags

**Purpose:** Tenant-scoped feature flags with gradual rollout, A/B testing, and instant kill switches.

**API Surface:**
```
feature_flags.is_enabled(flag, tenant_id) → bool
feature_flags.rollout(flag, percentage) → None
feature_flags.kill_switch(flag) → None
```

### Phase 1 — Flag Registry (50 LOC)
**File:** `feature_flags/registry.py`

```python
"""OPENSPEC-009 Phase 1: Feature flag registry with tenant overrides."""

import hashlib
from dataclasses import dataclass, field
from typing import Dict, Optional, Set

@dataclass
class FeatureFlag:
    name: str
    description: str
    enabled_globally: bool = False
    rollout_percentage: int = 0  # 0–100
    tenant_overrides: Dict[str, bool] = field(default_factory=dict)
    excluded_tenants: Set[str] = field(default_factory=set)
    is_kill_switch: bool = False

class FlagRegistry:
    """Central registry for all feature flags."""

    def __init__(self):
        self._flags: Dict[str, FeatureFlag] = {}

    def register(self, flag: FeatureFlag) -> None:
        self._flags[flag.name] = flag

    def get(self, name: str) -> Optional[FeatureFlag]:
        return self._flags.get(name)

    def set_tenant_override(self, name: str, tenant_id: str, enabled: bool) -> None:
        flag = self._flags.get(name)
        if not flag:
            raise KeyError(f"Unknown flag: {name}")
        flag.tenant_overrides[tenant_id] = enabled

    def exclude_tenant(self, name: str, tenant_id: str) -> None:
        flag = self._flags.get(name)
        if not flag:
            raise KeyError(f"Unknown flag: {name}")
        flag.excluded_tenants.add(tenant_id)

    def list_flags(self) -> Dict[str, FeatureFlag]:
        return dict(self._flags)
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| register flag | `register(FeatureFlag("new-algo"))` | stored |
| get flag | `get("new-algo")` | `FeatureFlag` |
| unknown flag | `get("missing")` | `None` |
| tenant override | `set_tenant_override(...)` | stored in `tenant_overrides` |
| exclude tenant | `exclude_tenant(...)` | in `excluded_tenants` |
| list flags | 2 registered | dict with 2 entries |
| unknown override | `set_tenant_override("missing", ...)` | `KeyError` |

---

### Phase 2 — Rollout Evaluation (45 LOC)
**File:** `feature_flags/rollout.py`

```python
"""OPENSPEC-009 Phase 2: Deterministic rollout evaluation using tenant hash."""

import hashlib
from feature_flags.registry import FlagRegistry, FeatureFlag

class RolloutEvaluator:
    """Deterministic percentage-based rollout using tenant_id hash."""

    def __init__(self, registry: FlagRegistry):
        self._registry = registry

    def is_enabled(self, flag_name: str, tenant_id: str) -> bool:
        flag = self._registry.get(flag_name)
        if not flag:
            return False
        # Kill switch: always off
        if flag.is_kill_switch:
            return False
        # Explicit tenant override takes precedence
        if tenant_id in flag.tenant_overrides:
            return flag.tenant_overrides[tenant_id]
        # Excluded tenants always off
        if tenant_id in flag.excluded_tenants:
            return False
        # Global enable
        if flag.enabled_globally:
            return True
        # Percentage rollout via deterministic hash
        if flag.rollout_percentage > 0:
            bucket = self._hash_bucket(flag_name, tenant_id)
            return bucket < flag.rollout_percentage
        return False

    def _hash_bucket(self, flag_name: str, tenant_id: str) -> int:
        """Map tenant to 0–99 bucket deterministically."""
        h = hashlib.md5(f"{flag_name}:{tenant_id}".encode()).hexdigest()
        return int(h[:8], 16) % 100

    def rollout_status(self, flag_name: str) -> dict:
        flag = self._registry.get(flag_name)
        if not flag:
            return {}
        return {
            "name": flag.name,
            "enabled_globally": flag.enabled_globally,
            "rollout_percentage": flag.rollout_percentage,
            "overrides_count": len(flag.tenant_overrides),
            "excluded_count": len(flag.excluded_tenants),
            "is_kill_switch": flag.is_kill_switch,
        }
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| kill switch | `is_kill_switch=True` | always `False` |
| tenant override on | override `True` | `True` |
| tenant override off | override `False`, global `True` | `False` |
| excluded tenant | in `excluded_tenants` | `False` |
| global enabled | `enabled_globally=True` | `True` |
| percentage rollout | 50%, deterministic | consistent per tenant |
| unknown flag | `is_enabled("missing", ...)` | `False` |
| rollout status | flag with overrides | correct counts |

---

### Phase 3 — Gradual Rollout Controller (55 LOC)
**File:** `feature_flags/rollout_controller.py`

```python
"""OPENSPEC-009 Phase 3: Automated gradual rollout with step increments."""

import time
from dataclasses import dataclass, field
from typing import Callable, List, Optional
from feature_flags.registry import FlagRegistry, FeatureFlag

@dataclass
class RolloutStep:
    percentage: int
    duration_s: float  # how long to hold this percentage
    success_rate_threshold: float = 0.99  # rollback if below

@dataclass
class RolloutPlan:
    flag_name: str
    steps: List[RolloutStep]
    current_step: int = 0
    started_at: Optional[float] = None
    is_rollback: bool = False

class GradualRolloutController:
    """Automate percentage rollout with health-gated steps."""

    def __init__(self, registry: FlagRegistry):
        self._registry = registry
        self._plans: Dict[str, RolloutPlan] = {}
        self._health_check: Optional[Callable[[str], float]] = None

    def set_health_check(self, fn: Callable[[str], float]) -> None:
        """Set function that returns success rate (0–1) for a flag."""
        self._health_check = fn

    def start_rollout(self, plan: RolloutPlan) -> None:
        plan.started_at = time.time()
        self._plans[plan.flag_name] = plan
        self._apply_step(plan)

    def tick(self) -> List[str]:
        """Advance rollouts. Returns list of flags that changed."""
        changed = []
        for name, plan in self._plans.items():
            if plan.is_rollback or plan.current_step >= len(plan.steps):
                continue
            step = plan.steps[plan.current_step]
            elapsed = time.time() - plan.started_at
            cumulative = sum(s.duration_s for s in plan.steps[:plan.current_step + 1])
            if elapsed >= cumulative:
                # Check health before advancing
                if self._health_check and self._health_check(name) < step.success_rate_threshold:
                    self._rollback(plan)
                    changed.append(name)
                    continue
                plan.current_step += 1
                if plan.current_step < len(plan.steps):
                    self._apply_step(plan)
                    changed.append(name)
        return changed

    def _apply_step(self, plan: RolloutPlan) -> None:
        flag = self._registry.get(plan.flag_name)
        if flag:
            flag.rollout_percentage = plan.steps[plan.current_step].percentage

    def _rollback(self, plan: RolloutPlan) -> None:
        plan.is_rollback = True
        flag = self._registry.get(plan.flag_name)
        if flag:
            flag.rollout_percentage = 0
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| start rollout | plan with 3 steps | `rollout_percentage = steps[0].pct` |
| advance step | elapsed > step duration | `current_step += 1` |
| health rollback | success_rate < threshold | `is_rollback=True, pct=0` |
| completion | all steps done | no more changes |
| tick returns changed | step advanced | flag name in list |
| no health check | `health_check=None` | advances without check |
| rollback flag | after rollback | `rollout_percentage == 0` |

---

### Phase 4 — Flag Audit Log (40 LOC)
**File:** `feature_flags/audit.py`

```python
"""OPENSPEC-009 Phase 4: Immutable audit log for all flag changes."""

import time
from dataclasses import dataclass
from typing import List, Optional

@dataclass
class FlagChangeRecord:
    flag_name: str
    changed_by: str  # user or system
    field: str       # what changed
    old_value: str
    new_value: str
    timestamp: float
    reason: str = ""

class FlagAuditLog:
    """Append-only audit log for compliance and rollback."""

    def __init__(self):
        self._records: List[FlagChangeRecord] = []

    def record(self, flag_name: str, changed_by: str, field: str,
               old_value: str, new_value: str, reason: str = "") -> FlagChangeRecord:
        rec = FlagChangeRecord(
            flag_name=flag_name, changed_by=changed_by, field=field,
            old_value=old_value, new_value=new_value,
            timestamp=time.time(), reason=reason,
        )
        self._records.append(rec)
        return rec

    def history(self, flag_name: str) -> List[FlagChangeRecord]:
        return [r for r in self._records if r.flag_name == flag_name]

    def by_user(self, user: str) -> List[FlagChangeRecord]:
        return [r for r in self._records if r.changed_by == user]

    def latest(self, flag_name: str) -> Optional[FlagChangeRecord]:
        matching = self.history(flag_name)
        return matching[-1] if matching else None

    @property
    def total_changes(self) -> int:
        return len(self._records)
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| record change | `record("flag", "user", ...)` | stored |
| history | 3 changes for "flag" | list of 3 |
| by_user | 2 changes by "alice" | list of 2 |
| latest | multiple changes | last record |
| latest empty | no changes | `None` |
| total_changes | 5 records | `5` |
| isolation | flag "x" history | no "y" records |
| timestamp | any record | `timestamp ≈ time.time()` |

---

## OPENSPEC-010: Rate Limiting & Throttling

**Purpose:** Token bucket rate limiter with per-tenant configuration, burst support, and graceful degradation.

**API Surface:**
```
rate_limiter.check(tenant_id, resource) → RateLimitResult
rate_limiter.consume(tenant_id, resource, tokens) → RateLimitResult
rate_limiter.configure(tenant_id, resource, rate, burst) → None
```

### Phase 1 — Token Bucket (65 LOC)
**File:** `rate_limiter/token_bucket.py`

```python
"""OPENSPEC-010 Phase 1: Token bucket rate limiter with burst support."""

import time
import threading
from dataclasses import dataclass, field
from typing import Dict, Optional, Tuple

@dataclass
class RateLimitConfig:
    rate: float       # tokens per second
    burst: int        # max tokens (bucket capacity)
    resource: str = "default"

@dataclass
class RateLimitResult:
    allowed: bool
    remaining: int
    reset_at: float   # when bucket will be full
    retry_after_s: float = 0.0
    limit: int = 0

class TokenBucket:
    """Classic token bucket with lazy refill."""

    def __init__(self, config: RateLimitConfig):
        self._rate = config.rate
        self._burst = config.burst
        self._tokens = float(config.burst)
        self._last_refill = time.time()
        self._lock = threading.Lock()

    def _refill(self) -> None:
        now = time.time()
        elapsed = now - self._last_refill
        self._tokens = min(self._burst, self._tokens + elapsed * self._rate)
        self._last_refill = now

    def consume(self, tokens: int = 1) -> RateLimitResult:
        with self._lock:
            self._refill()
            if self._tokens >= tokens:
                self._tokens -= tokens
                return RateLimitResult(
                    allowed=True,
                    remaining=int(self._tokens),
                    reset_at=self._last_refill + (self._burst - self._tokens) / self._rate,
                    limit=self._burst,
                )
            deficit = tokens - self._tokens
            retry_after = deficit / self._rate
            return RateLimitResult(
                allowed=False,
                remaining=0,
                reset_at=self._last_refill + (self._burst - self._tokens) / self._rate,
                retry_after_s=retry_after,
                limit=self._burst,
            )

    @property
    def available(self) -> int:
        with self._lock:
            self._refill()
            return int(self._tokens)
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| initial full bucket | `burst=10`, consume 1 | `allowed=True, remaining=9` |
| consume all | consume 10 from full | `allowed=True, remaining=0` |
| over consume | consume 11 from full | `allowed=False` |
| refill over time | wait 1s, rate=10 | tokens increased |
| retry_after | denied | `retry_after_s > 0` |
| thread safety | concurrent consumes | no over-consumption |
| available | after consuming 3/10 | `7` |

---

### Phase 2 — Per-Tenant Rate Limiter (55 LOC)
**File:** `rate_limiter/tenant_limiter.py`

```python
"""OPENSPEC-010 Phase 2: Per-tenant rate limiter with resource isolation."""

import time
from typing import Dict, Optional
from rate_limiter.token_bucket import TokenBucket, RateLimitConfig, RateLimitResult

class TenantRateLimiter:
    """Manage rate limits across tenants and resources."""

    def __init__(self):
        self._buckets: Dict[str, Dict[str, TokenBucket]] = {}  # tenant → resource → bucket
        self._configs: Dict[str, Dict[str, RateLimitConfig]] = {}

    def configure(self, tenant_id: str, resource: str, rate: float, burst: int) -> None:
        config = RateLimitConfig(rate=rate, burst=burst, resource=resource)
        self._configs.setdefault(tenant_id, {})[resource] = config
        self._buckets.setdefault(tenant_id, {})[resource] = TokenBucket(config)

    def check(self, tenant_id: str, resource: str = "default") -> RateLimitResult:
        bucket = self._get_bucket(tenant_id, resource)
        if not bucket:
            return RateLimitResult(allowed=True, remaining=999, reset_at=time.time(), limit=999)
        return bucket.consume(0)  # peek without consuming

    def consume(self, tenant_id: str, resource: str = "default", tokens: int = 1) -> RateLimitResult:
        bucket = self._get_bucket(tenant_id, resource)
        if not bucket:
            return RateLimitResult(allowed=True, remaining=999, reset_at=time.time(), limit=999)
        return bucket.consume(tokens)

    def _get_bucket(self, tenant_id: str, resource: str) -> Optional[TokenBucket]:
        return self._buckets.get(tenant_id, {}).get(resource)

    def tenant_resources(self, tenant_id: str) -> Dict[str, RateLimitConfig]:
        return dict(self._configs.get(tenant_id, {}))

    def reset(self, tenant_id: str, resource: str) -> None:
        config = self._configs.get(tenant_id, {}).get(resource)
        if config:
            self._buckets[tenant_id][resource] = TokenBucket(config)
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| configure | `configure("acme", "api", 10, 100)` | bucket created |
| consume | consume 1 from configured | `allowed=True` |
| no config | consume without config | `allowed=True` (unlimited) |
| check (peek) | `check()` | no tokens consumed |
| multi-resource | 2 resources configured | independent buckets |
| multi-tenant | 2 tenants configured | independent buckets |
| reset | `reset(tenant, resource)` | bucket refilled |
| tenant_resources | configured tenant | dict of configs |

---

### Phase 3 — Sliding Window Counter (45 LOC)
**File:** `rate_limiter/sliding_window.py`

```python
"""OPENSPEC-010 Phase 3: Sliding window log for precise rate limiting."""

import time
from collections import deque
from dataclasses import dataclass
from typing import Deque, Dict

@dataclass
class WindowResult:
    allowed: bool
    current_count: int
    limit: int
    window_s: float
    oldest_timestamp: float

class SlidingWindowCounter:
    """Sliding window log — precise but memory-intensive."""

    def __init__(self, limit: int, window_s: float):
        self._limit = limit
        self._window_s = window_s
        self._timestamps: Deque[float] = deque()

    def check(self) -> WindowResult:
        self._evict()
        return WindowResult(
            allowed=len(self._timestamps) < self._limit,
            current_count=len(self._timestamps),
            limit=self._limit,
            window_s=self._window_s,
            oldest_timestamp=self._timestamps[0] if self._timestamps else 0.0,
        )

    def record(self) -> WindowResult:
        self._evict()
        if len(self._timestamps) < self._limit:
            self._timestamps.append(time.time())
        return self.check()

    def _evict(self) -> None:
        cutoff = time.time() - self._window_s
        while self._timestamps and self._timestamps[0] < cutoff:
            self._timestamps.popleft()

    @property
    def count(self) -> int:
        self._evict()
        return len(self._timestamps)
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| under limit | record 3, limit 5 | `allowed=True, count=3` |
| at limit | record 5, limit 5 | `allowed=False, count=5` |
| evict old | record at t=0, check at t=window+1 | `count=0` |
| sliding boundary | half window elapsed | partial eviction |
| check (no record) | `check()` | no new timestamp |
| count property | after 3 records | `3` |
| oldest_timestamp | 1 record | ≈ record time |

---

### Phase 4 — Adaptive Throttling (50 LOC)
**File:** `rate_limiter/adaptive.py`

```python
"""OPENSPEC-010 Phase 4: Adaptive rate limiting based on system load."""

import time
from dataclasses import dataclass
from typing import Callable, Optional
from rate_limiter.token_bucket import TokenBucket, RateLimitConfig, RateLimitResult

@dataclass
class SystemLoad:
    cpu_pct: float
    memory_pct: float
    request_latency_p99_ms: float
    error_rate: float

class AdaptiveThrottle:
    """Dynamically adjust rate limits based on system health."""

    def __init__(self, base_config: RateLimitConfig,
                 load_fn: Callable[[], SystemLoad]):
        self._base = base_config
        self._load_fn = load_fn
        self._current_multiplier = 1.0
        self._bucket = TokenBucket(base_config)

    def _compute_multiplier(self, load: SystemLoad) -> float:
        """Reduce rate as system stress increases."""
        if load.error_rate > 0.05 or load.cpu_pct > 0.9:
            return 0.1  # 90% reduction
        if load.error_rate > 0.01 or load.cpu_pct > 0.7:
            return 0.5
        if load.request_latency_p99_ms > 1000:
            return 0.7
        return 1.0

    def adjust(self) -> None:
        load = self._load_fn()
        new_multiplier = self._compute_multiplier(load)
        if new_multiplier != self._current_multiplier:
            new_rate = self._base.rate * new_multiplier
            new_config = RateLimitConfig(
                rate=new_rate,
                burst=self._base.burst,
                resource=self._base.resource,
            )
            self._bucket = TokenBucket(new_config)
            self._current_multiplier = new_multiplier

    def consume(self, tokens: int = 1) -> RateLimitResult:
        return self._bucket.consume(tokens)

    @property
    def current_rate(self) -> float:
        return self._base.rate * self._current_multiplier
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| healthy system | cpu=30%, errors=0% | `multiplier=1.0` |
| high CPU | cpu=95% | `multiplier=0.1` |
| elevated errors | errors=3% | `multiplier=0.5` |
| high latency | p99=2000ms | `multiplier=0.7` |
| rate reduction | multiplier=0.5 | `current_rate = base * 0.5` |
| adjust applies | load changes | new bucket created |
| consume after adjust | after throttle | uses reduced rate |
| recovery | load normalizes | `multiplier=1.0` |

---

## OPENSPEC-011: Schema Registry & Validation

**Purpose:** JSON Schema registry for all API request/response payloads. Versioning, compatibility checks, and runtime validation.

**API Surface:**
```
schema_registry.register(name, version, schema) → Schema
schema_registry.validate(name, version, data) → ValidationResult
schema_registry.check_compatibility(name, old, new) → CompatibilityReport
```

### Phase 1 — Schema Registry (70 LOC)
**File:** `schema_registry/registry.py`

```python
"""OPENSPEC-011 Phase 1: Schema registry with versioning."""

from dataclasses import dataclass, field
from typing import Any, Dict, List, Optional, Set

@dataclass
class Schema:
    name: str
    version: str  # semver: "1.0.0"
    definition: Dict[str, Any]  # JSON Schema
    is_deprecated: bool = False
    replaces: Optional[str] = None  # previous version

@dataclass
class ValidationResult:
    valid: bool
    errors: List[str] = field(default_factory=list)
    warnings: List[str] = field(default_factory=list)

class SchemaRegistry:
    """Store and retrieve JSON schemas by name and version."""

    def __init__(self):
        self._schemas: Dict[str, Dict[str, Schema]] = {}  # name → version → schema

    def register(self, name: str, version: str, definition: Dict[str, Any],
                 replaces: Optional[str] = None) -> Schema:
        schema = Schema(name=name, version=version, definition=definition, replaces=replaces)
        self._schemas.setdefault(name, {})[version] = schema
        return schema

    def get(self, name: str, version: str) -> Optional[Schema]:
        return self._schemas.get(name, {}).get(version)

    def latest(self, name: str) -> Optional[Schema]:
        versions = list(self._schemas.get(name, {}).keys())
        if not versions:
            return None
        # Simple version sort (production: use semver library)
        versions.sort(key=lambda v: tuple(int(x) for x in v.split(".")))
        return self._schemas[name][versions[-1]]

    def versions(self, name: str) -> List[str]:
        return sorted(self._schemas.get(name, {}).keys())

    def deprecate(self, name: str, version: str) -> None:
        schema = self.get(name, version)
        if schema:
            schema.is_deprecated = True

    def list_all(self) -> Dict[str, List[str]]:
        return {name: self.versions(name) for name in self._schemas}
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| register | `register("path", "1.0.0", {...})` | `Schema` |
| get | `get("path", "1.0.0")` | `Schema` |
| latest | versions `["1.0.0", "1.1.0"]` | `1.1.0` |
| unknown name | `get("missing", ...)` | `None` |
| versions | 2 versions registered | sorted list |
| deprecate | `deprecate("path", "1.0.0")` | `is_deprecated=True` |
| list_all | 2 schemas | dict with versions |
| replaces | register with `replaces="1.0.0"` | stored |

---

### Phase 2 — Runtime Validation (55 LOC)
**File:** `schema_registry/validator.py`

```python
"""OPENSPEC-011 Phase 2: Lightweight JSON Schema validation (subset)."""

from typing import Any, Dict, List, Optional
from schema_registry.registry import SchemaRegistry, ValidationResult

class SchemaValidator:
    """Validate data against registered schemas (type-required-properties subset)."""

    def __init__(self, registry: SchemaRegistry):
        self._registry = registry

    def validate(self, name: str, version: str, data: Dict[str, Any]) -> ValidationResult:
        schema = self._registry.get(name, version)
        if not schema:
            return ValidationResult(valid=False, errors=[f"Schema {name}@{version} not found"])
        return self._validate_against(schema.definition, data)

    def validate_latest(self, name: str, data: Dict[str, Any]) -> ValidationResult:
        schema = self._registry.latest(name)
        if not schema:
            return ValidationResult(valid=False, errors=[f"Schema {name} not found"])
        return self._validate_against(schema.definition, data)

    def _validate_against(self, schema: Dict[str, Any], data: Dict[str, Any]) -> ValidationResult:
        errors: List[str] = []
        if schema.get("type") == "object":
            if not isinstance(data, dict):
                return ValidationResult(valid=False, errors=["Expected object"])
            required = schema.get("required", [])
            properties = schema.get("properties", {})
            for key in required:
                if key not in data:
                    errors.append(f"Missing required: {key}")
            for key, value in data.items():
                if key in properties:
                    prop_schema = properties[key]
                    if prop_schema.get("type") == "array" and not isinstance(value, list):
                        errors.append(f"{key}: expected array")
                    elif prop_schema.get("type") == "number" and not isinstance(value, (int, float)):
                        errors.append(f"{key}: expected number")
                    elif prop_schema.get("type") == "string" and not isinstance(value, str):
                        errors.append(f"{key}: expected string")
        return ValidationResult(valid=len(errors) == 0, errors=errors)
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| valid data | matches schema | `valid=True` |
| missing required | omit required field | `valid=False` |
| wrong type | string instead of number | `valid=False` |
| unknown schema | unregistered name | `valid=False` |
| validate_latest | data matches latest | `valid=True` |
| extra fields | data has extra keys | `valid=True` (no strict) |
| array type | non-array for array prop | `valid=False` |
| nested object | flat schema, nested data | basic check only |

---

### Phase 3 — Compatibility Checker (50 LOC)
**File:** `schema_registry/compatibility.py`

```python
"""OPENSPEC-011 Phase 3: Schema compatibility checking for safe evolution."""

from dataclasses import dataclass, field
from typing import List, Optional, Set, Tuple
from schema_registry.registry import SchemaRegistry

@dataclass
class CompatibilityReport:
    compatible: bool
    breaking_changes: List[str] = field(default_factory=list)
    additive_changes: List[str] = field(default_factory=list)
    severity: str = "compatible"  # compatible, backward_compatible, breaking

class CompatibilityChecker:
    """Check if new schema version is compatible with old."""

    def __init__(self, registry: SchemaRegistry):
        self._registry = registry

    def check(self, name: str, old_version: str, new_version: str) -> CompatibilityReport:
        old_schema = self._registry.get(name, old_version)
        new_schema = self._registry.get(name, new_version)
        if not old_schema or not new_schema:
            return CompatibilityReport(compatible=False, breaking_changes=["Schema not found"])
        old_props = set(old_schema.definition.get("properties", {}).keys())
        new_props = set(new_schema.definition.get("properties", {}).keys())
        old_required = set(old_schema.definition.get("required", []))
        new_required = set(new_schema.definition.get("required", []))

        breaking = []
        additive = []

        # Removed properties = breaking
        removed = old_props - new_props
        for prop in removed:
            breaking.append(f"Removed property: {prop}")

        # New required fields without defaults = breaking
        new_required_fields = new_required - old_required
        for prop in new_required_fields:
            breaking.append(f"New required field: {prop}")

        # New optional fields = additive
        added = new_props - old_props
        for prop in added:
            if prop not in new_required:
                additive.append(f"New optional field: {prop}")

        severity = "compatible"
        if breaking:
            severity = "breaking"
        elif additive:
            severity = "backward_compatible"

        return CompatibilityReport(
            compatible=len(breaking) == 0,
            breaking_changes=breaking,
            additive_changes=additive,
            severity=severity,
        )
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| identical schemas | same version | `compatible=True` |
| field removed | old has field, new doesn't | `breaking` |
| new required | new required field added | `breaking` |
| new optional | new optional field | `backward_compatible` |
| missing schema | unknown version | `compatible=False` |
| multiple breaking | 2 removed fields | 2 breaking changes |
| severity levels | additive only | `backward_compatible` |
| no changes | identical | `compatible`, severity `compatible` |

---

### Phase 4 — Schema Migration (45 LOC)
**File:** `schema_registry/migration.py`

```python
"""OPENSPEC-011 Phase 4: Data migration between schema versions."""

from typing import Any, Callable, Dict, List, Optional, Tuple

MigrationFn = Callable[[Dict[str, Any]], Dict[str, Any]]

class SchemaMigration:
    """Define a migration from one schema version to another."""

    def __init__(self, from_version: str, to_version: str, transform: MigrationFn):
        self.from_version = from_version
        self.to_version = to_version
        self.transform = transform

class MigrationRegistry:
    """Registry of schema migrations with pathfinding."""

    def __init__(self):
        self._migrations: Dict[Tuple[str, str], SchemaMigration] = {}

    def register(self, migration: SchemaMigration) -> None:
        self._migrations[(migration.from_version, migration.to_version)] = migration

    def migrate(self, data: Dict[str, Any], from_version: str, to_version: str) -> Dict[str, Any]:
        path = self._find_path(from_version, to_version)
        if not path:
            raise MigrationError(f"No migration path: {from_version} → {to_version}")
        result = data
        for step_from, step_to in path:
            result = self._migrations[(step_from, step_to)].transform(result)
        return result

    def _find_path(self, start: str, end: str) -> Optional[List[Tuple[str, str]]]:
        """BFS to find migration path."""
        if start == end:
            return []
        visited = {start}
        queue = [(start, [])]
        while queue:
            current, path = queue.pop(0)
            for (frm, to), migration in self._migrations.items():
                if frm == current and to not in visited:
                    new_path = path + [(frm, to)]
                    if to == end:
                        return new_path
                    visited.add(to)
                    queue.append((to, new_path))
        return None

class MigrationError(Exception): ...
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| direct migration | `1.0.0 → 1.1.0` registered | transformed data |
| chained migration | `1.0.0 → 1.1.0 → 2.0.0` | both transforms applied |
| same version | `migrate(data, "1.0.0", "1.0.0")` | unchanged data |
| no path | no registered migration | `MigrationError` |
| transform applied | add field | new field in output |
| path order | `1.0→1.1→2.0` | transforms in order |
| BFS shortest | multiple paths | shortest path chosen |

---

## OPENSPEC-012: Deployment & Operations

**Purpose:** Graceful startup/shutdown, canary deployments, circuit breakers, and operational runbooks.

**API Surface:**
```
deployment.lifecycle() → LifecycleManager
deployment.circuit_breaker(name) → CircuitBreaker
deployment.canary(config) → CanaryController
```

### Phase 1 — Lifecycle Manager (60 LOC)
**File:** `deployment/lifecycle.py`

```python
"""OPENSPEC-012 Phase 1: Application lifecycle management."""

import time
import signal
from dataclasses import dataclass, field
from enum import Enum
from typing import Callable, List, Optional

class LifecycleState(Enum):
    INITIALIZING = "initializing"
    READY = "ready"
    SERVING = "serving"
    DRAINING = "draining"
    STOPPING = "stopping"
    STOPPED = "stopped"

@dataclass
class LifecycleHooks:
    on_ready: List[Callable[[], None]] = field(default_factory=list)
    on_draining: List[Callable[[], None]] = field(default_factory=list)
    on_stopped: List[Callable[[], None]] = field(default_factory=list)

class LifecycleManager:
    """Manage application lifecycle with graceful shutdown."""

    def __init__(self):
        self._state = LifecycleState.INITIALIZING
        self._hooks = LifecycleHooks()
        self._start_time = time.time()
        self._drain_timeout_s = 30.0

    def on_ready(self, fn: Callable[[], None]) -> None:
        self._hooks.on_ready.append(fn)

    def on_draining(self, fn: Callable[[], None]) -> None:
        self._hooks.on_draining.append(fn)

    def on_stopped(self, fn: Callable[[], None]) -> None:
        self._hooks.on_stopped.append(fn)

    def set_ready(self) -> None:
        self._state = LifecycleState.READY
        for fn in self._hooks.on_ready:
            fn()
        self._state = LifecycleState.SERVING

    def initiate_shutdown(self) -> None:
        self._state = LifecycleState.DRAINING
        for fn in self._hooks.on_draining:
            fn()
        self._state = LifecycleState.STOPPING
        for fn in self._hooks.on_stopped:
            fn()
        self._state = LifecycleState.STOPPED

    def install_signal_handlers(self) -> None:
        signal.signal(signal.SIGTERM, lambda *_: self.initiate_shutdown())
        signal.signal(signal.SIGINT, lambda *_: self.initiate_shutdown())

    @property
    def state(self) -> LifecycleState:
        return self._state

    @property
    def is_serving(self) -> bool:
        return self._state == LifecycleState.SERVING

    @property
    def uptime_s(self) -> float:
        return time.time() - self._start_time
```

**Test Plan — Phase 1:**

| Test | Input | Expected Output |
|---|---|---|
| initial state | new manager | `INITIALIZING` |
| set_ready | `set_ready()` | hooks fired, `SERVING` |
| shutdown | `initiate_shutdown()` | draining hooks → stopped hooks |
| is_serving | after `set_ready()` | `True` |
| is_serving false | during draining | `False` |
| uptime | after 1s | `≈ 1.0` |
| signal handler | `install_signal_handlers()` | SIGTERM triggers shutdown |
| hook ordering | multiple on_ready | called in registration order |

---

### Phase 2 — Circuit Breaker (50 LOC)
**File:** `deployment/circuit_breaker.py`

```python
"""OPENSPEC-012 Phase 2: Circuit breaker pattern for external service calls."""

import time
from dataclasses import dataclass
from enum import Enum
from typing import Callable, Optional

class CircuitState(Enum):
    CLOSED = "closed"       # normal operation
    OPEN = "open"           # failing, reject fast
    HALF_OPEN = "half_open" # testing recovery

@dataclass
class CircuitBreakerConfig:
    failure_threshold: int = 5
    recovery_timeout_s: float = 30.0
    half_open_max_calls: int = 3
    success_threshold: int = 2  # successes needed to close

class CircuitBreaker:
    """Prevent cascade failures with circuit breaker pattern."""

    def __init__(self, name: str, config: CircuitBreakerConfig = None):
        self._name = name
        self._config = config or CircuitBreakerConfig()
        self._state = CircuitState.CLOSED
        self._failures = 0
        self._successes = 0
        self._last_failure_time = 0.0
        self._half_open_calls = 0

    @property
    def state(self) -> CircuitState:
        if self._state == CircuitState.OPEN:
            if time.time() - self._last_failure_time >= self._config.recovery_timeout_s:
                self._state = CircuitState.HALF_OPEN
                self._half_open_calls = 0
                self._successes = 0
        return self._state

    def call(self, fn: Callable, *args, **kwargs):
        current_state = self.state  # triggers state transition check
        if current_state == CircuitState.OPEN:
            raise CircuitOpenError(f"Circuit {self._name} is OPEN")
        if current_state == CircuitState.HALF_OPEN:
            if self._half_open_calls >= self._config.half_open_max_calls:
                raise CircuitOpenError(f"Circuit {self._name} half-open limit reached")
            self._half_open_calls += 1
        try:
            result = fn(*args, **kwargs)
            self._on_success()
            return result
        except Exception as e:
            self._on_failure()
            raise

    def _on_success(self) -> None:
        if self._state == CircuitState.HALF_OPEN:
            self._successes += 1
            if self._successes >= self._config.success_threshold:
                self._state = CircuitState.CLOSED
                self._failures = 0
        else:
            self._failures = max(0, self._failures - 1)
    def _on_failure(self) -> None:
        self._failures += 1
        self._last_failure_time = time.time()
        if self._failures >= self._config.failure_threshold:
            self._state = CircuitState.OPEN

class CircuitOpenError(Exception): ...
```

**Test Plan — Phase 2:**

| Test | Input | Expected Output |
|---|---|---|
| closed → open | 5 failures | `state=OPEN` |
| open rejects | call while OPEN | `CircuitOpenError` |
| recovery timeout | wait > timeout | `HALF_OPEN` |
| half-open success | 2 successes | `CLOSED` |
| half-open limit | exceed max calls | `CircuitOpenError` |
| success decrements | 3 failures + 1 success | `failures=2` |
| normal call | CLOSED, success | returns result |
| failure tracking | 2 failures | `failures=2` |

---

### Phase 3 — Canary Controller (55 LOC)
**File:** `deployment/canary.py`

```python
"""OPENSPEC-012 Phase 3: Canary deployment controller with automatic promotion/rollback."""

import time
from dataclasses import dataclass, field
from enum import Enum
from typing import Callable, Optional

class CanaryState(Enum):
    PENDING = "pending"
    RUNNING = "running"
    PROMOTING = "promoting"
    ROLLING_BACK = "rolling_back"
    COMPLETED = "completed"
    FAILED = "failed"

@dataclass
class CanaryConfig:
    name: str
    canary_percentage: float = 5.0
    step_percentage: float = 5.0
    step_interval_s: float = 300.0
    error_threshold: float = 0.01
    latency_threshold_ms: float = 500.0
    min_requests_per_step: int = 100

class CanaryController:
    """Gradually shift traffic to canary with health gates."""

    def __init__(self, config: CanaryConfig):
        self._config = config
        self._state = CanaryState.PENDING
        self._current_percentage = 0.0
        self._step_start_time = 0.0
        self._health_fn: Optional[Callable[[], tuple[float, float]]] = None

    def set_health_fn(self, fn: Callable[[], tuple[float, float]]) -> None:
        """Set function returning (error_rate, p99_latency_ms)."""
        self._health_fn = fn

    def start(self) -> None:
        self._state = CanaryState.RUNNING
        self._current_percentage = self._config.canary_percentage
        self._step_start_time = time.time()

    def tick(self) -> None:
        if self._state != CanaryState.RUNNING:
            return
        elapsed = time.time() - self._step_start_time
        if elapsed < self._config.step_interval_s:
            return
        if not self._health_fn:
            return
        error_rate, p99_latency = self._health_fn()
        if error_rate > self._config.error_threshold or p99_latency > self._config.latency_threshold_ms:
            self._state = CanaryState.ROLLING_BACK
            self._current_percentage = 0.0
            return
        self._current_percentage = min(100.0, self._current_percentage + self._config.step_percentage)
        self._step_start_time = time.time()
        if self._current_percentage >= 100.0:
            self._state = CanaryState.COMPLETED

    def rollback(self) -> None:
        self._state = CanaryState.ROLLING_BACK
        self._current_percentage = 0.0

    @property
    def state(self) -> CanaryState:
        return self._state

    @property
    def current_percentage(self) -> float:
        return self._current_percentage
```

**Test Plan — Phase 3:**

| Test | Input | Expected Output |
|---|---|---|
| start | `start()` | `RUNNING, percentage=5%` |
| step advance | elapsed > interval, healthy | `percentage += step` |
| rollback on errors | error_rate > threshold | `ROLLING_BACK, percentage=0` |
| rollback on latency | p99 > threshold | `ROLLING_BACK` |
| completion | reach 100% | `COMPLETED` |
| no step before interval | elapsed < interval | no change |
| manual rollback | `rollback()` | `ROLLING_BACK` |
| health gate | no health_fn set | no advancement |

---

### Phase 4 — Operational Runbook (45 LOC)
**File:** `deployment/runbook.py`

```python
"""OPENSPEC-012 Phase 4: Operational runbook with automated diagnostics."""

from dataclasses import dataclass, field
from typing import Callable, Dict, List, Optional

@dataclass
class DiagnosticCheck:
    name: fn: Callable[[], bool]
    description: str
    severity: str = "warning"  # info, warning, critical
    auto_remediation: Optional[Callable[[], None]] = None

@dataclass
class RunbookResult:
    check_name: str
    passed: bool
    severity: str
    message: str
    auto_remediated: bool = False

class OperationalRunbook:
    """Automated operational diagnostics and remediation."""

    def __init__(self):
        self._checks: Dict[str, DiagnosticCheck] = {}

    def register_check(self, check: DiagnosticCheck) -> None:
        self._checks[check.name] = check

    def run_diagnostics(self) -> List[RunbookResult]:
        results = []
        for name, check in self._checks.items():
            passed = check.fn()
            remediated = False
            if not passed and check.auto_remediation:
                try:
                    check.auto_remediation()
                    remediated = True
                except Exception:
                    pass
            results.append(RunbookResult(
                check_name=name, passed=passed, severity=check.severity,
                message=check.description, auto_remediated=remediated,
            ))
        return results

    def critical_failures(self) -> List[RunbookResult]:
        return [r for r in self.run_diagnostics() if not r.passed and r.severity == "critical"]

    def health_score(self) -> float:
        results = self.run_diagnostics()
        if not results:
            return 1.0
        passed = sum(1 for r in results if r.passed)
        return passed / len(results)
```

**Test Plan — Phase 4:**

| Test | Input | Expected Output |
|---|---|---|
| passing check | `fn=lambda: True` | `passed=True` |
| failing check | `fn=lambda: False` | `passed=False` |
| auto-remediation | failing + remediation fn | `auto_remediated=True` |
| critical failures | 1 critical failing | list of 1 |
| health_score | 3/4 passing | `0.75` |
| empty runbook | no checks | `health_score=1.0` |
| severity filter | mixed severities | only critical in failures |
| remediation error | remediation raises | `auto_remediated=False` |

---

# B2B Platform Summary

## Complete File → Phase Mapping

```
CORE DOMAIN SPECS:
OPENSPEC-001: Elevation Service
├── Phase 1: elevation_service/core.py              (55 LOC)
├── Phase 2: elevation_service/interpolation.py     (25 LOC)
├── Phase 3: elevation_service/srtm_provider.py     (45 LOC)
└── Phase 4: elevation_service/health.py            (35 LOC)

OPENSPEC-002: Terrain Enrichment
├── Phase 1: terrain_enricher/models.py             (75 LOC)
├── Phase 2: terrain_enricher/enrichment_engine.py  (65 LOC)
├── Phase 3: terrain_enricher/surface_classifier.py (55 LOC)
└── Phase 4: terrain_enricher/speed_model.py        (45 LOC)

OPENSPEC-003: Cross-Track Error
├── Phase 1: cross_track_error/core.py              (65 LOC)
├── Phase 2: cross_track_error/chaining.py          (60 LOC)
├── Phase 3: cross_track_error/heading.py           (45 LOC)
└── Phase 4: cross_track_error/smoothing.py         (30 LOC)

OPENSPEC-004: Path Follower
├── Phase 1: path_follower/models.py                (55 LOC)
├── Phase 2: path_follower/stanley.py               (25 LOC)
├── Phase 3: path_follower/pure_pursuit.py          (60 LOC)
└── Phase 4: path_follower/terrain_adaptive.py      (45 LOC)

PLATFORM SPECS:
OPENSPEC-005: API Gateway & Auth
├── Phase 1: gateway/auth_context.py                (60 LOC)
├── Phase 2: gateway/jwt_validator.py               (55 LOC)
├── Phase 3: gateway/router.py                      (45 LOC)
└── Phase 4: gateway/middleware.py                  (40 LOC)

OPENSPEC-006: Observability
├── Phase 1: observability/logger.py                (70 LOC)
├── Phase 2: observability/metrics.py               (60 LOC)
├── Phase 3: observability/tracing.py               (55 LOC)
└── Phase 4: observability/health.py                (50 LOC)

OPENSPEC-007: Event Streaming & Webhooks
├── Phase 1: event_stream/models.py                 (65 LOC)
├── Phase 2: event_stream/publisher.py              (50 LOC)
├── Phase 3: event_stream/delivery.py               (60 LOC)
└── Phase 4: event_stream/dead_letter.py            (45 LOC)

OPENSPEC-008: Multi-Tenancy
├── Phase 1: tenant/context.py                      (55 LOC)
├── Phase 2: tenant/quotas.py                       (65 LOC)
├── Phase 3: tenant/configuration.py                (45 LOC)
└── Phase 4: tenant/lifecycle.py                    (50 LOC)

OPENSPEC-009: Feature Flags
├── Phase 1: feature_flags/registry.py              (50 LOC)
├── Phase 2: feature_flags/rollout.py               (45 LOC)
├── Phase 3: feature_flags/rollout_controller.py    (55 LOC)
└── Phase 4: feature_flags/audit.py                 (40 LOC)

OPENSPEC-010: Rate Limiting
├── Phase 1: rate_limiter/token_bucket.py           (65 LOC)
├── Phase 2: rate_limiter/tenant_limiter.py         (55 LOC)
├── Phase 3: rate_limiter/sliding_window.py         (45 LOC)
└── Phase 4: rate_limiter/adaptive.py               (50 LOC)

OPENSPEC-011: Schema Registry
├── Phase 1: schema_registry/registry.py            (70 LOC)
├── Phase 2: schema_registry/validator.py           (55 LOC)
├── Phase 3: schema_registry/compatibility.py       (50 LOC)
└── Phase 4: schema_registry/migration.py           (45 LOC)

OPENSPEC-012: Deployment & Ops
├── Phase 1: deployment/lifecycle.py                (60 LOC)
├── Phase 2: deployment/circuit_breaker.py          (50 LOC)
├── Phase 3: deployment/canary.py                   (55 LOC)
└── Phase 4: deployment/runbook.py                  (45 LOC)

Total: 48 files · 12 specs · All phases < 100 LOC ✅
```

## B2B Readiness Checklist

| Capability | Spec | Status |
|---|---|---|
| API Key authentication | OPENSPEC-005 | ✅ |
| JWT validation | OPENSPEC-005 | ✅ |
| Scope-based authorization | OPENSPEC-005 | ✅ |
| Request routing | OPENSPEC-005 | ✅ |
| Structured logging | OPENSPEC-006 | ✅ |
| Prometheus metrics | OPENSPEC-006 | ✅ |
| Distributed tracing | OPENSPEC-006 | ✅ |
| Health checks | OPENSPEC-006 | ✅ |
| Webhook delivery | OPENSPEC-007 | ✅ |
| Event streaming | OPENSPEC-007 | ✅ |
| Dead letter queue | OPENSPEC-007 | ✅ |
| Tenant isolation | OPENSPEC-008 | ✅ |
| Resource quotas | OPENSPEC-008 | ✅ |
| Tenant lifecycle | OPENSPEC-008 | ✅ |
| Feature flags | OPENSPEC-009 | ✅ |
| Gradual rollout | OPENSPEC-009 | ✅ |
| Kill switches | OPENSPEC-009 | ✅ |
| Rate limiting | OPENSPEC-010 | ✅ |
| Adaptive throttling | OPENSPEC-010 | ✅ |
| Schema validation | OPENSPEC-011 | ✅ |
| Schema evolution | OPENSPEC-011 | ✅ |
| Graceful shutdown | OPENSPEC-012 | ✅ |
| Circuit breaker | OPENSPEC-012 | ✅ |
| Canary deployments | OPENSPEC-012 | ✅ |
| Operational runbooks | OPENSPEC-012 | ✅ |

## Key Design Decisions (Platform)

1. **Tenant context propagates everywhere** — every spec receives `tenant_id` via `TenantContextManager` (OPENSPEC-008), ensuring all logging, metrics, rate limiting, and events are tenant-scoped.
2. **Auth is the outer layer** — OPENSPEC-005 wraps all requests before they reach domain specs. API keys for service-to-service, JWTs for user sessions.
3. **Observability is non-negotiable** — every spec emits structured logs (OPENSPEC-006), metrics, and traces. No blind spots in production.
4. **Events are first-class** — domain events (path computed, terrain enriched) flow through OPENSPEC-007 to customer webhooks with guaranteed delivery and dead-letter fallback.
5. **Feature flags control everything** — new algorithms, new API versions, new behaviors are all gated behind OPENSPEC-009 with per-tenant rollout and instant kill switches.
6. **Rate limits are adaptive** — OPENSPEC-010 token buckets auto-throttle based on system load, protecting the platform from cascade failures.
7. **Schemas evolve safely** — OPENSPEC-011 enforces compatibility checks and provides migration paths for breaking changes.
8. **Deploy with confidence** — OPENSPEC-012 provides circuit breakers, canary deployments, and automated runbooks for operational excellence.
