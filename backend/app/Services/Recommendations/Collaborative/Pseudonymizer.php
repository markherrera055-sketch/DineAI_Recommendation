<?php

namespace App\Services\Recommendations\Collaborative;

/**
 * Keyed pseudonyms for KNN training data (config `dineai.knn.pseudonym_key`,
 * env DINEAI_KNN_PSEUDONYM_KEY):
 *
 *   pseudonym = first 32 hex of HMAC-SHA256(key, "user:{id}")
 *   self tag  = first 16 hex of SHA-256("dineai-knn-self:" + pseudonym)
 *   key id    = first 12 hex of HMAC-SHA256(key, "dineai-knn-key-id")
 *
 * Exported datasets carry only pseudonyms, so the training machine never sees user ids.
 * Without the key a pseudonym can't be linked back to a customer. The model stores self tags
 * so the server can skip a customer's own row; the key id tells whether a model was trained
 * with the current key.
 */
final class Pseudonymizer
{
    public const MIN_KEY_LENGTH = 32;

    public function __construct(private ?string $key) {}

    public static function fromConfig(): self
    {
        $key = config('dineai.knn.pseudonym_key');

        return new self(is_string($key) ? $key : null);
    }

    public function isConfigured(): bool
    {
        return is_string($this->key) && strlen($this->key) >= self::MIN_KEY_LENGTH;
    }

    public function pseudonym(int $userId): string
    {
        return substr(hash_hmac('sha256', "user:{$userId}", $this->key()), 0, 32);
    }

    public function selfTag(int $userId): string
    {
        return substr(hash('sha256', 'dineai-knn-self:'.$this->pseudonym($userId)), 0, 16);
    }

    public function keyId(): string
    {
        return substr(hash_hmac('sha256', 'dineai-knn-key-id', $this->key()), 0, 12);
    }

    private function key(): string
    {
        if (! $this->isConfigured()) {
            throw new KnnUnavailableException(KnnUnavailableException::KEY_MISSING, 'DINEAI_KNN_PSEUDONYM_KEY is not set or shorter than '.self::MIN_KEY_LENGTH.' characters. Generate one with: php -r "echo bin2hex(random_bytes(32));"');
        }

        return $this->key;
    }
}
