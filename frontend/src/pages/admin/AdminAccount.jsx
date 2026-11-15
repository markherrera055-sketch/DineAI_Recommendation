import { useState } from 'react';
import Button from '../../components/ui/Button';
import Card, { CardTitle } from '../../components/ui/Card';
import { Alert, TextField } from '../../components/ui/FormField';
import { PageHeader } from '../../components/ui/PageStates';
import PasswordStrength from '../../components/ui/PasswordStrength';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import api, { describeApiError } from '../../lib/api';

/**
 * The only place the system administrator account can be edited.
 * Laravel requires the current password for every change.
 */
export default function AdminAccount() {
  const { user, updateUser } = useAuth();
  const { notify } = useNotice();
  const [form, setForm] = useState({ name: user.name, email: user.email, current_password: '', password: '', password_confirmation: '' });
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

    try {
      const { data } = await api.put('/api/admin/account', form);
      updateUser(data.data);
      setForm((current) => ({ ...current, name: data.data.name, email: data.data.email, current_password: '', password: '', password_confirmation: '' }));
      notify(data.message, 'success');
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
    } finally {
      setIsSaving(false);
    }
  }

  return (
    <>
      <PageHeader title="Account Settings" subtitle="DineAI has a single system administrator account. Only you can change it, here." />

      <Card as="section" className="mt-7 max-w-2xl p-5 sm:p-6">
        <CardTitle>Administrator account</CardTitle>

        <form onSubmit={handleSubmit} noValidate className="mt-6 space-y-5">
          {formError && <Alert>{formError}</Alert>}

          <TextField label="Full name" autoComplete="name" required {...field('name')} />
          <TextField label="Email address" type="email" autoComplete="email" required {...field('email')} />

          <fieldset className="space-y-5 rounded-xl border border-line p-4">
            <legend className="px-1.5 text-sm font-bold text-forest">Change password (optional)</legend>
            <div className="grid gap-5 sm:grid-cols-2">
              <TextField label="New password" type="password" autoComplete="new-password" placeholder="At least 12 characters" {...field('password')} />
              <TextField label="Confirm new password" type="password" autoComplete="new-password" {...field('password_confirmation')} />
            </div>
            {form.password && <PasswordStrength password={form.password} email={form.email} />}
          </fieldset>

          <TextField
            label="Current password"
            type="password"
            autoComplete="current-password"
            hint="Required to save any change."
            required
            {...field('current_password')}
          />

          <Button type="submit" disabled={isSaving}>
            {isSaving ? 'Saving…' : 'Save changes'}
          </Button>
        </form>
      </Card>
    </>
  );
}
