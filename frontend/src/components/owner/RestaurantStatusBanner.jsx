import { Alert } from '../ui/FormField';

/** Tells the owner when (and why) customers can't see their restaurant. */
export default function RestaurantStatusBanner({ restaurant, className }) {
  if (!restaurant || restaurant.is_listed) return null;

  if (restaurant.is_archived) {
    return (
      <Alert className={className}>
        Your restaurant listing has been archived by a DineAI administrator, so customers can’t see it and it can’t be edited. Please contact DineAI support.
      </Alert>
    );
  }

  if (restaurant.status === 'suspended') {
    return (
      <Alert className={className}>
        Your restaurant is suspended and hidden from customers{restaurant.status_reason ? `: “${restaurant.status_reason}”` : '.'} You can keep updating it while an
        administrator reviews the issue.
      </Alert>
    );
  }

  return null;
}
