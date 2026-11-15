import { useState } from 'react';
import { useSearchParams } from 'react-router';
import { ActionsCell, Cell, DataTable, ListToolbar } from '../../components/admin/Table';
import MenuItemForm from '../../components/restaurant/MenuItemForm';
import Button from '../../components/ui/Button';
import Dialog, { ConfirmDialog } from '../../components/ui/Dialog';
import { PlusIcon } from '../../components/ui/Icons';
import ImageUploader from '../../components/ui/ImageUploader';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { describeApiError } from '../../lib/api';
import { adminApi } from '../../lib/endpoints';
import { formatPrice } from '../../lib/restaurants';

const COLUMNS = ['Dish', 'Restaurant', 'Category', 'Price', 'Availability', 'Actions'];
const filterSelect = 'h-10 rounded-lg border border-line bg-white px-3 text-sm focus:border-forest focus:outline-none sm:w-64';

function DishDialog({ item, categories, restaurants, defaultRestaurantId, onClose, onSaved }) {
  const { notify } = useNotice();
  const [current, setCurrent] = useState(item);

  return (
    <Dialog open onClose={onClose} title={current ? `Edit ${current.name}` : 'Add a dish'} className="max-w-2xl" footer={<Button variant="outline" onClick={onClose}>Close</Button>}>
      <div className="space-y-6">
        <MenuItemForm
          item={current}
          categories={categories}
          restaurantOptions={restaurants}
          defaultRestaurantId={defaultRestaurantId}
          submitLabel={current ? 'Save changes' : 'Add dish'}
          onSubmit={async (dish) => {
            const response = await adminApi.saveMenuItem(current?.id, dish);
            notify(response.message, 'success');
            setCurrent(response.data);
            onSaved();
          }}
        />
        {current && (
          <ImageUploader
            label="Dish photo"
            aspect="aspect-[16/9] max-w-xs"
            imageUrl={current.image_url}
            onUpload={(file) => adminApi.uploadMenuItemImage(current.id, file)}
            onRemove={() => adminApi.deleteMenuItemImage(current.id)}
            onChanged={(updated) => {
              setCurrent(updated);
              onSaved();
            }}
          />
        )}
      </div>
    </Dialog>
  );
}

export default function AdminMenuItems() {
  const { notify } = useNotice();
  const [params] = useSearchParams();
  const [restaurantId, setRestaurantId] = useState(params.get('restaurant_id') ?? '');
  const [categoryId, setCategoryId] = useState('');
  const [availability, setAvailability] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState(null);
  const [archiving, setArchiving] = useState(null);
  const [busy, setBusy] = useState(false);
  const debouncedSearch = useDebouncedValue(search.trim());

  const { data, error, isLoading, reload } = useApiData('/api/admin/menu-items', {
    restaurant_id: restaurantId,
    food_category_id: categoryId,
    availability,
    search: debouncedSearch,
    page,
  });
  const { data: categoryData } = useApiData('/api/food-categories');
  const items = data?.data ?? [];
  const categories = categoryData?.data ?? [];
  const restaurants = data?.restaurants ?? [];
  const counts = data?.counts;
  const resetPage = (setter) => (value) => {
    setter(value);
    setPage(1);
  };

  async function run(action, onDone) {
    setBusy(true);
    try {
      const response = await action();
      notify(response.message, 'success');
      onDone?.();
      reload();
    } catch (requestError) {
      notify(describeApiError(requestError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <PageHeader title="Menu Items" subtitle="Every dish across participating restaurants. Archived dishes are hidden from customers but keep their history.">
        <Button onClick={() => setEditing('new')} disabled={restaurants.length === 0}>
          <PlusIcon size={14} /> Add dish
        </Button>
      </PageHeader>

      <div className="mt-7 space-y-4">
        <ListToolbar
          tabs={[
            { value: '', label: 'All', count: counts?.all },
            { value: 'available', label: 'Available', count: counts?.available },
            { value: 'unavailable', label: 'Unavailable', count: counts?.unavailable },
            { value: 'archived', label: 'Archived', count: counts?.archived },
          ]}
          activeTab={availability}
          onTab={resetPage(setAvailability)}
          search={search}
          onSearch={resetPage(setSearch)}
          searchPlaceholder="Search dish or restaurant"
        />
        <div className="flex flex-col gap-3 sm:flex-row">
          <select aria-label="Filter by restaurant" value={restaurantId} onChange={(event) => resetPage(setRestaurantId)(event.target.value)} className={filterSelect}>
            <option value="">All restaurants</option>
            {restaurants.map((restaurant) => (
              <option key={restaurant.id} value={restaurant.id}>
                {restaurant.name}
              </option>
            ))}
          </select>
          <select aria-label="Filter by category" value={categoryId} onChange={(event) => resetPage(setCategoryId)(event.target.value)} className={filterSelect}>
            <option value="">All categories</option>
            {categories.map((category) => (
              <option key={category.id} value={category.id}>
                {category.name}
              </option>
            ))}
          </select>
        </div>

        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable
            columns={COLUMNS}
            isLoading={isLoading}
            isEmpty={items.length === 0}
            emptyMessage={restaurants.length === 0 ? 'Add a restaurant first, then you can add its dishes.' : 'No dishes match these filters.'}
            footer={<Pagination meta={data?.meta} onPage={setPage} />}
          >
            {items.map((item) => (
              <tr key={item.id} className="hover:bg-canvas/50">
                <Cell>
                  <span className="flex items-center gap-3">
                    {item.image_url && <img src={item.image_url} alt="" loading="lazy" decoding="async" className="size-10 rounded-lg object-cover" />}
                    <span>
                      <span className="block font-semibold">{item.name}</span>
                      {item.food_attributes.length > 0 && <span className="text-[12px] text-muted">{item.food_attributes.map((attribute) => attribute.label).join(' · ')}</span>}
                    </span>
                  </span>
                </Cell>
                <Cell>{item.restaurant?.name ?? '—'}</Cell>
                <Cell>{item.category?.name ?? <span className="text-muted">None</span>}</Cell>
                <Cell className="font-semibold whitespace-nowrap text-forest">{formatPrice(item.price)}</Cell>
                <Cell>{item.archived_at ? <span className="text-muted">Archived</span> : item.is_available ? 'Available' : <span className="text-tangerine">Unavailable</span>}</Cell>
                <ActionsCell>
                  {item.archived_at ? (
                    <button type="button" disabled={busy} onClick={() => run(() => adminApi.restoreMenuItem(item.id))} className="text-[13px] font-semibold text-forest hover:underline">
                      Restore
                    </button>
                  ) : (
                    <>
                      <button type="button" onClick={() => setEditing(item)} className="text-[13px] font-semibold text-forest hover:underline">
                        Edit
                      </button>
                      <button type="button" onClick={() => setArchiving(item)} className="text-[13px] font-semibold text-danger hover:underline">
                        Archive
                      </button>
                    </>
                  )}
                </ActionsCell>
              </tr>
            ))}
          </DataTable>
        )}
      </div>

      {editing && (
        <DishDialog
          item={editing === 'new' ? null : editing}
          categories={categories}
          restaurants={restaurants}
          defaultRestaurantId={restaurantId}
          onClose={() => setEditing(null)}
          onSaved={reload}
        />
      )}
      <ConfirmDialog
        open={Boolean(archiving)}
        onClose={() => setArchiving(null)}
        onConfirm={() => run(() => adminApi.archiveMenuItem(archiving.id), () => setArchiving(null))}
        busy={busy}
        tone="danger"
        title={`Archive ${archiving?.name ?? 'this dish'}?`}
        description="It will be removed from the restaurant’s menu for customers. You can restore it later."
        confirmLabel="Archive dish"
        busyLabel="Archiving…"
      />
    </>
  );
}
