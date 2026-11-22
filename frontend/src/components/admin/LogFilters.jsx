import { useState } from 'react';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { downloadReport, readBlobError } from '../../lib/download';
import Button from '../ui/Button';

const control = 'h-10 rounded-lg border border-line bg-white px-3 text-sm focus:border-forest focus:outline-none';

/**
 * Search, one category menu, a date range, sort order and CSV export for the admin log
 * pages. `values` holds the current filters; `onChange(patch)` updates them.
 */
export default function LogFilters({ values, onChange, options, optionLabel, allLabel, searchPlaceholder, exportPath, exportName }) {
  const { notify } = useNotice();
  const [exporting, setExporting] = useState(false);
  const rangeIsInvalid = values.from && values.to && values.to < values.from;

  async function exportCsv() {
    setExporting(true);
    try {
      await downloadReport(exportPath, { ...values, page: undefined }, exportName);
      notify('Your CSV report has been downloaded.', 'success');
    } catch (error) {
      notify(describeApiError(await readBlobError(error)).message);
    } finally {
      setExporting(false);
    }
  }

  return (
    <div className="flex flex-col gap-3 rounded-2xl border border-line bg-white p-4 print:hidden">
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(4,minmax(0,1fr))]">
        <input
          type="search"
          value={values.search}
          maxLength={100}
          onChange={(event) => onChange({ search: event.target.value })}
          placeholder={searchPlaceholder}
          aria-label={searchPlaceholder}
          className={control}
        />
        <select aria-label={optionLabel} value={values.option} onChange={(event) => onChange({ option: event.target.value })} className={control}>
          <option value="">{allLabel}</option>
          {options.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </select>
        <label className="flex flex-col text-[12px] text-muted">
          <span className="sr-only">From date</span>
          <input type="date" value={values.from} max={values.to || undefined} onChange={(event) => onChange({ from: event.target.value })} aria-label="From date" className={control} />
        </label>
        <label className="flex flex-col text-[12px] text-muted">
          <span className="sr-only">To date</span>
          <input
            type="date"
            value={values.to}
            min={values.from || undefined}
            onChange={(event) => onChange({ to: event.target.value })}
            aria-label="To date"
            aria-invalid={rangeIsInvalid || undefined}
            className={control}
          />
        </label>
        <select aria-label="Sort order" value={values.direction} onChange={(event) => onChange({ direction: event.target.value })} className={control}>
          <option value="desc">Newest first</option>
          <option value="asc">Oldest first</option>
        </select>
      </div>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-[13px] text-muted" role={rangeIsInvalid ? 'alert' : undefined}>
          {rangeIsInvalid ? 'The end date must be on or after the start date.' : 'Dates are in Philippine time. Exports use the filters above.'}
        </p>
        <div className="flex gap-2">
          <Button size="sm" variant="ghost" onClick={() => onChange({ search: '', option: '', from: '', to: '', direction: 'desc' })}>
            Clear filters
          </Button>
          <Button size="sm" variant="outline" onClick={exportCsv} disabled={exporting || rangeIsInvalid}>
            {exporting ? 'Preparing CSV…' : 'Export CSV'}
          </Button>
        </div>
      </div>
    </div>
  );
}
