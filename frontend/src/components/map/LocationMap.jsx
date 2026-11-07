import { MapContainer, Marker, TileLayer } from 'react-leaflet';
import { mapTypeById } from '../../lib/mapLayers';
import { SELECTED_RESTAURANT_ICON } from './markers';

const BASE = mapTypeById('map');

/** Small map centred on one restaurant's stored coordinates. */
export default function LocationMap({ latitude, longitude, name }) {
  return (
    <div className="relative isolate h-[300px] overflow-hidden rounded-xl" role="region" aria-label={`Map showing ${name}`}>
      <MapContainer center={[latitude, longitude]} zoom={16} scrollWheelZoom={false} className="h-full w-full bg-mint">
        <TileLayer url={BASE.url} className={BASE.className} attribution={BASE.attribution} maxNativeZoom={BASE.maxNativeZoom} maxZoom={19} />
        <Marker position={[latitude, longitude]} icon={SELECTED_RESTAURANT_ICON} title={name} alt={name} />
      </MapContainer>
    </div>
  );
}
