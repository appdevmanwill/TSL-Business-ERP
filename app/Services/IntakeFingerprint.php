<?php

namespace App\Services;

/** Indexed duplicate signals are advisory, never a uniqueness or posting authority. */
final class IntakeFingerprint
{
    public static function keys(array $fields): array
    {
        $normalise = fn ($s) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim((string) $s)));
        $vendor = $normalise($fields['vendor'] ?? '');
        $reference = $normalise($fields['reference'] ?? '');
        $identity = $vendor !== '' && $reference !== '' ? hash('sha256', $vendor.'|'.$reference) : null;
        $amount = null;
        try {
            if ($vendor !== '' && ! empty($fields['date']) && ! empty($fields['currency']) && isset($fields['total']) && $fields['total'] !== '') {
                $amount = hash('sha256', implode('|', [$vendor, $fields['date'], strtoupper($fields['currency']), Money::fromDecimal($fields['total'])]));
            }
        } catch (\Throwable) {
        }

        return ['identity_sha256' => $identity, 'amount_sha256' => $amount];
    }
}
