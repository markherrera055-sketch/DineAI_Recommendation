/**
 * Live feedback for the password policy Laravel enforces on every NEW password
 * (Password::defaults() in AppServiceProvider + App\Rules\NotCommonPassword).
 * Laravel is the authority: it also checks the Have I Been Pwned breach list, which
 * the browser can't. Signing in never applies this policy.
 */

export const PASSWORD_MIN_LENGTH = 12;
export const PASSWORD_MAX_LENGTH = 72;

export const PASSWORD_REQUIREMENTS = [
  { id: 'length', label: `At least ${PASSWORD_MIN_LENGTH} characters`, short: `${PASSWORD_MIN_LENGTH}+ chars`, test: (value) => value.length >= PASSWORD_MIN_LENGTH && value.length <= PASSWORD_MAX_LENGTH },
  { id: 'upper', label: 'An uppercase letter (A–Z)', short: 'A–Z', test: (value) => /\p{Lu}/u.test(value) },
  { id: 'lower', label: 'A lowercase letter (a–z)', short: 'a–z', test: (value) => /\p{Ll}/u.test(value) },
  { id: 'number', label: 'A number (0–9)', short: '0–9', test: (value) => /\p{N}/u.test(value) },
  { id: 'symbol', label: 'A symbol (e.g. ! @ # $)', short: 'Symbol', test: (value) => /[\p{Z}\p{S}\p{P}]/u.test(value) },
];

/** Same list and substitutions as App\Rules\NotCommonPassword. */
const COMMON_WORDS = new Set([
  'password', 'passwort', 'passcode', 'welcome', 'qwerty', 'qwertyuiop', 'asdfgh', 'asdfghjkl', 'zxcvbn', 'zxcvbnm',
  'letmein', 'iloveyou', 'iloveu', 'admin', 'administrator', 'login', 'changeme', 'secret', 'default', 'guest',
  'master', 'dragon', 'monkey', 'shadow', 'sunshine', 'princess', 'football', 'baseball', 'basketball', 'superman',
  'batman', 'trustno', 'abc', 'abcd', 'abcde', 'abcdef', 'abcdefg', 'abcdefgh', 'test', 'tester', 'user',
  'dineai', 'mindoro', 'philippines', 'pilipinas', 'mahalkita', 'mahal', 'restaurant', 'customer', 'owner',
]);
const SUBSTITUTIONS = { '@': 'a', 4: 'a', 8: 'b', 3: 'e', 1: 'i', '!': 'i', 0: 'o', $: 's', 5: 's', 7: 't', '+': 't' };

function predictabilityIssue(password, email) {
  const lower = password.toLowerCase();

  if (new Set(lower).size < 6) return 'Uses too few different characters.';

  const lettersOnly = lower.replace(/[^a-z]/g, '');
  const core = lower.replace(/^[^a-z]+|[^a-z]+$/g, '') || lower;
  const deSubstituted = [...core].map((char) => SUBSTITUTIONS[char] ?? char).join('').replace(/[^a-z]/g, '');
  if (COMMON_WORDS.has(lettersOnly) || COMMON_WORDS.has(deSubstituted)) return 'Too common. Avoid words like “password” or “welcome”.';

  const emailName = (email ?? '').trim().toLowerCase().split('@')[0];
  if (emailName.length >= 4 && lower.includes(emailName)) return 'Must not contain your email address.';

  return null;
}

/**
 * @returns {{ checks: Array<{id: string, label: string, short: string, met: boolean}>, strength: 'weak'|'medium'|'strong'|null, issue: string|null, meetsPolicy: boolean }}
 */
export function evaluatePassword(password = '', email = '') {
  const checks = PASSWORD_REQUIREMENTS.map(({ id, label, short, test }) => ({ id, label, short, met: test(password) }));

  if (password === '') return { checks, strength: null, issue: null, meetsPolicy: false };

  const issue = predictabilityIssue(password, email);
  const meetsPolicy = checks.every((check) => check.met) && issue === null;
  const variety = new Set(password).size;

  let strength = 'weak';
  if (meetsPolicy) strength = password.length >= 16 && variety >= 10 ? 'strong' : 'medium';

  return { checks, strength, issue, meetsPolicy };
}

const ALPHABETS = {
  upper: 'ABCDEFGHJKLMNPQRSTUVWXYZ',
  lower: 'abcdefghijkmnpqrstuvwxyz',
  number: '23456789',
  symbol: '!@#$%*?-_+=',
};

/** Unbiased random index below `max` from the browser's cryptographic RNG. */
function randomIndex(max) {
  const limit = 2 ** 32 - (2 ** 32 % max);
  const buffer = new Uint32Array(1);
  do crypto.getRandomValues(buffer);
  while (buffer[0] >= limit);
  return buffer[0] % max;
}

/**
 * A random password that always meets the policy: at least one character from every
 * class, no look-alike characters (0/O, 1/l/I) so it is easy to read out, then shuffled.
 */
export function generateStrongPassword(length = 16) {
  const all = Object.values(ALPHABETS).join('');
  const characters = Object.values(ALPHABETS).map((set) => set[randomIndex(set.length)]);
  while (characters.length < length) characters.push(all[randomIndex(all.length)]);

  for (let index = characters.length - 1; index > 0; index -= 1) {
    const swap = randomIndex(index + 1);
    [characters[index], characters[swap]] = [characters[swap], characters[index]];
  }

  const password = characters.join('');
  return evaluatePassword(password).meetsPolicy ? password : generateStrongPassword(length);
}
