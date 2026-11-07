import { useEffect, useState } from 'react';
import { CompassIcon, MinusIcon, PlusIcon, RotateIcon, TiltIcon } from '../ui/Icons';

const ROTATE_STEP = 45;
const TILTED_PITCH = 60;

function ControlButton({ label, onClick, children, pressed }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-label={label}
      aria-pressed={pressed}
      title={label}
      className="grid size-9 place-items-center text-forest transition-colors hover:bg-mint aria-pressed:bg-mint"
    >
      {children}
    </button>
  );
}

/** Zoom, rotate, tilt and reset-north buttons for the 3D (MapLibre) map. */
export default function Map3DControls({ map }) {
  const [camera, setCamera] = useState(() => ({ bearing: map.getBearing(), pitch: map.getPitch() }));

  useEffect(() => {
    const update = () => setCamera({ bearing: map.getBearing(), pitch: map.getPitch() });
    map.on('rotate', update);
    map.on('pitch', update);
    return () => {
      map.off('rotate', update);
      map.off('pitch', update);
    };
  }, [map]);

  const tilted = camera.pitch > 10;
  const rotate = (delta) => map.easeTo({ bearing: map.getBearing() + delta, duration: 500 });

  return (
    <div className="absolute top-3 left-3 z-[1000] flex flex-col gap-2">
      <div className="flex flex-col divide-y divide-line overflow-hidden rounded-lg bg-white shadow-md shadow-ink/10 ring-1 ring-line">
        <ControlButton label="Zoom in" onClick={() => map.zoomIn()}>
          <PlusIcon size={16} />
        </ControlButton>
        <ControlButton label="Zoom out" onClick={() => map.zoomOut()}>
          <MinusIcon size={16} />
        </ControlButton>
      </div>
      <div className="flex flex-col divide-y divide-line overflow-hidden rounded-lg bg-white shadow-md shadow-ink/10 ring-1 ring-line">
        <ControlButton label="Rotate left" onClick={() => rotate(-ROTATE_STEP)}>
          <RotateIcon direction="left" size={16} />
        </ControlButton>
        <ControlButton label="Rotate right" onClick={() => rotate(ROTATE_STEP)}>
          <RotateIcon direction="right" size={16} />
        </ControlButton>
        <ControlButton label={tilted ? 'Flatten view' : 'Tilt view'} pressed={tilted} onClick={() => map.easeTo({ pitch: tilted ? 0 : TILTED_PITCH, duration: 600 })}>
          <TiltIcon size={16} />
        </ControlButton>
        <ControlButton label="Reset to north" onClick={() => map.easeTo({ bearing: 0, duration: 500 })}>
          <span className="block transition-transform" style={{ transform: `rotate(${-camera.bearing}deg)` }}>
            <CompassIcon size={16} className="text-tangerine" />
          </span>
        </ControlButton>
      </div>
    </div>
  );
}
