import { useState } from 'react';
import { describeApiError } from '../../lib/api';
import { toHoursForm, toHoursPayload } from '../../lib/hours';
import { SECOND_DISTRICT_MUNICIPALITIES } from '../../lib/municipalities';
import Button from '../ui/Button';
import ChipGroup from '../ui/ChipGroup';
import { Alert, SelectField, TextAreaField, TextField } from '../ui/FormField';
import OpeningHoursEditor from './OpeningHoursEditor';

const TEXT_FIELDS = ['name', 'cuisine', 'description', 'municipality', 'address', 'contact_number', 'email', 'latitude', 'longitude'];

function toForm(restaurant) {
  return {
    ...Object.fromEntries(TEXT_FIELDS.map((field) => [field, restaurant?.[field] ?? ''])),
    categories: (restaurant?.categories ?? []).map((category) => category.id),
    owner_id: '',
  };
}

/**
 * Restaurant details form shared by owners (their own profile) and administrators
 * (any restaurant). `onSubmit(payload)` sends it to Laravel and resolves with the response.
 *
 * Pass `categoryOptions` to edit food categories in the same form, and `ownerOptions`
 * to pick an owner when an administrator creates a restaurant.
 */
export default function RestaurantForm({ restaurant, onSubmit, submitLabel = 'Save', detailsRequired = true, categoryOptions, ownerOptions }) {
  const [form, setForm] = useState(() => toForm(restaurant));
  const [hours, setHours] = useState(() => toHoursForm(restaurant?.opening_hours));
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

    const payload = {
      ...Object.fromEntries(TEXT_FIELDS.map((name) => [name, form[name] === '' ? null : form[name]])),
      opening_hours: toHoursPayload(hours),
      ...(categoryOptions ? { categories: form.categories } : {}),
      ...(ownerOptions && form.owner_id ? { owner_id: Number(form.owner_id) } : {}),
    };

    try {
      await onSubmit(payload);
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
    } finally {
      setIsSaving(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} noValidate className="space-y-5">
      {formError && <Alert>{formError}</Alert>}
      <div className="grid gap-5 sm:grid-cols-2">
        <TextField label="Restaurant name" required {...field('name')} />
        <TextField label="Cuisine" placeholder="e.g. Filipino, Seafood" {...field('cuisine')} />
      </div>
      <TextAreaField label={detailsRequired ? 'Description' : 'Description (optional)'} required={detailsRequired} {...field('description')} />
      <div className="grid gap-5 sm:grid-cols-2">
        <SelectField label="Municipality" options={SECOND_DISTRICT_MUNICIPALITIES} placeholder="Choose a municipality" required {...field('municipality')} />
        <TextField label={detailsRequired ? 'Contact number' : 'Contact number (optional)'} type="tel" required={detailsRequired} {...field('contact_number')} />
      </div>
      <div className="grid gap-5 sm:grid-cols-2">
        <TextField label={detailsRequired ? 'Address' : 'Address (optional)'} required={detailsRequired} {...field('address')} />
        <TextField label="Email (optional)" type="email" {...field('email')} />
      </div>

      {categoryOptions && (
        <ChipGroup
          label="Food categories"
          hint="Used for recommendations, browsing filters and the map."
          options={categoryOptions.map((category) => ({ value: category.id, label: category.name }))}
          value={form.categories}
          onChange={(categories) => setForm((current) => ({ ...current, categories }))}
          error={errors.categories ?? errors['categories.0']}
        />
      )}

      {ownerOptions && (
        <SelectField
          label="Owner account (optional)"
          hint="Leave empty to list the restaurant as managed by DineAI. You can assign an owner later."
          placeholder="Managed by DineAI"
          options={ownerOptions.map((owner) => ({ value: owner.id, label: `${owner.name} · ${owner.email} (${owner.status_label})` }))}
          {...field('owner_id')}
        />
      )}

      <fieldset className="rounded-xl bg-mint/60 p-4">
        <legend className="sr-only">Map location</legend>
        <p className="text-sm font-semibold text-forest">Map pin (optional)</p>
        <p className="mt-1 text-[13px] text-muted">
          On openstreetmap.org, right-click the storefront and choose “Show address”, then copy the two numbers. Leave both blank to stay off the map.
        </p>
        <div className="mt-4 grid gap-4 sm:grid-cols-2">
          <TextField label="Latitude" inputMode="decimal" placeholder="e.g. 12.7446" {...field('latitude')} />
          <TextField label="Longitude" inputMode="decimal" placeholder="e.g. 121.4883" {...field('longitude')} />
        </div>
      </fieldset>

      <OpeningHoursEditor value={hours} onChange={setHours} errors={errors} />

      <Button type="submit" disabled={isSaving}>
        {isSaving ? 'Saving…' : submitLabel}
      </Button>
    </form>
  );
}
