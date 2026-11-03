import { divIcon } from 'leaflet';

/*
 * Leaflet's default marker images don't survive bundling, so pins are inline SVG.
 * The markup is static: restaurant names never go into icon HTML.
 */
function pinIcon(variant) {
  const selected = variant === 'selected';
  const [width, height] = selected ? [36, 46] : [28, 36];

  return divIcon({
    className: `dineai-pin dineai-pin--${variant}`,
    iconSize: [width, height],
    iconAnchor: [width / 2, height - 1],
    popupAnchor: [0, -height + 4],
    html: `<svg viewBox="0 0 28 36" width="${width}" height="${height}" aria-hidden="true"><path d="M14 35s12-11.3 12-20.5a12 12 0 0 0-24 0C2 23.7 14 35 14 35z" stroke="#fff" stroke-width="2"/><circle cx="14" cy="14" r="4.5" fill="#fff"/></svg>`,
  });
}

export const RESTAURANT_ICON = pinIcon('default');
export const SELECTED_RESTAURANT_ICON = pinIcon('selected');

const labelIcons = new Map();

/** Text label for a municipality; names come from the bundled boundary data. */
export function municipalityLabelIcon(name, highlighted) {
  const key = `${name}:${highlighted}`;
  if (!labelIcons.has(key)) {
    labelIcons.set(
      key,
      divIcon({
        className: `dineai-muni-label${highlighted ? ' dineai-muni-label--active' : ''}`,
        iconSize: [0, 0],
        html: `<span>${name}</span>`,
      }),
    );
  }
  return labelIcons.get(key);
}
