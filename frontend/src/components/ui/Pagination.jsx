import Button from './Button';

/** Previous/next controls for a Laravel paginated response's `meta`. */
export default function Pagination({ meta, onPage }) {
  if (!meta || meta.last_page <= 1) return null;

  return (
    <nav aria-label="Pagination" className="flex items-center justify-between gap-3 border-t border-line px-4 py-3 text-[13px] text-muted">
      <span>
        Page {meta.current_page} of {meta.last_page} · {meta.total} total
      </span>
      <span className="flex gap-2">
        <Button size="sm" variant="outline" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)} className="disabled:opacity-40">
          Previous
        </Button>
        <Button
          size="sm"
          variant="outline"
          disabled={meta.current_page >= meta.last_page}
          onClick={() => onPage(meta.current_page + 1)}
          className="disabled:opacity-40"
        >
          Next
        </Button>
      </span>
    </nav>
  );
}
