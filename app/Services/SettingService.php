<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;

class SettingService
{
    public function get(?int $companyId, string $key, mixed $default = null): mixed
    {
        $setting = Setting::where('company_id', $companyId)->where('key', $key)->first();
        if (! $setting) {
            return $default;
        }
        if ($setting->encrypted) {
            // A secret such as "1234", "true", or "null" is still an exact
            // string. JSON coercion would silently change the SMTP credential.
            return Crypt::decryptString($setting->value);
        }
        $value = (string) $setting->value;
        if (in_array($key, ['default_theme', 'pwa_name', 'locale', 'timezone', 'smtp_host', 'smtp_username', 'from_email', 'from_name'], true)) {
            return $value;
        }
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    public function set(?int $companyId, string $group, string $key, mixed $value, bool $encrypted = false): Setting
    {
        $serialized = is_scalar($value) || $value === null ? (string) $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($encrypted) {
            $serialized = Crypt::encryptString($serialized);
        }

        return Setting::updateOrCreate(['company_id' => $companyId, 'key' => $key], [
            'group' => $group, 'value' => $serialized, 'encrypted' => $encrypted,
        ]);
    }
}
