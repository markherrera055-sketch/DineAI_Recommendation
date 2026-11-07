import { useState } from 'react';
import { describeApiError } from '../../lib/api';
import { FOOD_ATTRIBUTES } from '../../lib/foodAttributes';
import Button from '../ui/Button';
import ChipGroup from '../ui/ChipGroup';
import { Alert, SelectField, TextAreaField, TextField } from '../ui/FormField';

function toForm(item, restaurantId) {
  return {
    name: item?.name ?? '',
    description: item?.description ?? '',
    price: item?.price != null ? String(item.price) : '',
    is_available: item?.is_available ?? true,
    food_category_id: item?.food_category_id ? String(item.food_category_id) : '',
    food_attributes: (item?.food_attributes ?? []).map((attribute) => attribute.value),
    restaurant_id: item?.restaurant?.id ? String(item.restaurant.id) : (restaurantId ?? ''),
  };
}

/**
 * Dish form shared by owners and administrators. Pass `restaurantOptions` (admin) to
 * choose which restaurant the dish belongs to; owners' dishes always go to their own.
 */
export default function MenuItemForm({ item, categories = [], restaurantOptions, defaultRestaurantId, submitLabel = 'Save dish', onSubmit, onCancel }) {
  const [form, setForm] = useState(() => toForm(item, defaultRestaurantId));
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSaving, setIsSaving] = useState(false);

  const set = (changes) => setForm((current) => ({ ...current, ...changes }));
  const field = (name) => ({ name, value: form[name], error: errors[name], onChange: (event) => set({ [name]: event.target.value }) });

  async function handleSubmit(event) {
    event.preventDefault();
    setIsSaving(true);
    setErrors({});
    setFormError('');

    const payload = {
      name: form.name,
      description: form.description || null,
      price: form.price,
      is_available: form.is_available,
      food_category_id: form.food_category_id ? Number(form.food_category_id) : null,
      food_attributes: form.food_attributes,
      ...(restaurantOptions ? { restaurant_id: form.restaurant_id ? Number(form.restaurant_id) : null } : {}),
    };

    try {
      await onSubmit(payload);
      if (!item) setForm(toForm(null, form.restaurant_id));
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(Object.keys(fieldErrors).length ? '' : message);
    } finally {
      setIsSaving(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} noValidate className="space-y-4">
      {formError && <Alert>{formError}</Alert>}
      {restaurantOptions && (
        <SelectField
          label="Restaurant"
          placeholder="Choose a restaurant"
          options={restaurantOptions.map((restaurant) => ({ value: restaurant.id, label: restaurant.name }))}
          required
          {...field('restaurant_id')}
        />
      )}
      <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_150px]">
        <TextField label="Dish name" required {...field('name')} />
        <TextField label="Price (₱)" inputMode="decimal" required {...field('price')} />
      </div>
      <TextAreaField label="Description (optional)" rows={2} {...field('description')} />
      <SelectField
        label="Food category"
        placeholder="No category"
        options={categories.map((category) => ({ value: category.id, label: category.name }))}
        error={errors.food_category_id}
        {...field('food_category_id')}
      />
      <ChipGroup
        label="Dish attributes (optional)"
        hint="Help customers with matching preferences find this dish."
        options={FOOD_ATTRIBUTES}
        value={form.food_attributes}
        onChange={(food_attributes) => set({ food_attributes })}
        error={errors.food_attributes ?? errors['food_attributes.0']}
      />
      <label className="flex items-center gap-2 text-sm font-medium">
        <input type="checkbox" checked={form.is_available} onChange={(event) => set({ is_available: event.target.checked })} className="size-4 accent-forest" />
        Available to order (unavailable dishes are hidden from customers)
      </label>
      <div className="flex flex-wrap gap-2">
        <Button type="submit" disabled={isSaving}>
          {isSaving ? 'Saving…' : submitLabel}
        </Button>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={isSaving}>
            Cancel
          </Button>
        )}
      </div>
    </form>
  );
}
