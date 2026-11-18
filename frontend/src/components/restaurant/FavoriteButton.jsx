import { useState } from 'react';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { customerApi } from '../../lib/endpoints';
import Button from '../ui/Button';
import { HeartIcon } from '../ui/Icons';

/**
 * Save / remove a favorite. Laravel's endpoints are idempotent and the favorites table
 * has a unique index, so double clicks can't create duplicates.
 */
export default function FavoriteButton({ restaurantId, isFavorite, onChange, variant = 'button', className }) {
  const { notify } = useNotice();
  const [saved, setSaved] = useState(isFavorite);
  const [busy, setBusy] = useState(false);

  async function toggle(event) {
    event?.preventDefault();
    setBusy(true);
    try {
      const response = saved ? await customerApi.removeFavorite(restaurantId) : await customerApi.addFavorite(restaurantId);
      setSaved(response.data.is_favorite);
      notify(response.message, 'success');
      onChange?.(response.data.is_favorite);
    } catch (error) {
      notify(describeApiError(error).message);
    } finally {
      setBusy(false);
    }
  }

  if (variant === 'icon') {
    return (
      <button
        type="button"
        onClick={toggle}
        disabled={busy}
        aria-pressed={saved}
        aria-label={saved ? 'Remove from favorites' : 'Save to favorites'}
        className={cn('flex size-9 items-center justify-center rounded-full bg-white/95 shadow-sm transition-colors hover:bg-white disabled:opacity-60', saved ? 'text-tangerine' : 'text-muted', className)}
      >
        <HeartIcon size={18} filled={saved} />
      </button>
    );
  }

  return (
    <Button block variant="outline" onClick={toggle} disabled={busy} aria-pressed={saved} className={className}>
      <HeartIcon size={14} filled={saved} className={saved ? 'text-tangerine' : undefined} />
      {saved ? 'Saved to favorites' : 'Save to favorites'}
    </Button>
  );
}
