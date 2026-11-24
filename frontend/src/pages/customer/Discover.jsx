import { useState } from 'react';
import { Link, useNavigate } from 'react-router';
import DishRecommendationCard from '../../components/restaurant/DishRecommendationCard';
import RecommendationCard from '../../components/restaurant/RecommendationCard';
import Button from '../../components/ui/Button';
import EmptyState from '../../components/ui/EmptyState';
import { ArrowRightIcon, MapPinIcon, SparkleIcon, UtensilsIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel } from '../../components/ui/PageStates';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { cn } from '../../lib/cn';
import { LEARNED_PREFERENCES_PATH, PERSONALIZATION_PATH, firstName } from '../../lib/roles';

/** Decorative emoji for the seeded categories; categories added later get a plate. */
const CATEGORY_EMOJI = {
  'filipino-food': '🍲',
  chicken: '🍗',
  seafood: '🦐',
  pork: '🥓',
  beef: '🥩',
  'noodles-and-pasta': '🍜',
  'rice-meals': '🍛',
  vegetables: '🥗',
  'healthy-food': '🥑',
  desserts: '🍧',
  snacks: '🍟',
  'cafe-and-drinks': '☕',
};

function greetingForHour(hour) {
  if (hour < 12) return 'Good morning';
  if (hour < 18) return 'Good afternoon';
  return 'Good evening';
}

function FilterSelect({ label, options, value, onChange, placeholder, className }) {
  return (
    <select
      aria-label={label}
      value={value}
      onChange={(event) => onChange(event.target.value)}
      className={cn('h-11 appearance-none rounded-md bg-white px-4 text-[13px] text-ink focus:outline-none', className)}
    >
      <option value="">{placeholder}</option>
      {options.map((option) => (
        <option key={option.value} value={option.value}>
          {option.label}
        </option>
      ))}
    </select>
  );
}

function PreferenceSummary({ preferences, interests }) {
  if (!preferences) return null;
  const parts = [
    preferences.categories.map((category) => category.name).join(', '),
    preferences.budget_range_label,
    preferences.preferred_location_label ?? 'Anywhere in the district',
    ...preferences.food_attributes.map((attribute) => attribute.label),
  ].filter(Boolean);

  return (
    <p className="mt-1.5 text-[15px] text-muted">
      Based on your preferences: <span className="text-ink">{parts.join(' · ')}</span>.{' '}
      <Link to={PERSONALIZATION_PATH} className="tap-target font-semibold text-forest hover:underline">
        Edit preferences
      </Link>
      {interests?.length > 0 && (
        <span className="mt-1 block">
          And what you’ve been exploring lately: <span className="text-ink">{interests.map((interest) => interest.name).join(' · ')}</span>.{' '}
          <Link to={LEARNED_PREFERENCES_PATH} className="tap-target font-semibold text-forest hover:underline">
            See what DineAI learned
          </Link>
        </span>
      )}
    </p>
  );
}

/**
 * Says when learned interests or similar customers' tastes adjusted the order (additive
 * `meta.personalization` from the API), or that learning is paused and the picks use only
 * the saved preferences, with a link to review, resume or reset.
 */
function PersonalizationNote({ personalization, hasInterests }) {
  if (!personalization) return null;
  const { learned_interests_used: learned, collaborative_used: collaborative, learning_paused: paused } = personalization;

  if (paused) {
    return (
      <p className="mt-1 text-[13px] text-muted">
        Learning is paused, so these picks use only your saved food preferences.{' '}
        <Link to={LEARNED_PREFERENCES_PATH} className="font-semibold text-forest hover:underline">
          Manage learning
        </Link>
      </p>
    );
  }

  if (!learned && !collaborative) return null;
  // The interests line in PreferenceSummary already links to the learned page.
  if (hasInterests && !collaborative) return null;

  const sources = [learned && 'what you’ve been exploring lately', collaborative && 'customers with similar tastes'].filter(Boolean).join(' and ');

  return (
    <p className="mt-1 text-[13px] text-muted">
      The order is also fine-tuned by {sources}.{' '}
      <Link to={LEARNED_PREFERENCES_PATH} className="font-semibold text-forest hover:underline">
        See what DineAI learned
      </Link>
    </p>
  );
}

export default function Discover() {
  const { user } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();
  const [location, setLocation] = useState(null);
  const [isLocating, setIsLocating] = useState(false);
  const { data, error, isLoading } = useApiData('/api/customer/discover', location ?? {});
  const [search, setSearch] = useState('');
  const [budget, setBudget] = useState('');
  const [municipality, setMunicipality] = useState('');

  function handleSearch(event) {
    event.preventDefault();
    const params = new URLSearchParams(Object.entries({ search: search.trim(), budget, municipality }).filter(([, value]) => value));
    navigate(`/restaurants${params.size ? `?${params}` : ''}`);
  }

  function locateMe() {
    if (!navigator.geolocation) {
      notify('Your browser can’t share its location.');
      return;
    }
    setIsLocating(true);
    navigator.geolocation.getCurrentPosition(
      ({ coords }) => {
        setLocation({ latitude: coords.latitude.toFixed(5), longitude: coords.longitude.toFixed(5) });
        setIsLocating(false);
      },
      () => {
        notify('Location access was denied, so your preferred municipality is used instead.');
        setIsLocating(false);
      },
      { enableHighAccuracy: false, timeout: 10000 },
    );
  }

  const recommendations = data?.recommendations ?? [];
  const dishRecommendations = data?.dish_recommendations ?? [];

  return (
    <>
      <section>
        <h1 className="text-[28px] leading-tight font-bold tracking-tight sm:text-[30px]">
          {greetingForHour(new Date().getHours())}, {firstName(user.name)}!
        </h1>
        <p className="mt-1.5 text-base text-muted sm:text-lg">Find your next favorite meal around Oriental Mindoro’s 2nd District.</p>
      </section>

      <form onSubmit={handleSearch} className="mt-7 flex flex-col gap-4 rounded-2xl bg-forest p-5 sm:p-6 xl:flex-row xl:items-start xl:justify-between xl:py-[18px]">
        <h2 className="text-lg font-semibold text-white xl:pt-2">What are you craving today?</h2>
        <div className="grid gap-3 sm:grid-cols-2 xl:mr-[72px] xl:flex xl:gap-[14px]">
          <input
            type="search"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder="Search dishes or restaurants"
            aria-label="Search dishes or restaurants"
            className="h-11 rounded-md bg-white px-4 text-[13px] placeholder:text-muted focus:outline-none sm:col-span-2 xl:w-[270px]"
          />
          <FilterSelect label="Budget" placeholder="Any budget" options={data?.options.budget_ranges ?? []} value={budget} onChange={setBudget} className="xl:w-[160px]" />
          <FilterSelect label="Municipality" placeholder="Any municipality" options={data?.options.locations ?? []} value={municipality} onChange={setMunicipality} className="xl:w-[174px]" />
          <button type="submit" className="h-[42px] rounded-md bg-lime text-sm font-semibold text-forest transition-colors hover:bg-lime-deep sm:col-span-2 xl:w-[150px] xl:self-center">
            Find food
          </button>
        </div>
      </form>

      {isLoading && !data && <LoadingPanel />}
      {error && !data && (
        <div className="mt-8">
          <ErrorPanel error={error} />
        </div>
      )}

      {data && (
        <>
          <section className="mt-10">
            <div className="flex flex-wrap items-end justify-between gap-3">
              <h2 className="text-2xl font-bold tracking-tight">Browse by category</h2>
              <Link to="/restaurants" className="inline-flex items-center gap-1 text-sm font-semibold text-forest hover:underline tap-target">
                All restaurants <ArrowRightIcon size={13} />
              </Link>
            </div>
            <div className="mt-[18px] grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6 lg:gap-5">
              {data.categories.map((category) => (
                <Link
                  key={category.slug}
                  to={`/restaurants?category=${encodeURIComponent(category.slug)}`}
                  className="flex h-[86px] items-center gap-4 rounded-xl border border-transparent bg-white px-4 text-left text-[15px] font-medium transition-colors hover:border-line"
                >
                  <span className="text-[26px]" aria-hidden="true">
                    {CATEGORY_EMOJI[category.slug] ?? '🍽️'}
                  </span>
                  <span>
                    {category.name}
                    <span className="block text-[12px] font-normal text-muted">
                      {category.restaurants_count} {category.restaurants_count === 1 ? 'restaurant' : 'restaurants'}
                    </span>
                  </span>
                </Link>
              ))}
            </div>
          </section>

          <section className={cn('mt-9 transition-opacity', isLoading && 'opacity-60')}>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <h2 className="text-2xl font-bold tracking-tight">Picked for your preferences</h2>
              <Button size="sm" variant="outline" onClick={locateMe} disabled={isLocating}>
                <MapPinIcon size={14} />
                {isLocating ? 'Locating…' : data.meta.used_device_location ? 'Using your location' : 'Use my location'}
              </Button>
            </div>
            <PreferenceSummary preferences={data.preferences} interests={data.meta.interest_categories} />
            <PersonalizationNote personalization={data.meta.personalization} hasInterests={data.meta.interest_categories?.length > 0} />
            {data.meta.device_location_ignored && (
              <p className="mt-2 text-[13px] text-tangerine">Your location is outside the 2nd District, so distances use your preferred municipality.</p>
            )}

            {recommendations.length === 0 ? (
              <EmptyState
                className="mt-6"
                icon={UtensilsIcon}
                title={data.meta.listed_restaurants === 0 ? 'No restaurants are listed yet' : 'Nothing fits your preferences yet'}
                message={
                  data.meta.listed_restaurants === 0
                    ? 'Restaurants appear here once they are added and approved on DineAI.'
                    : 'No listed restaurant has an available dish within your budget right now. Try widening your budget or adding more food categories.'
                }
                action={
                  <Button as={Link} to={data.meta.listed_restaurants === 0 ? '/explore' : PERSONALIZATION_PATH} variant="outline">
                    {data.meta.listed_restaurants === 0 ? 'Open the map' : 'Edit preferences'}
                  </Button>
                }
              />
            ) : (
              <div className="mt-[22px] grid gap-6 sm:grid-cols-2 lg:grid-cols-3 lg:gap-[30px] xl:max-w-[1260px]">
                {recommendations.map((recommendation) => (
                  <RecommendationCard key={recommendation.restaurant.id} recommendation={recommendation} />
                ))}
              </div>
            )}

          </section>

          {dishRecommendations.length > 0 && (
            <section className={cn('mt-10 transition-opacity', isLoading && 'opacity-60')}>
              <h2 className="text-2xl font-bold tracking-tight">Dishes picked for you</h2>
              <p className="mt-1.5 text-[15px] text-muted">Specific dishes within your budget that match your favorite categories, what you’ve been exploring lately, and your dish preferences.</p>
              <div className="mt-[22px] grid grid-cols-1 gap-5 min-[480px]:grid-cols-2 lg:grid-cols-4 xl:max-w-[1260px]">
                {dishRecommendations.map((recommendation) => (
                  <DishRecommendationCard key={recommendation.dish.id} recommendation={recommendation} />
                ))}
              </div>
            </section>
          )}

          <details className="mt-8 max-w-3xl rounded-xl bg-white px-4 py-3 text-[13px] text-muted">
            <summary className="cursor-pointer font-semibold text-forest">How is the match calculated?</summary>
            <p className="mt-2">
              <span className="font-semibold text-ink">Restaurants:</span> the match compares your saved preferences with each restaurant’s categories,
              dishes and location: food categories (40 points), budget fit (25), distance from your municipality or location (20), dish preferences (10),
              and similarity to restaurants you saved or rated highly (10).
            </p>
            <p className="mt-2">
              <span className="font-semibold text-ink">Dishes:</span> only available dishes within your budget that fit at least one of your food
              preferences are picked. Each is scored on its food category (45 points), dish preferences such as spicy or vegetarian (20), the
              restaurant’s distance (20), and similarity to restaurants you saved or rated highly (15). At most two dishes come from one restaurant,
              and at most three from one food category while dishes from your other categories also fit.
            </p>
            <p className="mt-2">
              Only the factors you set are counted, then scaled to 100%. Ratings and how often dishes are opened affect the order, not the match.
              Restaurants without ratings are never excluded.
            </p>
            <p className="mt-2">
              <span className="font-semibold text-ink">What you do counts too:</span> DineAI learns from what you search, open and save. The food
              categories you’ve been exploring most (up to three, beyond the ones you saved) count as preferred categories, and their dishes can
              be priced like the ones you opened, even above your saved budget (a bilao or package is usually shared). Learned interests also
              move picks up, and once there is enough activity across DineAI, so can what customers with similar tastes liked, without ever
              revealing who those customers are. You can review, pause or reset what DineAI learned on{' '}
              <Link to={LEARNED_PREFERENCES_PATH} className="font-semibold text-forest hover:underline">
                What DineAI learned
              </Link>
              .
            </p>
          </details>
        </>
      )}

      <Link
        to="/chatbot"
        className="fixed right-4 bottom-[calc(var(--app-bottom-inset)_+_1.25rem)] z-30 inline-flex h-[52px] items-center gap-3 rounded-full bg-forest px-7 text-base font-semibold text-white shadow-lg shadow-forest/25 transition-colors hover:bg-forest-deep sm:right-8 lg:right-16 lg:bottom-[42px] lg:h-[58px] lg:px-9 lg:text-[17px]"
      >
        <SparkleIcon size={18} />
        Ask DineAI
      </Link>
    </>
  );
}
