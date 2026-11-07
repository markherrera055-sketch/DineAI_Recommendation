/*
 * Map types for the Explore Map. Every source here is a public, keyless tile service, and
 * the same definitions drive both the 2D Leaflet map and the 3D MapLibre view.
 *
 * Tile URLs use {z}/{x}/{y} placeholders, which both libraries understand. `maxNativeZoom`
 * is the deepest zoom the service actually has tiles for; beyond it the last tiles are
 * scaled up instead of showing "no data" placeholders.
 */

export const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">OpenStreetMap</a> contributors';
export const OSM_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

const ESRI = 'https://server.arcgisonline.com/ArcGIS/rest/services';
const ESRI_IMAGERY_ATTRIBUTION = 'Imagery &copy; <a href="https://www.esri.com" target="_blank" rel="noreferrer">Esri</a>, Maxar, Earthstar Geographics, and the GIS User Community';
const ESRI_LABELS_ATTRIBUTION = 'Labels &copy; Esri';

export const MAP_TYPES = [
  {
    id: 'roadmap',
    label: 'Roadmap',
    description: 'Streets and places',
    tiles: [OSM_TILE_URL],
    attribution: OSM_ATTRIBUTION,
    maxNativeZoom: 19,
    imagery: false,
  },
  {
    id: 'satellite',
    label: 'Satellite',
    description: 'Aerial imagery',
    tiles: [`${ESRI}/World_Imagery/MapServer/tile/{z}/{y}/{x}`],
    attribution: ESRI_IMAGERY_ATTRIBUTION,
    maxNativeZoom: 18,
    imagery: true,
  },
  {
    id: 'hybrid',
    label: 'Hybrid',
    description: 'Imagery with roads and labels',
    tiles: [`${ESRI}/World_Imagery/MapServer/tile/{z}/{y}/{x}`],
    attribution: ESRI_IMAGERY_ATTRIBUTION,
    maxNativeZoom: 18,
    imagery: true,
    overlays: [
      { id: 'roads', tiles: [`${ESRI}/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}`], attribution: ESRI_LABELS_ATTRIBUTION, maxNativeZoom: 18 },
      { id: 'places', tiles: [`${ESRI}/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}`], attribution: '', maxNativeZoom: 18 },
    ],
  },
  {
    id: 'terrain',
    label: 'Terrain',
    description: 'Elevation and contours',
    tiles: ['a', 'b', 'c'].map((server) => `https://${server}.tile.opentopomap.org/{z}/{x}/{y}.png`),
    // Leaflet spreads requests across servers with its own {s} placeholder.
    leafletUrl: 'https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png',
    attribution: `${OSM_ATTRIBUTION}, SRTM | Style &copy; <a href="https://opentopomap.org" target="_blank" rel="noreferrer">OpenTopoMap</a> (CC-BY-SA)`,
    maxNativeZoom: 17,
    imagery: false,
  },
];

export const DEFAULT_MAP_TYPE = 'roadmap';

/** The single URL template Leaflet's TileLayer takes for a layer or overlay. */
export function leafletTileUrl(layer) {
  return layer.leafletUrl ?? layer.tiles[0];
}

export function mapTypeById(id) {
  return MAP_TYPES.find((type) => type.id === id) ?? MAP_TYPES[0];
}

/** Elevation tiles (Terrarium encoding) used to raise the 3D view's terrain. */
export const ELEVATION_SOURCE = {
  type: 'raster-dem',
  tiles: ['https://s3.amazonaws.com/elevation-tiles-prod/terrarium/{z}/{x}/{y}.png'],
  encoding: 'terrarium',
  tileSize: 256,
  maxzoom: 15,
  attribution: 'Elevation: <a href="https://registry.opendata.aws/terrain-tiles/" target="_blank" rel="noreferrer">Terrain Tiles</a> (AWS Open Data)',
};

/** OpenStreetMap building footprints with heights, used for 3D buildings. */
export const BUILDINGS_SOURCE = {
  type: 'vector',
  url: 'https://tiles.openfreemap.org/planet',
};

const STORAGE_KEY = 'dineai:map-type';

/** The map type this browser last used. Storage can be unavailable, so failures fall back quietly. */
export function loadSavedMapType() {
  try {
    const saved = window.localStorage.getItem(STORAGE_KEY);
    return MAP_TYPES.some((type) => type.id === saved) ? saved : DEFAULT_MAP_TYPE;
  } catch {
    return DEFAULT_MAP_TYPE;
  }
}

export function saveMapType(id) {
  try {
    window.localStorage.setItem(STORAGE_KEY, id);
  } catch {
    // Not remembering the choice is fine.
  }
}

/** Boundary colours; over aerial imagery the outline turns lime and the fill lighter so photos stay readable. */
export function boundaryColors({ active, dimmed, imagery }) {
  return {
    line: imagery ? '#C8E58A' : '#195F49',
    lineWidth: active ? 3 : 1.5,
    lineOpacity: dimmed ? 0.45 : 0.9,
    fill: active ? '#C8E58A' : '#E8F1E3',
    fillOpacity: imagery ? (active ? 0.18 : 0) : active ? 0.35 : dimmed ? 0.05 : 0.2,
  };
}
