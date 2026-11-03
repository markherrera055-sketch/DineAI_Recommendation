import { useState } from 'react';
import { useNotice } from '../../context/NoticeContext';
import api, { describeApiError } from '../../lib/api';
import { STATUSES } from '../../lib/roles';
import Button from '../ui/Button';
import { ConfirmDialog } from '../ui/Dialog';
import { Alert, TextAreaField } from '../ui/FormField';

const MIN_REASON_LENGTH = 10;

/**
 * Approve / Reject buttons with their confirmation dialogs. Buttons only appear for
 * changes Laravel allows; Laravel re-checks the status and the admin role on every request.
 */
export default function ApplicationActions({ application, onChanged, size = 'sm' }) {
  const { notify } = useNotice();
  const [dialog, setDialog] = useState(null);
  const [reason, setReason] = useState('');
  const [error, setError] = useState({ message: '', fieldErrors: {} });
  const [isBusy, setIsBusy] = useState(false);

  const canApprove = [STATUSES.pending, STATUSES.rejected].includes(application.status);
  const canReject = application.status === STATUSES.pending;
  const restaurantName = application.restaurant?.name ?? 'this restaurant';

  function open(kind) {
    setDialog(kind);
    setReason('');
    setError({ message: '', fieldErrors: {} });
  }

  async function submit() {
    if (dialog === 'reject' && reason.trim().length < MIN_REASON_LENGTH) {
      setError({ message: '', fieldErrors: { reason: `Please give the owner a clear reason (at least ${MIN_REASON_LENGTH} characters).` } });
      return;
    }

    setIsBusy(true);
    try {
      const { data } = await api.patch(`/api/admin/applications/${application.id}/${dialog}`, dialog === 'reject' ? { reason } : {});
      notify(data.message, 'success');
      setDialog(null);
      onChanged?.(data.data);
    } catch (requestError) {
      setError(describeApiError(requestError));
    } finally {
      setIsBusy(false);
    }
  }

  if (!canApprove && !canReject) return null;

  return (
    <>
      <span className="flex flex-wrap gap-2">
        {canApprove && (
          <Button size={size} variant="lime" onClick={() => open('approve')}>
            Approve
          </Button>
        )}
        {canReject && (
          <Button size={size} variant="outline" onClick={() => open('reject')} className="border-danger/40 text-danger hover:bg-danger-soft">
            Reject
          </Button>
        )}
      </span>

      <ConfirmDialog
        open={dialog === 'approve'}
        onClose={() => setDialog(null)}
        onConfirm={submit}
        busy={isBusy}
        title="Approve this application?"
        description={
          <>
            <strong className="text-ink">{application.owner_name}</strong> will be able to open the restaurant dashboard, and{' '}
            <strong className="text-ink">{restaurantName}</strong> will become visible to customers.
          </>
        }
        confirmLabel="Approve application"
        busyLabel="Approving…"
      >
        {error.message && <Alert>{error.message}</Alert>}
      </ConfirmDialog>

      <ConfirmDialog
        open={dialog === 'reject'}
        onClose={() => setDialog(null)}
        onConfirm={submit}
        busy={isBusy}
        tone="danger"
        title="Reject this application?"
        description={
          <>
            <strong className="text-ink">{application.owner_name}</strong> won’t get access to the restaurant dashboard. They will see your reason on their
            status page.
          </>
        }
        confirmLabel="Reject application"
        busyLabel="Rejecting…"
      >
        <div className="space-y-3">
          {error.message && !error.fieldErrors.reason && <Alert>{error.message}</Alert>}
          <TextAreaField
            label="Reason for rejection"
            value={reason}
            onChange={(event) => {
              setReason(event.target.value);
              setError({ message: '', fieldErrors: {} });
            }}
            error={error.fieldErrors.reason}
            placeholder="e.g. The restaurant address could not be verified."
            rows={4}
            required
          />
        </div>
      </ConfirmDialog>
    </>
  );
}
