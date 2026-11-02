import { useState } from 'react';
import { Link } from 'react-router';
import Badge, { SampleTag } from '../../components/ui/Badge';
import { ArrowRightIcon, SparkleIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel } from '../../components/ui/PageStates';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { useSampleData } from '../../hooks/useSampleData';
import { cn } from '../../lib/cn';
import { firstName } from '../../lib/roles';

const CARD_TONES = {
  orange: 'bg-tangerine',
  mint: 'bg-mint',
  mango: 'bg-mango',
};

function greetingForHour(hour) {
  if (hour < 12) return 'Good morning';
  if (hour < 18) return 'Good afternoon';
  return 'Good evening';
}

function PrefixedSelect({ prefix, options, value, onChange, className }) {
  return (
    <select
      aria-label={prefix}
      value={value}
      onChange={(event) => onChange(event.target.value)}
      className={cn('h-11 appearance-none rounded-md bg-white px-4 text-[13px] text-ink focus:outline-none', className)}
    >
      {options.map((option) => (
        <option key={option} value={option}>
          {prefix}: {option}
        </option>
      ))}
    </select>
  );
}

function RecommendationCard({ item }) {
  return (
    <article className="flex flex-col rounded-2xl bg-white p-4 pb-5">
      <div className={cn('flex h-[142px] items-center justify-center rounded-xl text-[40px]', CARD_TONES[item.tone])} aria-hidden="true">
        {item.emoji}
      </div>
      <div className="px-0.5 pt-[18px]">
        <Badge>{item.match}% match</Badge>
        <h3 className="mt-3 text-[19px] font-bold tracking-tight">{item.dish}</h3>
        <p className="mt-1.5 text-[13px] text-muted">
          {item.location} • {item.cuisine}
        </p>
        <div className="mt-4 flex items-center justify-between gap-4">
          <p className="text-[17px] font-bold text-forest">{item.price_range}</p>
          <Link to={`/restaurants/${item.restaurant_id}`} className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline sm:mr-5">
            View details <ArrowRightIcon size={13} />
          </Link>
        </div>
      </div>
    </article>
  );
}

export default function Discover() {
  const { user } = useAuth();
  const { notifyPreview } = useNotice();
  const { data, error, isLoading } = useSampleData('/api/customer/discover');
  const [search, setSearch] = useState('');
  const [budget, setBudget] = useState('Any');
  const [location, setLocation] = useState('Nearby');

  function handleSearch(event) {
    event.preventDefault();
    notifyPreview('Food search and filtering');
  }

  return (
    <>
      <section>
        <h1 className="text-[28px] leading-tight font-bold tracking-tight sm:text-[30px]">
          {greetingForHour(new Date().getHours())}, {firstName(user.name)}!
        </h1>
        <p className="mt-1.5 text-base text-muted sm:text-lg">Find your next favorite meal around Oriental Mindoro.</p>
      </section>

      <form
        onSubmit={handleSearch}
        className="mt-7 flex flex-col gap-4 rounded-2xl bg-forest p-5 sm:p-6 xl:flex-row xl:items-start xl:justify-between xl:py-[18px]"
      >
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
          <PrefixedSelect prefix="Budget" options={data?.budgets ?? ['Any']} value={budget} onChange={setBudget} className="xl:w-[160px]" />
          <PrefixedSelect prefix="Location" options={data?.locations ?? ['Nearby']} value={location} onChange={setLocation} className="xl:w-[174px]" />
          <button
            type="submit"
            className="h-[42px] rounded-md bg-lime text-sm font-semibold text-forest transition-colors hover:bg-lime-deep sm:col-span-2 xl:w-[150px] xl:self-center"
          >
            Find food
          </button>
        </div>
      </form>

      {isLoading && <LoadingPanel />}
      {error && <ErrorPanel error={error} />}

      {data && (
        <>
          <section className="mt-10">
            <h2 className="text-2xl font-bold tracking-tight">Browse by category</h2>
            <div className="mt-[18px] grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6 lg:gap-5">
              {data.categories.map((category) => (
                <button
                  key={category.slug}
                  type="button"
                  onClick={() => notifyPreview(`The ${category.name} category`)}
                  className="flex h-[86px] items-center gap-4 rounded-xl border border-transparent bg-white px-4 text-left text-[15px] font-medium transition-colors hover:border-line"
                >
                  <span className="text-[26px]" aria-hidden="true">
                    {category.emoji}
                  </span>
                  {category.name}
                </button>
              ))}
            </div>
          </section>

          <section className="mt-9">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
              <h2 className="text-2xl font-bold tracking-tight">Picked for your preferences</h2>
              <SampleTag />
            </div>
            <p className="mt-1.5 text-[15px] text-muted">Based on your budget, food interests, and nearby locations.</p>
            <div className="mt-[22px] grid gap-6 sm:grid-cols-2 lg:grid-cols-3 lg:gap-[30px] xl:max-w-[1260px]">
              {data.recommendations.map((item) => (
                <RecommendationCard key={item.restaurant_id} item={item} />
              ))}
            </div>
          </section>
        </>
      )}

      <Link
        to="/chatbot"
        className="fixed right-4 bottom-5 z-30 inline-flex h-[52px] items-center gap-3 rounded-full bg-forest px-7 text-base font-semibold text-white shadow-lg shadow-forest/25 transition-colors hover:bg-forest-deep sm:right-8 lg:right-16 lg:bottom-[42px] lg:h-[58px] lg:px-9 lg:text-[17px]"
      >
        <SparkleIcon size={18} />
        Ask DineAI
      </Link>
    </>
  );
}
