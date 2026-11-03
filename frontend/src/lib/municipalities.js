/**
 * The seven municipalities of Oriental Mindoro's 2nd District, for forms.
 * Pola is in the 1st District and is never offered. Laravel validates the same list.
 */
export const SECOND_DISTRICT_MUNICIPALITIES = ['Bansud', 'Bongabong', 'Bulalacao', 'Gloria', 'Mansalay', 'Pinamalayan', 'Roxas'].map((label) => ({
  value: label.toLowerCase(),
  label,
}));
