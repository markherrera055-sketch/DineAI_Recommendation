import { useState } from 'react';
import Button from '../../components/ui/Button';
import Card, { CardTitle } from '../../components/ui/Card';
import { ConfirmDialog } from '../../components/ui/Dialog';
import { Alert, SelectField, TextAreaField, TextField } from '../../components/ui/FormField';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import api, { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { SECOND_DISTRICT_MUNICIPALITIES } from '../../lib/municipalities';
import { formatPrice } from '../../lib/restaurants';

const PROFILE_FIELDS = ['name', 'cuisine', 'description', 'municipality', 'address', 'contact_number', 'latitude', 'longitude'];

function toProfileForm(restaurant) {
  return Object.fromEntries(PROFILE_FIELDS.map((field) => [field, restaurant?.[field] ?? '']));
}

function ProfileForm({ restaurant, onSaved }) {
  const { notify } = useNotice();
  const [form, setForm] = useState(() => toProfileForm(restaurant));
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSaving, setIsSaving] = useState(false);

  const field = (name) => ({
    name,
    value: form[name],
    error: errors[name],
    onChange: (event) => setForm((current) => ({ ...current, [name]: event.target.value })),
  });

  async function handleSubmit(event) {
    event.preventDefault();
    setIsSaving(true);
    setErrors({});
    setFormError('');

    // Blank coordinates mean "no map pin".
    const payload = { ...form, latitude: form.latitude === '' ? null : form.latitude, longitude: form.longitude === '' ? null : form.longitude };

    try {
      const { data } = await api.put('/api/owner/restaurant', payload);
      notify(data.message, 'success');
      onSaved(data.data);
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
    } finally {
      setIsSaving(false);
    }
  }

  return (
    <Card as="section" className="p-5 sm:p-6">
      <CardTitle>Restaurant profile</CardTitle>
      <p className="mt-1 text-sm text-muted">This is what customers see on your restaurant page and the Explore Map.</p>

      <form onSubmit={handleSubmit} noValidate className="mt-6 space-y-5">
        {formError && <Alert>{formError}</Alert>}
        <div className="grid gap-5 sm:grid-cols-2">
          <TextField label="Restaurant name" required {...field('name')} />
          <TextField label="Cuisine" placeholder="e.g. Filipino, Seafood" {...field('cuisine')} />
        </div>
        <TextAreaField label="Description" required {...field('description')} />
        <div className="grid gap-5 sm:grid-cols-2">
          <SelectField label="Municipality" options={SECOND_DISTRICT_MUNICIPALITIES} placeholder="Choose a municipality" required {...field('municipality')} />
          <TextField label="Contact number" type="tel" required {...field('contact_number')} />
        </div>
        <TextField label="Address" required {...field('address')} />

        <fieldset className="rounded-xl bg-mint/60 p-4">
          <legend className="sr-only">Map location</legend>
          <p className="text-sm font-semibold text-forest">Map pin (optional)</p>
          <p className="mt-1 text-[13px] text-muted">
            On openstreetmap.org, right-click your storefront and choose “Show address”, then copy the two numbers. Leave both blank to stay off the map.
          </p>
          <div className="mt-4 grid gap-4 sm:grid-cols-2">
            <TextField label="Latitude" inputMode="decimal" placeholder="e.g. 12.7446" {...field('latitude')} />
            <TextField label="Longitude" inputMode="decimal" placeholder="e.g. 121.4883" {...field('longitude')} />
          </div>
        </fieldset>

        <Button type="submit" disabled={isSaving}>
          {isSaving ? 'Saving…' : 'Save profile'}
        </Button>
      </form>
    </Card>
  );
}

const EMPTY_DISH = { name: '', price: '', is_available: true };

function DishForm({ initial = EMPTY_DISH, submitLabel, onSubmit, onCancel }) {
  const [dish, setDish] = useState(initial);
  const [errors, setErrors] = useState({});
  const [isSaving, setIsSaving] = useState(false);

  async function handleSubmit(event) {
    event.preventDefault();
    setIsSaving(true);
    setErrors({});
    try {
      await onSubmit(dish);
      if (!onCancel) setDish(EMPTY_DISH);
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(Object.keys(fieldErrors).length ? fieldErrors : { name: message });
    } finally {
      setIsSaving(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} noValidate className="grid items-start gap-3 sm:grid-cols-[minmax(0,1fr)_140px_auto]">
      <TextField label="Dish name" value={dish.name} onChange={(event) => setDish({ ...dish, name: event.target.value })} error={errors.name} required />
      <TextField
        label="Price (₱)"
        inputMode="decimal"
        value={dish.price}
        onChange={(event) => setDish({ ...dish, price: event.target.value })}
        error={errors.price}
        required
      />
      <div className="flex flex-wrap items-center gap-3 sm:pt-[30px]">
        <label className="flex items-center gap-2 text-sm">
          <input
            type="checkbox"
            checked={dish.is_available}
            onChange={(event) => setDish({ ...dish, is_available: event.target.checked })}
            className="size-4 accent-forest"
          />
          Available
        </label>
        <Button type="submit" disabled={isSaving}>
          {isSaving ? 'Saving…' : submitLabel}
        </Button>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel}>
            Cancel
          </Button>
        )}
      </div>
    </form>
  );
}

function MenuManager({ items, onChange }) {
  const { notify } = useNotice();
  const [editingId, setEditingId] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [isDeleting, setIsDeleting] = useState(false);

  async function addDish(dish) {
    const { data } = await api.post('/api/owner/menu-items', dish);
    notify(data.message, 'success');
    onChange([...items, data.data]);
  }

  async function saveDish(id, dish) {
    const { data } = await api.put(`/api/owner/menu-items/${id}`, dish);
    onChange(items.map((item) => (item.id === id ? data.data : item)));
    return data;
  }

  async function toggleAvailability(item) {
    try {
      await saveDish(item.id, { ...item, is_available: !item.is_available });
    } catch (error) {
      notify(describeApiError(error).message);
    }
  }

  async function confirmDelete() {
    setIsDeleting(true);
    try {
      const { data } = await api.delete(`/api/owner/menu-items/${deleting.id}`);
      notify(data.message, 'success');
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
      <p className="mt-1 text-sm text-muted">Prices power the Explore Map budget filter. Unavailable dishes are hidden from customers.</p>

      <div className="mt-5 rounded-xl border border-dashed border-line p-4">
        <p className="mb-3 text-sm font-semibold">Add a dish</p>
        <DishForm submitLabel="Add dish" onSubmit={addDish} />
      </div>

      {items.length === 0 ? (
        <p className="mt-6 text-sm text-muted">No dishes yet.</p>
      ) : (
        <ul className="mt-5 divide-y divide-line border-y border-line">
          {items.map((item) =>
            editingId === item.id ? (
              <li key={item.id} className="py-4">
                <DishForm
                  initial={{ name: item.name, price: String(item.price), is_available: item.is_available }}
                  submitLabel="Save"
                  onSubmit={async (dish) => {
                    const data = await saveDish(item.id, dish);
                    notify(data.message, 'success');
                    setEditingId(null);
                  }}
                  onCancel={() => setEditingId(null)}
                />
              </li>
            ) : (
              <li key={item.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3">
                <span className={cn('min-w-0 flex-1 font-medium', !item.is_available && 'text-muted line-through')}>{item.name}</span>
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
        description="It will disappear from your menu and from customer searches."
        confirmLabel="Remove dish"
        busyLabel="Removing…"
      />
    </Card>
  );
}

export default function MyRestaurant() {
  const { data, error, isLoading } = useApiData('/api/owner/restaurant');
  const [saved, setSaved] = useState(null);
  const restaurant = saved ?? data?.data ?? null;

  return (
    <>
      <PageHeader title="Restaurant & menu" subtitle="Keep your restaurant details, map pin and dishes up to date." />

      {isLoading && !data && <LoadingPanel />}
      {error && (
        <div className="mt-7">
          <ErrorPanel error={error} />
        </div>
      )}

      {data && (
        <div className="mt-7 grid gap-6 xl:grid-cols-2">
          <ProfileForm key={restaurant?.id ?? 'new'} restaurant={restaurant} onSaved={setSaved} />
          {restaurant ? (
            <MenuManager items={restaurant.menu_items ?? []} onChange={(menuItems) => setSaved({ ...restaurant, menu_items: menuItems })} />
          ) : (
            <Card className="p-6 text-sm text-muted">Save your restaurant profile first, then you can add dishes.</Card>
          )}
        </div>
      )}
    </>
  );
}
