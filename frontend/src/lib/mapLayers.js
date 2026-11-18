/*
 * Base maps for the DineAI maps. Every source here is a public, keyless tile service.
 *
 * "Map" is OpenStreetMap, slightly softened (see `.dineai-tiles-soft` in index.css) so restaurant
 * pins and the customer's location stand out. "Satellite" is Esri imagery with road and place labels.
 * `maxNativeZoom` is the deepest zoom the service has tiles for; beyond it tiles are scaled up.
 */

const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">OpenStreetMap</a> contributors';

const ESRI = 'https://server.arcgisonline.com/ArcGIS/rest/services';
const ESRI_IMAGERY_ATTRIBUTION = 'Imagery &copy; <a href="https://www.esri.com" target="_blank" rel="noreferrer">Esri</a>, Maxar, Earthstar Geographics';

export const MAP_TYPES = [
  {
    id: 'map',
    label: 'Map',
    url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    attribution: OSM_ATTRIBUTION,
    maxNativeZoom: 19,
    className: 'dineai-tiles-soft',
    imagery: false,
  },
  {
    id: 'satellite',
    label: 'Satellite',
    url: `${ESRI}/World_Imagery/MapServer/tile/{z}/{y}/{x}`,
    attribution: ESRI_IMAGERY_ATTRIBUTION,
    maxNativeZoom: 18,
    imagery: true,
    overlays: [
      { id: 'roads', url: `${ESRI}/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}`, attribution: 'Labels &copy; Esri', maxNativeZoom: 18 },
      { id: 'places', url: `${ESRI}/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}`, attribution: '', maxNativeZoom: 18 },
    ],
  },
];

export const DEFAULT_MAP_TYPE = 'map';

export function mapTypeById(id) {
  return MAP_TYPES.find((type) => type.id === id) ?? MAP_TYPES[0];
}

const STORAGE_KEY = 'dineai:map-base';

/** The base map this browser last used. Storage can be unavailable, so failures fall back quietly. */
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
    lineWidth: active ? 2.5 : 1.25,
    lineOpacity: dimmed ? 0.35 : 0.75,
    fill: active ? '#C8E58A' : '#E8F1E3',
    fillOpacity: imagery ? (active ? 0.15 : 0) : active ? 0.18 : dimmed ? 0.03 : 0.08,
  };
}
