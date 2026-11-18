import { geoJSON, latLngBounds } from 'leaflet';
import districtGeoJson from '../data/second-district.json';

/**
 * Municipal boundaries of Oriental Mindoro's 2nd Legislative District.
 *
 * Source: NAMRIA and PSA administrative boundaries (via OCHA COD-AB, CC BY-IGO),
 * as prepared by faeldon/philippines-json-maps (PSGC 3Q 2026, medium resolution).
 * Only the seven 2nd District municipalities are kept, matched by PSGC code; Pola and
 * the rest of the 1st District are excluded. Each feature's `label` is the centroid of
 * its largest land part, computed from the boundary itself.
 */
export const DISTRICT_GEOJSON = districtGeoJson;

/** [[south, west], [north, east]] of all seven municipal boundaries. */
export const DISTRICT_BOUNDS = districtGeoJson.metadata.bounds;

export const BOUNDARY_ATTRIBUTION =
  'Boundaries: <a href="https://data.humdata.org/dataset/cod-ab-phl" target="_blank" rel="noreferrer">NAMRIA, PSA</a> (CC BY-IGO)';

/** The seven municipalities in alphabetical order, as `{ value, label, labelPoint }`. */
export const MUNICIPALITIES = districtGeoJson.features.map(({ properties }) => ({
  value: properties.slug,
  label: properties.name,
  labelPoint: properties.label,
}));

export function municipalityLabel(value) {
  return MUNICIPALITIES.find((municipality) => municipality.value === value)?.label ?? null;
}

/** Leaflet bounds of each municipality's boundary, keyed by slug. */
export const MUNICIPALITY_BOUNDS = Object.fromEntries(
  districtGeoJson.features.map((feature) => [feature.properties.slug, geoJSON(feature).getBounds()]),
);

/**
 * Panning limit for the district maps: near the district without boxing it in tightly, and with
 * enough room for a popup on a pin at the district edge to pan fully into view on a phone.
 */
export const MAX_BOUNDS = latLngBounds(DISTRICT_BOUNDS).pad(1);
