import { useState } from 'react';
import { Link } from 'react-router';
import Button from '../components/ui/Button';
import Card, { CardTitle } from '../components/ui/Card';
import { Alert, TextField } from '../components/ui/FormField';
import { PageHeader } from '../components/ui/PageStates';
import PasswordStrength from '../components/ui/PasswordStrength';
import { useAuth } from '../context/AuthContext';
import { useNotice } from '../context/NoticeContext';
import { describeApiError } from '../lib/api';
import { accountApi } from '../lib/endpoints';
import { PERSONALIZATION_PATH, ROLES } from '../lib/roles';

function useForm(initial) {
  const [values, setValues] = useState(initial);
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSaving, setIsSaving] = useState(false);

  const field = (name) => ({
    name,
    value: values[name],
    error: errors[name],
    onChange: (event) => setValues((current) => ({ ...current, [name]: event.target.value })),
  });

  async function submit(request, onSuccess) {
    setIsSaving(true);
    setErrors({});
    setFormError('');
    try {
      await onSuccess(await request(values));
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
    } finally {
      setIsSaving(false);
    }
  }

  return { values, setValues, field, submit, formError, isSaving };
}

/** Customers' and restaurant owners' own account details and password. */
export default function AccountSettings() {
  const { user, updateUser } = useAuth();
  const { notify } = useNotice();
  const profile = useForm({ name: user.name, email: user.email, contact_number: user.contact_number ?? '' });
  const password = useForm({ current_password: '', password: '', password_confirmation: '' });

  return (
    <>
      <PageHeader title="Account settings" subtitle="Update your name, email address and password." />

      <div className="mt-7 grid max-w-5xl gap-6 lg:grid-cols-2">
        <Card as="section" className="p-5 sm:p-6">
          <CardTitle>Account details</CardTitle>
          <form
            noValidate
            className="mt-5 space-y-4"
            onSubmit={(event) => {
              event.preventDefault();
              profile.submit(
                (values) => accountApi.updateProfile({ ...values, contact_number: values.contact_number || null }),
                (response) => {
                  updateUser(response.data);
                  notify(response.message, 'success');
                },
              );
            }}
          >
            {profile.formError && <Alert>{profile.formError}</Alert>}
            <TextField label="Full name" autoComplete="name" required {...profile.field('name')} />
            <TextField label="Email address" type="email" autoComplete="email" required {...profile.field('email')} />
            <TextField label="Contact number (optional)" type="tel" autoComplete="tel" {...profile.field('contact_number')} />
            <Button type="submit" disabled={profile.isSaving}>
              {profile.isSaving ? 'Saving…' : 'Save details'}
            </Button>
          </form>
        </Card>

        <Card as="section" className="p-5 sm:p-6">
          <CardTitle>Change password</CardTitle>
          <form
            noValidate
            className="mt-5 space-y-4"
            onSubmit={(event) => {
              event.preventDefault();
              password.submit(accountApi.updatePassword, (response) => {
                password.setValues({ current_password: '', password: '', password_confirmation: '' });
                notify(response.message, 'success');
              });
            }}
          >
            {password.formError && <Alert>{password.formError}</Alert>}
            <TextField label="Current password" type="password" autoComplete="current-password" required {...password.field('current_password')} />
            <TextField label="New password" type="password" autoComplete="new-password" required {...password.field('password')} />
            <PasswordStrength password={password.values.password} email={user.email} />
            <TextField label="Confirm new password" type="password" autoComplete="new-password" required {...password.field('password_confirmation')} />
            <Button type="submit" disabled={password.isSaving}>
              {password.isSaving ? 'Changing…' : 'Change password'}
            </Button>
          </form>
        </Card>

        {user.role === ROLES.customer && (
          <Card className="p-5 sm:p-6 lg:col-span-2">
            <CardTitle as="h2">Food preferences</CardTitle>
            <p className="mt-2 text-sm text-muted">Your categories, budget, municipality and dish preferences decide your recommendations.</p>
            <Button as={Link} to={PERSONALIZATION_PATH} variant="outline" className="mt-4">
              Edit food preferences
            </Button>
          </Card>
        )}
      </div>
    </>
  );
}
