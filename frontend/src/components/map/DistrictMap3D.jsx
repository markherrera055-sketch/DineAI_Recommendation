import { latLngBounds } from 'leaflet';
import { Map as MapLibreMap, Marker, Popup, setWorkerUrl } from 'maplibre-gl';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';
import { useEffect, useImperativeHandle, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { BOUNDARY_ATTRIBUTION, DISTRICT_BOUNDS, DISTRICT_GEOJSON, MAX_BOUNDS, MUNICIPALITIES, MUNICIPALITY_BOUNDS } from '../../lib/district';
import { boundaryColors, BUILDINGS_SOURCE, ELEVATION_SOURCE, mapTypeById } from '../../lib/mapLayers';
import Map3DControls from './Map3DControls';
import { pinSvg } from './markers';
import RestaurantPopup from './RestaurantPopup';

/*
 * The 3D Explore Map, built on MapLibre GL (WebGL). It's loaded only when someone turns 3D on.
 *
 * MapLibre counts zoom in 512px tiles and Leaflet in 256px tiles, so a MapLibre zoom is one
 * less than the Leaflet zoom showing the same area. Views passed in and out use Leaflet's scale.
 */

// Vite bundles MapLibre, so its worker must be pointed at explicitly.
setWorkerUrl(workerUrl);

const ZOOM_OFFSET = 1;
const FOCUS_ZOOM = 15 - ZOOM_OFFSET;
const TILTED_VIEW = { pitch: 60, bearing: -20 };
const FIT_PADDING = 40;
const TERRAIN_EXAGGERATION = 1.4;
const POPUP_OFFSET = { top: [0, 0], 'top-left': [0, 0], 'top-right': [0, 0], bottom: [0, -44], 'bottom-left': [0, -44], 'bottom-right': [0, -44], left: [18, -24], right: [-18, -24] };

/** [[west, south], [east, north]] from Leaflet bounds or a [[south, west], [north, east]] array. */
function toLngLatBounds(bounds) {
  const box = latLngBounds(bounds);
  return [
    [box.getWest(), box.getSouth()],
    [box.getEast(), box.getNorth()],
  ];
}

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// Hillshading reads its own copy of the elevation tiles, as MapLibre recommends; one credit is enough.
const { attribution: _elevationCredit, ...HILLSHADE_SOURCE } = ELEVATION_SOURCE;

function rasterSource(layer) {
  return { type: 'raster', tiles: layer.tiles, tileSize: 256, maxzoom: layer.maxNativeZoom, ...(layer.attribution && { attribution: layer.attribution }) };
}

/** The whole map style for a map type and highlighted municipality. MapLibre diffs it on change. */
function buildStyle(mapTypeId, municipality) {
  const type = mapTypeById(mapTypeId);
  const overlays = type.overlays ?? [];
  const isActive = ['==', ['get', 'slug'], municipality];
  const pick = (key, active, other) => ['case', isActive, active[key], other[key]];
  const active = boundaryColors({ active: true, dimmed: false, imagery: type.imagery });
  const other = boundaryColors({ active: false, dimmed: Boolean(municipality), imagery: type.imagery });

  return {
    version: 8,
    sources: {
      base: rasterSource(type),
      ...Object.fromEntries(overlays.map((overlay) => [`overlay-${overlay.id}`, rasterSource(overlay)])),
      elevation: ELEVATION_SOURCE,
      hillshade: HILLSHADE_SOURCE,
      buildings: BUILDINGS_SOURCE,
      district: { type: 'geojson', data: DISTRICT_GEOJSON, attribution: BOUNDARY_ATTRIBUTION },
    },
    layers: [
      { id: 'base', type: 'raster', source: 'base' },
      ...(type.id === 'roadmap'
        ? [{ id: 'hillshade', type: 'hillshade', source: 'hillshade', paint: { 'hillshade-exaggeration': 0.3, 'hillshade-shadow-color': '#4D5E4A' } }]
        : []),
      ...overlays.map((overlay) => ({ id: `overlay-${overlay.id}`, type: 'raster', source: `overlay-${overlay.id}` })),
      {
        id: 'district-fill',
        type: 'fill',
        source: 'district',
        paint: { 'fill-color': pick('fill', active, other), 'fill-opacity': pick('fillOpacity', active, other) },
      },
      {
        id: 'district-line',
        type: 'line',
        source: 'district',
        paint: { 'line-color': active.line, 'line-width': pick('lineWidth', active, other), 'line-opacity': pick('lineOpacity', active, other) },
      },
      {
        id: 'buildings-3d',
        type: 'fill-extrusion',
        source: 'buildings',
        'source-layer': 'building',
        minzoom: 14,
        filter: ['!=', ['get', 'hide_3d'], true],
        paint: {
          'fill-extrusion-color': type.imagery ? '#EFE9DC' : '#D8D1C2',
          // Buildings rise as you zoom in, so they don't pop in at full height.
          'fill-extrusion-height': ['interpolate', ['linear'], ['zoom'], 14, 0, 15.5, ['coalesce', ['get', 'render_height'], 5]],
          'fill-extrusion-base': ['coalesce', ['get', 'render_min_height'], 0],
          'fill-extrusion-opacity': 0.85,
        },
      },
    ],
    terrain: { source: 'elevation', exaggeration: TERRAIN_EXAGGERATION },
    sky: {
      'sky-color': '#9CCBEA',
      'horizon-color': '#E8F1E3',
      'fog-color': '#E8F1E3',
      'sky-horizon-blend': 0.6,
      'horizon-fog-blend': 0.6,
      'fog-ground-blend': 0.85,
    },
  };
}

// Classes are toggled, never assigned: MapLibre positions markers through its own classes on the same element.
function setPin(element, selected) {
  const variant = selected ? 'selected' : 'default';
  if (element.classList.contains(`dineai-pin--${variant}`)) return;
  element.classList.add('dineai-pin', 'dineai-pin-3d', `dineai-pin--${variant}`);
  element.classList.remove(`dineai-pin--${selected ? 'default' : 'selected'}`);
  element.innerHTML = pinSvg(variant);
  element.style.zIndex = selected ? '2' : '';
}

/**
 * Same props and behaviour as DistrictMap2D, on a tiltable, rotatable map with terrain and
 * 3D buildings. Calls `onUnavailable(message)` if the browser can't run WebGL.
 */
export default function DistrictMap3D({
  ref,
  restaurants,
  municipality,
  selection,
  mapType,
  picking,
  initialView,
  onViewChange,
  onSelectRestaurant,
  onDeselectRestaurant,
  onSelectMunicipality,
  onPick,
  onStreetView,
  onUnavailable,
}) {
  const containerRef = useRef(null);
  const [map, setMap] = useState(null);
  const [popupNode] = useState(() => document.createElement('div'));
  const [setup] = useState(() => ({ initialView, mapType, municipality }));
  const fittedRef = useRef(municipality);
  const markersRef = useRef(new Map());
  const labelsRef = useRef(new Map());

  // MapLibre listeners are registered once, so they read the latest props from here.
  const latest = useRef(null);
  useLayoutEffect(() => {
    latest.current = { picking, selection, onViewChange, onSelectRestaurant, onDeselectRestaurant, onSelectMunicipality, onPick, onUnavailable };
  });

  // Create the map once.
  useEffect(() => {
    let instance;
    const { initialView: view } = setup;
    try {
      instance = new MapLibreMap({
        container: containerRef.current,
        style: buildStyle(setup.mapType, setup.municipality),
        ...(view
          ? { center: [view.center[1], view.center[0]], zoom: view.zoom - ZOOM_OFFSET }
          : { bounds: toLngLatBounds(DISTRICT_BOUNDS), fitBoundsOptions: { padding: FIT_PADDING } }),
        minZoom: 8 - ZOOM_OFFSET,
        maxZoom: 19 - ZOOM_OFFSET,
        maxPitch: 75,
        maxBounds: toLngLatBounds(MAX_BOUNDS),
        attributionControl: { compact: true },
      });
    } catch {
      latest.current.onUnavailable('Your browser or device can’t show the 3D view (WebGL is unavailable), so the 2D map is shown instead.');
      return undefined;
    }

    // A failing tile or tile service just leaves a gap (MapLibre would otherwise log each one).
    // Any other error before the style is ready means the 3D view can't start.
    let started = false;
    instance.on('error', (event) => {
      if (event.sourceId || event.tile) return;
      if (!started) latest.current.onUnavailable('The 3D view couldn’t be started, so the 2D map is shown instead.');
      else if (import.meta.env.DEV) console.warn('3D map:', event.error);
    });

    // 'style.load' rather than 'load': 'load' waits for every visible tile, so one slow tile
    // server would hold back the pins and controls.
    instance.once('style.load', () => {
      started = true;
      setMap(instance);
      if (prefersReducedMotion()) instance.jumpTo(TILTED_VIEW);
      else instance.easeTo({ ...TILTED_VIEW, duration: 1200 });
    });

    instance.on('moveend', () => {
      const center = instance.getCenter();
      latest.current.onViewChange?.({ center: [center.lat, center.lng], zoom: instance.getZoom() + ZOOM_OFFSET });
    });

    // Pins stop their own clicks, so this only sees clicks on the ground.
    instance.on('click', (event) => {
      const { picking: isPicking, selection: current, onPick: pick, onSelectMunicipality: selectMunicipality, onDeselectRestaurant: deselect } = latest.current;
      if (isPicking) {
        pick({ lat: event.lngLat.lat, lng: event.lngLat.lng });
        return;
      }
      const feature = instance.getLayer('district-fill') ? instance.queryRenderedFeatures(event.point, { layers: ['district-fill'] })[0] : null;
      if (feature) selectMunicipality(feature.properties.slug);
      else if (current) deselect(current.id);
    });

    instance.on('mousemove', 'district-fill', () => {
      if (!latest.current.picking) instance.getCanvas().style.cursor = 'pointer';
    });
    instance.on('mouseleave', 'district-fill', () => {
      if (!latest.current.picking) instance.getCanvas().style.cursor = '';
    });

    return () => {
      instance.remove();
      setMap(null);
    };
  }, [setup]);

  // Swap tiles and boundary highlight without rebuilding the map. The style the map was created
  // with is already in place, so it isn't re-applied (that could restart a style still loading).
  const appliedStyleRef = useRef(`${setup.mapType}|${setup.municipality}`);
  useEffect(() => {
    const key = `${mapType}|${municipality}`;
    if (!map || appliedStyleRef.current === key) return;
    appliedStyleRef.current = key;
    map.setStyle(buildStyle(mapType, municipality));
  }, [map, mapType, municipality]);

  useEffect(() => {
    if (map) map.getCanvas().style.cursor = picking ? 'crosshair' : '';
  }, [map, picking]);

  useImperativeHandle(
    ref,
    () => ({
      showDistrict: () => map?.fitBounds(toLngLatBounds(DISTRICT_BOUNDS), { padding: FIT_PADDING, pitch: map.getPitch(), bearing: map.getBearing(), duration: 900 }),
    }),
    [map],
  );

  // Frame the chosen municipality, keeping the current tilt and rotation.
  useEffect(() => {
    if (!map || fittedRef.current === municipality) return;
    fittedRef.current = municipality;
    const bounds = MUNICIPALITY_BOUNDS[municipality] ?? DISTRICT_BOUNDS;
    map.fitBounds(toLngLatBounds(bounds), { padding: FIT_PADDING, pitch: map.getPitch(), bearing: map.getBearing(), duration: 900 });
  }, [map, municipality]);

  // Municipality labels; they let clicks through to the map.
  useEffect(() => {
    if (!map) return undefined;
    const labels = labelsRef.current;
    MUNICIPALITIES.forEach((item) => {
      const element = document.createElement('div');
      element.classList.add('dineai-muni-label', 'dineai-muni-label-3d');
      const text = document.createElement('span');
      text.textContent = item.label;
      element.append(text);
      const marker = new Marker({ element, anchor: 'center' }).setLngLat([item.labelPoint[1], item.labelPoint[0]]).addTo(map);
      labels.set(item.value, { marker, element });
    });
    return () => {
      labels.forEach(({ marker }) => marker.remove());
      labels.clear();
    };
  }, [map]);

  useEffect(() => {
    labelsRef.current.forEach(({ element }, value) => {
      element.classList.toggle('dineai-muni-label--active', value === municipality);
    });
  }, [map, municipality]);

  // Restaurant pins.
  useEffect(() => {
    if (!map) return undefined;
    const markers = markersRef.current;
    restaurants.forEach((restaurant) => {
      const element = document.createElement('button');
      element.type = 'button';
      element.setAttribute('aria-label', restaurant.name);
      element.title = restaurant.name;
      setPin(element, false);
      element.addEventListener('click', (event) => {
        event.stopPropagation();
        latest.current.onSelectRestaurant(restaurant.id, 'map');
      });
      const marker = new Marker({ element, anchor: 'bottom', offset: [0, 1] }).setLngLat([restaurant.longitude, restaurant.latitude]).addTo(map);
      markers.set(restaurant.id, { marker, element });
    });
    return () => {
      markers.forEach(({ marker }) => marker.remove());
      markers.clear();
    };
  }, [map, restaurants]);

  const selected = restaurants.find((restaurant) => restaurant.id === selection?.id) ?? null;
  const selectedId = selected?.id;
  const selectedSource = selection?.source;
  const selectedLng = selected?.longitude;
  const selectedLat = selected?.latitude;

  useEffect(() => {
    markersRef.current.forEach(({ element }, id) => setPin(element, id === selectedId));
  }, [map, restaurants, selectedId]);

  // One popup, for the selected restaurant. Its content is rendered by React below.
  useEffect(() => {
    if (!map || selectedId === undefined) return undefined;
    const popup = new Popup({ className: 'dineai-popup', maxWidth: '260px', offset: POPUP_OFFSET, closeOnClick: false, focusAfterOpen: false })
      .setLngLat([selectedLng, selectedLat])
      .setDOMContent(popupNode)
      .addTo(map);
    const onClose = () => latest.current.onDeselectRestaurant(selectedId);
    popup.on('close', onClose);

    if (selectedSource === 'list') {
      map.flyTo({ center: [selectedLng, selectedLat], zoom: Math.max(map.getZoom(), FOCUS_ZOOM), duration: prefersReducedMotion() ? 0 : 900 });
    }

    return () => {
      // Removing it ourselves (new selection, leaving 3D) isn't the user closing it.
      popup.off('close', onClose);
      popup.remove();
    };
  }, [map, popupNode, selectedId, selectedSource, selectedLng, selectedLat]);

  return (
    <>
      <div ref={containerRef} className="h-full w-full bg-mint" />
      {map && <Map3DControls map={map} />}
      {selected && createPortal(<RestaurantPopup restaurant={selected} onStreetView={onStreetView} />, popupNode)}
    </>
  );
}
