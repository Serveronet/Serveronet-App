<?php

namespace App\Support\SNSEC;

use App\Http\Consts;

/* Tunnel packet framing shared by middleware, tunnel dispatch and client. */
class SnsecWire
{
    public static function aad(string $sid, int $seq, string $direction, string $site_id): string
    {
        return Consts::snsecProto.'|'.$sid.'|'.$seq.'|'.$direction.'|'.$site_id;
    }

    public static function pad(string $plain): string
    {
        foreach (Consts::snsecPaddingBuckets as $bucket) {
            if (strlen($plain) <= $bucket) {
                return str_pad($plain, $bucket, ' ');
            }
        }
        return $plain;
    }

    public static function unpad(string $plain): string
    {
        return rtrim($plain, ' ');
    }

    public static function encodePacket(string $sid, int $seq, string $sealed): string
    {
        return base64_encode(json_encode([
            'sid' => $sid,
            'seq' => $seq,
            'ct' => base64_encode($sealed),
        ]));
    }

    public static function decodePacket(string $packet): ?array
    {
        $outer = json_decode(base64_decode($packet, true) ?: '', true);
        if (! is_array($outer) || ! isset($outer['sid'], $outer['seq'], $outer['ct'])) {
            return null;
        }
        $ct = base64_decode($outer['ct'], true);
        if ($ct === false) {
            return null;
        }
        return ['sid' => $outer['sid'], 'seq' => (int) $outer['seq'], 'ct' => $ct];
    }
}
