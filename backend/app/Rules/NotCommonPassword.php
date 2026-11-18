<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/**
 * Rejects new passwords that only meet the complexity rules by decorating a well-known
 * word ("Password123!", "P@ssw0rd2026!"), that repeat a handful of characters
 * ("Aa1!Aa1!Aa1!"), or that contain the account's own email name.
 *
 * Works offline. The Have I Been Pwned check (`uncompromised()`) in Password::defaults()
 * covers leaked passwords beyond this list.
 */
class NotCommonPassword implements DataAwareRule, ValidationRule
{
    /** Lowercase base words that appear at the top of every leaked-password list. */
    private const COMMON_WORDS = [
        'password', 'passwort', 'passcode', 'welcome', 'qwerty', 'qwertyuiop', 'asdfgh', 'asdfghjkl', 'zxcvbn', 'zxcvbnm',
        'letmein', 'iloveyou', 'iloveu', 'admin', 'administrator', 'login', 'changeme', 'secret', 'default', 'guest',
        'master', 'dragon', 'monkey', 'shadow', 'sunshine', 'princess', 'football', 'baseball', 'basketball', 'superman',
        'batman', 'trustno', 'abc', 'abcd', 'abcde', 'abcdef', 'abcdefg', 'abcdefgh', 'test', 'tester', 'user',
        'dineai', 'mindoro', 'philippines', 'pilipinas', 'mahalkita', 'mahal', 'restaurant', 'customer', 'owner',
    ];

    /** Common letter-for-symbol substitutions ("p@ssw0rd" reads as "password"). */
    private const SUBSTITUTIONS = ['@' => 'a', '4' => 'a', '8' => 'b', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '$' => 's', '5' => 's', '7' => 't', '+' => 't'];

    private const MIN_UNIQUE_CHARACTERS = 6;

    private const MIN_EMAIL_NAME_LENGTH = 4;

    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $password = mb_strtolower((string) $value);

        if (count(array_unique(mb_str_split($password))) < self::MIN_UNIQUE_CHARACTERS) {
            $fail('The :attribute repeats too few different characters. Please choose a less predictable password.');

            return;
        }

        if ($this->isDecoratedCommonWord($password)) {
            $fail('The :attribute is too common. Please avoid well-known words such as "password" or "welcome".');

            return;
        }

        $emailName = $this->emailName();
        if ($emailName !== null && str_contains($password, $emailName)) {
            $fail('The :attribute must not contain your email address.');
        }
    }

    /**
     * Strips the digits and symbols people wrap around a word ("Password123!") and undoes
     * look-alike substitutions ("P@ssw0rd!"), then compares what is left with the list.
     */
    private function isDecoratedCommonWord(string $password): bool
    {
        $lettersOnly = preg_replace('/[^a-z]/', '', $password);
        $core = preg_replace('/^[^a-z]+|[^a-z]+$/', '', $password) ?: $password;
        $deSubstituted = preg_replace('/[^a-z]/', '', strtr($core, self::SUBSTITUTIONS));

        return in_array($lettersOnly, self::COMMON_WORDS, true)
            || in_array($deSubstituted, self::COMMON_WORDS, true);
    }

    /** The part of the account's email before the "@", from the form or the signed-in user. */
    private function emailName(): ?string
    {
        $email = $this->data['email'] ?? Auth::user()?->email;
        $name = mb_strtolower(trim(strstr((string) $email, '@', true) ?: ''));

        return mb_strlen($name) >= self::MIN_EMAIL_NAME_LENGTH ? $name : null;
    }
}
