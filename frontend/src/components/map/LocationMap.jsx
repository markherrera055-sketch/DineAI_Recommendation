import { MapContainer, Marker, TileLayer } from 'react-leaflet';
import { OSM_ATTRIBUTION, OSM_TILE_URL } from '../../lib/mapLayers';
import { SELECTED_RESTAURANT_ICON } from './markers';

/** Small map centred on one restaurant's stored coordinates. */
export default function LocationMap({ latitude, longitude, name }) {
  return (
    <div className="relative isolate h-[300px] overflow-hidden rounded-xl" role="region" aria-label={`Map showing ${name}`}>
      <MapContainer center={[latitude, longitude]} zoom={16} scrollWheelZoom={false} className="h-full w-full bg-mint">
        <TileLayer url={OSM_TILE_URL} attribution={OSM_ATTRIBUTION} maxZoom={19} />
        <Marker position={[latitude, longitude]} icon={SELECTED_RESTAURANT_ICON} title={name} alt={name} />
      </MapContainer>
    </div>
  );
}
