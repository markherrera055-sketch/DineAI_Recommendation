import api from './api';
import { invalidateCache } from './requestCache';

/**
 * Reusable Laravel API calls for actions (GET pages use the useApiData hook).
 * Every function returns Axios' `data` so callers get `{ data, message, ... }`.
 */

const unwrap = (request) => request.then((response) => response.data);

/** Upload a photo with multipart form data. */
function uploadImage(path, file) {
  const body = new FormData();
  body.append('image', file);
  return unwrap(api.post(path, body, { headers: { 'Content-Type': 'multipart/form-data' } }));
}

export const customerApi = {
  addFavorite: (restaurantId) => unwrap(api.put(`/api/customer/restaurants/${restaurantId}/favorite`)),
  removeFavorite: (restaurantId) => unwrap(api.delete(`/api/customer/restaurants/${restaurantId}/favorite`)),
  saveReview: (restaurantId, review) => unwrap(api.put(`/api/customer/restaurants/${restaurantId}/review`, review)),
  deleteReview: (restaurantId) => unwrap(api.delete(`/api/customer/restaurants/${restaurantId}/review`)),
  reportReview: (reviewId, report) => unwrap(api.post(`/api/customer/reviews/${reviewId}/report`, report)),
  sendChatMessage: (message, conversationId) =>
    unwrap(api.post('/api/customer/chatbot/messages', { message, conversation_id: conversationId }, { timeout: 20000 })),
  forgetChatConversation: (conversationId) => unwrap(api.delete(`/api/customer/chatbot/conversations/${conversationId}`)),
  setLearningPaused: (paused) => unwrap(api.put('/api/customer/learned-preferences/settings', { paused })),
  resetLearnedPreferences: () => unwrap(api.delete('/api/customer/learned-preferences')),
};

export const accountApi = {
  updateProfile: (details) => unwrap(api.put('/api/user/profile', details)),
  updatePassword: (passwords) => unwrap(api.put('/api/user/password', passwords)),
};

export const ownerApi = {
  saveRestaurant: (profile) => unwrap(api.put('/api/owner/restaurant', profile)),
  saveCategories: (categories) => unwrap(api.put('/api/owner/restaurant/categories', { categories })),
  uploadRestaurantImage: (file) => uploadImage('/api/owner/restaurant/image', file),
  deleteRestaurantImage: () => unwrap(api.delete('/api/owner/restaurant/image')),
  addMenuItem: (dish) => unwrap(api.post('/api/owner/menu-items', dish)),
  updateMenuItem: (id, dish) => unwrap(api.put(`/api/owner/menu-items/${id}`, dish)),
  deleteMenuItem: (id) => unwrap(api.delete(`/api/owner/menu-items/${id}`)),
  uploadMenuItemImage: (id, file) => uploadImage(`/api/owner/menu-items/${id}/image`, file),
  deleteMenuItemImage: (id) => unwrap(api.delete(`/api/owner/menu-items/${id}/image`)),
  saveRoiRecord: (id, record) => unwrap(id ? api.put(`/api/owner/roi-records/${id}`, record) : api.post('/api/owner/roi-records', record)),
  deleteRoiRecord: (id) => unwrap(api.delete(`/api/owner/roi-records/${id}`)),
};

export const adminApi = {
  createRestaurant: (restaurant) => unwrap(api.post('/api/admin/restaurants', restaurant)),
  updateRestaurant: (id, restaurant) => unwrap(api.put(`/api/admin/restaurants/${id}`, restaurant)),
  suspendRestaurant: (id, reason) => unwrap(api.patch(`/api/admin/restaurants/${id}/suspend`, { reason })),
  reactivateRestaurant: (id) => unwrap(api.patch(`/api/admin/restaurants/${id}/reactivate`)),
  archiveRestaurant: (id) => unwrap(api.delete(`/api/admin/restaurants/${id}`)),
  restoreRestaurant: (id) => unwrap(api.patch(`/api/admin/restaurants/${id}/restore`)),
  assignOwner: (id, ownerId) => unwrap(api.put(`/api/admin/restaurants/${id}/owner`, { owner_id: ownerId })),
  createOwnerAccount: (account) => unwrap(api.post('/api/admin/users/restaurant-owners', account)),
  uploadRestaurantImage: (id, file) => uploadImage(`/api/admin/restaurants/${id}/image`, file),
  deleteRestaurantImage: (id) => unwrap(api.delete(`/api/admin/restaurants/${id}/image`)),
  saveMenuItem: (id, dish) => unwrap(id ? api.put(`/api/admin/menu-items/${id}`, dish) : api.post('/api/admin/menu-items', dish)),
  archiveMenuItem: (id) => unwrap(api.delete(`/api/admin/menu-items/${id}`)),
  restoreMenuItem: (id) => unwrap(api.patch(`/api/admin/menu-items/${id}/restore`)),
  uploadMenuItemImage: (id, file) => uploadImage(`/api/admin/menu-items/${id}/image`, file),
  deleteMenuItemImage: (id) => unwrap(api.delete(`/api/admin/menu-items/${id}/image`)),
  saveCategory: (id, name) =>
    unwrap(id ? api.put(`/api/admin/food-categories/${id}`, { name }) : api.post('/api/admin/food-categories', { name })).finally(() =>
      invalidateCache('/api/food-categories'),
    ),
  deleteCategory: (id) => unwrap(api.delete(`/api/admin/food-categories/${id}`)).finally(() => invalidateCache('/api/food-categories')),
  hideReview: (id, reason) => unwrap(api.patch(`/api/admin/reviews/${id}/hide`, { reason })),
  unhideReview: (id) => unwrap(api.patch(`/api/admin/reviews/${id}/unhide`)),
  dismissReports: (id) => unwrap(api.patch(`/api/admin/reviews/${id}/dismiss-reports`)),
  removeReview: (id) => unwrap(api.delete(`/api/admin/reviews/${id}`)),
};

/** A random UUID per event, so a retried or double-sent event is stored once. */
function newEventId() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  const bytes = new Uint8Array(16);
  if (globalThis.crypto?.getRandomValues) globalThis.crypto.getRandomValues(bytes);
  else bytes.forEach((_, index) => (bytes[index] = Math.floor(Math.random() * 256)));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/**
 * Record a customer engagement event: restaurant view, dish click, recommendation click,
 * contact or map link, menu viewed, map pin selected, or municipality explored. It feeds
 * the owner's analytics and the customer's learned preferences. Fire-and-forget: tracking
 * must never break the page, so failures are ignored.
 */
export function trackInteraction({ restaurantId, type, source, menuItemId, municipality }) {
  api
    .post('/api/customer/interactions', {
      ...(restaurantId ? { restaurant_id: restaurantId } : {}),
      type,
      source: source ?? null,
      ...(menuItemId ? { menu_item_id: menuItemId } : {}),
      ...(municipality ? { municipality } : {}),
      client_event_id: newEventId(),
    })
    .catch(() => {});
}

/** Mirrors App\Enums\InteractionSource values the frontend sends. */
export const SOURCES = {
  discover: 'discover',
  chatbot: 'chatbot',
  map: 'map',
  restaurantPage: 'restaurant_page',
  favorites: 'favorites',
  browse: 'browse',
};
