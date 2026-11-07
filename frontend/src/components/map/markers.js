import { divIcon } from 'leaflet';

/*
 * Leaflet's default marker images don't survive bundling, so markers are inline SVG/HTML.
 * The markup is static: restaurant names never go into icon HTML.
 */
export const PIN_SIZES = { default: [30, 38], selected: [38, 48] };

/** Restaurant pin: a teardrop with a fork and knife, so it reads as "restaurant" at a glance. */
export function pinSvg(variant) {
  const [width, height] = PIN_SIZES[variant];
  return `<svg viewBox="0 0 28 36" width="${width}" height="${height}" aria-hidden="true"><path class="dineai-pin__body" d="M14 35s12-11.3 12-20.5a12 12 0 0 0-24 0C2 23.7 14 35 14 35z" stroke="#fff" stroke-width="2"/><path d="M10.4 8.5v4.1a1.7 1.7 0 0 0 3.4 0V8.5M12.1 8.5v11M17.6 19.5v-11c-1.5 1-2.2 2.7-2.2 4.8v1.7h2.2" fill="none" stroke="#fff" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
}

function pinIcon(variant) {
  const [width, height] = PIN_SIZES[variant];

  return divIcon({
    className: `dineai-pin dineai-pin--${variant}`,
    iconSize: [width, height],
    iconAnchor: [width / 2, height - 1],
    popupAnchor: [0, -height + 4],
    tooltipAnchor: [0, -height + 4],
    html: pinSvg(variant),
  });
}

export const RESTAURANT_ICON = pinIcon('default');
export const SELECTED_RESTAURANT_ICON = pinIcon('selected');

/** The customer's GPS position: a blue dot with a soft pulsing halo. */
export const CUSTOMER_ICON = divIcon({
  className: 'dineai-me',
  iconSize: [22, 22],
  iconAnchor: [11, 11],
  tooltipAnchor: [0, -12],
  html: '<span class="dineai-me__pulse"></span><span class="dineai-me__dot"></span>',
});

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
