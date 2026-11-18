import { Link } from 'react-router';
import RestaurantCard from '../../components/restaurant/RestaurantCard';
import Button from '../../components/ui/Button';
import EmptyState from '../../components/ui/EmptyState';
import { HeartIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useApiData } from '../../hooks/useApiData';
import { SOURCES } from '../../lib/endpoints';

export default function Favorites() {
  const { data, error, isLoading, reload } = useApiData('/api/customer/favorites');
  const restaurants = data?.data ?? [];

  return (
    <>
      <PageHeader title="Favorites" subtitle="Restaurants you saved. Saving restaurants also helps DineAI learn what you like." />

      {isLoading && !data && <LoadingPanel />}
      {error && !data && (
        <div className="mt-7">
          <ErrorPanel error={error} />
        </div>
      )}

      {data &&
        (restaurants.length === 0 ? (
          <EmptyState
            className="mt-7"
            icon={HeartIcon}
            title="No favorites yet"
            message="Tap “Save to favorites” on any restaurant page to keep it here."
            action={
              <Button as={Link} to="/restaurants">
                Browse restaurants
              </Button>
            }
          />
        ) : (
          <div className="mt-7 grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            {restaurants.map((restaurant) => (
              // Removing a favorite reloads the list so it disappears.
              <RestaurantCard key={restaurant.id} restaurant={restaurant} source={SOURCES.favorites} onFavoriteChange={(isFavorite) => !isFavorite && reload()} />
            ))}
          </div>
        ))}
    </>
  );
}
