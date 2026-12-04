<?php

namespace App\Support\SNSEC;

class KeySchedule
{
    const LABEL_C2S = 'snsec-record-c2s-v1';
    const LABEL_S2C = 'snsec-record-s2c-v1';
    const LABEL_TICKET = 'snsec-ticket-v1';

    /* Canonical transcript string for signing and key derivation binding. */
    public static function transcript(string ...$parts): string
    {
        return implode('|', $parts);
    }

    /* Session key pair from the KEM shared secret + full transcript binding. */
    public static function sessionKeys(string $sharedSecret, string $transcript, string $siteId): array
    {
        return [
            'c2s' => static::derive($sharedSecret, $transcript . '|' . $siteId, self::LABEL_C2S),
            's2c' => static::derive($sharedSecret, $transcript . '|' . $siteId, self::LABEL_S2C),
        ];
    }

    public static function ticketKey(string $sharedSecret, string $siteId, string $visitorId): string
    {
        return static::derive($sharedSecret, $siteId . '|' . $visitorId, self::LABEL_TICKET);
    }

    /* HKDF-SHA256 with the KeySchedule domain as the info label. */
    public static function derive(string $secret, string $context, string $label, int $length = 32): string
    {
        return hash_hkdf('sha256', $secret, $length, $label . '|' . $context);
    }
}
