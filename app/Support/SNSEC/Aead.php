<?php

namespace App\Support\SNSEC;

use RuntimeException;

class Aead
{
    const KEY_BYTES = 32;
    const NONCE_BYTES = 24;
    const TAG_BYTES = 16;

    const METHOD_XCHACHA20_POLY1305 = 'xchacha20poly1305-ietf';
    const METHOD_AES256GCM = 'aes-256-gcm';

    protected static ?string $method = null;

    public static function method(): string
    {
        if (static::$method !== null) {
            return static::$method;
        }

        if (function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            static::$method = self::METHOD_XCHACHA20_POLY1305;
        } elseif (in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            static::$method = self::METHOD_AES256GCM;
        } else {
            throw new RuntimeException('no_aead_available');
        }

        return static::$method;
    }

    public static function usable(): bool
    {
        try {
            static::method();
            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public static function generateKey(): string
    {
        return random_bytes(self::KEY_BYTES);
    }

    public static function generateNonce(): string
    {
        return random_bytes(self::NONCE_BYTES);
    }

    /* Returns nonce(24) || ciphertext || tag */
    public static function seal(string $key, string $plaintext, string $aad = ''): string
    {
        static::assertKey($key);
        $nonce = static::generateNonce();
        return $nonce . static::sealWithNonce($key, $plaintext, $aad, $nonce);
    }

    public static function sealWithNonce(string $key, string $plaintext, string $aad, string $nonce): string
    {
        static::assertKey($key);
        if (strlen($nonce) !== self::NONCE_BYTES) {
            throw new RuntimeException('bad_nonce_length');
        }

        if (static::method() === self::METHOD_XCHACHA20_POLY1305) {
            return sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $key);
        }

        /* aes-256-gcm: nonce 12 bytes required — derive from 24-byte extended nonce */
        $shortNonce = substr(hash('sha256', $nonce, true), 0, 12);
        $tag = '';
        $ct = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $shortNonce, $tag, $aad, 16);
        if ($ct === false) {
            throw new RuntimeException('aead_seal_failed');
        }
        return $ct . $tag;
    }

    /* Returns plaintext or null on any authentication failure */
    public static function open(string $key, string $sealed, string $aad = ''): ?string
    {
        static::assertKey($key);
        if (strlen($sealed) <= self::NONCE_BYTES + self::TAG_BYTES) {
            return null;
        }
        $nonce = substr($sealed, 0, self::NONCE_BYTES);
        $body = substr($sealed, self::NONCE_BYTES);
        return static::openWithNonce($key, $body, $aad, $nonce);
    }

    public static function openWithNonce(string $key, string $body, string $aad, string $nonce): ?string
    {
        static::assertKey($key);
        if (strlen($nonce) !== self::NONCE_BYTES) {
            return null;
        }

        if (static::method() === self::METHOD_XCHACHA20_POLY1305) {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($body, $aad, $nonce, $key);
            return $plaintext === false ? null : $plaintext;
        }

        if (strlen($body) < 16) {
            return null;
        }
        $tag = substr($body, -16);
        $ct = substr($body, 0, strlen($body) - 16);
        $shortNonce = substr(hash('sha256', $nonce, true), 0, 12);
        $plaintext = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $shortNonce, $tag, $aad);
        return $plaintext === false ? null : $plaintext;
    }

    protected static function assertKey(string $key): void
    {
        if (strlen($key) !== self::KEY_BYTES) {
            throw new RuntimeException('bad_key_length');
        }
    }

}
