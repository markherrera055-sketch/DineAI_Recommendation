import { useState } from 'react';
import { useNotice } from '../../context/NoticeContext';
import api, { describeApiError } from '../../lib/api';
import { STATUSES } from '../../lib/roles';
import Button from '../ui/Button';
import { ConfirmDialog } from '../ui/Dialog';
import { Alert } from '../ui/FormField';

/** Suspend an active account, or reactivate a suspended one, after confirmation. */
export default function AccountAccessActions({ account, onChanged }) {
  const { notify } = useNotice();
  const [isOpen, setIsOpen] = useState(false);
  const [error, setError] = useState('');
  const [isBusy, setIsBusy] = useState(false);

  const action = account.status === STATUSES.approved ? 'suspend' : account.status === STATUSES.suspended ? 'reactivate' : null;
  if (!action) return null;

  async function submit() {
    setIsBusy(true);
    setError('');
    try {
      const { data } = await api.patch(`/api/admin/users/${account.id}/${action}`);
      notify(data.message, 'success');
      setIsOpen(false);
      onChanged?.(data.data);
    } catch (requestError) {
      setError(describeApiError(requestError).message);
    } finally {
      setIsBusy(false);
    }
  }

  const suspending = action === 'suspend';

  return (
    <>
      <Button
        size="sm"
        variant="outline"
        onClick={() => {
          setError('');
          setIsOpen(true);
        }}
        className={suspending ? 'border-line text-ink hover:bg-canvas' : undefined}
      >
        {suspending ? 'Suspend' : 'Reactivate'}
      </Button>
      <ConfirmDialog
        open={isOpen}
        onClose={() => setIsOpen(false)}
        onConfirm={submit}
        busy={isBusy}
        tone={suspending ? 'danger' : 'primary'}
        title={suspending ? `Suspend ${account.name}?` : `Reactivate ${account.name}?`}
        description={
          suspending
            ? 'They will be blocked from DineAI features right away. Their account, restaurant and history are kept, and you can reactivate them at any time.'
            : 'They will regain access to DineAI right away.'
        }
        confirmLabel={suspending ? 'Suspend account' : 'Reactivate account'}
        busyLabel={suspending ? 'Suspending…' : 'Reactivating…'}
      >
        {error && <Alert>{error}</Alert>}
      </ConfirmDialog>
    </>
  );
}
