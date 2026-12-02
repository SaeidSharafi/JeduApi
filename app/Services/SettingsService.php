<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Cache\CacheStore;
use App\Enums\System\CacheKey;
use App\Enums\System\SettingKeyEnum;
use App\Events\StorefrontCacheInvalidated;
use App\Models\AdminActionLog;
use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

final class SettingsService
{
    /**
     * Keys on the admin integration settings surface — credentials only, never media.
     *
     * These keys skip `witImages()`: their payloads cannot contain media references,
     * and the payment gateways (whose icon is hydrated) must keep resolving media.
     */
    private const array INTEGRATION_KEYS = [
        SettingKeyEnum::IMS,
        SettingKeyEnum::MOODLE,
        SettingKeyEnum::SPOT_PLAYER,
        SettingKeyEnum::SKYROOM,
        SettingKeyEnum::NILIROOM,
        SettingKeyEnum::SMS_IPPANEL,
        SettingKeyEnum::SMS_NAVAPHONE,
    ];

    public function __construct(private readonly CacheStore $cache) {}

    public function get(SettingKeyEnum $key, mixed $default = null): mixed
    {
        $allSettings = $this->getAll();

        // Retrieve the specific setting model from the collection.
        $setting = $allSettings->get($key->value);

        // If the setting doesn't exist, return the default.
        if (! $setting) {
            return $default;
        }

        $value = $setting->value;

        // Decrypt secret fields for secret-bearing keys (backward-compatible: plaintext passes through).
        $secretFields = $key->readableSecretFields();

        if (is_array($value) && $secretFields !== []) {
            foreach ($secretFields as $field) {
                $stored = data_get($value, $field);
                if (is_string($stored)) {
                    data_set($value, $field, $this->tryDecrypt($stored));
                }
            }
        }

        // Integration keys store credentials — skip media resolution.
        if (is_array($value) && ! empty($value) && ! in_array($key, self::INTEGRATION_KEYS, true)) {
            return Setting::witImages($value);
        }

        return $value;
    }

    /**
     * Persists a setting value, invalidates the cache, and returns the Setting model.
     */
    public function set(SettingKeyEnum $key, mixed $value, string $type = 'json', ?string $group = null): Setting
    {
        if (is_array($value) && $key->hasSecrets()) {
            $value = $this->resolveSecretFields($key, $value);
        }

        $setting = Setting::setValue($key, $value, $type, $group);
        $this->forget();

        if ($key === SettingKeyEnum::DIGIPAY) {
            // A rotated credential must not keep authenticating with a token minted from the old one.
            $this->cache->forget(CacheKey::DigipayAccessToken);
        }

        $this->auditIntegrationWrite($key, $value);

        $storefrontTags = $key->storefrontTags();

        if ($storefrontTags !== []) {
            StorefrontCacheInvalidated::dispatch(...$storefrontTags);
        }

        return $setting;
    }

    /**
     * Forgets the settings cache. This is our public method for invalidation.
     */
    public function forget(): void
    {
        $this->cache->forget(CacheKey::Settings);
    }

    private function storedValue(SettingKeyEnum $key): mixed
    {
        $value = Setting::where('key', $key->value)->value('value');

        return is_string($value) ? json_decode($value, true) : $value;
    }

    /**
     * Apply the shared secret-write contract to a saved value.
     *
     * Omitted, null, and masked registered secrets keep the stored credential
     * (including a flat legacy value). A non-empty string replaces it and is
     * encrypted; an explicit empty string clears it.
     *
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function resolveSecretFields(SettingKeyEnum $key, array $value): array
    {
        $stored = null;

        foreach ($key->secretFields() as $field) {
            $submitted = data_get($value, $field);

            if ($submitted === null || $submitted === SettingSecretRedactor::REDACTED) {
                $stored ??= $this->storedValue($key);
                $retained = data_get($stored, $field) ?? $this->legacySecret($key, $stored, $field);

                if (is_string($retained) && $retained !== '') {
                    data_set($value, $field, $this->encryptIfPlaintext($retained));
                } elseif (Arr::has($value, $field)) {
                    // Keep the declared shape without inventing a credential.
                    data_set($value, $field, '');
                } else {
                    data_forget($value, $field);
                }

                continue;
            }

            if (! is_string($submitted)) {
                data_forget($value, $field);

                continue;
            }

            if ($submitted !== '') {
                data_set($value, $field, Crypt::encryptString($submitted));
            }
        }

        return $value;
    }

    /**
     * A flat pre-nesting credential stored under the same short name.
     */
    private function legacySecret(SettingKeyEnum $key, mixed $stored, string $field): ?string
    {
        if (! is_array($stored)) {
            return null;
        }

        $short = str_starts_with($field, 'config.') ? mb_substr($field, mb_strlen('config.')) : $field;

        if (! in_array($short, $key->legacySecretFields(), true)) {
            return null;
        }

        $legacy = data_get($stored, $short);

        return is_string($legacy) ? $legacy : null;
    }

    private function encryptIfPlaintext(string $value): string
    {
        return $this->isEncrypted($value) ? $value : Crypt::encryptString($value);
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * Creates an audit log entry when a secret-bearing setting is written.
     * Secret fields are redacted — never stored in the log.
     */
    private function auditIntegrationWrite(SettingKeyEnum $key, mixed $value): void
    {
        if (! $key->hasSecrets()) {
            return;
        }

        if (! auth('staff')->check()) {
            return;
        }

        $redactor  = new SettingSecretRedactor();
        $safeValue = $redactor->redact($key->value, $value);

        AdminActionLog::create([
            'admin_id'        => auth('staff')->id(),
            'action_type'     => 'update',
            'resource_type'   => 'integration_setting',
            'resource_id'     => null,
            'route_name'      => 'settings.integration.'.$key->value,
            'http_method'     => 'PUT',
            'request_data'    => ['key' => $key->value, 'value' => $safeValue],
            'response_status' => 200,
            'ip_address'      => request()->ip(),
            'user_agent'      => request()->userAgent(),
            'session_id'      => session()->getId(),
            'risk_level'      => 'high',
            'metadata'        => [
                'timestamp'       => now()->toISOString(),
                'integration_key' => $key->value,
            ],
        ]);
    }

    /**
     * Retrieves the entire collection of settings.
     * If not in the cache, it loads from the DB and caches it forever.
     */
    /**
     * @return Collection<int, Setting>
     */
    private function getAll(): Collection
    {
        return $this->cache->rememberForever(CacheKey::Settings, [], function (): Collection {
            // This closure only runs if the cache is empty.
            // It hits the database ONCE and then stores the result.
            return Setting::all()->keyBy('key');
        });
    }

    /**
     * Attempts to decrypt a string value.
     * Returns the original value if decryption fails (plaintext legacy value).
     */
    private function tryDecrypt(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            // Plaintext legacy value — return as-is for backward compatibility.
            return $value;
        }
    }
}
