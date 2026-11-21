import { useState } from 'react';
import { Link } from 'react-router';
import Button from '../../components/ui/Button';
import Card, { CardTitle } from '../../components/ui/Card';
import { ConfirmDialog } from '../../components/ui/Dialog';
import EmptyState from '../../components/ui/EmptyState';
import { Alert } from '../../components/ui/FormField';
import { ResetIcon, SparkleIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { customerApi } from '../../lib/endpoints';
import { PERSONALIZATION_PATH } from '../../lib/roles';

/** The learned interest groups, in the order the API returns them. */
const GROUPS = [
  { key: 'categories', title: 'Food categories', empty: 'No food categories yet.' },
  { key: 'dishes', title: 'Dishes', empty: 'No dishes yet.' },
  { key: 'restaurants', title: 'Restaurants', empty: 'No restaurants yet.' },
  { key: 'municipalities', title: 'Areas you explore', empty: 'No areas yet.' },
];

const dateFormat = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short' });

/** A 0–100 strength bar, relative to the strongest interest of the same kind. */
function InterestRow({ interest }) {
  return (
    <li className="py-2.5">
      <div className="flex items-baseline justify-between gap-3 text-[14px]">
        <span className="min-w-0 truncate font-medium text-ink">
          {interest.name}
          {interest.detail && <span className="font-normal text-muted"> · {interest.detail}</span>}
        </span>
        <span className="shrink-0 text-[12px] text-muted">{interest.strength}%</span>
      </div>
      <div
        className="mt-1.5 h-1.5 rounded-full bg-canvas"
        role="meter"
        aria-label={`${interest.name}: ${interest.strength}% of your strongest interest of this kind`}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={interest.strength}
      >
        <div className="h-full rounded-full bg-forest" style={{ width: `${Math.max(4, interest.strength)}%` }} />
      </div>
    </li>
  );
}

function LearningSwitch({ paused, busy, onChange }) {
  return (
    <button
      type="button"
      role="switch"
      aria-checked={!paused}
      aria-label="Learn from my activity"
      disabled={busy}
      onClick={() => onChange(!paused)}
      className={cn(
        'relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors focus-visible:ring-2 focus-visible:ring-forest/30 focus-visible:outline-none disabled:opacity-60',
        paused ? 'bg-line' : 'bg-forest',
      )}
    >
      <span className={cn('inline-block size-5 rounded-full bg-white shadow transition-transform', paused ? 'translate-x-1' : 'translate-x-6')} />
    </button>
  );
}

/**
 * The customer's own learned preferences: what DineAI picked up from their activity,
 * a switch to pause learning, and a reset. Nothing here is visible to anyone else.
 */
export default function LearnedPreferences() {
  const { notify } = useNotice();
  const { data, error, isLoading, reload } = useApiData('/api/customer/learned-preferences');
  const [savingPause, setSavingPause] = useState(false);
  const [confirmingReset, setConfirmingReset] = useState(false);
  const [resetting, setResetting] = useState(false);
  const [actionError, setActionError] = useState('');

  const learned = data?.data;

  async function changePaused(paused) {
    setSavingPause(true);
    setActionError('');
    try {
      const response = await customerApi.setLearningPaused(paused);
      notify(response.message);
      reload();
    } catch (requestError) {
      setActionError(describeApiError(requestError));
    } finally {
      setSavingPause(false);
    }
  }

  async function reset() {
    setResetting(true);
    setActionError('');
    try {
      const response = await customerApi.resetLearnedPreferences();
      notify(response.message);
      setConfirmingReset(false);
      reload();
    } catch (requestError) {
      setActionError(describeApiError(requestError));
    } finally {
      setResetting(false);
    }
  }

  return (
    <>
      <PageHeader
        title="What DineAI has learned"
        subtitle="Interests picked up from what you search, open and save. They fine-tune the order of your Discover picks; your saved food preferences still come first."
      />

      {isLoading && !data && <LoadingPanel />}
      {error && !data && (
        <div className="mt-7">
          <ErrorPanel error={error} />
        </div>
      )}

      {learned && (
        <div className="mt-7 grid max-w-[1100px] gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
          <section aria-labelledby="learned-interests" className="min-w-0">
            {actionError && <Alert className="mb-4">{actionError}</Alert>}

            {learned.paused && learned.has_learned && (
              <p role="status" className="mb-4 rounded-lg border border-line bg-canvas px-4 py-3 text-sm text-ink">
                Learning is paused. These interests are saved but aren’t being used for your Discover picks right now. They’ll be used again when you turn learning back on.
              </p>
            )}

            {learned.has_learned ? (
              <div className="grid gap-5 sm:grid-cols-2">
                {GROUPS.map((group) => {
                  const interests = learned.interests[group.key] ?? [];
                  return (
                    <Card key={group.key} className="p-5">
                      <h2 id={group.key === 'categories' ? 'learned-interests' : undefined} className="text-[16px] font-bold tracking-tight">
                        {group.title}
                      </h2>
                      {interests.length > 0 ? (
                        <ul className="mt-2 divide-y divide-line">
                          {interests.map((interest) => (
                            <InterestRow key={interest.key} interest={interest} />
                          ))}
                        </ul>
                      ) : (
                        <p className="mt-3 text-[13px] text-muted">{group.empty}</p>
                      )}
                    </Card>
                  );
                })}
              </div>
            ) : (
              <EmptyState
                icon={SparkleIcon}
                title="Nothing learned yet"
                message={
                  learned.paused
                    ? 'Learning is paused, so DineAI isn’t picking up interests from your activity. Your Discover picks use your saved food preferences.'
                    : 'As you search, open restaurants and save favorites, DineAI learns what you like. Until then, your Discover picks use your saved food preferences.'
                }
                action={
                  <Button as={Link} to="/discover" variant="outline">
                    Back to Discover
                  </Button>
                }
              />
            )}
            {learned.has_learned && learned.last_activity_at && (
              <p className="mt-4 text-[13px] text-muted">Last activity counted: {dateFormat.format(new Date(learned.last_activity_at))}.</p>
            )}
          </section>

          <aside className="space-y-5">
            <Card className="p-5">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <CardTitle as="h2" className="text-[17px]">
                    Learn from my activity
                  </CardTitle>
                  <p className="mt-1.5 text-[13px] text-muted" aria-live="polite">
                    {learned.paused
                      ? 'Paused. New activity isn’t linked to you or learned from, and your Discover picks use only your saved food preferences. What DineAI already learned is kept, not deleted, and is used again when you turn learning back on.'
                      : 'On. Searches, restaurant and dish views, and favorites help tune your picks.'}
                  </p>
                </div>
                <LearningSwitch paused={learned.paused} busy={savingPause} onChange={changePaused} />
              </div>
            </Card>

            <Card className="p-5">
              <CardTitle as="h2" className="text-[17px]">
                Reset learned preferences
              </CardTitle>
              <p className="mt-1.5 text-[13px] text-muted">
                Permanently forget everything learned from your activity, including interests kept while learning is paused. Your saved food preferences, favorites and reviews are kept.
              </p>
              <Button variant="outline" size="sm" className="mt-4" onClick={() => setConfirmingReset(true)} disabled={!learned.has_learned || resetting}>
                <ResetIcon size={14} />
                Reset what DineAI learned
              </Button>
            </Card>

            <Card className="p-5 text-[13px] text-muted">
              <p>
                <span className="font-semibold text-ink">Private to you.</span> Only you can see this page. When DineAI says a pick is liked by
                customers with similar tastes, it never shows who they are or what they did.
              </p>
              <Link to={PERSONALIZATION_PATH} className="mt-3 inline-block font-semibold text-forest hover:underline">
                Edit saved food preferences
              </Link>
            </Card>
          </aside>
        </div>
      )}

      <ConfirmDialog
        open={confirmingReset}
        onClose={() => setConfirmingReset(false)}
        onConfirm={reset}
        title="Reset what DineAI learned?"
        description="DineAI will forget the interests learned from your activity and unlink your past activity from your account. This can’t be undone. Your saved food preferences, favorites and reviews stay."
        confirmLabel="Reset"
        busyLabel="Resetting…"
        busy={resetting}
        tone="danger"
      />
    </>
  );
}
