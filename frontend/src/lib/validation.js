/**
 * Client-side checks that give instant feedback before a form is sent. Laravel's Form
 * Requests validate the same rules again, so these never replace server validation.
 */

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export function isValidEmail(value) {
  return EMAIL_PATTERN.test(String(value ?? '').trim());
}

/**
 * Returns `{ field: message }` for the problems found (empty when the values are fine).
 *
 * @param {Record<string, unknown>} values
 * @param {Record<string, Array<(value: unknown, values: Record<string, unknown>) => string | null>>} rules
 */
export function validate(values, rules) {
  return Object.fromEntries(
    Object.entries(rules)
      .map(([field, checks]) => [field, checks.map((check) => check(values[field], values)).find(Boolean)])
      .filter(([, message]) => message),
  );
}

export const required = (label) => (value) => (String(value ?? '').trim() === '' ? `Please enter your ${label}.` : null);

export const email = () => (value) => (String(value ?? '').trim() !== '' && !isValidEmail(value) ? 'Please enter a valid email address, e.g. you@example.com.' : null);

export const maxLength = (limit, label) => (value) => (String(value ?? '').length > limit ? `Your ${label} must be at most ${limit} characters.` : null);
