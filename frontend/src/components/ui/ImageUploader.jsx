import { useRef, useState } from 'react';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import Button from './Button';
import { ImageIcon } from './Icons';

const MAX_BYTES = 2 * 1024 * 1024;
const ACCEPTED = ['image/jpeg', 'image/png', 'image/webp'];

/**
 * Photo picker with preview. Checks type and size before uploading (Laravel validates
 * again). `onUpload(file)` and `onRemove()` call the API and return its response.
 */
export default function ImageUploader({ imageUrl, label = 'Photo', onUpload, onRemove, onChanged, className, aspect = 'aspect-[4/3]' }) {
  const { notify } = useNotice();
  const inputRef = useRef(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function run(action) {
    setBusy(true);
    setError('');
    try {
      const response = await action();
      notify(response.message, 'success');
      onChanged?.(response.data);
    } catch (requestError) {
      const { message, fieldErrors } = describeApiError(requestError);
      setError(fieldErrors.image ?? message);
    } finally {
      setBusy(false);
      if (inputRef.current) inputRef.current.value = '';
    }
  }

  function handleFile(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    if (!ACCEPTED.includes(file.type)) {
      setError('Please choose a JPG, PNG or WebP image.');
      return;
    }
    if (file.size > MAX_BYTES) {
      setError('The photo must be 2 MB or smaller.');
      return;
    }
    run(() => onUpload(file));
  }

  return (
    <div className={className}>
      <p className="mb-1.5 text-sm font-semibold text-ink">{label}</p>
      <div className={cn('relative flex items-center justify-center overflow-hidden rounded-xl border border-dashed border-line bg-canvas', aspect)}>
        {imageUrl ? (
          <img src={imageUrl} alt="" className="size-full object-cover" />
        ) : (
          <span className="flex flex-col items-center gap-1 text-[13px] text-muted">
            <ImageIcon size={26} className="text-sage" />
            No photo yet
          </span>
        )}
        {busy && <span className="absolute inset-0 flex items-center justify-center bg-white/70 text-sm font-semibold text-forest">Uploading…</span>}
      </div>
      <input ref={inputRef} type="file" accept={ACCEPTED.join(',')} onChange={handleFile} className="sr-only" aria-label={`Choose ${label.toLowerCase()}`} />
      <div className="mt-2 flex flex-wrap gap-2">
        <Button size="sm" variant="outline" disabled={busy} onClick={() => inputRef.current?.click()}>
          {imageUrl ? 'Replace photo' : 'Upload photo'}
        </Button>
        {imageUrl && onRemove && (
          <Button size="sm" variant="ghost" disabled={busy} onClick={() => run(onRemove)} className="text-danger hover:bg-danger-soft">
            Remove
          </Button>
        )}
      </div>
      <p className={cn('mt-1.5 text-[12px]', error ? 'text-danger' : 'text-muted')}>{error || 'JPG, PNG or WebP, up to 2 MB.'}</p>
    </div>
  );
}
