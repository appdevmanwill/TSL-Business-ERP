<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Pure-PHP RFC 6238 TOTP Two-Factor Authentication service ($0, offline, AI-off).
 *
 * Policy guarantees:
 * - Company 2FA is DISABLED by default until an administrator enables it.
 * - Compulsory 2FA NEVER applies to administrators/owners (admins remain exempt).
 * - Disabling company 2FA immediately stops 2FA prompts & compulsory checks for that company.
 */
class TwoFactorService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30;

    private const DIGITS = 6;

    private const WINDOW = 1;

    private const RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly SettingService $settings) {}

    public function companyPolicy(int $companyId): array
    {
        $enabled = (bool) $this->settings->get($companyId, 'two_factor_enabled', false);
        $requiredForNonAdmins = $enabled
            && (bool) $this->settings->get($companyId, 'two_factor_required_for_non_admins', false);

        return [
            'enabled' => $enabled,
            'required_for_non_admins' => $requiredForNonAdmins,
        ];
    }

    public function companyEnabled(int $companyId): bool
    {
        return (bool) $this->settings->get($companyId, 'two_factor_enabled', false);
    }

    public function isAdminExempt(User $user, int $companyId): bool
    {
        if ($user->isPlatformAdministrator()) {
            return true;
        }
        if ($user->roles()->wherePivot('company_id', $companyId)->whereIn('slug', ['owner', 'admin', 'super_admin'])->exists()) {
            return true;
        }

        return $user->hasPermission($companyId, 'settings.manage')
            || $user->hasPermission($companyId, 'users.manage');
    }

    public function isUserIndividuallyRequired(User $user, int $companyId): bool
    {
        if ($this->isAdminExempt($user, $companyId)) {
            return false;
        }

        return (bool) DB::table('company_user')
            ->where('company_id', $companyId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->value('two_factor_required');
    }

    public function isCompulsoryForUser(User $user, int $companyId): bool
    {
        $policy = $this->companyPolicy($companyId);
        if (! $policy['enabled']) {
            return false;
        }
        if ($this->isAdminExempt($user, $companyId)) {
            return false;
        }

        return $policy['required_for_non_admins'] || $this->isUserIndividuallyRequired($user, $companyId);
    }

    public function requiresEnrollment(User $user, int $companyId): bool
    {
        return $this->isCompulsoryForUser($user, $companyId) && ! $user->hasConfirmedTwoFactor();
    }

    public function mustChallengeAtLogin(User $user, ?Company $defaultCompany): bool
    {
        if (! $user->hasConfirmedTwoFactor()) {
            return false;
        }
        if ($defaultCompany && $this->companyEnabled($defaultCompany->id)) {
            return true;
        }
        $companyIds = $user->companies()->wherePivot('status', 'active')->where('companies.active', true)->pluck('companies.id');
        foreach ($companyIds as $companyId) {
            if ($this->companyEnabled((int) $companyId)) {
                return true;
            }
        }

        return false;
    }

    public function generateSecret(int $bytes = 20): string
    {
        return $this->base32Encode(random_bytes($bytes));
    }

    public function beginEnrollment(User $user): string
    {
        $secret = $this->generateSecret();
        $user->forceFill([
            'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();

        return $secret;
    }

    public function decryptedSecret(User $user): ?string
    {
        if (! filled($user->two_factor_secret)) {
            return null;
        }
        try {
            return Crypt::decryptString($user->two_factor_secret);
        } catch (\Throwable) {
            return null;
        }
    }

    public function provisioningUri(User $user, string $secret, ?Company $company = null): string
    {
        $issuer = trim((string) ($company?->name ?: config('app.name', 'TSL Business')));
        if ($issuer === '') {
            $issuer = 'TSL Business';
        }
        $label = rawurlencode($issuer.':'.$user->email);

        return sprintf(
            'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            $label,
            rawurlencode($secret),
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD
        );
    }

    public function confirmEnrollment(User $user, string $code): ?array
    {
        $secret = $this->decryptedSecret($user);
        if (! $secret) {
            return null;
        }
        $step = $this->matchTotpStep($secret, $code, $user->two_factor_last_step);
        if ($step === null) {
            return null;
        }
        $plainCodes = $this->generateRecoveryCodes();
        $hashedCodes = array_map(fn (string $plain) => Hash::make($plain), $plainCodes);

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode($hashedCodes, JSON_THROW_ON_ERROR)),
        ])->save();

        return $plainCodes;
    }

    public function regenerateRecoveryCodes(User $user): array
    {
        $plainCodes = $this->generateRecoveryCodes();
        $hashedCodes = array_map(fn (string $plain) => Hash::make($plain), $plainCodes);
        $user->forceFill([
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode($hashedCodes, JSON_THROW_ON_ERROR)),
        ])->save();

        return $plainCodes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    public function verifyCode(User $user, string $code): bool
    {
        if (! $user->hasConfirmedTwoFactor()) {
            return false;
        }
        $secret = $this->decryptedSecret($user);
        if (! $secret) {
            return false;
        }

        return DB::transaction(function () use ($user, $secret, $code) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $step = $this->matchTotpStep($secret, $code, $locked->two_factor_last_step);
            if ($step === null) {
                return false;
            }
            $locked->forceFill(['two_factor_last_step' => $step])->save();

            return true;
        });
    }

    public function verifyRecoveryCode(User $user, string $input): bool
    {
        $normalized = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim($input)) ?? '');
        if ($normalized === '' || ! $user->hasConfirmedTwoFactor()) {
            return false;
        }
        $formatted = strlen($normalized) === 12
            ? substr($normalized, 0, 4).'-'.substr($normalized, 4, 4).'-'.substr($normalized, 8, 4)
            : strtoupper(trim($input));

        return DB::transaction(function () use ($user, $formatted) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! filled($locked->two_factor_recovery_codes)) {
                return false;
            }
            try {
                $hashes = json_decode(Crypt::decryptString($locked->two_factor_recovery_codes), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return false;
            }
            if (! is_array($hashes)) {
                return false;
            }
            foreach ($hashes as $idx => $hash) {
                if (is_string($hash) && Hash::check($formatted, $hash)) {
                    unset($hashes[$idx]);
                    $remaining = array_values($hashes);
                    $locked->forceFill([
                        'two_factor_recovery_codes' => Crypt::encryptString(json_encode($remaining, JSON_THROW_ON_ERROR)),
                    ])->save();

                    return true;
                }
            }

            return false;
        });
    }

    public function remainingRecoveryCodeCount(User $user): int
    {
        if (! filled($user->two_factor_recovery_codes)) {
            return 0;
        }
        try {
            $hashes = json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true, 512, JSON_THROW_ON_ERROR);

            return is_array($hashes) ? count($hashes) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    public function currentCodeForSecret(string $secret, ?int $timestamp = null): string
    {
        $step = (int) floor(($timestamp ?? time()) / self::PERIOD);

        return $this->totpAtStep($secret, $step);
    }

    private function matchTotpStep(string $secret, string $code, ?int $lastUsedStep): ?int
    {
        $clean = preg_replace('/\s+/', '', trim($code)) ?? '';
        if (! preg_match('/^\d{6}$/', $clean)) {
            return null;
        }
        $currentStep = (int) floor(time() / self::PERIOD);
        for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
            $step = $currentStep + $offset;
            if ($step < 0 || ($lastUsedStep !== null && $step <= $lastUsedStep)) {
                continue;
            }
            if (hash_equals($this->totpAtStep($secret, $step), $clean)) {
                return $step;
            }
        }

        return null;
    }

    private function totpAtStep(string $secret, int $step): string
    {
        $key = $this->base32Decode($secret);
        $counter = pack('N2', ($step >> 32) & 0xFFFFFFFF, $step & 0xFFFFFFFF);
        $hash = hash_hmac('sha1', $counter, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($binary % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    private function generateRecoveryCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max = strlen($alphabet) - 1;
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $parts = [];
            for ($g = 0; $g < 3; $g++) {
                $chunk = '';
                for ($c = 0; $c < 4; $c++) {
                    $chunk .= $alphabet[random_int(0, $max)];
                }
                $parts[] = $chunk;
            }
            $codes[] = implode('-', $parts);
        }

        return $codes;
    }

    private function base32Encode(string $data): string
    {
        $bits = '';
        for ($i = 0, $len = strlen($data); $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
        }
        $output = '';
        for ($i = 0, $len = strlen($bits); $i < $len; $i += 5) {
            $chunk = substr($bits, $i, 5);
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $output .= self::BASE32_ALPHABET[bindec($chunk)];
        }

        return $output;
    }

    private function base32Decode(string $encoded): string
    {
        $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
        $bits = '';
        for ($i = 0, $len = strlen($clean); $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $output = '';
        for ($i = 0, $len = strlen($bits); $i + 8 <= $len; $i += 8) {
            $output .= chr(bindec(substr($bits, $i, 8)));
        }

        return $output;
    }
}
