import { cn } from '../../lib/cn';
import { MUNICIPALITIES } from '../../lib/district';

function Chip({ selected, onClick, children }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={selected}
      className={cn(
        'inline-flex h-9 items-center gap-1.5 rounded-full border px-3.5 text-[13px] font-medium transition-colors',
        selected ? 'border-forest bg-forest text-white' : 'border-line bg-white text-ink hover:border-forest/40 hover:bg-mint',
      )}
    >
      {children}
    </button>
  );
}

function Group({ label, id, children }) {
  return (
    <fieldset aria-labelledby={id}>
      <legend id={id} className="text-xs font-semibold tracking-wide text-muted uppercase">
        {label}
      </legend>
      <div className="mt-2.5 flex flex-wrap gap-2">{children}</div>
    </fieldset>
  );
}

/**
 * Municipality, food category and budget filters for the Explore Map.
 * An empty string means "no filter" for every field. `showCategory={false}` leaves the food
 * category out, for pages that offer it elsewhere (the Explore Map's chip row).
 */
export default function MapFilters({ filters, onChange, categories, budgets, preferredMunicipality, showCategory = true }) {
  const set = (field) => (value) => onChange({ ...filters, [field]: value });

  return (
    <div className="space-y-6">
      <Group label="Municipality" id="filter-municipality">
        <Chip selected={filters.municipality === ''} onClick={() => set('municipality')('')}>
          All municipalities
        </Chip>
        {MUNICIPALITIES.map((municipality) => (
          <Chip key={municipality.value} selected={filters.municipality === municipality.value} onClick={() => set('municipality')(municipality.value)}>
            {municipality.label}
            {municipality.value === preferredMunicipality && (
              <span
                className={cn('size-1.5 rounded-full', filters.municipality === municipality.value ? 'bg-lime' : 'bg-tangerine')}
                title="Your saved municipality"
                aria-label="(your saved municipality)"
              />
            )}
          </Chip>
        ))}
      </Group>

      {showCategory && (
        <div>
          <label htmlFor="filter-category" className="text-xs font-semibold tracking-wide text-muted uppercase">
            Food category
          </label>
          <select
            id="filter-category"
            value={filters.category}
            onChange={(event) => set('category')(event.target.value)}
            className="mt-2.5 h-11 w-full rounded-lg border border-line bg-white px-3 text-sm text-ink focus:border-forest focus:outline-none"
          >
            <option value="">All food categories</option>
            {categories.map((category) => (
              <option key={category.slug} value={category.slug}>
                {category.name}
              </option>
            ))}
          </select>
        </div>
      )}

      <Group label="Budget per dish" id="filter-budget">
        <Chip selected={filters.budget === ''} onClick={() => set('budget')('')}>
          Any budget
        </Chip>
        {budgets.map((budget) => (
          <Chip key={budget.value} selected={filters.budget === budget.value} onClick={() => set('budget')(budget.value)}>
            {budget.label}
          </Chip>
        ))}
      </Group>
    </div>
  );
}
