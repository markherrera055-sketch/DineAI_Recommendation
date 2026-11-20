import { Link } from 'react-router';
import Badge, { SampleTag } from '../components/ui/Badge';
import Button from '../components/ui/Button';
import Card from '../components/ui/Card';
import { ArrowRightIcon, CheckIcon, SparkleIcon } from '../components/ui/Icons';
import { InstallAppCallout } from '../components/pwa/InstallApp';
import Logo from '../components/ui/Logo';
import { useAuth } from '../context/AuthContext';
import { cn } from '../lib/cn';
import { homePathForUser } from '../lib/roles';

const TOWNS = ['Bansud', 'Bongabong', 'Bulalacao', 'Gloria', 'Mansalay', 'Pinamalayan', 'Roxas'];

const CATEGORIES = [
  { name: 'Noodles', emoji: '🍜' },
  { name: 'Chicken', emoji: '🍗' },
  { name: 'Rice meals', emoji: '🍚' },
  { name: 'Healthy', emoji: '🥗' },
  { name: 'Desserts', emoji: '🍰' },
  { name: 'Cafe', emoji: '☕' },
];

const FEATURES = [
  {
    emoji: '🍗',
    tone: 'bg-tangerine',
    title: 'Personalized recommendations',
    description: 'Dishes ranked by how well they match your taste, budget, and location, each with a clear match score.',
  },
  {
    emoji: '💬',
    tone: 'bg-mint',
    title: 'Ask the DineAI assistant',
    description: 'Describe what you’re craving in plain words, like “chicken around ₱150 near Bongabong,” and get suggestions from restaurant and menu data.',
  },
  {
    emoji: '🗺️',
    tone: 'bg-mango',
    title: 'Details and directions',
    description: 'Check menu highlights, prices, ratings, and location before you go, and save the places you want to try.',
  },
];

const STEPS = [
  { title: 'Create your account', description: 'Sign up as a customer, or as a restaurant owner or staff member.' },
  { title: 'Share your preferences', description: 'Set a budget and location, pick a category, or just ask DineAI.' },
  { title: 'Discover and dine', description: 'Compare matches, check the menu and map, and head to your next favorite meal.' },
];

const OWNER_BENEFITS = [
  'Track restaurant views, menu clicks, and saves',
  'See which dishes customers look at most',
  'Learn preferred categories, budgets, and locations',
  'Measure campaign ROI with a clear, transparent formula',
];

const OWNER_METRICS = [
  { label: 'Restaurant views', value: '1,284', note: '+18% this month' },
  { label: 'Menu clicks', value: '436', note: '+12% this month' },
  { label: 'Saves / favorites', value: '98', note: '+9% this month' },
  { label: 'Customer rating', value: '4.7 / 5', note: 'From 86 reviews' },
];

const PREVIEW_BARS = [38, 55, 46, 73, 62, 85, 100];

function SectionHeading({ eyebrow, title, subtitle, className }) {
  return (
    <div className={cn('max-w-2xl', className)}>
      {eyebrow && <p className="text-sm font-semibold text-tangerine">{eyebrow}</p>}
      <h2 className="mt-2 text-[28px] leading-tight font-bold tracking-tight sm:text-[34px]">{title}</h2>
      {subtitle && <p className="mt-3 text-base text-muted sm:text-lg">{subtitle}</p>}
    </div>
  );
}

function PrimaryActions({ user, className }) {
  if (user) {
    return (
      <div className={className}>
        <Button as={Link} to={homePathForUser(user)} size="lg">
          Continue to DineAI <ArrowRightIcon size={15} />
        </Button>
      </div>
    );
  }

  return (
    <div className={cn('flex flex-wrap gap-3', className)}>
      <Button as={Link} to="/register" size="lg">
        Create an account <ArrowRightIcon size={15} />
      </Button>
      <Button as={Link} to="/login" size="lg" variant="outline">
        Log in
      </Button>
    </div>
  );
}

/** Static illustration of the assistant, using the same sample content as the chatbot screen. */
function HeroPreview() {
  return (
    <div className="relative mx-auto w-full max-w-[540px] lg:mx-0 lg:ml-auto">
      <div className="rounded-[28px] bg-forest p-4 shadow-xl shadow-forest/15 sm:p-6" aria-hidden="true">
        <div className="flex items-center justify-between px-1 text-white">
          <p className="flex items-center gap-2 text-lg font-semibold">
            <SparkleIcon size={16} />
            DineAI Assistant
          </p>
          <Badge tone="lime">Preview</Badge>
        </div>

        <div className="mt-5 space-y-4 rounded-2xl bg-white p-4 sm:p-5">
          <p className="ml-auto max-w-[300px] rounded-xl bg-mint px-4 py-3 text-sm">I want chicken, around ₱150, near Bongabong.</p>
          <div className="max-w-[340px] rounded-xl bg-canvas px-4 py-3 text-sm">
            Here are a few matches within your budget:
            <div className="mt-2.5 flex flex-wrap gap-x-5 gap-y-1 text-xs font-semibold text-forest">
              <span>Chicken</span>
              <span>₱100–₱180</span>
              <span>Near Bongabong</span>
            </div>
          </div>

          {[
            { emoji: '🍗', tone: 'bg-tangerine', name: 'Chicken Inasal House', meta: 'Bongabong • Filipino • ₱120–₱180', match: 92 },
            { emoji: '🍝', tone: 'bg-mint', name: 'Pasta Corner Bongabong', meta: 'Bongabong • Pasta • ₱150–₱220', match: 88 },
          ].map((item) => (
            <div key={item.name} className="flex items-center gap-3.5 rounded-xl border border-line p-3">
              <span className={cn('flex size-14 shrink-0 items-center justify-center rounded-lg text-2xl', item.tone)}>{item.emoji}</span>
              <div className="min-w-0">
                <p className="truncate font-bold">{item.name}</p>
                <p className="truncate text-[13px] text-muted">{item.meta}</p>
              </div>
              <Badge className="ml-auto hidden sm:inline-flex">{item.match}% match</Badge>
            </div>
          ))}
        </div>
      </div>

      <div className="absolute -bottom-6 -left-6 hidden rounded-2xl border border-line bg-white px-5 py-4 shadow-lg shadow-ink/5 sm:block" aria-hidden="true">
        <p className="text-xs text-muted">Preference match</p>
        <p className="mt-1 text-[28px] leading-none font-bold text-forest">92%</p>
      </div>

      <SampleTag label="Sample preview" className="absolute -bottom-3 right-4 sm:right-6" />
    </div>
  );
}

function OwnerPreview() {
  return (
    <Card className="p-5 text-ink sm:p-6" aria-hidden="true">
      <div className="flex items-center justify-between gap-3">
        <p className="text-lg font-bold">Overview</p>
        <SampleTag />
      </div>
      <div className="mt-4 grid grid-cols-2 gap-3">
        {OWNER_METRICS.map((metric) => (
          <div key={metric.label} className="rounded-xl border border-line px-3.5 py-3">
            <p className="text-xs text-muted">{metric.label}</p>
            <p className="mt-1.5 text-xl font-bold">{metric.value}</p>
            <p className="mt-1 text-xs font-semibold text-forest">{metric.note}</p>
          </div>
        ))}
      </div>
      <div className="mt-4 rounded-xl border border-line px-4 pt-4 pb-3">
        <p className="text-sm font-semibold">Restaurant engagement</p>
        <div className="mt-3 grid h-24 grid-cols-7 items-end gap-2 border-b border-line">
          {PREVIEW_BARS.map((height, index) => (
            <div key={index} className={cn('mx-auto w-full max-w-[22px] rounded-[3px]', index === PREVIEW_BARS.length - 1 ? 'bg-forest' : 'bg-sage')} style={{ height: `${height}%` }} />
          ))}
        </div>
        <div className="mt-2 grid grid-cols-7 text-center text-[11px] text-muted">
          {['M', 'T', 'W', 'T', 'F', 'S', 'S'].map((day, index) => (
            <span key={index}>{day}</span>
          ))}
        </div>
      </div>
    </Card>
  );
}

export default function Landing() {
  // Guest actions show until the session check finishes; signed-in users then see "Open DineAI".
  const { user } = useAuth();
  const container = 'mx-auto w-full max-w-[1440px] px-4 sm:px-8 lg:px-16';

  return (
    <div className="min-h-screen bg-canvas">
      <header className="sticky top-0 z-40 border-b border-line/70 bg-white/95 pt-[env(safe-area-inset-top)] backdrop-blur">
        <div className="flex h-[76px] items-center gap-6 px-4 sm:px-8">
          <Logo to="/" withTagline className="gap-3" />
          <nav aria-label="Landing" className="ml-auto hidden items-center gap-10 text-sm lg:flex">
            <a href="#features" className="hover:text-forest">
              Features
            </a>
            <a href="#how-it-works" className="hover:text-forest">
              How it works
            </a>
            <a href="#restaurants" className="hover:text-forest">
              For restaurants
            </a>
          </nav>
          <div className="ml-auto flex items-center gap-2 lg:ml-6">
            {user ? (
              <Button as={Link} to={homePathForUser(user)} size="sm">
                Open DineAI
              </Button>
            ) : (
              <>
                <Button as={Link} to="/login" size="sm" variant="ghost" className="px-3 sm:px-4">
                  Log in
                </Button>
                <Button as={Link} to="/register" size="sm" className="px-3 sm:px-4">
                  Get started
                </Button>
              </>
            )}
          </div>
        </div>
      </header>

      <main>
        <section className={cn(container, 'grid grid-cols-1 items-center gap-14 pt-12 pb-20 lg:grid-cols-[1.05fr_1fr] lg:pt-20 lg:pb-28')}>
          <div className="min-w-0">
            <p className="inline-flex items-center gap-2 rounded-full bg-mint px-3 py-1.5 text-xs font-semibold text-forest">
              <SparkleIcon size={12} className="shrink-0" />
              Food recommendations for Oriental Mindoro’s 2nd District
            </p>
            <h1 className="mt-6 text-[40px] leading-[1.05] font-bold tracking-tight sm:text-5xl lg:text-[58px]">
              Find food that fits your <span className="text-forest">taste</span>, <span className="text-tangerine">budget</span>, and location.
            </h1>
            <p className="mt-5 max-w-xl text-lg leading-relaxed text-muted">
              DineAI suggests dishes and restaurants based on what you like, how much you want to spend, and where you are. It also helps
              local restaurants understand what their customers are looking for.
            </p>
            <PrimaryActions user={user} className="mt-8" />
            <ul className="mt-8 flex flex-wrap gap-x-6 gap-y-2 text-sm text-muted">
              {['Budget-aware picks', 'Nearby restaurants', 'No guessing on missing details'].map((point) => (
                <li key={point} className="flex items-center gap-2">
                  <CheckIcon size={15} className="text-forest" />
                  {point}
                </li>
              ))}
            </ul>
            {/* Only where the browser can install DineAI, and never once it is installed. */}
            <InstallAppCallout className="mt-8" />
          </div>
          <HeroPreview />
        </section>

        <section className="border-y border-line bg-white">
          <div className={cn(container, 'flex flex-col gap-4 py-6 md:flex-row md:items-center md:gap-8')}>
            <p className="shrink-0 text-sm font-semibold text-muted">Made for diners and restaurants in</p>
            <ul className="flex flex-wrap gap-2">
              {TOWNS.map((town) => (
                <li key={town} className="rounded-full bg-mint px-3 py-1.5 text-[13px] font-semibold text-forest">
                  {town}
                </li>
              ))}
            </ul>
          </div>
        </section>

        <section id="features" className={cn(container, 'scroll-mt-20 py-20 lg:py-24')}>
          <SectionHeading
            eyebrow="For customers"
            title="Everything you need to decide where to eat"
            subtitle="Spend less time scrolling and more time eating. DineAI brings recommendations, menus, and locations together."
          />
          <div className="mt-10 grid gap-6 md:grid-cols-3">
            {FEATURES.map((feature) => (
              <Card key={feature.title} className="p-6">
                <span className={cn('flex size-14 items-center justify-center rounded-xl text-[26px]', feature.tone)} aria-hidden="true">
                  {feature.emoji}
                </span>
                <h3 className="mt-5 text-xl font-bold tracking-tight">{feature.title}</h3>
                <p className="mt-2 text-[15px] leading-relaxed text-muted">{feature.description}</p>
              </Card>
            ))}
          </div>

          <div className="mt-10">
            <p className="text-sm font-semibold text-muted">Browse by category</p>
            <ul className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6 lg:gap-5">
              {CATEGORIES.map((category) => (
                <li key={category.name} className="flex h-[72px] items-center gap-3 rounded-xl bg-white px-4 text-[15px] font-medium">
                  <span className="text-2xl" aria-hidden="true">
                    {category.emoji}
                  </span>
                  {category.name}
                </li>
              ))}
            </ul>
          </div>
        </section>

        <section id="how-it-works" className="scroll-mt-20 bg-white py-20 lg:py-24">
          <div className={container}>
            <SectionHeading eyebrow="How it works" title="From craving to table in three steps" />
            <ol className="mt-10 grid gap-6 md:grid-cols-3">
              {STEPS.map((step, index) => (
                <li key={step.title} className="rounded-2xl bg-canvas p-6">
                  <span className="flex size-10 items-center justify-center rounded-full bg-forest text-sm font-bold text-white">{index + 1}</span>
                  <h3 className="mt-5 text-xl font-bold tracking-tight">{step.title}</h3>
                  <p className="mt-2 text-[15px] leading-relaxed text-muted">{step.description}</p>
                </li>
              ))}
            </ol>
          </div>
        </section>

        <section id="restaurants" className={cn(container, 'scroll-mt-20 py-20 lg:py-24')}>
          <div className="grid grid-cols-1 items-center gap-10 rounded-[28px] bg-forest p-6 text-white sm:p-10 lg:grid-cols-2 lg:gap-14 lg:p-14">
            <div>
              <p className="text-sm font-semibold text-lime">For restaurant owners &amp; staff</p>
              <h2 className="mt-2 text-[28px] leading-tight font-bold tracking-tight sm:text-[34px]">Understand what your customers are looking for</h2>
              <p className="mt-3 text-base text-white/80 sm:text-lg">
                A restaurant space with engagement, menu performance, and customer preference insights in one place.
              </p>
              <ul className="mt-6 space-y-3">
                {OWNER_BENEFITS.map((benefit) => (
                  <li key={benefit} className="flex items-start gap-3 text-[15px]">
                    <span className="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-lime text-forest">
                      <CheckIcon size={12} />
                    </span>
                    {benefit}
                  </li>
                ))}
              </ul>
              {!user && (
                <>
                  <Button as={Link} to="/login" variant="lime" size="lg" className="mt-8">
                    Owner log in <ArrowRightIcon size={15} />
                  </Button>
                  <p className="mt-3 text-sm text-white/70">Owner accounts are created by the DineAI administrator for listed restaurants.</p>
                </>
              )}
            </div>
            <OwnerPreview />
          </div>
        </section>

        <section className={cn(container, 'pb-20 lg:pb-24')}>
          <Card className="flex flex-col items-center px-6 py-14 text-center">
            <h2 className="text-[28px] leading-tight font-bold tracking-tight sm:text-[34px]">Ready to find food that fits you?</h2>
            <p className="mt-3 max-w-xl text-base text-muted sm:text-lg">Create a DineAI account and start discovering meals around Oriental Mindoro.</p>
            <PrimaryActions user={user} className="mt-8 justify-center" />
          </Card>
        </section>
      </main>

      <footer className="border-t border-line bg-white">
        <div className={cn(container, 'flex flex-col gap-4 py-8 text-sm text-muted md:flex-row md:items-center md:justify-between')}>
          <Logo to="/" withTagline />
          <p className="max-w-xl md:text-right">
            An AI-powered food recommendation and customer preference analysis system for restaurants in Oriental Mindoro’s 2nd District. ©{' '}
            {new Date().getFullYear()} DineAI.
          </p>
        </div>
      </footer>
    </div>
  );
}
