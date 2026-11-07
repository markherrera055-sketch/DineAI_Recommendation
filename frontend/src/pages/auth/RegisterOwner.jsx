import { useState } from 'react';
import { Link, useNavigate } from 'react-router';
import AccountTypeSwitch from '../../components/auth/AccountTypeSwitch';
import AuthLayout from '../../components/layout/AuthLayout';
import Button from '../../components/ui/Button';
import { Alert, SelectField, TextAreaField, TextField } from '../../components/ui/FormField';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { SECOND_DISTRICT_MUNICIPALITIES } from '../../lib/municipalities';
import { ACCOUNT_STATUS_PATH } from '../../lib/roles';

const EMPTY_FORM = {
  name: '',
  email: '',
  contact_number: '',
  password: '',
  password_confirmation: '',
  restaurant_name: '',
  restaurant_description: '',
  restaurant_address: '',
  municipality: '',
  restaurant_contact_number: '',
};

function FormSection({ title, description, children }) {
  return (
    <fieldset className="space-y-5 rounded-xl border border-line p-4 sm:p-5">
      <legend className="px-1.5 text-sm font-bold text-forest">{title}</legend>
      {description && <p className="-mt-2 text-[13px] text-muted">{description}</p>}
      {children}
    </fieldset>
  );
}

/**
 * Restaurant owner registration. The account is created as pending; an administrator
 * must approve it before the restaurant dashboard opens.
 */
export default function RegisterOwner() {
  const { register } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();

  const [form, setForm] = useState(EMPTY_FORM);
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);

  const field = (name) => ({
    name,
    value: form[name],
    error: errors[name],
    onChange: (event) => setForm((current) => ({ ...current, [name]: event.target.value })),
  });

  async function handleSubmit(event) {
    event.preventDefault();
    setIsSubmitting(true);
    setErrors({});
    setFormError('');

    try {
      const { message } = await register(form, 'restaurant-owner');
      notify(message, 'success');
      navigate(ACCOUNT_STATUS_PATH, { replace: true });
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
      setIsSubmitting(false);
    }
  }

  return (
    <AuthLayout>
      <h1 className="text-[28px] leading-tight font-bold tracking-tight">Register your restaurant</h1>
      <p className="mt-2 text-[15px] text-muted">
        Tell us about you and your restaurant. A DineAI administrator reviews every application before the restaurant dashboard is unlocked.
      </p>

      <div className="mt-7">
        <AccountTypeSwitch current="restaurant-owner" />
      </div>

      <form onSubmit={handleSubmit} noValidate className="mt-7 space-y-6">
        {formError && <Alert>{formError}</Alert>}

        <FormSection title="Owner details">
          <TextField label="Owner's full name" autoComplete="name" placeholder="Juan Dela Cruz" required {...field('name')} />
          <div className="grid gap-5 sm:grid-cols-2">
            <TextField label="Email address" type="email" autoComplete="email" placeholder="you@example.com" required {...field('email')} />
            <TextField label="Contact number" type="tel" autoComplete="tel" placeholder="0917 123 4567" required {...field('contact_number')} />
          </div>
          <div className="grid gap-5 sm:grid-cols-2">
            <TextField label="Password" type="password" autoComplete="new-password" placeholder="At least 8 characters" required {...field('password')} />
            <TextField label="Confirm password" type="password" autoComplete="new-password" placeholder="Re-enter password" required {...field('password_confirmation')} />
          </div>
        </FormSection>

        <FormSection title="Restaurant details" description="Only restaurants in Oriental Mindoro’s 2nd District can be listed.">
          <TextField label="Restaurant name" placeholder="e.g. Kusina ni Juan" required {...field('restaurant_name')} />
          <TextAreaField label="Restaurant description" placeholder="What do you serve? What makes your place special?" required {...field('restaurant_description')} />
          <TextField label="Restaurant address" autoComplete="street-address" placeholder="Street, barangay" required {...field('restaurant_address')} />
          <div className="grid gap-5 sm:grid-cols-2">
            <SelectField label="Municipality" options={SECOND_DISTRICT_MUNICIPALITIES} placeholder="Choose a municipality" required {...field('municipality')} />
            <TextField label="Restaurant contact number" type="tel" placeholder="(043) 288-1234" required {...field('restaurant_contact_number')} />
          </div>
        </FormSection>

        <Button type="submit" size="lg" block disabled={isSubmitting}>
          {isSubmitting ? 'Submitting application…' : 'Submit application'}
        </Button>
      </form>

      <p className="mt-8 text-center text-sm text-muted">
        Already applied?{' '}
        <Link to="/login" className="font-semibold text-forest hover:underline">
          Log in to check your status
        </Link>
      </p>
    </AuthLayout>
  );
}
