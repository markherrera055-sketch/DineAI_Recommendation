export const ROLES = {
  customer: 'customer',
  restaurantOwner: 'restaurant_owner',
  admin: 'admin',
};

export const ROLE_LABELS = {
  [ROLES.customer]: 'Customer',
  [ROLES.restaurantOwner]: 'Restaurant Owner',
  [ROLES.admin]: 'System Administrator',
};

/** Mirrors App\Enums\AccountStatus. Laravel decides the status; the UI only reacts to it. */
export const STATUSES = {
  pending: 'pending',
  approved: 'approved',
  rejected: 'rejected',
  suspended: 'suspended',
};

const HOME_PATHS = {
  [ROLES.customer]: '/discover',
  [ROLES.restaurantOwner]: '/owner/dashboard',
  [ROLES.admin]: '/admin/dashboard',
};

export const PERSONALIZATION_PATH = '/personalization';
export const LEARNED_PREFERENCES_PATH = '/learned-preferences';
export const ACCOUNT_STATUS_PATH = '/account-status';

const AREA_PREFIXES = {
  [ROLES.customer]: ['/discover', '/explore', '/chatbot', '/restaurants', '/favorites', '/account', PERSONALIZATION_PATH, LEARNED_PREFERENCES_PATH],
  [ROLES.restaurantOwner]: ['/owner'],
  [ROLES.admin]: ['/admin'],
};

export function homePathFor(role) {
  return HOME_PATHS[role] ?? '/login';
}

export function isApproved(user) {
  return user?.status === STATUSES.approved;
}

/** Customers must finish food preference onboarding first. Owners and admins never do. */
export function needsPersonalization(user) {
  return user?.role === ROLES.customer && !user.preferences_completed;
}

/**
 * Where a signed-in user should land: the status page while an account isn't approved,
 * onboarding for new customers, otherwise their role's home.
 */
export function homePathForUser(user) {
  if (!isApproved(user)) return ACCOUNT_STATUS_PATH;
  return needsPersonalization(user) ? PERSONALIZATION_PATH : homePathFor(user?.role);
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
