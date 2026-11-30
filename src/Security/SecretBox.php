<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Symmetric encryption (libsodium secretbox) for secrets that must be recoverable, e.g. customer webhook secrets.
 */
final class SecretBox
{
    public function __construct(private readonly string $encryptionKey)
    {
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    public function decrypt(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if (false === $raw || \strlen($raw) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Invalid ciphertext.');
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key());
        if (false === $plain) {
            throw new \RuntimeException('Decryption failed.');
        }

        return $plain;
    }

    private function key(): string
    {
        $key = base64_decode($this->encryptionKey, true);
        if (false === $key || \SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($key)) {
            throw new \RuntimeException('APP_ENCRYPTION_KEY must be 32 random bytes, base64 encoded.');
        }

        return $key;
    }
}
