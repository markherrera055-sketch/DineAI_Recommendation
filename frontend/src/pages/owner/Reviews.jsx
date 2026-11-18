import { useState } from 'react';
import Card from '../../components/ui/Card';
import EmptyState from '../../components/ui/EmptyState';
import { StarIcon } from '../../components/ui/Icons';
import { ProgressBar } from '../../components/ui/Metric';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import { StarDisplay } from '../../components/ui/StarRating';
import { useApiData } from '../../hooks/useApiData';
import { cn } from '../../lib/cn';
import { formatDate } from '../../lib/format';

/** Read-only: owners see their customers' reviews but can never change ratings. */
export default function Reviews() {
  const [rating, setRating] = useState('');
  const [page, setPage] = useState(1);
  const { data, error, isLoading } = useApiData('/api/owner/reviews', { rating, page });

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) return <ErrorPanel error={error} />;

  const { summary } = data;
  const reviews = data.data;

  return (
    <>
      <PageHeader title="Reviews & feedback" subtitle="What customers say about your restaurant. Reviews hidden by moderators aren’t shown or counted." />

      <Card className="mt-7 flex flex-col gap-6 p-5 sm:flex-row sm:items-center sm:p-6">
        <div className="sm:w-48">
          <p className="text-[42px] leading-none font-bold">{summary.average != null ? summary.average.toFixed(1) : '—'}</p>
          <StarDisplay value={summary.average} className="mt-2" />
          <p className="mt-1 text-[13px] text-muted">
            {summary.count} {summary.count === 1 ? 'review' : 'reviews'}
          </p>
        </div>
        <ul className="flex-1 space-y-1.5">
          {[5, 4, 3, 2, 1].map((star) => (
            <li key={star}>
              <button
                type="button"
                onClick={() => {
                  setRating(rating === String(star) ? '' : String(star));
                  setPage(1);
                }}
                aria-pressed={rating === String(star)}
                className={cn('flex w-full items-center gap-3 rounded px-1 text-[13px] hover:bg-canvas', rating === String(star) && 'bg-mint')}
              >
                <span className="w-12 text-left text-muted">{star} star</span>
                <ProgressBar percent={summary.count ? (summary.distribution[star] / summary.count) * 100 : 0} tone="orange" className="h-2 flex-1" label={`${star} star: ${summary.distribution[star]}`} />
                <span className="w-6 text-right text-muted">{summary.distribution[star]}</span>
              </button>
            </li>
          ))}
        </ul>
      </Card>

      {rating && <p className="mt-4 text-sm text-muted">Showing {rating}-star reviews. Click the bar again to show all.</p>}

      {reviews.length === 0 ? (
        <EmptyState className="mt-6" icon={StarIcon} title="No reviews yet" message="Reviews appear here when customers rate your restaurant." />
      ) : (
        <Card className={cn('mt-6 overflow-hidden', isLoading && 'opacity-60')}>
          <ul className="divide-y divide-line">
            {reviews.map((review) => (
              <li key={review.id} className="px-5 py-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="flex items-center gap-3 text-sm font-semibold">
                    {review.reviewer?.name} <StarDisplay value={review.rating} size={13} />
                  </span>
                  <span className="text-[12px] text-muted">
                    {formatDate(review.created_at)}
                    {review.updated_at !== review.created_at && ' · edited'}
                  </span>
                </div>
                {review.comment ? <p className="mt-2 text-[15px] leading-relaxed">{review.comment}</p> : <p className="mt-2 text-[13px] text-muted">Rating only, no comment.</p>}
              </li>
            ))}
          </ul>
          <Pagination meta={data.meta} onPage={setPage} />
        </Card>
      )}
    </>
  );
}
