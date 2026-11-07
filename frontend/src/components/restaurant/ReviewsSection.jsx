import { useState } from 'react';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { customerApi } from '../../lib/endpoints';
import { REPORT_REASONS } from '../../lib/foodAttributes';
import { formatDate } from '../../lib/format';
import Button from '../ui/Button';
import Card from '../ui/Card';
import Dialog, { ConfirmDialog } from '../ui/Dialog';
import { Alert, SelectField, TextAreaField } from '../ui/FormField';
import { FlagIcon } from '../ui/Icons';
import { ProgressBar } from '../ui/Metric';
import { Spinner } from '../ui/PageStates';
import Pagination from '../ui/Pagination';
import { StarDisplay, StarInput } from '../ui/StarRating';

function RatingSummary({ summary }) {
  return (
    <div className="flex flex-col gap-5 sm:flex-row sm:items-center">
      <div className="sm:w-40">
        <p className="text-[40px] leading-none font-bold">{summary.average != null ? summary.average.toFixed(1) : '—'}</p>
        <StarDisplay value={summary.average} className="mt-2" />
        <p className="mt-1 text-[13px] text-muted">
          {summary.count} {summary.count === 1 ? 'review' : 'reviews'}
        </p>
      </div>
      <ul className="flex-1 space-y-1.5">
        {[5, 4, 3, 2, 1].map((star) => {
          const count = summary.distribution[star] ?? 0;
          return (
            <li key={star} className="flex items-center gap-3 text-[13px]">
              <span className="w-10 text-muted">{star} star</span>
              <ProgressBar percent={summary.count ? (count / summary.count) * 100 : 0} tone="orange" className="h-2 flex-1" label={`${star} star reviews: ${count}`} />
              <span className="w-6 text-right text-muted">{count}</span>
            </li>
          );
        })}
      </ul>
    </div>
  );
}

function ReviewForm({ restaurantId, existing, onSaved, onCancel }) {
  const { notify } = useNotice();
  const [rating, setRating] = useState(existing?.rating ?? 0);
  const [comment, setComment] = useState(existing?.comment ?? '');
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [busy, setBusy] = useState(false);

  async function handleSubmit(event) {
    event.preventDefault();
    if (!rating) {
      setErrors({ rating: 'Please choose a star rating.' });
      return;
    }
    setBusy(true);
    setErrors({});
    setFormError('');
    try {
      const response = await customerApi.saveReview(restaurantId, { rating, comment: comment.trim() || null });
      notify(response.message, 'success');
      onSaved();
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} noValidate className="space-y-4">
      {formError && <Alert>{formError}</Alert>}
      <StarInput value={rating} onChange={setRating} error={errors.rating} />
      <TextAreaField
        label="Your review (optional)"
        rows={3}
        maxLength={1000}
        value={comment}
        onChange={(event) => setComment(event.target.value)}
        error={errors.comment}
        placeholder="What did you order? How was it?"
      />
      <div className="flex gap-2">
        <Button type="submit" disabled={busy}>
          {busy ? 'Saving…' : existing ? 'Update review' : 'Post review'}
        </Button>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={busy}>
            Cancel
          </Button>
        )}
      </div>
    </form>
  );
}

function ReportDialog({ review, onClose, onReported }) {
  const { notify } = useNotice();
  const [reason, setReason] = useState('');
  const [details, setDetails] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit() {
    if (!reason) {
      setError('Please choose a reason.');
      return;
    }
    setBusy(true);
    try {
      const response = await customerApi.reportReview(review.id, { reason, details: details.trim() || null });
      notify(response.message, 'success');
      onReported(review.id);
    } catch (requestError) {
      setError(describeApiError(requestError).message);
      setBusy(false);
    }
  }

  return (
    <Dialog
      open
      onClose={onClose}
      busy={busy}
      title="Report this review"
      description="An administrator will check it against DineAI’s guidelines. The reviewer won’t see who reported it."
      footer={
        <>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button onClick={submit} disabled={busy}>
            {busy ? 'Sending…' : 'Send report'}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <SelectField label="Reason" placeholder="Choose a reason" options={REPORT_REASONS} value={reason} onChange={(event) => setReason(event.target.value)} error={error} />
        <TextAreaField label="Details (optional)" rows={3} maxLength={500} value={details} onChange={(event) => setDetails(event.target.value)} />
      </div>
    </Dialog>
  );
}

/**
 * Ratings and reviews on a restaurant page: summary, the customer's own review
 * (create / edit / delete), other reviews, and reporting.
 */
export default function ReviewsSection({ restaurantId, onSummaryChange }) {
  const { notify } = useNotice();
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [isDeleting, setIsDeleting] = useState(false);
  const [reporting, setReporting] = useState(null);
  const [reported, setReported] = useState([]);
  const { data, error, isLoading, reload } = useApiData(`/api/customer/restaurants/${restaurantId}/reviews`, { page });

  const myReview = data?.my_review;
  const reviews = (data?.data ?? []).filter((review) => !review.is_mine);

  function refresh() {
    setEditing(false);
    reload();
    onSummaryChange?.();
  }

  async function confirmDelete() {
    setIsDeleting(true);
    try {
      const response = await customerApi.deleteReview(restaurantId);
      notify(response.message, 'success');
      setDeleting(false);
      refresh();
    } catch (requestError) {
      notify(describeApiError(requestError).message);
    } finally {
      setIsDeleting(false);
    }
  }

  return (
    <section className="mt-10" aria-labelledby="reviews-title">
      <h3 id="reviews-title" className="text-[22px] font-bold tracking-tight">
        Ratings &amp; reviews
      </h3>

      {error && !data && <p className="mt-3 text-sm text-danger">{describeApiError(error).message}</p>}
      {!data && isLoading && (
        <div className="py-8">
          <Spinner />
        </div>
      )}

      {data && (
        <>
          <Card className="mt-4 p-5">
            <RatingSummary summary={data.summary} />
          </Card>

          <Card className="mt-4 p-5">
            {myReview && !editing ? (
              <div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                  <p className="text-sm font-semibold">Your review</p>
                  <div className="flex gap-1">
                    <Button size="sm" variant="ghost" onClick={() => setEditing(true)}>
                      Edit
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => setDeleting(true)} className="text-danger hover:bg-danger-soft">
                      Delete
                    </Button>
                  </div>
                </div>
                <StarDisplay value={myReview.rating} className="mt-2" />
                {myReview.comment && <p className="mt-2 text-[15px]">{myReview.comment}</p>}
                {myReview.is_hidden && (
                  <Alert className="mt-3">
                    A moderator hid this review from other customers{myReview.hidden_reason ? `: “${myReview.hidden_reason}”` : '.'} It doesn’t count toward the rating.
                  </Alert>
                )}
              </div>
            ) : (
              <>
                <p className="mb-3 text-sm font-semibold">{myReview ? 'Edit your review' : 'Rate this restaurant'}</p>
                <ReviewForm restaurantId={restaurantId} existing={myReview} onSaved={refresh} onCancel={myReview ? () => setEditing(false) : null} />
              </>
            )}
          </Card>

          {reviews.length === 0 ? (
            <p className="mt-5 text-[15px] text-muted">{myReview ? 'No other reviews yet.' : 'No reviews yet. Be the first to share your experience.'}</p>
          ) : (
            <Card className="mt-4 overflow-hidden">
              <ul className="divide-y divide-line">
                {reviews.map((review) => (
                  <li key={review.id} className="px-5 py-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className="flex items-center gap-3">
                        <span className="text-sm font-semibold">{review.reviewer?.name}</span>
                        <StarDisplay value={review.rating} size={13} />
                      </span>
                      <span className="text-[12px] text-muted">{formatDate(review.created_at)}</span>
                    </div>
                    {review.comment && <p className="mt-2 text-[15px] leading-relaxed">{review.comment}</p>}
                    {review.reported_by_me || reported.includes(review.id) ? (
                      <p className="mt-2 text-[12px] text-muted">You reported this review.</p>
                    ) : (
                      <button type="button" onClick={() => setReporting(review)} className="mt-2 inline-flex items-center gap-1 text-[12px] font-medium text-muted hover:text-danger">
                        <FlagIcon size={12} /> Report
                      </button>
                    )}
                  </li>
                ))}
              </ul>
              <Pagination meta={data.meta} onPage={setPage} />
            </Card>
          )}
        </>
      )}

      <ConfirmDialog
        open={deleting}
        onClose={() => setDeleting(false)}
        onConfirm={confirmDelete}
        busy={isDeleting}
        tone="danger"
        title="Delete your review?"
        description="Your rating and comment will be removed from this restaurant."
        confirmLabel="Delete review"
        busyLabel="Deleting…"
      />
      {reporting && (
        <ReportDialog
          review={reporting}
          onClose={() => setReporting(null)}
          onReported={(id) => {
            setReported((current) => [...current, id]);
            setReporting(null);
          }}
        />
      )}
    </section>
  );
}
