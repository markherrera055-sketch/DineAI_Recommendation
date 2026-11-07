# DineAI API Master

The single reference for DineAI's database entities and every backend API endpoint.

- **Backend:** Laravel 13 (PHP 8.3), MySQL 8.4 — `backend/`
- **Frontend:** React (Vite) SPA — `frontend/`
- **Status legend:** **Existing** = shipped before this document; **New** = added with this document. Existing endpoints were not changed.

---

## Contents

1. [Conventions](#1-conventions)
2. [Entities](#2-entities)
3. [Entity relationships](#3-entity-relationships)
4. [API modules](#4-api-modules)
   1. [Authentication](#41-authentication-api)
   2. [User Management](#42-user-management-api)
   3. [Restaurant Management](#43-restaurant-management-api)
   4. [Restaurant Application](#44-restaurant-application-api)
   5. [Food Category](#45-food-category-api)
   6. [Menu Management](#46-menu-management-api)
   7. [Customer Preference](#47-customer-preference-api)
   8. [Favorites](#48-favorites-api)
   9. [Ratings and Reviews](#49-ratings-and-reviews-api)
   10. [Recommendation](#410-recommendation-api)
   11. [Chatbot](#411-chatbot-api)
   12. [Map and Location](#412-map-and-location-api)
   13. [Analytics and ROI](#413-analytics-and-roi-api)
   14. [System Administration](#414-system-administration-api)
5. [Activity log actions](#5-activity-log-actions)
6. [Endpoint index](#6-endpoint-index)

---

## 1. Conventions

### Base URL and versioning

All endpoints live under `/api` (for example `http://localhost:8000/api/login`). The API is not versioned: the frontend already calls these unversioned paths, so new endpoints follow the same convention.

### Authentication

DineAI uses **Laravel Sanctum SPA (cookie session) authentication**, not bearer tokens.

1. `GET /sanctum/csrf-cookie` sets the `XSRF-TOKEN` cookie (204).
2. Every request sends the session cookie (`withCredentials: true`) and the `X-XSRF-TOKEN` header.
3. Requests must come from a stateful origin (`SANCTUM_STATEFUL_DOMAINS`, `localhost:5173` in development).
4. `POST /api/login` or a registration endpoint starts the session; `POST /api/logout` ends it.

### Access layers

| Layer | Middleware | Effect when it fails |
|---|---|---|
| Signed in | `auth:sanctum` | `401 {"message": "Unauthenticated."}` |
| Role | `role:customer` / `role:restaurant_owner` / `role:admin` | `403 "Your account type does not have access to this area."` |
| Approved account | `approved` | `403 {"message": "...", "account_status": "pending\|rejected\|suspended"}` |
| Ownership | `MenuItemPolicy`, `RoiRecordPolicy` | `403` |

Customers and administrators are approved on creation. Restaurant owner accounts are created only by the System Admin, as `approved` (Active) or `suspended` (Inactive). Suspended accounts cannot sign in (`POST /api/login` returns `422`). `pending` and `rejected` remain only for owners who applied through the retired public owner registration; they can reach `/api/owner/application-status` but nothing else.

### Roles (`users.role`, enum `App\Enums\UserRole`)

| Value | Label | Created by |
|---|---|---|
| `customer` | Customer | `POST /api/register/customer` |
| `restaurant_owner` | Restaurant Owner | `POST /api/admin/users/restaurant-owners` (System Admin only) |
| `admin` | System Administrator | `AdminSeeder` only — never through the API |

### Responses

- Single records: `{"data": {...}}`, often with a `message`.
- Lists: `{"data": [...]}`. Paginated lists add Laravel's `links` and `meta` (`current_page`, `per_page`, `total`, …); choose a page with `?page=N`.
- Money is returned as numbers in pesos (for example `180` or `85.5`). Dates are `YYYY-MM-DD`; timestamps are ISO 8601.

### Status codes

| Code | Meaning in DineAI |
|---|---|
| 200 | OK (read, update, idempotent repeat) |
| 201 | Created |
| 401 | Not signed in |
| 403 | Wrong role, account not approved, or not the record's owner |
| 404 | Not found, or hidden from this user (unlisted restaurants respond as if they didn't exist) |
| 409 | Not allowed in the current state (for example approving an approved application, or adding a dish before saving a restaurant profile) |
| 422 | Validation failed: `{"message": "...", "errors": {"field": ["..."]}}` |
| 429 | Too many requests (throttled routes) |

### Throttling

| Routes | Limit |
|---|---|
| `POST /register/customer`, `POST /login` | 10 per minute |
| `PUT /customer/restaurants/{id}/review` | 20 per minute |
| `POST /customer/interactions` | 120 per minute |

---

## 2. Entities

Roles, account statuses, budget ranges and municipalities are fixed lists in PHP enums, not tables. A lookup table for them would duplicate the enums and the code that relies on them.

### User management

| Entity | Storage | Status | Description |
|---|---|---|---|
| **User** | `users` | Existing | Every account: customers, restaurant owners and the administrator. Holds `role`, `status`, `contact_number`, and the review fields `approved_by`, `approved_at`, `rejection_reason`. |
| **Role** | `users.role` → `App\Enums\UserRole` | Existing | `customer`, `restaurant_owner`, `admin`. |
| **Account Status** | `users.status` → `App\Enums\AccountStatus` | Existing | `pending`, `approved`, `rejected`, `suspended`. |

### Restaurant management

| Entity | Storage | Status | Description |
|---|---|---|---|
| **Restaurant** | `restaurants` | Existing | Name, cuisine, description, municipality, address, contact number, map pin. `owner_id` is null for DineAI-managed listings. |
| **Restaurant Owner** | `users` with `role = restaurant_owner` + `restaurants.owner_id` (unique) | Existing | One owner has at most one restaurant. |
| **Restaurant Application** | The owner's `users` row (`status`, `approved_by`, `approved_at`, `rejection_reason`) + their restaurant | Existing | An application *is* the owner account under review; there is no separate table. |

### Food and menu management

| Entity | Storage | Status | Description |
|---|---|---|---|
| **Food Category** | `food_categories` | Existing | Fixed list of 12 seeded categories (`FoodCategorySeeder`), shared by personalization and the Explore Map. |
| **Restaurant Category** | `food_category_restaurant` (pivot) | Existing table, **new endpoint** | Which categories a restaurant serves. Owners can now set these (§4.3). |
| **Menu Item** | `menu_items` | Existing | A dish with price and availability, belonging to one restaurant. |

### Customer preferences

| Entity | Storage | Status | Description |
|---|---|---|---|
| **User Preference** | `user_preferences` | Existing | One per customer: `budget_range` (enum `BudgetRange`), `preferred_location`, `is_completed`. |
| **Preferred Food Categories** | `user_preferred_categories` (pivot) | Existing | Categories the customer picked during personalization. |
| **Preferred Municipality** | `user_preferences.preferred_location` → `App\Enums\Municipality` | Existing | One preferred municipality per customer. Personalization collects a single municipality, so no extra table was added. |

### Customer interaction

| Entity | Storage | Status | Description |
|---|---|---|---|
| **Favorite** | `favorites` (pivot) | **New** | A customer saved a restaurant. Unique per customer and restaurant. |
| **Rating / Review** | `reviews` | **New** | A 1–5 star `rating` with an optional `comment`. One review per customer per restaurant: a rating is a review without text, so one table serves both. |
| **Recommendation Interaction** | `customer_interactions` | **New** | Append-only engagement events: `restaurant_view`, `menu_item_click`, `recommendation_click`, plus the screen they came from (`source`). |

### Restaurant analytics

| Entity | Storage | Status | Description |
|---|---|---|---|
| **Customer Engagement** | Calculated from `customer_interactions`, `favorites`, `reviews` | **New** (endpoint) | Not stored: counted on request, so it cannot drift from the events. |
| **ROI Record** | `roi_records` | **New** | An owner's campaign cost and attributed benefit for a period. Net benefit and ROI % are calculated, not stored. |

### System administration

| Entity | Storage | Status | Description |
|---|---|---|---|
| **Administrator Account** | `users` with `role = admin` | Existing | Created only by `AdminSeeder`; edited at `PUT /api/admin/account`. |
| **Application Approval Record** | `users.approved_by` / `approved_at` / `rejection_reason` + `activity_logs` (`application.approved`, `application.rejected`) | Existing | Current decision on the user row; the full history in the activity log. |
| **Activity Log** | `activity_logs` | Existing | Audit trail: actor, action, description, polymorphic subject, JSON properties. |

### Enum values

| Enum | Values |
|---|---|
| `UserRole` | `customer`, `restaurant_owner`, `admin` |
| `AccountStatus` | `pending`, `approved`, `rejected`, `suspended` |
| `BudgetRange` | `below_100`, `100_200`, `201_300`, `301_500`, `above_500` |
| `Municipality` | `bongabong`, `bansud`, `gloria`, `mansalay`, `pinamalayan`, `pola`, `roxas`, `bulalacao` (restaurants use the seven 2nd District values; `pola` is preference-only) |
| `InteractionType` (**new**) | `restaurant_view`, `menu_item_click`, `recommendation_click` |
| `InteractionSource` (**new**) | `discover`, `chatbot`, `map`, `restaurant_page`, `favorites` |

---

## 3. Entity relationships

```mermaid
erDiagram
    users ||--o| user_preferences : "has (customer)"
    user_preferences ||--o{ user_preferred_categories : ""
    food_categories ||--o{ user_preferred_categories : ""
    users ||--o| restaurants : "owns (owner_id, unique)"
    users ||--o{ users : "approved_by"
    restaurants ||--o{ menu_items : ""
    restaurants ||--o{ food_category_restaurant : ""
    food_categories ||--o{ food_category_restaurant : ""
    users ||--o{ favorites : ""
    restaurants ||--o{ favorites : ""
    users ||--o{ reviews : ""
    restaurants ||--o{ reviews : ""
    users |o--o{ customer_interactions : ""
    restaurants ||--o{ customer_interactions : ""
    menu_items |o--o{ customer_interactions : ""
    restaurants ||--o{ roi_records : ""
    users |o--o{ activity_logs : "actor_id"
```

`activity_logs.subject` is polymorphic (`subject_type`, `subject_id`) and usually points to a `users` or `restaurants` row.

### Relationship details

| Relationship | Type | Keys | On delete | Eloquent |
|---|---|---|---|---|
| User → User Preference | one-to-one | `user_preferences.user_id` (unique) | cascade | `User::preference()`, `UserPreference::user()` |
| User Preference ↔ Food Category | many-to-many | `user_preferred_categories` (unique pair) | cascade | `UserPreference::categories()`, `FoodCategory::userPreferences()` |
| Owner (User) → Restaurant | one-to-one | `restaurants.owner_id` (unique, nullable) | cascade | `User::restaurant()`, `Restaurant::owner()` |
| Admin (User) → approved Users | one-to-many | `users.approved_by` | set null | `User::approver()` |
| Restaurant → Menu Item | one-to-many | `menu_items.restaurant_id` | cascade | `Restaurant::menuItems()`, `MenuItem::restaurant()` |
| Restaurant ↔ Food Category | many-to-many | `food_category_restaurant` (unique pair) | cascade | `Restaurant::categories()`, `FoodCategory::restaurants()` |
| Customer ↔ Restaurant (**favorites**) | many-to-many | `favorites` (unique `user_id, restaurant_id`) | cascade | `User::favoriteRestaurants()`, `Restaurant::favoritedBy()` |
| Customer → Review (**new**) | one-to-many | `reviews.user_id` | cascade | `User::reviews()`, `Review::user()` |
| Restaurant → Review (**new**) | one-to-many | `reviews.restaurant_id`; unique `user_id, restaurant_id` | cascade | `Restaurant::reviews()`, `Review::restaurant()` |
| Customer → Interaction (**new**) | one-to-many | `customer_interactions.user_id` (nullable) | **set null** (analytics survive account deletion) | `User::interactions()`, `CustomerInteraction::user()` |
| Restaurant → Interaction (**new**) | one-to-many | `customer_interactions.restaurant_id` | cascade | `Restaurant::interactions()`, `CustomerInteraction::restaurant()` |
| Menu Item → Interaction (**new**) | one-to-many | `customer_interactions.menu_item_id` (nullable) | **set null** (click history survives dish removal) | `MenuItem::interactions()`, `CustomerInteraction::menuItem()` |
| Restaurant → ROI Record (**new**) | one-to-many | `roi_records.restaurant_id` | cascade | `Restaurant::roiRecords()`, `RoiRecord::restaurant()` |
| User → Activity Log | one-to-many | `activity_logs.actor_id` (nullable) | set null | `ActivityLog::actor()` |

### New tables

**`favorites`**

| Column | Type | Constraints |
|---|---|---|
| `id` | bigint unsigned | PK |
| `user_id` | bigint unsigned | FK `users.id`, cascade |
| `restaurant_id` | bigint unsigned | FK `restaurants.id`, cascade |
| `created_at`, `updated_at` | timestamp | `created_at` = when it was saved |
| | | UNIQUE (`user_id`, `restaurant_id`) |

**`reviews`**

| Column | Type | Constraints |
|---|---|---|
| `id` | bigint unsigned | PK |
| `user_id` | bigint unsigned | FK `users.id`, cascade |
| `restaurant_id` | bigint unsigned | FK `restaurants.id`, cascade |
| `rating` | tinyint unsigned | 1–5 (validated) |
| `comment` | text | nullable, ≤ 1000 chars (validated) |
| `created_at`, `updated_at` | timestamp | |
| | | UNIQUE (`user_id`, `restaurant_id`); INDEX (`restaurant_id`, `created_at`) |

**`customer_interactions`**

| Column | Type | Constraints |
|---|---|---|
| `id` | bigint unsigned | PK |
| `user_id` | bigint unsigned | nullable, FK `users.id`, set null |
| `restaurant_id` | bigint unsigned | FK `restaurants.id`, cascade |
| `menu_item_id` | bigint unsigned | nullable, FK `menu_items.id`, set null; required only for `menu_item_click` |
| `type` | varchar(32) | `InteractionType` |
| `source` | varchar(32) | nullable, `InteractionSource` |
| `created_at` | timestamp | default `CURRENT_TIMESTAMP`; no `updated_at` (rows are never updated) |
| | | INDEX (`restaurant_id`, `type`, `created_at`) |

**`roi_records`**

| Column | Type | Constraints |
|---|---|---|
| `id` | bigint unsigned | PK |
| `restaurant_id` | bigint unsigned | FK `restaurants.id`, cascade |
| `title` | varchar(150) | |
| `period_start`, `period_end` | date | `period_end ≥ period_start` (validated) |
| `campaign_cost` | decimal(12,2) | > 0 (validated) |
| `attributed_benefit` | decimal(12,2) | ≥ 0 (validated) |
| `notes` | text | nullable |
| `created_at`, `updated_at` | timestamp | |
| | | INDEX (`restaurant_id`, `period_start`) |

`ROI % = (attributed_benefit − campaign_cost) ÷ campaign_cost × 100`. It is calculated when read.

---

## 4. API modules

Each endpoint lists **Auth** (sign-in required), **Role**, **Parameters** (path and query), **Body**, **Response** and **Validation**. "Approved" means the `approved` middleware applies.

### 4.1 Authentication API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/sanctum/csrf-cookie` | Set the CSRF cookie before any write | No | — | Existing (Sanctum) |
| POST | `/api/register/customer` | Create a customer account and sign in | No | — | Existing |
| ~~POST~~ | ~~`/api/register/restaurant-owner`~~ | **Removed.** Returns `404`; owners are created by the System Admin | — | — | Removed |
| POST | `/api/login` | Sign in | No | — | Existing |
| GET | `/api/user` | The signed-in user | Yes | Any (any status) | Existing |
| POST | `/api/logout` | Sign out and rotate the CSRF token | Yes | Any (any status) | Existing |

**POST `/api/register/customer`** — throttle 10/min

- Body: `name`, `email`, `password`, `password_confirmation`
- Validation: `name` required, string, ≤ 255 · `email` required, email, lowercased, ≤ 255, unique in `users` · `password` required, confirmed, ≥ 8
- Always creates an approved `customer`. Any `role`, `status` or restaurant fields in the body are ignored.
- Response `201`: `{"data": User, "message": "Your DineAI account has been created."}`

`User` = `{id, name, email, role, role_label, status, status_label, preferences_completed (customers only), created_at}`

**POST `/api/login`** — throttle 10/min

- Body: `email`, `password`, `remember` (optional boolean)
- Validation: `email` required, email · `password` required
- Response `200`: `{"data": User, "message": "Logged in successfully."}` (owners include `restaurant`; the SPA redirects them to `/owner/dashboard`) · `422` on bad credentials · `422` "This account is inactive…" for a suspended account (only after the password is verified; no session is started)

**GET `/api/user`** → `200 {"data": User}` · **POST `/api/logout`** → `200 {"message": "You have been logged out."}`

---

### 4.2 User Management API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/admin/users` | List customer or owner accounts | Yes | Admin | Existing |
| POST | `/api/admin/users/restaurant-owners` | Create an owner account linked to an existing restaurant | Yes | Admin | **New** |
| GET | `/api/admin/restaurants/assignable` | Restaurants without an owner, for the assignment dropdown | Yes | Admin | **New** |
| PATCH | `/api/admin/users/{id}/suspend` | Suspend an active account | Yes | Admin | Existing |
| PATCH | `/api/admin/users/{id}/reactivate` | Reactivate a suspended account | Yes | Admin | Existing |

**GET `/api/admin/users`**

- Query: `role` (required: `customer` \| `restaurant_owner`), `status` (`AccountStatus`), `search` (name or email, ≤ 100), `page`
- Response `200`: paginated (15) `{id, name, email, contact_number, role, role_label, status, status_label, restaurant_id, restaurant_name (owners), preferences_completed (customers), created_at}`

**POST `/api/admin/users/restaurant-owners`** (**new**)

- Body: `name`, `email`, `contact_number`, `password`, `password_confirmation`, `restaurant_id`, `status`
- Validation: `name` required ≤ 255 · `email` required, lowercase, unique · `contact_number` required (`ContactNumber`) · `password` required, confirmed, ≥ 8 · `restaurant_id` **required**, must be a restaurant with no owner that isn't archived · `status` required, `approved` (Active) or `suspended` (Inactive)
- Effect: creates a `restaurant_owner` with the chosen status (`approved_by` = the admin) and sets `restaurants.owner_id` on the chosen restaurant. **No restaurant record is created**, so the restaurant's menu, reviews, ratings and favorites carry over. The assignment runs under a row lock, so two admins can't assign the same restaurant at once.
- Response `201`: `{"data": AdminUser, "message": "..."}` · `422` if the restaurant is already owned or archived · logged as `owner.created` and `restaurant.owner_assigned`

**GET `/api/admin/restaurants/assignable`** (**new**) → `200 {"data": [{id, name, municipality_label, address, status, status_label}]}` (non-archived restaurants with `owner_id` null, by name)

Ownership model: `restaurants.owner_id` → `users.id` (nullable, **unique**). A restaurant has at most one owner and an owner at most one restaurant. `PUT /api/admin/restaurants/{id}/owner` returns `409` if the restaurant already has a different owner; unassign first (`owner_id: null`).

**PATCH `/api/admin/users/{id}/suspend`** · **`/reactivate`**

- Path: `id` (numeric; customer or owner only — admins return 404)
- Response `200`: `{"data": AdminUser, "message": "..."}` · `409` if the account isn't approved (suspend) or suspended (reactivate) · `403` for your own account
- Logged as `account.suspended` / `account.reactivated`

---

### 4.3 Restaurant Management API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/owner/restaurant` | The owner's restaurant profile and full menu | Yes | Owner, approved | Existing |
| PUT | `/api/owner/restaurant` | Save the restaurant profile | Yes | Owner, approved | Existing |
| GET | `/api/owner/restaurant/categories` | Food categories the restaurant serves | Yes | Owner, approved | **New** |
| PUT | `/api/owner/restaurant/categories` | Replace the restaurant's food categories | Yes | Owner, approved | **New** |
| GET | `/api/customer/restaurants/{id}` | Restaurant details for customers | Yes | Customer, approved | Existing |
| GET | `/api/admin/restaurants` | Every restaurant with owner status and visibility | Yes | Admin | Existing |

**GET `/api/owner/restaurant`** → `200 {"data": {id, name, cuisine, description, municipality, municipality_label, address, contact_number, latitude, longitude, menu_items: [MenuItem]} | null}`

**PUT `/api/owner/restaurant`**

- Body: `name`, `cuisine`, `description`, `municipality`, `address`, `contact_number`, `latitude`, `longitude`
- Validation: `name` required ≤ 150 · `cuisine` nullable ≤ 100 · `description` required ≤ 2000 · `municipality` required, 2nd District · `address` required ≤ 255 · `contact_number` required (`ContactNumber`) · `latitude` nullable, required with `longitude`, 12.19–13.14 · `longitude` nullable, required with `latitude`, 121.21–121.58
- Response `200`: restaurant profile + `message` · `409` if no restaurant has been assigned to the owner (owners never create restaurant records; administrators assign them) · logged as `restaurant.updated`

**GET `/api/owner/restaurant/categories`** (**new**)

- Response `200`: `{"data": [{id, name, slug}]}` · `409` if the owner has no restaurant yet

**PUT `/api/owner/restaurant/categories`** (**new**)

- Body: `{"categories": [1, 2]}` (food category ids)
- Validation: `categories` required array, ≥ 1 · each required integer, distinct, exists in `food_categories`
- Response `200`: `{"data": [FoodCategory], "message": "..."}` · `409` without a restaurant · logged as `restaurant.categories_updated`
- Effect: the Explore Map `?category=` filter now matches this restaurant.

**GET `/api/customer/restaurants/{id}`**

- Response `200`: `{"is_sample": false, "restaurant": {id, name, tags, location, address, latitude, longitude, badge, rating, match, emoji, menu: [{name, price: "₱150"}]}}`. Ids 1–3 that are not in the database return the prototype sample (`is_sample: true`). Unlisted restaurants and unknown ids return `404`.

**GET `/api/admin/restaurants`**

- Query: `municipality` (2nd District), `search` (name, ≤ 100), `page`
- Response `200`: paginated (15) `{id, name, municipality_label, address, contact_number, owner {id, name, status, status_label} | null, is_listed, has_location, menu_items_count, created_at}`

---

### 4.4 Restaurant Application API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/owner/application-status` | The owner's own application, whatever its status | Yes | Owner (any status) | Existing |
| GET | `/api/admin/applications` | List applications with status counts | Yes | Admin | Existing |
| GET | `/api/admin/applications/{id}` | One application with its review history | Yes | Admin | Existing |
| PATCH | `/api/admin/applications/{id}/approve` | Approve a pending or rejected application | Yes | Admin | Existing |
| PATCH | `/api/admin/applications/{id}/reject` | Reject a pending application | Yes | Admin | Existing |

`Application` = `{id, owner_name, email, contact_number, status, status_label, submitted_at, approved_at, approved_by {id, name} (admins only), rejection_reason, restaurant {id, name, description, address, municipality, municipality_label, contact_number} | null}`

**GET `/api/admin/applications`**

- Query: `status` (`AccountStatus`), `search` (owner name, email or restaurant name, ≤ 100), `page`
- Response `200`: paginated (15) `Application` + `counts: {"pending": n, "approved": n, ...}`

**GET `/api/admin/applications/{id}`** → `200 {"data": Application, "history": [ActivityLog]}` · `404` if not an owner

**PATCH `/api/admin/applications/{id}/approve`** → `200 {"data": Application, "message"}` · `409` unless pending or rejected · logged as `application.approved`

**PATCH `/api/admin/applications/{id}/reject`**

- Body: `{"reason": "..."}`
- Validation: `reason` required, string, 10–1000 chars (trimmed)
- Response `200` · `409` unless pending · logged as `application.rejected`

---

### 4.5 Food Category API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/food-categories` | All food categories | Yes | Any, approved | Existing |
| GET | `/api/admin/food-categories` | Categories with restaurant and customer counts | Yes | Admin | Existing |

- **GET `/api/food-categories`** → `200 {"data": [{id, name, slug}]}`
- **GET `/api/admin/food-categories`** → `200 {"data": [{id, name, slug, restaurants_count, customers_count}]}`

Categories are a fixed list maintained by `FoodCategorySeeder`, so there are deliberately no create, update or delete endpoints. Restaurants are linked to categories through `PUT /api/owner/restaurant/categories` (§4.3).

---

### 4.6 Menu Management API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| POST | `/api/owner/menu-items` | Add a dish to the owner's restaurant | Yes | Owner, approved | Existing |
| PUT | `/api/owner/menu-items/{menuItem}` | Update one of the owner's dishes | Yes | Owner, approved + `MenuItemPolicy` | Existing |
| DELETE | `/api/owner/menu-items/{menuItem}` | Remove one of the owner's dishes | Yes | Owner, approved + `MenuItemPolicy` | Existing |

The menu is read through `GET /api/owner/restaurant` (owners) and `GET /api/customer/restaurants/{id}` (customers, available dishes only).

- Body (POST/PUT): `name`, `price`, `is_available`
- Validation: `name` required ≤ 150 · `price` required numeric 0–99,999.99, ≤ 2 decimals · `is_available` required boolean
- Response: `201` / `200` `{"data": {id, name, price, is_available}, "message"}` · `409` on POST without a restaurant · `403` for another restaurant's dish · DELETE `200 {"message"}`
- Logged as `menu_item.created` / `menu_item.deleted`

---

### 4.7 Customer Preference API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/user/preferences` | Saved preferences and selectable options | Yes | Customer, approved | Existing |
| POST | `/api/user/preferences` | Create or replace preferences | Yes | Customer, approved | Existing |

**GET `/api/user/preferences`** → `200 {"data": Preference | null, "is_completed": bool, "options": {"budget_ranges": [{value, label}], "locations": [{value, label}]}}`

`Preference` = `{id, is_completed, budget_range, budget_range_label, preferred_location, preferred_location_label, categories: [FoodCategory], updated_at}`

**POST `/api/user/preferences`**

- Body: `{"categories": [1, 2], "budget_range": "100_200", "preferred_location": "bongabong"}`
- Validation: `categories` required array ≥ 1, each integer, distinct, exists · `budget_range` required `BudgetRange` · `preferred_location` required `Municipality`
- Response: `201` on first save, `200` on update · `{"data": Preference, "message"}`

---

### 4.8 Favorites API

All **new**. Saving and removing are idempotent, so the frontend can toggle the heart without checking the current state first.

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/customer/favorites` | The customer's saved restaurants, newest first | Yes | Customer, approved | **New** |
| PUT | `/api/customer/restaurants/{id}/favorite` | Save a restaurant | Yes | Customer, approved | **New** |
| DELETE | `/api/customer/restaurants/{id}/favorite` | Remove a saved restaurant | Yes | Customer, approved | **New** |

**GET `/api/customer/favorites`**

- Response `200`: `{"data": [{id, name, cuisine, municipality, municipality_label, address, latitude, longitude, categories, price_range {min, max} | null}], "meta": {"count": n}}` (same card shape as the Explore Map). Restaurants that are no longer listed are left out.

**PUT `/api/customer/restaurants/{id}/favorite`**

- Path: `id` restaurant id (must be listed)
- Response: `201` first time, `200` if already saved · `{"data": {"restaurant_id", "is_favorite": true}, "message"}` · `404` if unknown or hidden

**DELETE `/api/customer/restaurants/{id}/favorite`** → `200 {"data": {"restaurant_id", "is_favorite": false}, "message"}` · `404` if unknown or hidden

---

### 4.9 Ratings and Reviews API

All **new**. Each customer has at most one review per restaurant.

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/customer/restaurants/{id}/reviews` | A restaurant's reviews, rating summary and my review | Yes | Customer, approved | **New** |
| PUT | `/api/customer/restaurants/{id}/review` | Post or update my review | Yes | Customer, approved | **New** |
| DELETE | `/api/customer/restaurants/{id}/review` | Delete my review | Yes | Customer, approved | **New** |
| GET | `/api/owner/reviews` | Reviews of the owner's restaurant | Yes | Owner, approved | **New** |
| GET | `/api/admin/reviews` | All reviews, for moderation | Yes | Admin | **New** |
| DELETE | `/api/admin/reviews/{id}` | Remove a review | Yes | Admin | **New** |

`Review` = `{id, rating, comment, reviewer {name, id (admins only)}, is_mine, restaurant {id, name} (admin list), created_at, updated_at}`. Reviewer emails are never exposed.

`Summary` = `{"average": 4.3 | null, "count": 12, "distribution": {"5": 6, "4": 4, "3": 1, "2": 1, "1": 0}}`

**GET `/api/customer/restaurants/{id}/reviews`**

- Query: `page`
- Response `200`: paginated (10) `Review` newest first + `summary` + `my_review` (`Review` | null) · `404` if unknown or hidden

**PUT `/api/customer/restaurants/{id}/review`** — throttle 20/min

- Body: `{"rating": 5, "comment": "Great inasal!"}`
- Validation: `rating` required integer 1–5 · `comment` nullable string ≤ 1000 (trimmed; blank → null)
- Response: `201` created / `200` updated · `{"data": Review, "summary": Summary, "message"}` · `404` if hidden

**DELETE `/api/customer/restaurants/{id}/review`** → `200 {"summary", "message"}` · `404` if you have no review there

**GET `/api/owner/reviews`**

- Query: `rating` (1–5), `page`
- Response `200`: paginated (15) `Review` + `summary` · `409` without a restaurant. Owners can read reviews but not change them.

**GET `/api/admin/reviews`**

- Query: `rating` (1–5), `search` (comment, restaurant name or reviewer name, ≤ 100), `page`
- Response `200`: paginated (15) `Review` with `restaurant` and `reviewer.id`

**DELETE `/api/admin/reviews/{id}`** → `200 {"message"}` · `404` if unknown · logged as `review.removed` (properties: `rating`, `reviewer_id`)

---

### 4.10 Recommendation API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/customer/discover` | Discover screen: categories, filters and recommendations | Yes | Customer, approved | Existing (sample data) |
| POST | `/api/customer/interactions` | Record a view, menu click or recommendation click | Yes | Customer, approved | **New** |

**GET `/api/customer/discover`** → `200 {"is_sample": true, "categories", "budgets", "locations", "recommendations": [{restaurant_id, dish, location, cuisine, price_range, match, emoji, tone}]}`. Unchanged; still prototype data.

**POST `/api/customer/interactions`** (**new**) — throttle 120/min

- Body: `{"restaurant_id": 1, "type": "menu_item_click", "menu_item_id": 4, "source": "restaurant_page"}`
- Validation: `restaurant_id` required integer (must be listed, else `404`) · `type` required `InteractionType` · `source` nullable `InteractionSource` · `menu_item_id` required when `type = menu_item_click`, prohibited otherwise, must be a dish of that restaurant
- Response `201`: `{"data": {id, restaurant_id, menu_item_id, type, source, created_at}}`
- Suggested frontend use: `restaurant_view` when a restaurant page opens; `menu_item_click` when a dish is tapped; `recommendation_click` when a Discover or Chatbot recommendation card is opened.

---

### 4.11 Chatbot API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/customer/chatbot` | Chatbot conversation and suggested prompts | Yes | Customer, approved | Existing (sample data) |

→ `200 {"is_sample": true, "messages": [{from, text, chips?, recommendation?}], "suggestions": [{title, prompt}]}`

Unchanged. A send-message endpoint does not exist yet and was not added: changing chatbot behaviour needs separate approval. Recommendation clicks from the chatbot are recorded with `POST /api/customer/interactions` and `source = chatbot`.

---

### 4.12 Map and Location API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/restaurants/map` | Listed restaurants with a pin inside the 2nd District | Yes | Any, approved | Existing |

- Query: `municipality` (2nd District value), `category` (food category slug; must exist), `budget` (`BudgetRange`)
- Response `200`: `{"data": [{id, name, cuisine, municipality, municipality_label, address, latitude, longitude, categories, price_range {min, max} | null, menu_highlights: [{name, price}] (≤ 3)}], "meta": {"count": n}}`
- Validation errors: `422` with "Please choose one of the …" messages.

Municipality options for forms come from `GET /api/user/preferences` → `options.locations`.

---

### 4.13 Analytics and ROI API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/owner/dashboard` | Owner dashboard | Yes | Owner, approved | Existing (sample data) |
| GET | `/api/owner/insights` | Owner insights and ROI explanation | Yes | Owner, approved | Existing (sample data) |
| GET | `/api/owner/analytics/engagement` | Live engagement for the owner's restaurant | Yes | Owner, approved | **New** |
| GET | `/api/owner/roi-records` | ROI records with totals | Yes | Owner, approved | **New** |
| POST | `/api/owner/roi-records` | Add an ROI record | Yes | Owner, approved | **New** |
| PUT | `/api/owner/roi-records/{roiRecord}` | Update an ROI record | Yes | Owner, approved + `RoiRecordPolicy` | **New** |
| DELETE | `/api/owner/roi-records/{roiRecord}` | Remove an ROI record | Yes | Owner, approved + `RoiRecordPolicy` | **New** |

`/owner/dashboard` and `/owner/insights` are unchanged and still return `is_sample: true`. The new endpoints provide the real data those screens can switch to later.

**GET `/api/owner/analytics/engagement`** (**new**)

- Query: `days` — `7`, `30` (default) or `90`
- Validation: `days` must be one of the listed periods (`422` otherwise)
- Response `200`:

```json
{
  "data": {
    "period": {"days": 7, "from": "2026-10-28", "to": "2026-11-03"},
    "totals": {"restaurant_views": 1, "menu_item_clicks": 1, "recommendation_clicks": 0, "favorites": 1, "new_favorites": 1},
    "rating": {"average": 4, "count": 1, "distribution": {"5": 0, "4": 1, "3": 0, "2": 0, "1": 0}},
    "daily": [{"date": "2026-10-28", "restaurant_views": 0, "menu_item_clicks": 0, "recommendation_clicks": 0}],
    "sources": [{"source": "map", "label": "Explore Map", "total": 1}],
    "top_menu_items": [{"id": 1, "name": "Pecho meal", "clicks": 1}]
  }
}
```

`favorites` is the all-time total; `new_favorites` counts saves inside the period. `daily` has one zero-filled row per day; `top_menu_items` lists up to 5 dishes with at least one click. `409` without a restaurant.

`RoiRecord` = `{id, title, period_start, period_end, campaign_cost, attributed_benefit, net_benefit, roi_percentage, notes, created_at}`

**GET `/api/owner/roi-records`**

- Response `200`: `{"data": [RoiRecord] (newest period first), "summary": {records_count, total_campaign_cost, total_attributed_benefit, net_benefit, roi_percentage}, "formula": "ROI = (Attributed benefit − campaign cost) ÷ campaign cost × 100"}` · `409` without a restaurant

**POST `/api/owner/roi-records`** · **PUT `/api/owner/roi-records/{roiRecord}`**

- Body: `{"title": "November promo", "period_start": "2026-11-01", "period_end": "2026-11-30", "campaign_cost": 2000, "attributed_benefit": 8400, "notes": null}`
- Validation: `title` required ≤ 150 · `period_start` required `Y-m-d` · `period_end` required `Y-m-d`, on or after `period_start` · `campaign_cost` required numeric 0.01–9,999,999,999.99, ≤ 2 decimals · `attributed_benefit` required numeric 0–9,999,999,999.99, ≤ 2 decimals · `notes` nullable ≤ 2000
- Response: `201` (POST) / `200` (PUT) `{"data": RoiRecord, "message"}`. Example: cost 2000, benefit 8400 → `net_benefit` 6400, `roi_percentage` 320
- `409` on POST without a restaurant · `403` for another restaurant's record · POST logged as `roi_record.created`

**DELETE `/api/owner/roi-records/{roiRecord}`** → `200 {"message"}` · `403` for another restaurant's record · logged as `roi_record.deleted`

---

### 4.14 System Administration API

| Method | Endpoint | Description | Auth | Role | Status |
|---|---|---|---|---|---|
| GET | `/api/admin/dashboard` | Account and application totals, pending queue, recent activity | Yes | Admin | Existing |
| PUT | `/api/admin/account` | Update the administrator's own account | Yes | Admin | Existing |
| GET | `/api/admin/activity-logs` | Audit trail, newest first | Yes | Admin | Existing |

Application review (§4.4), account suspension (§4.2) and review moderation (§4.9) are also administrator APIs.

**GET `/api/admin/dashboard`** → `200 {"metrics": {total_customers, total_restaurant_owners, approved_restaurants, pending_applications, rejected_applications, suspended_accounts}, "pending_applications": [Application] (≤ 5), "recent_activity": [ActivityLog] (≤ 8)}`

**PUT `/api/admin/account`**

- Body: `name`, `email`, `current_password`, `password`, `password_confirmation`
- Validation: `name` required ≤ 255 · `email` required, email, lowercased, unique (ignoring self) · `current_password` required, must match · `password` nullable, confirmed, ≥ 12
- Response `200 {"data": User, "message"}` · logged as `admin.account_updated` (field names only)

**GET `/api/admin/activity-logs`**

- Query: `page`
- Response `200`: paginated (20) `{id, action, description, actor {id, name, role_label} | null, subject_user_id, properties, created_at}`

---

## 5. Activity log actions

| Action | Logged when | Actor | Status |
|---|---|---|---|
| `customer.registered` | A customer registers | Customer | Existing |
| `owner.registered` | An owner applies | Owner | Existing |
| `application.approved` / `application.rejected` | An admin reviews an application | Admin | Existing |
| `account.suspended` / `account.reactivated` | An admin changes account access | Admin | Existing |
| `admin.account_updated` | The admin edits their account | Admin | Existing |
| `restaurant.updated` | An owner saves the restaurant profile | Owner | Existing |
| `menu_item.created` / `menu_item.deleted` | An owner adds or removes a dish | Owner | Existing |
| `restaurant.categories_updated` | An owner sets the restaurant's food categories | Owner | **New** |
| `roi_record.created` / `roi_record.deleted` | An owner adds or removes an ROI record | Owner | **New** |
| `review.removed` | An admin removes a review | Admin | **New** |

Customer favorites, reviews and interaction events are not logged: they are customer activity, not account administration, and they are already stored in their own tables.

---

## 6. Endpoint index

| # | Module | Method | Endpoint | Role | Status |
|---|---|---|---|---|---|
| 1 | Authentication | POST | `/api/register/customer` | Guest | Existing |
| 2 | Authentication | ~~POST~~ | ~~`/api/register/restaurant-owner`~~ | — | Removed |
| 3 | Authentication | POST | `/api/login` | Guest | Existing |
| 4 | Authentication | GET | `/api/user` | Any | Existing |
| 5 | Authentication | POST | `/api/logout` | Any | Existing |
| 6 | User Management | GET | `/api/admin/users` | Admin | Existing |
| 7 | User Management | PATCH | `/api/admin/users/{id}/suspend` | Admin | Existing |
| 8 | User Management | PATCH | `/api/admin/users/{id}/reactivate` | Admin | Existing |
| 9 | Restaurant Management | GET | `/api/owner/restaurant` | Owner | Existing |
| 10 | Restaurant Management | PUT | `/api/owner/restaurant` | Owner | Existing |
| 11 | Restaurant Management | GET | `/api/owner/restaurant/categories` | Owner | **New** |
| 12 | Restaurant Management | PUT | `/api/owner/restaurant/categories` | Owner | **New** |
| 13 | Restaurant Management | GET | `/api/customer/restaurants/{id}` | Customer | Existing |
| 14 | Restaurant Management | GET | `/api/admin/restaurants` | Admin | Existing |
| 15 | Restaurant Application | GET | `/api/owner/application-status` | Owner (any status) | Existing |
| 16 | Restaurant Application | GET | `/api/admin/applications` | Admin | Existing |
| 17 | Restaurant Application | GET | `/api/admin/applications/{id}` | Admin | Existing |
| 18 | Restaurant Application | PATCH | `/api/admin/applications/{id}/approve` | Admin | Existing |
| 19 | Restaurant Application | PATCH | `/api/admin/applications/{id}/reject` | Admin | Existing |
| 20 | Food Category | GET | `/api/food-categories` | Any | Existing |
| 21 | Food Category | GET | `/api/admin/food-categories` | Admin | Existing |
| 22 | Menu Management | POST | `/api/owner/menu-items` | Owner | Existing |
| 23 | Menu Management | PUT | `/api/owner/menu-items/{menuItem}` | Owner | Existing |
| 24 | Menu Management | DELETE | `/api/owner/menu-items/{menuItem}` | Owner | Existing |
| 25 | Customer Preference | GET | `/api/user/preferences` | Customer | Existing |
| 26 | Customer Preference | POST | `/api/user/preferences` | Customer | Existing |
| 27 | Favorites | GET | `/api/customer/favorites` | Customer | **New** |
| 28 | Favorites | PUT | `/api/customer/restaurants/{id}/favorite` | Customer | **New** |
| 29 | Favorites | DELETE | `/api/customer/restaurants/{id}/favorite` | Customer | **New** |
| 30 | Ratings and Reviews | GET | `/api/customer/restaurants/{id}/reviews` | Customer | **New** |
| 31 | Ratings and Reviews | PUT | `/api/customer/restaurants/{id}/review` | Customer | **New** |
| 32 | Ratings and Reviews | DELETE | `/api/customer/restaurants/{id}/review` | Customer | **New** |
| 33 | Ratings and Reviews | GET | `/api/owner/reviews` | Owner | **New** |
| 34 | Ratings and Reviews | GET | `/api/admin/reviews` | Admin | **New** |
| 35 | Ratings and Reviews | DELETE | `/api/admin/reviews/{id}` | Admin | **New** |
| 36 | Recommendation | GET | `/api/customer/discover` | Customer | Existing (sample) |
| 37 | Recommendation | POST | `/api/customer/interactions` | Customer | **New** |
| 38 | Chatbot | GET | `/api/customer/chatbot` | Customer | Existing (sample) |
| 39 | Map and Location | GET | `/api/restaurants/map` | Any | Existing |
| 40 | Analytics and ROI | GET | `/api/owner/dashboard` | Owner | Existing (sample) |
| 41 | Analytics and ROI | GET | `/api/owner/insights` | Owner | Existing (sample) |
| 42 | Analytics and ROI | GET | `/api/owner/analytics/engagement` | Owner | **New** |
| 43 | Analytics and ROI | GET | `/api/owner/roi-records` | Owner | **New** |
| 44 | Analytics and ROI | POST | `/api/owner/roi-records` | Owner | **New** |
| 45 | Analytics and ROI | PUT | `/api/owner/roi-records/{roiRecord}` | Owner | **New** |
| 46 | Analytics and ROI | DELETE | `/api/owner/roi-records/{roiRecord}` | Owner | **New** |
| 47 | System Administration | GET | `/api/admin/dashboard` | Admin | Existing |
| 48 | System Administration | PUT | `/api/admin/account` | Admin | Existing |
| 49 | System Administration | GET | `/api/admin/activity-logs` | Admin | Existing |

49 endpoints: 32 existing, 17 new.
