import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import UserMenu from '../../components/layout/UserMenu';
import BudgetOption from '../../components/personalization/BudgetOption';
import CategoryCard from '../../components/personalization/CategoryCard';
import LocationOption from '../../components/personalization/LocationOption';
import ProgressIndicator from '../../components/personalization/ProgressIndicator';
import ChipGroup from '../../components/ui/ChipGroup';
import Button from '../../components/ui/Button';
import { Alert } from '../../components/ui/FormField';
import { ArrowRightIcon, CheckIcon, SparkleIcon } from '../../components/ui/Icons';
import Logo from '../../components/ui/Logo';
import { ErrorPanel, LoadingPanel } from '../../components/ui/PageStates';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import api, { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { cachedGet, invalidateCache } from '../../lib/requestCache';
import { homePathFor, ROLES } from '../../lib/roles';

const REDIRECT_DELAY_MS = 900;

/** Client-side mirror of the Laravel rules, so obvious gaps are flagged before a request is sent. */
function validate({ categories, budgetRange }) {
  const errors = {};
  if (categories.length === 0) errors.categories = 'Please select at least one food category.';
  if (!budgetRange) errors.budget_range = 'Please select your usual food budget.';
  return errors;
}

/** Choosing no municipality is allowed: recommendations then cover the whole district. */
const ANYWHERE = { value: '', label: 'Anywhere in the district' };

/** Laravel reports array items as `categories.0`; show those under the categories section. */
function groupFieldErrors(fieldErrors) {
  return Object.entries(fieldErrors).reduce((grouped, [field, message]) => {
    const key = field.startsWith('categories') ? 'categories' : field;
    return grouped[key] ? grouped : { ...grouped, [key]: message };
  }, {});
}

function Section({ number, title, subtitle, aside, error, children, id }) {
  return (
    <section aria-labelledby={id} className="rounded-3xl bg-white/60 p-5 ring-1 ring-line sm:p-8">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex items-start gap-3.5">
          <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-forest text-sm font-bold text-white">{number}</span>
          <div>
            <h2 id={id} className="text-xl leading-tight font-bold tracking-tight text-forest sm:text-[22px]">
              {title}
            </h2>
            {subtitle && <p className="mt-1 text-sm text-muted">{subtitle}</p>}
          </div>
        </div>
        {aside}
      </div>
      {error && (
        <p role="alert" className="mt-4 text-[13px] font-medium text-danger">
          {error}
        </p>
      )}
      <div className="mt-6">{children}</div>
    </section>
  );
}

export default function Personalization() {
  const { user, updateUser } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();
  const redirectTimer = useRef(null);

  const [categories, setCategories] = useState([]);
  const [options, setOptions] = useState({ budget_ranges: [], locations: [] });
  const [loadError, setLoadError] = useState(null);
  const [isLoading, setIsLoading] = useState(true);
  const [isReturning, setIsReturning] = useState(false);

  const [selectedCategories, setSelectedCategories] = useState([]);
  const [budgetRange, setBudgetRange] = useState('');
  const [location, setLocation] = useState('');
  const [attributes, setAttributes] = useState([]);

  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSaving, setIsSaving] = useState(false);
  const [isSaved, setIsSaved] = useState(false);

  // Load the category list and any preferences already saved in MySQL.
  useEffect(() => {
    let active = true;

    // The edit form always reads the saved preferences fresh; the category list may be cached.
    Promise.all([cachedGet('/api/food-categories'), cachedGet('/api/user/preferences', { force: true })])
      .then(([categoryList, preferences]) => {
        if (!active) return;
        const { data: saved, options: choices, is_completed: completed } = preferences;

        setCategories(categoryList.data);
        setOptions(choices);
        setIsReturning(completed);

        if (saved) {
          setSelectedCategories(saved.categories.map((category) => category.id));
          setBudgetRange(saved.budget_range ?? '');
          setLocation(saved.preferred_location ?? '');
          setAttributes((saved.food_attributes ?? []).map((attribute) => attribute.value));
        }
      })
      .catch((error) => active && setLoadError(error))
      .finally(() => active && setIsLoading(false));

    return () => {
      active = false;
    };
  }, []);

  useEffect(() => () => clearTimeout(redirectTimer.current), []);

  const clearError = (field) => setErrors((current) => (current[field] ? { ...current, [field]: undefined } : current));

  function toggleCategory(id) {
    setSelectedCategories((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]));
    clearError('categories');
  }

  function selectBudget(value) {
    setBudgetRange(value);
    clearError('budget_range');
  }

  function selectLocation(value) {
    setLocation(value);
    clearError('preferred_location');
  }

  async function handleSave() {
    setFormError('');

    const clientErrors = validate({ categories: selectedCategories, budgetRange });
    if (Object.keys(clientErrors).length > 0) {
      setErrors(clientErrors);
      setFormError('Please complete the highlighted sections before saving.');
      return;
    }

    setErrors({});
    setIsSaving(true);

    try {
      const { data } = await api.post('/api/user/preferences', {
        categories: selectedCategories,
        budget_range: budgetRange,
        preferred_location: location || null,
        food_attributes: attributes,
      });

      // Only move on once Laravel confirms the record is saved and completed.
      invalidateCache('/api/user/preferences');
      updateUser({ preferences_completed: data.data.is_completed });
      setIsSaved(true);
      notify(data.message ?? 'Your food preferences have been saved.', 'success');
      redirectTimer.current = setTimeout(() => navigate(homePathFor(ROLES.customer), { replace: true }), REDIRECT_DELAY_MS);
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(groupFieldErrors(fieldErrors));
      setFormError(message);
      setIsSaving(false);
    }
  }

  const selectedCount = selectedCategories.length;
  const isBusy = isSaving || isSaved;

  return (
    <div className="min-h-screen bg-canvas">
      <header className="bg-white">
        <div className="mx-auto flex h-[76px] w-full max-w-[1200px] items-center gap-4 px-4 sm:px-8">
          <Logo to={isReturning ? '/discover' : '/personalization'} withTagline />
          <div className="ml-auto flex items-center gap-4">
            {isReturning && (
              <Link to="/discover" className="hidden text-sm font-semibold text-forest hover:underline sm:inline">
                Back to Discover
              </Link>
            )}
            <UserMenu />
          </div>
        </div>
      </header>

      <main className="mx-auto w-full max-w-[1200px] px-4 pt-8 pb-40 sm:px-8 lg:pt-12">
        <div className="relative overflow-hidden rounded-3xl bg-forest px-6 py-9 text-white sm:px-10 sm:py-11">
          <div className="pointer-events-none absolute -top-16 -right-10 size-56 rounded-full bg-lime/20" aria-hidden="true" />
          <div className="pointer-events-none absolute -right-4 -bottom-24 size-48 rounded-full bg-tangerine/30" aria-hidden="true" />
          <div className="relative max-w-2xl">
            <span className="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-3 py-1 text-xs font-semibold text-lime">
              <SparkleIcon size={12} />
              {isReturning ? 'Update preferences' : `Welcome, ${user?.name?.split(' ')[0] ?? 'foodie'}`}
            </span>
            <h1 className="mt-4 text-[28px] leading-tight font-bold tracking-tight sm:text-[36px]">
              {isReturning ? 'Update your food preferences' : 'Let’s personalize your food experience!'}
            </h1>
            <p className="mt-3 text-base text-white/80 sm:text-lg">
              Tell us what you love to eat so DineAI can understand your food preferences.
            </p>
          </div>
          <div className="relative mt-7 rounded-2xl bg-white p-4 sm:inline-block sm:min-w-[340px]">
            <ProgressIndicator step={1} total={1} label="Food Preferences" />
          </div>
        </div>

        {isLoading ? (
          <LoadingPanel />
        ) : loadError ? (
          <div className="mt-8">
            <ErrorPanel error={loadError} />
          </div>
        ) : (
          <div className="mt-8 space-y-6">
            {formError && <Alert>{formError}</Alert>}

            <Section
              id="categories-heading"
              number={1}
              title="Select your food categories"
              subtitle="Pick as many as you like. Tap a card again to remove it."
              error={errors.categories}
              aside={
                <span
                  className={cn(
                    'rounded-full px-3 py-1 text-[13px] font-semibold',
                    selectedCount > 0 ? 'bg-lime text-forest' : 'bg-mint text-muted',
                  )}
                  aria-live="polite"
                >
                  {selectedCount} selected
                </span>
              }
            >
              <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4 lg:grid-cols-4">
                {categories.map((category) => (
                  <CategoryCard
                    key={category.id}
                    category={category}
                    selected={selectedCategories.includes(category.id)}
                    onToggle={toggleCategory}
                  />
                ))}
              </div>
            </Section>

            <Section id="budget-heading" number={2} title="How much do you usually spend on food?" subtitle="Choose one budget range per meal." error={errors.budget_range}>
              <div role="radiogroup" aria-labelledby="budget-heading" className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                {options.budget_ranges.map((option) => (
                  <BudgetOption key={option.value} option={option} selected={budgetRange === option.value} onSelect={selectBudget} />
                ))}
              </div>
            </Section>

            <Section
              id="location-heading"
              number={3}
              title="Where do you usually look for food?"
              subtitle="Optional. Restaurants in or near this municipality rank higher. Choose “Anywhere” to skip."
              error={errors.preferred_location}
            >
              <div role="radiogroup" aria-labelledby="location-heading" className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {[...options.locations, ANYWHERE].map((option) => (
                  <LocationOption key={option.value || 'anywhere'} option={option} selected={location === option.value} onSelect={selectLocation} />
                ))}
              </div>
            </Section>

            <Section
              id="attributes-heading"
              number={4}
              title="Any dish preferences?"
              subtitle="Optional. Dishes tagged with these are matched first. You can skip this."
              error={errors.food_attributes}
            >
              <ChipGroup options={options.food_attributes ?? []} value={attributes} onChange={setAttributes} />
            </Section>
          </div>
        )}
      </main>

      {!isLoading && !loadError && (
        <div className="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-white/95 backdrop-blur">
          <div className="mx-auto flex w-full max-w-[1200px] flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-8">
            <p className="text-sm text-muted" aria-live="polite">
              {isSaved ? (
                <span className="inline-flex items-center gap-1.5 font-semibold text-forest">
                  <CheckIcon size={16} /> Preferences saved! Taking you to Discover…
                </span>
              ) : (
                <>
                  <strong className="text-ink">{selectedCount}</strong> {selectedCount === 1 ? 'category' : 'categories'} ·{' '}
                  {options.budget_ranges.find((option) => option.value === budgetRange)?.label ?? 'No budget'} ·{' '}
                  {options.locations.find((option) => option.value === location)?.label ?? 'Anywhere'}
                </>
              )}
            </p>
            <Button size="lg" onClick={handleSave} disabled={isBusy} className="w-full sm:w-auto">
              {isSaved ? (
                <>
                  <CheckIcon size={16} /> Saved
                </>
              ) : isSaving ? (
                <>
                  <span className="size-4 animate-spin rounded-full border-2 border-white/40 border-t-white" aria-hidden="true" />
                  Saving…
                </>
              ) : (
                <>
                  Save My Preferences <ArrowRightIcon size={16} />
                </>
              )}
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}
