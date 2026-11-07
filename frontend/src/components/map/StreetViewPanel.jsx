import { useEffect, useRef, useState } from 'react';
import { loadStreetViewLibrary, onGoogleMapsAuthFailure } from '../../lib/streetView';
import { ArrowRightIcon, StreetViewIcon } from '../ui/Icons';
import { Spinner } from '../ui/PageStates';

function formatImageDate(value) {
  const [year, month] = value.split('-').map(Number);
  if (!year) return '';
  return month ? new Date(year, month - 1).toLocaleDateString(undefined, { month: 'short', year: 'numeric' }) : String(year);
}

/**
 * Google Street View over the map. It only opens for a panorama that Google has
 * confirmed exists (see useStreetView), so it never shows an empty viewer.
 */
export default function StreetViewPanel({ target, panorama, onClose }) {
  const viewerRef = useRef(null);
  const closeRef = useRef(null);
  const [failed, setFailed] = useState(false);
  const [loaded, setLoaded] = useState(false);

  useEffect(() => {
    let active = true;
    let viewer = null;

    loadStreetViewLibrary()
      .then(({ StreetViewPanorama }) => {
        if (!active || !viewerRef.current) return;
        viewer = new StreetViewPanorama(viewerRef.current, {
          pano: panorama.pano,
          pov: { heading: panorama.heading, pitch: 0 },
          zoom: 0,
          addressControl: false,
          fullscreenControl: true,
          motionTracking: false,
          motionTrackingControl: false,
          enableCloseButton: false,
          showRoadLabels: true,
        });
        setLoaded(true);
      })
      .catch(() => active && setFailed(true));

    const stopListening = onGoogleMapsAuthFailure(() => active && setFailed(true));
    return () => {
      active = false;
      stopListening();
      viewer?.setVisible(false);
    };
  }, [panorama]);

  // Escape returns to the map; focus starts on the way back out.
  useEffect(() => {
    closeRef.current?.focus();
    const closeOnEscape = (event) => event.key === 'Escape' && onClose();
    document.addEventListener('keydown', closeOnEscape);
    return () => document.removeEventListener('keydown', closeOnEscape);
  }, [onClose]);

  const imageDate = formatImageDate(panorama.imageDate);
  const subtitle = [panorama.description, imageDate && `Imagery ${imageDate}`].filter(Boolean).join(' · ');

  return (
    <div role="dialog" aria-modal="false" aria-label={`Street View${target.label ? ` near ${target.label}` : ''}`} className="absolute inset-0 z-[1200] flex flex-col bg-ink">
      <div className="flex items-center gap-3 bg-white px-3 py-2.5 ring-1 ring-line">
        <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-mint text-forest">
          <StreetViewIcon size={16} />
        </span>
        <div className="min-w-0 flex-1">
          <p className="truncate text-[14px] font-bold text-ink">{target.label ? `Street View near ${target.label}` : 'Street View'}</p>
          {subtitle && <p className="truncate text-[12px] text-muted">{subtitle}</p>}
        </div>
        <button
          ref={closeRef}
          type="button"
          onClick={onClose}
          className="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg bg-forest px-3 text-[13px] font-semibold text-white hover:bg-forest-deep"
        >
          <ArrowRightIcon size={14} className="rotate-180" />
          Back to map
        </button>
      </div>

      <div className="relative min-h-0 flex-1">
        <div ref={viewerRef} className="absolute inset-0" />
        {!loaded && !failed && (
          <div className="absolute inset-0 grid place-items-center bg-white">
            <Spinner label="Opening Street View…" />
          </div>
        )}
        {failed && (
          <div className="absolute inset-0 grid place-items-center bg-white p-6 text-center">
            <div>
              <p className="text-sm font-semibold text-danger">Street View couldn’t be displayed.</p>
              <p className="mt-1 text-[13px] text-muted">Google Maps is unavailable right now. Please try again later.</p>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
