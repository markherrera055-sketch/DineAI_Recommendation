import { useState } from 'react';
import { Link } from 'react-router';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { adminApi } from '../../lib/endpoints';
import { STATUSES } from '../../lib/roles';
import Button from '../ui/Button';
import Dialog from '../ui/Dialog';
import { Alert, SelectField, TextField } from '../ui/FormField';

const EMPTY = {
  name: '',
  email: '',
  contact_number: '',
  password: '',
  password_confirmation: '',
  restaurant_id: '',
  status: STATUSES.approved,
};

/** Mirrors StoreRestaurantOwnerRequest::STATUSES. Laravel re-validates the choice. */
const STATUS_OPTIONS = [
  { value: STATUSES.approved, label: 'Active: can log in right away' },
  { value: STATUSES.suspended, label: 'Inactive: cannot log in until reactivated' },
];

// No look-alike characters (0/O, 1/l/I), so the password is easy to read out to the owner.
const PASSWORD_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%*?';
const PASSWORD_LENGTH = 14;

/** A random temporary password from the browser's cryptographic RNG (rejection-sampled, so unbiased). */
function generatePassword() {
  const limit = 256 - (256 % PASSWORD_ALPHABET.length);
  let password = '';
  while (password.length < PASSWORD_LENGTH) {
    for (const byte of crypto.getRandomValues(new Uint8Array(PASSWORD_LENGTH * 2))) {
      if (byte < limit && password.length < PASSWORD_LENGTH) password += PASSWORD_ALPHABET[byte % PASSWORD_ALPHABET.length];
    }
  }
  return password;
}

/**
 * Creates a restaurant owner account and links it to a restaurant that already exists in
 * Restaurant Management. No restaurant record is created here, and each restaurant can
 * only have one owner.
 */
export default function CreateOwnerDialog({ onClose, onCreated }) {
  const { notify } = useNotice();
  const { data, error: loadError } = useApiData('/api/admin/restaurants/assignable');
  const [form, setForm] = useState(EMPTY);
  const [fieldErrors, setFieldErrors] = useState({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [generated, setGenerated] = useState('');
  const [copied, setCopied] = useState(false);

  const restaurants = data?.data ?? [];
  const noneAssignable = Boolean(data) && restaurants.length === 0;
  const field = (name) => ({
    value: form[name],
    error: fieldErrors[name],
    onChange: (event) => {
      const { value } = event.target;
      setForm((current) => ({ ...current, [name]: value }));
      if (name === 'password' || name === 'password_confirmation') setGenerated('');
    },
  });

  function applyGeneratedPassword() {
    const password = generatePassword();
    setForm((current) => ({ ...current, password, password_confirmation: password }));
    setGenerated(password);
    setCopied(false);
  }

  async function copyGenerated() {
    try {
      await navigator.clipboard.writeText(generated);
      setCopied(true);
    } catch {
      setCopied(false);
    }
  }

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError('');
    setFieldErrors({});
    try {
      const response = await adminApi.createOwnerAccount({
        ...form,
        restaurant_id: form.restaurant_id ? Number(form.restaurant_id) : null,
      });
      notify(response.message, 'success');
      onCreated(response.data);
    } catch (requestError) {
      const { message, fieldErrors: errors } = describeApiError(requestError);
      setError(message);
      setFieldErrors(errors);
      setBusy(false);
    }
  }

  return (
    <Dialog
      open
      onClose={onClose}
      busy={busy}
      className="max-w-lg"
      title="Add a restaurant owner"
      description="Link the owner to a restaurant you've already added, so no duplicate listing is created. The owner signs in with the details you set here."
      footer={
        <>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button type="submit" form="create-owner-form" disabled={busy || noneAssignable}>
            {busy ? 'Creating…' : 'Create account'}
          </Button>
        </>
      }
    >
      <form id="create-owner-form" onSubmit={submit} className="space-y-4" noValidate>
        {error && <Alert>{error}</Alert>}
        <TextField label="Owner's full name" autoComplete="off" maxLength={255} {...field('name')} />
        <TextField label="Email address" type="email" autoComplete="off" maxLength={255} {...field('email')} />
        <TextField label="Contact number" type="tel" placeholder="0917 123 4567" {...field('contact_number')} />

        <div>
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField label="Temporary password" type="password" autoComplete="new-password" hint="At least 8 characters." {...field('password')} />
            <TextField label="Confirm password" type="password" autoComplete="new-password" {...field('password_confirmation')} />
          </div>
          <button type="button" onClick={applyGeneratedPassword} className="mt-2 text-[13px] font-semibold text-forest hover:underline">
            Generate a secure password
          </button>
          {generated && (
            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border border-line bg-canvas px-3 py-2 text-[13px]">
              <code className="font-mono text-sm break-all text-ink">{generated}</code>
              <button type="button" onClick={copyGenerated} className="font-semibold text-forest hover:underline">
                {copied ? 'Copied' : 'Copy'}
              </button>
              <span className="basis-full text-muted">Share it with the owner privately. It won't be shown again.</span>
            </div>
          )}
        </div>

        <SelectField
          label="Assign Existing Restaurant"
          placeholder={data ? 'Choose a restaurant' : 'Loading restaurants…'}
          disabled={!data || noneAssignable}
          options={restaurants.map((restaurant) => ({
            value: restaurant.id,
            label: `${restaurant.name} · ${restaurant.municipality_label}${restaurant.status === 'active' ? '' : ` (${restaurant.status_label})`}`,
          }))}
          hint={
            loadError
              ? describeApiError(loadError).message
              : noneAssignable
                ? 'Every restaurant already has an owner. Add the restaurant under Restaurant Management first.'
                : 'Only restaurants without an owner are listed. Each restaurant can have one owner.'
          }
          {...field('restaurant_id')}
        />
        {noneAssignable && (
          <Link to="/admin/restaurants/new" className="inline-block text-[13px] font-semibold text-forest hover:underline">
            + Add a restaurant
          </Link>
        )}

        <SelectField
          label="Account Status"
          options={STATUS_OPTIONS}
          hint={
            form.status === STATUSES.suspended
              ? 'While the account is inactive, its restaurant is also hidden from customers. Reactivate it from this list.'
              : 'The owner can log in and manage the assigned restaurant immediately.'
          }
          {...field('status')}
        />
      </form>
    </Dialog>
  );
}
