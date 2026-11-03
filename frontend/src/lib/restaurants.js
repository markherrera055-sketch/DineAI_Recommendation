const wholePeso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 0 });
const exactPeso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', minimumFractionDigits: 2 });

/** "₱150" for whole amounts, "₱85.50" otherwise. */
export function formatPrice(amount) {
  return (Number.isInteger(amount) ? wholePeso : exactPeso).format(amount);
}

/** "₱130–₱180", "₱150", or null when the restaurant hasn't listed prices. */
export function formatPriceRange(range) {
  if (!range) return null;
  return range.min === range.max ? formatPrice(range.min) : `${formatPrice(range.min)}–${formatPrice(range.max)}`;
}

/** Cuisine followed by the restaurant's food categories, without repeats. */
export function restaurantTags(restaurant) {
  return [...new Set([restaurant.cuisine, ...(restaurant.categories ?? []).map((category) => category.name)].filter(Boolean))];
}

/** OpenStreetMap link centred on a pin, for "Open in maps". */
export function openStreetMapUrl(latitude, longitude) {
  return `https://www.openstreetmap.org/?mlat=${latitude}&mlon=${longitude}#map=17/${latitude}/${longitude}`;
}
