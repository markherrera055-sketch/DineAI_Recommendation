export const ROLES = {
  customer: 'customer',
  restaurantStaff: 'restaurant_staff',
};

export const ROLE_LABELS = {
  [ROLES.customer]: 'Customer',
  [ROLES.restaurantStaff]: 'Restaurant Owner/Staff',
};

const HOME_PATHS = {
  [ROLES.customer]: '/discover',
  [ROLES.restaurantStaff]: '/owner/dashboard',
};

const AREA_PREFIXES = {
  [ROLES.customer]: ['/discover', '/chatbot', '/restaurants'],
  [ROLES.restaurantStaff]: ['/owner'],
};

export function homePathFor(role) {
  return HOME_PATHS[role] ?? '/login';
}

export function canAccessPath(role, pathname) {
  return (AREA_PREFIXES[role] ?? []).some((prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`));
}

/** "Mark Daniel Herrera" -> "Mark H." */
export function shortName(name = '') {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  if (parts.length < 2) return parts[0] ?? '';
  return `${parts[0]} ${parts[parts.length - 1][0].toUpperCase()}.`;
}

export function firstName(name = '') {
  return name.trim().split(/\s+/)[0] ?? '';
}
