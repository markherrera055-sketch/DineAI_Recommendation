import { Cell, DataTable } from '../../components/admin/Table';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import { useApiData } from '../../hooks/useApiData';

export default function AdminFoodCategories() {
  const { data, error, isLoading } = useApiData('/api/admin/food-categories');
  const categories = data?.data ?? [];

  return (
    <>
      <PageHeader
        title="Food Categories"
        subtitle="The categories customers choose during personalization and restaurants are filtered by on the map."
      />

      <div className="mt-7">
        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable columns={['Category', 'Slug', 'Restaurants', 'Customers who chose it']} isLoading={isLoading} isEmpty={categories.length === 0} emptyMessage="No categories yet.">
            {categories.map((category) => (
              <tr key={category.id}>
                <Cell className="font-semibold">{category.name}</Cell>
                <Cell className="font-mono text-[13px] text-muted">{category.slug}</Cell>
                <Cell>{category.restaurants_count}</Cell>
                <Cell>{category.customers_count}</Cell>
              </tr>
            ))}
          </DataTable>
        )}
        <p className="mt-3 text-[13px] text-muted">
          The category list is fixed for now because personalization and the Explore Map share it. Changes are made in the FoodCategorySeeder.
        </p>
      </div>
    </>
  );
}
