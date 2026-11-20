import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import RestaurantForm from '../../components/restaurant/RestaurantForm';
import Button from '../../components/ui/Button';
import Card, { CardTitle } from '../../components/ui/Card';
import Dialog, { ConfirmDialog } from '../../components/ui/Dialog';
import { Alert, SelectField, TextAreaField } from '../../components/ui/FormField';
import ImageUploader from '../../components/ui/ImageUploader';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import StatusBadge from '../../components/ui/StatusBadge';
import { useNotice } from '../../context/NoticeContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { adminApi } from '../../lib/endpoints';
import { formatDateTime } from '../../lib/format';

function SuspendDialog({ restaurant, onClose, onDone }) {
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit() {
    setBusy(true);
    setError('');
    try {
      onDone(await adminApi.suspendRestaurant(restaurant.id, reason.trim()));
    } catch (requestError) {
      const { message, fieldErrors } = describeApiError(requestError);
      setError(fieldErrors.reason ?? message);
      setBusy(false);
    }
  }

  return (
    <Dialog
      open
      onClose={onClose}
      busy={busy}
      title={`Suspend ${restaurant.name}?`}
      description="Customers won’t see it on DineAI until you reactivate it. The owner keeps access and sees your reason."
      footer={
        <>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button onClick={submit} disabled={busy} className="bg-danger hover:bg-danger/90">
            {busy ? 'Suspending…' : 'Suspend restaurant'}
          </Button>
        </>
      }
    >
      <TextAreaField label="Reason" rows={3} maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} error={error} placeholder="e.g. Business permit expired" />
    </Dialog>
  );
}

function OwnerCard({ restaurant, onChanged }) {
  const { notify } = useNotice();
  const { data } = useApiData('/api/admin/restaurants/assignable-owners');
  const [ownerId, setOwnerId] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function assign(id) {
    setBusy(true);
    setError('');
    try {
      const response = await adminApi.assignOwner(restaurant.id, id);
      notify(response.message, 'success');
      setOwnerId('');
      onChanged(response.data);
    } catch (requestError) {
      setError(describeApiError(requestError).message);
    } finally {
      setBusy(false);
    }
  }

  const owners = data?.data ?? [];
  const noOwnersAvailable = data !== undefined && owners.length === 0;

  return (
    <Card as="section" className="p-5 sm:p-6">
      <CardTitle className="text-lg">Owner</CardTitle>
      {restaurant.owner ? (
        <div className="mt-3 space-y-3 text-sm">
          <p>
            <Link to={`/admin/applications/${restaurant.owner.id}`} className="font-semibold text-forest hover:underline">
              {restaurant.owner.name}
            </Link>
            <span className="block text-muted">{restaurant.owner.email}</span>
          </p>
          <StatusBadge status={restaurant.owner.status} label={restaurant.owner.status_label} />
          <Button size="sm" variant="outline" disabled={busy} onClick={() => assign(null)}>
            Unassign (managed by DineAI)
          </Button>
        </div>
      ) : (
        <div className="mt-3 space-y-3">
          <p className="text-sm text-muted">Managed by DineAI. Link it to a registered owner who has no restaurant yet.</p>
          {noOwnersAvailable ? (
            <p className="rounded-lg bg-black/5 p-3 text-[13px] text-muted">
              Every restaurant owner account already has a restaurant.{' '}
              <Link to="/admin/owners" className="font-semibold text-forest hover:underline">
                Add an owner account
              </Link>{' '}
              and choose this restaurant under “Assign Existing Restaurant”.
            </p>
          ) : (
            <>
              <SelectField
                label="Owner account"
                placeholder={data ? 'Choose an owner' : 'Loading owners…'}
                options={owners.map((owner) => ({ value: owner.id, label: `${owner.name} · ${owner.email} (${owner.status_label})` }))}
                value={ownerId}
                onChange={(event) => setOwnerId(event.target.value)}
              />
              <Button size="sm" disabled={busy || !ownerId} onClick={() => assign(Number(ownerId))}>
                {busy ? 'Assigning…' : 'Assign owner'}
              </Button>
            </>
          )}
        </div>
      )}
      {error && <Alert className="mt-3">{error}</Alert>}
    </Card>
  );
}

function NewRestaurant() {
  const { notify } = useNotice();
  const navigate = useNavigate();
  const { data: categories } = useApiData('/api/food-categories');
  const { data: owners } = useApiData('/api/admin/restaurants/assignable-owners');

  return (
    <>
      <Link to="/admin/restaurants" className="text-[13px] font-semibold text-forest hover:underline tap-target">
        ← Restaurants
      </Link>
      <PageHeader title="Add a restaurant" subtitle="Restaurants you add are listed right away and managed by DineAI unless you choose an owner." />
      <Card className="mt-7 max-w-4xl p-5 sm:p-6">
        {!categories || !owners ? (
          <LoadingPanel />
        ) : (
          <RestaurantForm
            detailsRequired={false}
            categoryOptions={categories.data}
            ownerOptions={owners.data}
            submitLabel="Add restaurant"
            onSubmit={async (payload) => {
              const response = await adminApi.createRestaurant(payload);
              notify(response.message, 'success');
              navigate(`/admin/restaurants/${response.data.id}`, { replace: true });
            }}
          />
        )}
      </Card>
    </>
  );
}

function ManageRestaurant({ id }) {
  const { notify } = useNotice();
  const { data, error, isLoading, reload } = useApiData(`/api/admin/restaurants/${id}`);
  const { data: categories } = useApiData('/api/food-categories');
  const [dialog, setDialog] = useState(null);
  const [busy, setBusy] = useState(false);

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) return <ErrorPanel error={error} notFoundTitle="Restaurant not found" backTo="/admin/restaurants" backLabel="Back to restaurants" />;

  const restaurant = data.data;

  async function run(action) {
    setBusy(true);
    try {
      const response = await action();
      notify(response.message, 'success');
      setDialog(null);
      reload();
    } catch (requestError) {
      notify(describeApiError(requestError).message);
    } finally {
      setBusy(false);
    }
  }

  const statusTone = restaurant.is_archived ? 'rejected' : restaurant.status === 'active' ? 'approved' : 'suspended';

  return (
    <>
      <Link to="/admin/restaurants" className="text-[13px] font-semibold text-forest hover:underline tap-target">
        ← Restaurants
      </Link>
      <PageHeader title={restaurant.name} subtitle={`${restaurant.municipality_label} · ${restaurant.is_listed ? 'Visible to customers' : 'Hidden from customers'}`}>
        <div className="flex flex-wrap gap-2">
          <Button as={Link} to={`/admin/menu-items?restaurant_id=${restaurant.id}`} variant="outline">
            Manage menu
          </Button>
          {!restaurant.is_archived &&
            (restaurant.status === 'active' ? (
              <Button variant="outline" onClick={() => setDialog('suspend')}>
                Suspend
              </Button>
            ) : (
              <Button variant="outline" disabled={busy} onClick={() => run(() => adminApi.reactivateRestaurant(restaurant.id))}>
                Reactivate
              </Button>
            ))}
          {restaurant.is_archived ? (
            <Button disabled={busy} onClick={() => run(() => adminApi.restoreRestaurant(restaurant.id))}>
              Restore
            </Button>
          ) : (
            <Button variant="outline" onClick={() => setDialog('archive')} className="border-danger text-danger hover:bg-danger-soft">
              Archive
            </Button>
          )}
        </div>
      </PageHeader>

      <div className="mt-4 flex flex-wrap items-center gap-3 text-sm">
        <StatusBadge status={statusTone} label={restaurant.status_label} />
        {restaurant.status_reason && <span className="text-muted">Reason: {restaurant.status_reason}</span>}
        <span className="text-muted">
          {restaurant.menu_items_count} dishes · {restaurant.reviews_count} reviews · {restaurant.favorites_count} favorites ·{' '}
          {restaurant.rating?.average != null ? `${restaurant.rating.average.toFixed(1)}★ average` : 'not rated yet'}
        </span>
      </div>

      <div className="mt-7 grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <Card as="section" className="p-5 sm:p-6">
          <CardTitle className="text-lg">Restaurant details</CardTitle>
          <div className="mt-5">
            {categories ? (
              <RestaurantForm
                key={restaurant.id}
                restaurant={restaurant}
                detailsRequired={false}
                categoryOptions={categories.data}
                submitLabel="Save changes"
                onSubmit={async (payload) => {
                  const response = await adminApi.updateRestaurant(restaurant.id, payload);
                  notify(response.message, 'success');
                  reload();
                }}
              />
            ) : (
              <LoadingPanel />
            )}
          </div>
        </Card>

        <div className="space-y-6">
          <Card as="section" className="p-5 sm:p-6">
            <ImageUploader
              label="Restaurant photo"
              imageUrl={restaurant.image_url}
              onUpload={(file) => adminApi.uploadRestaurantImage(restaurant.id, file)}
              onRemove={() => adminApi.deleteRestaurantImage(restaurant.id)}
              onChanged={reload}
            />
          </Card>
          <OwnerCard restaurant={restaurant} onChanged={reload} />
          <Card as="section" className="p-5 sm:p-6">
            <CardTitle className="text-lg">History</CardTitle>
            {data.history.length === 0 ? (
              <p className="mt-3 text-sm text-muted">No recorded changes yet.</p>
            ) : (
              <ul className="mt-3 space-y-3 text-[13px]">
                {data.history.map((entry) => (
                  <li key={entry.id}>
                    <p>{entry.description}</p>
                    <p className="text-muted">
                      {entry.actor?.name ?? 'System'} · {formatDateTime(entry.created_at)}
                    </p>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>
      </div>

      {dialog === 'suspend' && <SuspendDialog restaurant={restaurant} onClose={() => setDialog(null)} onDone={(response) => run(async () => response)} />}
      <ConfirmDialog
        open={dialog === 'archive'}
        onClose={() => setDialog(null)}
        onConfirm={() => run(() => adminApi.archiveRestaurant(restaurant.id))}
        busy={busy}
        tone="danger"
        title={`Archive ${restaurant.name}?`}
        description="It disappears from DineAI for customers. Its menu, reviews, favorites and history are kept, and you can restore it at any time."
        confirmLabel="Archive restaurant"
        busyLabel="Archiving…"
      />
    </>
  );
}

export default function AdminRestaurantDetails() {
  const { id } = useParams();
  return id === 'new' ? <NewRestaurant /> : <ManageRestaurant key={id} id={id} />;
}
