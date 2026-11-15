import { useState } from 'react';
import RestaurantStatusBanner from '../../components/owner/RestaurantStatusBanner';
import MenuItemForm from '../../components/restaurant/MenuItemForm';
import RestaurantForm from '../../components/restaurant/RestaurantForm';
import Button from '../../components/ui/Button';
import Card, { CardTitle } from '../../components/ui/Card';
import ChipGroup from '../../components/ui/ChipGroup';
import { ConfirmDialog } from '../../components/ui/Dialog';
import EmptyState from '../../components/ui/EmptyState';
import { StoreIcon } from '../../components/ui/Icons';
import ImageUploader from '../../components/ui/ImageUploader';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { ownerApi } from '../../lib/endpoints';
import { formatPrice } from '../../lib/restaurants';

function CategoriesEditor({ restaurant, categories, onSaved }) {
  const { notify } = useNotice();
  const [selected, setSelected] = useState(() => restaurant.categories.map((category) => category.id));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function save() {
    setBusy(true);
    setError('');
    try {
      const response = await ownerApi.saveCategories(selected);
      notify(response.message, 'success');
      onSaved(response.data);
    } catch (requestError) {
      const { message, fieldErrors } = describeApiError(requestError);
      setError(fieldErrors.categories ?? message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div>
      <ChipGroup
        label="Food categories"
        hint="Customers who prefer these categories will see your restaurant recommended."
        options={categories.map((category) => ({ value: category.id, label: category.name }))}
        value={selected}
        onChange={setSelected}
        error={error}
      />
      <Button size="sm" className="mt-3" onClick={save} disabled={busy}>
        {busy ? 'Saving…' : 'Save categories'}
      </Button>
    </div>
  );
}

function MenuManager({ items, categories, onChange }) {
  const { notify } = useNotice();
  const [editingId, setEditingId] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [isDeleting, setIsDeleting] = useState(false);

  const replace = (item) => onChange(items.map((current) => (current.id === item.id ? item : current)));

  async function toggleAvailability(item) {
    try {
      const response = await ownerApi.updateMenuItem(item.id, {
        name: item.name,
        description: item.description,
        price: item.price,
        is_available: !item.is_available,
        food_category_id: item.food_category_id,
        food_attributes: item.food_attributes.map((attribute) => attribute.value),
      });
      replace(response.data);
      notify(response.data.is_available ? `${item.name} is available again.` : `${item.name} is marked unavailable.`, 'success');
    } catch (error) {
      notify(describeApiError(error).message);
    }
  }

  async function confirmDelete() {
    setIsDeleting(true);
    try {
      const response = await ownerApi.deleteMenuItem(deleting.id);
      notify(response.message, 'success');
      onChange(items.filter((item) => item.id !== deleting.id));
      setDeleting(null);
    } catch (error) {
      notify(describeApiError(error).message);
    } finally {
      setIsDeleting(false);
    }
  }

  return (
    <Card as="section" className="p-5 sm:p-6">
      <CardTitle>Menu</CardTitle>
      <p className="mt-1 text-sm text-muted">Prices, categories and attributes power recommendations and filters. Unavailable dishes are hidden from customers.</p>

      <details className="mt-5 rounded-xl border border-dashed border-line p-4" open={items.length === 0}>
        <summary className="cursor-pointer text-sm font-semibold text-forest">Add a dish</summary>
        <div className="mt-4">
          <MenuItemForm
            categories={categories}
            submitLabel="Add dish"
            onSubmit={async (dish) => {
              const response = await ownerApi.addMenuItem(dish);
              notify(response.message, 'success');
              onChange([...items, response.data]);
            }}
          />
        </div>
      </details>

      {items.length === 0 ? (
        <p className="mt-6 text-sm text-muted">No dishes yet.</p>
      ) : (
        <ul className="mt-5 divide-y divide-line border-y border-line">
          {items.map((item) =>
            editingId === item.id ? (
              <li key={item.id} className="space-y-5 py-5">
                <MenuItemForm
                  item={item}
                  categories={categories}
                  onSubmit={async (dish) => {
                    const response = await ownerApi.updateMenuItem(item.id, dish);
                    notify(response.message, 'success');
                    replace(response.data);
                    setEditingId(null);
                  }}
                  onCancel={() => setEditingId(null)}
                />
                <ImageUploader
                  label="Dish photo"
                  aspect="aspect-[16/9] max-w-xs"
                  imageUrl={item.image_url}
                  onUpload={(file) => ownerApi.uploadMenuItemImage(item.id, file)}
                  onRemove={() => ownerApi.deleteMenuItemImage(item.id)}
                  onChanged={replace}
                />
              </li>
            ) : (
              <li key={item.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3">
                {item.image_url && <img src={item.image_url} alt="" loading="lazy" decoding="async" className="size-11 rounded-lg object-cover" />}
                <span className="min-w-0 flex-1">
                  <span className={cn('block font-medium', !item.is_available && 'text-muted line-through')}>{item.name}</span>
                  <span className="block text-[12px] text-muted">
                    {[item.category?.name, ...item.food_attributes.map((attribute) => attribute.label)].filter(Boolean).join(' · ') || 'No category'}
                  </span>
                </span>
                <span className="font-semibold text-forest">{formatPrice(item.price)}</span>
                <span className="flex gap-1">
                  <Button size="sm" variant="ghost" onClick={() => toggleAvailability(item)} aria-pressed={item.is_available}>
                    {item.is_available ? 'Available' : 'Unavailable'}
                  </Button>
                  <Button size="sm" variant="ghost" onClick={() => setEditingId(item.id)}>
                    Edit
                  </Button>
                  <Button size="sm" variant="ghost" onClick={() => setDeleting(item)} className="text-danger hover:bg-danger-soft">
                    Delete
                  </Button>
                </span>
              </li>
            ),
          )}
        </ul>
      )}

      <ConfirmDialog
        open={Boolean(deleting)}
        onClose={() => setDeleting(null)}
        onConfirm={confirmDelete}
        busy={isDeleting}
        tone="danger"
        title={`Remove ${deleting?.name ?? 'this dish'}?`}
        description="It will disappear from your menu and from customer searches. Its past click statistics are kept."
        confirmLabel="Remove dish"
        busyLabel="Removing…"
      />
    </Card>
  );
}

export default function MyRestaurant() {
  const { notify } = useNotice();
  const { data, error, isLoading } = useApiData('/api/owner/restaurant');
  const { data: categoryData } = useApiData('/api/food-categories');
  const [saved, setSaved] = useState(null);
  const restaurant = saved ?? data?.data ?? null;
  const categories = categoryData?.data ?? [];

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) return <ErrorPanel error={error} />;

  // Restaurants are created by administrators and assigned to owners, so an owner
  // without an assignment has nothing to edit (and can't create a duplicate listing).
  if (!restaurant) {
    return (
      <>
        <PageHeader title="Restaurant & menu" subtitle="Keep your restaurant details, hours, photos and dishes up to date." />
        <EmptyState
          className="mt-7"
          icon={StoreIcon}
          title="No restaurant assigned yet"
          message="A DineAI administrator links your account to your restaurant. Once it’s assigned, you can edit its profile, photos, categories and menu here."
        />
      </>
    );
  }

  const locked = Boolean(restaurant.is_archived);

  return (
    <>
      <PageHeader title="Restaurant & menu" subtitle="Keep your restaurant details, hours, photos and dishes up to date." />
      <RestaurantStatusBanner restaurant={restaurant} className="mt-6" />

      <div className={cn('mt-7 grid gap-6 xl:grid-cols-2', locked && 'pointer-events-none opacity-60')} aria-disabled={locked}>
        <div className="space-y-6">
          <Card as="section" className="p-5 sm:p-6">
            <CardTitle>Restaurant profile</CardTitle>
            <p className="mt-1 text-sm text-muted">This is what customers see on your restaurant page and the Explore Map.</p>
            <div className="mt-6">
              <RestaurantForm
                key={restaurant.id}
                restaurant={restaurant}
                submitLabel="Save profile"
                onSubmit={async (payload) => {
                  const response = await ownerApi.saveRestaurant(payload);
                  notify(response.message, 'success');
                  setSaved(response.data);
                }}
              />
            </div>
          </Card>
        </div>

        <div className="space-y-6">
          <Card as="section" className="grid gap-6 p-5 sm:grid-cols-2 sm:p-6">
            <ImageUploader
              label="Restaurant photo"
              imageUrl={restaurant.image_url}
              onUpload={ownerApi.uploadRestaurantImage}
              onRemove={ownerApi.deleteRestaurantImage}
              onChanged={setSaved}
            />
            {categories.length > 0 && (
              <CategoriesEditor
                key={restaurant.categories.map((category) => category.id).join(',')}
                restaurant={restaurant}
                categories={categories}
                onSaved={(selected) => setSaved({ ...restaurant, categories: selected })}
              />
            )}
          </Card>
          <MenuManager items={restaurant.menu_items ?? []} categories={categories} onChange={(menuItems) => setSaved({ ...restaurant, menu_items: menuItems })} />
        </div>
      </div>
    </>
  );
}
