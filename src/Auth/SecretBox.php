<?php

declare(strict_types=1);

namespace Lanlist\Auth;

/**
 * Encrypts small secrets (two-factor keys) for the database with libsodium, using
 * LANLIST_SECRET_KEY from /etc/lanlist/config.env (64 hex characters). A copy of the database alone
 * then can't be used to make login codes.
 *
 * Stored form: "v1:" . base64(nonce . ciphertext).
 */
final class SecretBox
{
    private const PREFIX = 'v1:';

    private string $key;

    /** @throws \RuntimeException when the key is missing or not 32 bytes of hex */
    public function __construct(string $hexKey)
    {
        $key = preg_match('/^[0-9a-f]{64}$/i', $hexKey) ? hex2bin($hexKey) : false;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('LANLIST_SECRET_KEY is missing or is not 64 hex characters.');
        }

        $this->key = $key;
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    /** @throws \RuntimeException when the value was not made with this key, or is damaged */
    public function decrypt(string $stored): string
    {
        $raw = str_starts_with($stored, self::PREFIX) ? base64_decode(substr($stored, strlen(self::PREFIX)), true) : false;
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Not an encrypted secret.');
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key
        );

        if ($plain === false) {
            throw new \RuntimeException('Could not decrypt the secret: wrong key, or damaged.');
        }

        return $plain;
    }
}
