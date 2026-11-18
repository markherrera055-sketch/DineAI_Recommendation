import { useState } from 'react';
import Button from '../../components/ui/Button';
import Card, { CardTitle } from '../../components/ui/Card';
import Dialog, { ConfirmDialog } from '../../components/ui/Dialog';
import EmptyState from '../../components/ui/EmptyState';
import { Alert, TextAreaField, TextField } from '../../components/ui/FormField';
import { ChartIcon } from '../../components/ui/Icons';
import { MetricCard } from '../../components/ui/Metric';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { ownerApi } from '../../lib/endpoints';
import { formatDate } from '../../lib/format';
import { formatPrice } from '../../lib/restaurants';

const EMPTY = { title: '', period_start: '', period_end: '', campaign_cost: '', attributed_benefit: '', notes: '' };

function RecordDialog({ record, onClose, onSaved }) {
  const [form, setForm] = useState(() => (record ? { ...record, notes: record.notes ?? '' } : EMPTY));
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [busy, setBusy] = useState(false);
  const field = (name) => ({ name, value: form[name], error: errors[name], onChange: (event) => setForm({ ...form, [name]: event.target.value }) });

  async function save() {
    setBusy(true);
    setErrors({});
    setFormError('');
    try {
      const response = await ownerApi.saveRoiRecord(record?.id, {
        title: form.title,
        period_start: form.period_start,
        period_end: form.period_end,
        campaign_cost: form.campaign_cost,
        attributed_benefit: form.attributed_benefit,
        notes: form.notes || null,
      });
      onSaved(response.message);
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
      setBusy(false);
    }
  }

  return (
    <Dialog
      open
      onClose={onClose}
      busy={busy}
      title={record ? 'Edit ROI record' : 'Add ROI record'}
      description="Enter your own figures for one promotion or campaign. DineAI only calculates the ROI from them."
      className="max-w-lg"
      footer={
        <>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button onClick={save} disabled={busy}>
            {busy ? 'Saving…' : 'Save record'}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {formError && <Alert>{formError}</Alert>}
        <TextField label="Campaign or promotion" placeholder="e.g. Weekend seafood promo" {...field('title')} />
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Start date" type="date" {...field('period_start')} />
          <TextField label="End date" type="date" {...field('period_end')} />
        </div>
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Campaign cost (₱)" inputMode="decimal" hint="What you spent on it." {...field('campaign_cost')} />
          <TextField label="Benefit you attribute (₱)" inputMode="decimal" hint="Your own estimate of extra income." {...field('attributed_benefit')} />
        </div>
        <TextAreaField label="Notes (optional)" rows={2} {...field('notes')} />
      </div>
    </Dialog>
  );
}

export default function Performance() {
  const { notify } = useNotice();
  const { data, error, isLoading, reload } = useApiData('/api/owner/roi-records');
  const [editing, setEditing] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [isDeleting, setIsDeleting] = useState(false);

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) return <ErrorPanel error={error} />;

  const summary = data.summary;
  const records = data.data;

  async function confirmDelete() {
    setIsDeleting(true);
    try {
      const response = await ownerApi.deleteRoiRecord(deleting.id);
      notify(response.message, 'success');
      setDeleting(null);
      reload();
    } catch (requestError) {
      notify(describeApiError(requestError).message);
    } finally {
      setIsDeleting(false);
    }
  }

  return (
    <>
      <PageHeader title="Performance & ROI" subtitle="Track the return on your promotions using figures you enter.">
        <Button onClick={() => setEditing('new')}>Add ROI record</Button>
      </PageHeader>

      <Alert tone="success" className="mt-6">
        These are estimates based only on the costs and benefits you enter. DineAI does not track your sales, so it never fills in revenue or profit for you.
      </Alert>

      <div className="mt-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <MetricCard label="Records" value={summary.records_count} note="Campaigns you’ve logged" />
        <MetricCard label="Total campaign cost" value={formatPrice(summary.total_campaign_cost)} note="As entered by you" />
        <MetricCard label="Total attributed benefit" value={formatPrice(summary.total_attributed_benefit)} note="Your own estimate" />
        <MetricCard label="Estimated ROI" value={summary.roi_percentage == null ? '—' : `${summary.roi_percentage}%`} note={`Net ${formatPrice(summary.net_benefit)}`} />
      </div>
      <p className="mt-2 text-[12px] text-muted">{data.formula}</p>

      {records.length === 0 ? (
        <EmptyState
          className="mt-6"
          icon={ChartIcon}
          title="No ROI records yet"
          message="Add a record after a promotion to see its estimated return."
          action={<Button onClick={() => setEditing('new')}>Add ROI record</Button>}
        />
      ) : (
        <Card className="mt-6 overflow-x-auto">
          <CardTitle className="px-5 pt-5 text-lg">Records</CardTitle>
          <table className="mt-3 w-full min-w-[720px] text-left text-sm">
            <thead className="bg-canvas text-xs font-semibold tracking-wide text-muted uppercase">
              <tr>
                {['Campaign', 'Period', 'Cost', 'Benefit', 'Net', 'ROI', ''].map((column) => (
                  <th key={column} className="px-4 py-3">
                    {column}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {records.map((record) => (
                <tr key={record.id}>
                  <td className="px-4 py-3">
                    <p className="font-semibold">{record.title}</p>
                    {record.notes && <p className="text-[12px] text-muted">{record.notes}</p>}
                  </td>
                  <td className="px-4 py-3 whitespace-nowrap">
                    {formatDate(record.period_start)} – {formatDate(record.period_end)}
                  </td>
                  <td className="px-4 py-3">{formatPrice(record.campaign_cost)}</td>
                  <td className="px-4 py-3">{formatPrice(record.attributed_benefit)}</td>
                  <td className="px-4 py-3">{formatPrice(record.net_benefit)}</td>
                  <td className="px-4 py-3 font-semibold">{record.roi_percentage}%</td>
                  <td className="px-4 py-3 whitespace-nowrap">
                    <Button size="sm" variant="ghost" onClick={() => setEditing(record)}>
                      Edit
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => setDeleting(record)} className="text-danger hover:bg-danger-soft">
                      Delete
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </Card>
      )}

      {editing && (
        <RecordDialog
          record={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(message) => {
            notify(message, 'success');
            setEditing(null);
            reload();
          }}
        />
      )}
      <ConfirmDialog
        open={Boolean(deleting)}
        onClose={() => setDeleting(null)}
        onConfirm={confirmDelete}
        busy={isDeleting}
        tone="danger"
        title={`Delete “${deleting?.title ?? ''}”?`}
        description="The record and its figures will be removed."
        confirmLabel="Delete record"
        busyLabel="Deleting…"
      />
    </>
  );
}
