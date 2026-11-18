/**
 * Dish attributes for menu forms. Mirrors App\Enums\FoodAttribute; Laravel validates
 * the same list, and customer-facing pages use the labels the API returns.
 */
export const FOOD_ATTRIBUTES = [
  { value: 'spicy', label: 'Spicy' },
  { value: 'vegetarian', label: 'Vegetarian' },
  { value: 'no_pork', label: 'No pork' },
  { value: 'for_sharing', label: 'Good for sharing' },
  { value: 'kid_friendly', label: 'Kid-friendly' },
];

/** Mirrors App\Enums\ReviewReportReason. */
export const REPORT_REASONS = [
  { value: 'spam', label: 'Spam or advertising' },
  { value: 'offensive', label: 'Offensive or abusive language' },
  { value: 'off_topic', label: 'Not about this restaurant' },
  { value: 'false_information', label: 'False or misleading' },
  { value: 'other', label: 'Something else' },
];
