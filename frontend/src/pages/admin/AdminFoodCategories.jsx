import { useState } from 'react';
import { ActionsCell, Cell, DataTable } from '../../components/admin/Table';
import Button from '../../components/ui/Button';
import Dialog, { ConfirmDialog } from '../../components/ui/Dialog';
import { TextField } from '../../components/ui/FormField';
import { PlusIcon } from '../../components/ui/Icons';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { adminApi } from '../../lib/endpoints';

function CategoryDialog({ category, onClose, onSaved }) {
  const [name, setName] = useState(category?.name ?? '');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function save() {
    setBusy(true);
    setError('');
    try {
      onSaved(await adminApi.saveCategory(category?.id, name));
    } catch (requestError) {
      const { message, fieldErrors } = describeApiError(requestError);
      setError(fieldErrors.name ?? message);
      setBusy(false);
    }
  }

  return (
    <Dialog
      open
      onClose={onClose}
      busy={busy}
      title={category ? `Rename ${category.name}` : 'Add a food category'}
      description={category ? 'Restaurants, dishes and customer preferences using it keep it under the new name.' : 'Customers can pick it during personalization right away.'}
      footer={
        <>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button onClick={save} disabled={busy || !name.trim()}>
            {busy ? 'Saving…' : 'Save category'}
          </Button>
        </>
      }
    >
      <form
        onSubmit={(event) => {
          event.preventDefault();
          save();
        }}
      >
        <TextField label="Category name" value={name} maxLength={100} onChange={(event) => setName(event.target.value)} error={error} placeholder="e.g. Korean" autoFocus />
      </form>
    </Dialog>
  );
}

export default function AdminFoodCategories() {
  const { notify } = useNotice();
  const { data, error, isLoading, reload } = useApiData('/api/admin/food-categories');
  const [editing, setEditing] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [busy, setBusy] = useState(false);
  const categories = data?.data ?? [];

  async function confirmDelete() {
    setBusy(true);
    try {
      const response = await adminApi.deleteCategory(deleting.id);
      notify(response.message, 'success');
      setDeleting(null);
      reload();
    } catch (requestError) {
      notify(describeApiError(requestError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <PageHeader title="Food Categories" subtitle="Shared by personalization, restaurant and dish tagging, browsing filters, the map and recommendations.">
        <Button onClick={() => setEditing('new')}>
          <PlusIcon size={14} /> Add category
        </Button>
      </PageHeader>

      <div className="mt-7">
        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable columns={['Category', 'Slug', 'Restaurants', 'Dishes', 'Customers who chose it', 'Actions']} isLoading={isLoading} isEmpty={categories.length === 0} emptyMessage="No categories yet.">
            {categories.map((category) => {
              const inUse = category.restaurants_count + category.menu_items_count + category.customers_count > 0;
              return (
                <tr key={category.id}>
                  <Cell className="font-semibold">{category.name}</Cell>
                  <Cell className="font-mono text-[13px] text-muted">{category.slug}</Cell>
                  <Cell>{category.restaurants_count}</Cell>
                  <Cell>{category.menu_items_count}</Cell>
                  <Cell>{category.customers_count}</Cell>
                  <ActionsCell>
                    <button type="button" onClick={() => setEditing(category)} className="text-[13px] font-semibold text-forest hover:underline">
                      Rename
                    </button>
                    <button
                      type="button"
                      onClick={() => setDeleting(category)}
                      disabled={inUse}
                      title={inUse ? 'Still used by restaurants, dishes or customer preferences' : undefined}
                      className="text-[13px] font-semibold text-danger hover:underline disabled:cursor-not-allowed disabled:text-muted disabled:no-underline"
                    >
                      Delete
                    </button>
                  </ActionsCell>
                </tr>
              );
            })}
          </DataTable>
        )}
        <p className="mt-3 text-[13px] text-muted">A category can only be deleted once no restaurant, dish or customer preference uses it.</p>
      </div>

      {editing && (
        <CategoryDialog
          category={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(response) => {
            notify(response.message, 'success');
            setEditing(null);
            reload();
          }}
        />
      )}
      <ConfirmDialog
        open={Boolean(deleting)}
        onClose={() => setDeleting(null)}
        onConfirm={confirmDelete}
        busy={busy}
        tone="danger"
        title={`Delete ${deleting?.name ?? 'this category'}?`}
        description="This can’t be undone."
        confirmLabel="Delete category"
        busyLabel="Deleting…"
      />
    </>
  );
}
