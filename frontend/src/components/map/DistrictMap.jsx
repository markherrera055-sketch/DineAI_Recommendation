import { lazy, Suspense, useCallback, useEffect, useRef, useState } from 'react';
import useStreetView from '../../hooks/useStreetView';
import { cn } from '../../lib/cn';
import { loadSavedMapType, saveMapType } from '../../lib/mapLayers';
import { isStreetViewConfigured } from '../../lib/streetView';
import { CubeIcon, ExpandIcon, StreetViewIcon } from '../ui/Icons';
import { Spinner } from '../ui/PageStates';
import DistrictMap2D from './DistrictMap2D';
import { MapControlButton, MapNotice } from './MapControls';
import MapTypeSelector from './MapTypeSelector';
import StreetViewPanel from './StreetViewPanel';

// MapLibre is large, so the 3D view is only downloaded when someone turns it on.
const DistrictMap3D = lazy(() =>
  import('./DistrictMap3D').catch(() => ({
    default: function Map3DLoadFailed({ onUnavailable }) {
      useEffect(() => onUnavailable('The 3D view couldn’t be loaded. Check your connection and try again.'), [onUnavailable]);
      return null;
    },
  })),
);

// Search radius around the spot someone clicks, and around a restaurant's pin.
const PICK_RADIUS_M = 60;
const RESTAURANT_RADIUS_M = 100;

const NOTICE_3D = {
  tone: 'info',
  text: 'Drag with the right mouse button or Ctrl + drag to rotate and tilt. On touch screens, drag with two fingers.',
};

// Without a key, Street View is hidden in production builds; during development the button explains what's missing.
const SHOW_STREET_VIEW = isStreetViewConfigured || import.meta.env.DEV;

/**
 * Interactive map of the 2nd District: municipal boundaries, labels and restaurant pins, with
 * Roadmap / Satellite / Hybrid / Terrain map types, an optional 3D view and Street View.
 *
 * `selection` is `{ id, source }`; a selection coming from the list flies to the pin and
 * opens its popup, while one from a pin click leaves the view alone.
 */
export default function DistrictMap({ restaurants, municipality, selection, onSelectRestaurant, onDeselectRestaurant, onSelectMunicipality, children }) {
  const [mapType, setMapType] = useState(loadSavedMapType);
  const [mode, setMode] = useState('2d');
  const [picking, setPicking] = useState(false);
  const [notice, setNotice] = useState(null);
  // The camera handed from one view to the other when switching between 2D and 3D.
  const [handoffView, setHandoffView] = useState(null);
  const viewRef = useRef(null);
  const mapRef = useRef(null);
  const streetView = useStreetView();
  const { close: closeStreetView, open: openStreetView } = streetView;
  const { status } = streetView.state;

  const changeMapType = (id) => {
    setMapType(id);
    saveMapType(id);
  };

  const toggle3D = () => {
    setHandoffView(viewRef.current);
    setMode((current) => (current === '3d' ? '2d' : '3d'));
    setNotice(mode === '2d' ? NOTICE_3D : null);
  };

  const fallBackTo2D = useCallback((text) => {
    setMode('2d');
    setNotice({ tone: 'error', text });
  }, []);

  const stopStreetView = useCallback(() => {
    setPicking(false);
    closeStreetView();
  }, [closeStreetView]);

  const toggleStreetView = () => {
    if (!isStreetViewConfigured) {
      setNotice({ tone: 'info', text: 'Street View needs a Google Maps API key. Add VITE_GOOGLE_MAPS_API_KEY to frontend/.env (see .env.example) and restart the dev server.' });
      return;
    }
    if (picking) {
      stopStreetView();
    } else {
      setNotice(null);
      setPicking(true);
    }
  };

  const pickStreetView = useCallback((point) => openStreetView({ ...point, radius: PICK_RADIUS_M, label: '' }), [openStreetView]);

  const showRestaurantStreetView = useCallback(
    (restaurant) => openStreetView({ lat: restaurant.latitude, lng: restaurant.longitude, radius: RESTAURANT_RADIUS_M, label: restaurant.name }),
    [openStreetView],
  );

  const rememberView = useCallback((view) => {
    viewRef.current = view;
  }, []);

  // The 3D gesture hint fades away on its own.
  useEffect(() => {
    if (notice !== NOTICE_3D) return undefined;
    const timer = setTimeout(() => setNotice((current) => (current === NOTICE_3D ? null : current)), 9000);
    return () => clearTimeout(timer);
  }, [notice]);

  // Escape leaves "pick a spot" mode (the Street View panel handles its own Escape).
  useEffect(() => {
    if (!picking || status === 'ready') return undefined;
    const cancelOnEscape = (event) => event.key === 'Escape' && stopStreetView();
    document.addEventListener('keydown', cancelOnEscape);
    return () => document.removeEventListener('keydown', cancelOnEscape);
  }, [picking, status, stopStreetView]);

  const mapProps = {
    ref: mapRef,
    restaurants,
    municipality,
    selection,
    mapType,
    picking,
    initialView: handoffView,
    onViewChange: rememberView,
    onSelectRestaurant,
    onDeselectRestaurant,
    onSelectMunicipality,
    onPick: pickStreetView,
    onStreetView: isStreetViewConfigured ? showRestaurantStreetView : undefined,
  };

  return (
    <div
      className={cn('relative isolate h-full w-full overflow-hidden rounded-2xl', picking && 'dineai-picking')}
      role="region"
      aria-label="Map of Oriental Mindoro’s 2nd District"
    >
      {mode === '3d' ? (
        <Suspense
          fallback={
            <div className="grid h-full w-full place-items-center bg-mint">
              <Spinner label="Loading 3D view…" />
            </div>
          }
        >
          <DistrictMap3D {...mapProps} onUnavailable={fallBackTo2D} />
        </Suspense>
      ) : (
        <DistrictMap2D {...mapProps} />
      )}

      {/* On phones an open restaurant popup can reach the corner, so the controls step aside until it closes. */}
      <div className={cn('absolute top-3 right-3 z-[1000] flex flex-col items-end gap-2', selection && 'max-sm:hidden')}>
        <MapControlButton icon={ExpandIcon} label="Full district" onClick={() => mapRef.current?.showDistrict()} />
        <MapTypeSelector value={mapType} onChange={changeMapType} />
        <MapControlButton icon={CubeIcon} label="3D view" active={mode === '3d'} aria-pressed={mode === '3d'} onClick={toggle3D} />
        {SHOW_STREET_VIEW && (
          <MapControlButton icon={StreetViewIcon} label="Street View" active={picking} aria-pressed={picking} onClick={toggleStreetView} />
        )}
      </div>

      <div className="pointer-events-none absolute inset-x-3 bottom-20 z-[1000] flex justify-center">
        <StreetViewNotice state={streetView.state} picking={picking} onCancel={stopStreetView} onDismiss={closeStreetView} />
        {!picking && status === 'idle' && notice && (
          <MapNotice tone={notice.tone} onDismiss={() => setNotice(null)}>
            {notice.text}
          </MapNotice>
        )}
      </div>

      {status === 'ready' && <StreetViewPanel target={streetView.state.target} panorama={streetView.state.panorama} onClose={stopStreetView} />}

      {children}
    </div>
  );
}

/** What Street View is doing, shown over the map. Unavailable imagery is said plainly, never faked. */
function StreetViewNotice({ state, picking, onCancel, onDismiss }) {
  const where = state.target?.label || 'this spot';

  if (state.status === 'loading') {
    return (
      <MapNotice>
        <Spinner label="Looking for Street View imagery…" />
      </MapNotice>
    );
  }
  if (state.status === 'unavailable') {
    return (
      <MapNotice onDismiss={onDismiss}>
        <strong className="font-semibold">No Street View imagery within {state.target.radius} m of {where}.</strong> Coverage in the 2nd District is mostly
        along main roads and town centres. {picking ? 'Try clicking closer to a main road.' : ''}
      </MapNotice>
    );
  }
  if (state.status === 'error') {
    return (
      <MapNotice tone="error" onDismiss={onDismiss}>
        {state.message}
      </MapNotice>
    );
  }
  if (picking && state.status === 'idle') {
    return (
      <MapNotice tone="active" onDismiss={onCancel} dismissLabel="Cancel Street View">
        <span className="font-semibold">Street View:</span> click a road on the map to see it at street level.
      </MapNotice>
    );
  }
  return null;
}
