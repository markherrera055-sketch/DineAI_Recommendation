import { useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { ListToolbar } from '../../components/admin/Table';
import Button from '../../components/ui/Button';
import Card from '../../components/ui/Card';
import Dialog, { ConfirmDialog } from '../../components/ui/Dialog';
import EmptyState from '../../components/ui/EmptyState';
import { TextAreaField } from '../../components/ui/FormField';
import { StarIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import { StarDisplay } from '../../components/ui/StarRating';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { adminApi } from '../../lib/endpoints';
import { formatDateTime } from '../../lib/format';

function HideDialog({ review, onClose, onDone }) {
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit() {
    setBusy(true);
    try {
      onDone(await adminApi.hideReview(review.id, reason.trim()));
    } catch (requestError) {
      const { message, fieldErrors } = describeApiError(requestError);
      setError(fieldErrors.reason ?? message);
      setBusy(false);
    }
  }

  return (
    <Dialog
      open
      onClose={onClose}
      busy={busy}
      title="Hide this review?"
      description="It is removed from the restaurant page and its rating, and open reports are resolved. The reviewer sees your reason. You can make it visible again later."
      footer={
        <>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button onClick={submit} disabled={busy}>
            {busy ? 'Hiding…' : 'Hide review'}
          </Button>
        </>
      }
    >
      <TextAreaField label="Reason" rows={2} maxLength={255} value={reason} onChange={(event) => setReason(event.target.value)} error={error} placeholder="e.g. Abusive language" />
    </Dialog>
  );
}

/** Review moderation: reported reviews, hiding with a reason, dismissing reports, removing. */
export default function AdminReviews() {
  const { notify } = useNotice();
  const [params] = useSearchParams();
  const [tab, setTab] = useState(params.get('reported') ? 'reported' : '');
  const [rating, setRating] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [hiding, setHiding] = useState(null);
  const [removing, setRemoving] = useState(null);
  const [busy, setBusy] = useState(false);
  const debouncedSearch = useDebouncedValue(search.trim());

  const { data, error, isLoading, reload } = useApiData('/api/admin/reviews', {
    reported: tab === 'reported' ? 1 : '',
    visibility: tab === 'hidden' ? 'hidden' : tab === 'visible' ? 'visible' : '',
    rating,
    search: debouncedSearch,
    page,
  });
  const reviews = data?.data ?? [];

  async function run(action, onDone) {
    setBusy(true);
    try {
      const response = await action();
      notify(response.message, 'success');
      onDone?.();
      reload();
    } catch (requestError) {
      notify(describeApiError(requestError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <PageHeader title="Reviews & Moderation" subtitle="Every moderation action is recorded in the activity log." />

      <div className="mt-7 space-y-4">
        <ListToolbar
          tabs={[
            { value: '', label: 'All', count: data?.counts.all },
            { value: 'reported', label: 'Reported', count: data?.counts.reported },
            { value: 'visible', label: 'Visible' },
            { value: 'hidden', label: 'Hidden', count: data?.counts.hidden },
          ]}
          activeTab={tab}
          onTab={(value) => {
            setTab(value);
            setPage(1);
          }}
          search={search}
          onSearch={(value) => {
            setSearch(value);
            setPage(1);
          }}
          searchPlaceholder="Search comment, restaurant or reviewer"
        />
        <select
          aria-label="Filter by rating"
          value={rating}
          onChange={(event) => {
            setRating(event.target.value);
            setPage(1);
          }}
          className="h-10 rounded-lg border border-line bg-white px-3 text-sm focus:border-forest focus:outline-none sm:w-48"
        >
          <option value="">All ratings</option>
          {[5, 4, 3, 2, 1].map((star) => (
            <option key={star} value={star}>
              {star} star{star === 1 ? '' : 's'}
            </option>
          ))}
        </select>

        {isLoading && !data && <LoadingPanel />}
        {error && !data && <ErrorPanel error={error} />}
        {data &&
          (reviews.length === 0 ? (
            <EmptyState icon={StarIcon} title="No reviews here" message={tab === 'reported' ? 'No reviews are waiting for moderation.' : 'No reviews match these filters.'} />
          ) : (
            <Card className={cn('overflow-hidden', isLoading && 'opacity-60')}>
              <ul className="divide-y divide-line">
                {reviews.map((review) => (
                  <li key={review.id} className="px-5 py-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div>
                        <p className="flex flex-wrap items-center gap-2 text-sm">
                          <span className="font-semibold">{review.reviewer?.name}</span>
                          <StarDisplay value={review.rating} size={13} />
                          <span className="text-muted">on</span>
                          <Link to={`/admin/restaurants/${review.restaurant?.id}`} className="font-semibold text-forest hover:underline">
                            {review.restaurant?.name}
                          </Link>
                        </p>
                        <p className="mt-0.5 text-[12px] text-muted">{formatDateTime(review.created_at)}</p>
                      </div>
                      <div className="flex flex-wrap gap-1">
                        {review.is_hidden ? (
                          <Button size="sm" variant="ghost" disabled={busy} onClick={() => run(() => adminApi.unhideReview(review.id))}>
                            Make visible
                          </Button>
                        ) : (
                          <Button size="sm" variant="ghost" onClick={() => setHiding(review)}>
                            Hide
                          </Button>
                        )}
                        {review.open_reports_count > 0 && !review.is_hidden && (
                          <Button size="sm" variant="ghost" disabled={busy} onClick={() => run(() => adminApi.dismissReports(review.id))}>
                            Dismiss reports
                          </Button>
                        )}
                        <Button size="sm" variant="ghost" onClick={() => setRemoving(review)} className="text-danger hover:bg-danger-soft">
                          Remove
                        </Button>
                      </div>
                    </div>
                    {review.comment ? <p className="mt-2 text-[15px] leading-relaxed">{review.comment}</p> : <p className="mt-2 text-[13px] text-muted">Rating only.</p>}
                    {review.is_hidden && <p className="mt-2 text-[13px] font-medium text-tangerine">Hidden from customers: {review.hidden_reason}</p>}
                    {review.reports?.length > 0 && (
                      <ul className="mt-3 space-y-1 rounded-lg bg-canvas px-3 py-2 text-[13px]">
                        {review.reports.map((report) => (
                          <li key={report.id}>
                            <span className="font-semibold">{report.reason_label}</span>
                            {report.details && ` — “${report.details}”`} <span className="text-muted">· {report.reporter?.name} · {report.status}</span>
                          </li>
                        ))}
                      </ul>
                    )}
                  </li>
                ))}
              </ul>
              <Pagination meta={data.meta} onPage={setPage} />
            </Card>
          ))}
      </div>

      {hiding && (
        <HideDialog
          review={hiding}
          onClose={() => setHiding(null)}
          onDone={(response) => {
            notify(response.message, 'success');
            setHiding(null);
            reload();
          }}
        />
      )}
      <ConfirmDialog
        open={Boolean(removing)}
        onClose={() => setRemoving(null)}
        onConfirm={() => run(() => adminApi.removeReview(removing.id), () => setRemoving(null))}
        busy={busy}
        tone="danger"
        title="Remove this review permanently?"
        description="The review and its reports are deleted. Consider hiding it instead if you may need it later."
        confirmLabel="Remove review"
        busyLabel="Removing…"
      />
    </>
  );
}
