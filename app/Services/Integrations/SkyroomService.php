<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Integrations\SkyroomClientContract;
use App\Enums\System\SettingKeyEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Helpers\ProvisioningErrorContext;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class SkyroomService extends AbstractIntegrationService implements SkyroomClientContract
{
    private const int NOT_FOUND = 15;

    /**
     * @return array<string, mixed>
     */
    public function findOrCreateUser(User $user): array
    {
        $this->assertConfigured();
        $username = 'user-'.$user->id;

        try {
            $existing = $this->request('getUser', ['username' => $username]);

            return ['skyroom_user_id' => (int) $existing['id']];
        } catch (UnrecoverableProvisioningException $exception) {
            if (! $exception->isUnknownLearner()) {
                throw $exception;
            }
        }

        $skyroomUserId = $this->request('createUser', [
            'username' => $username,
            'password' => Str::random(16),
            'nickname' => $user->full_name ?? $username,
            'status'   => 1,
        ]);

        return ['skyroom_user_id' => (int) $skyroomUserId];
    }

    public function addUserToRoom(int $roomId, int $skyroomUserId): void
    {
        $this->assertConfigured();
        try {
            $this->request('addRoomUsers', [
                'room_id' => $roomId,
                'users'   => [['user_id' => $skyroomUserId]],
            ]);
        } catch (RecoverableProvisioningException $exception) {
            if (data_get($exception->metaData, 'skyroom_error_code') !== self::NOT_FOUND) {
                throw $exception;
            }

            // addRoomUsers names both a room and a user. Confirm which is absent using getUser.
            $this->request('getUser', ['user_id' => $skyroomUserId]);

            throw $exception;
        }
    }

    public function createLoginUrl(
        int $roomId,
        string $userId,
        string $nickname,
        int $access = 1,
        int $ttl = 3600,
    ): string {
        return (string) $this->request('createLoginUrl', [
            'room_id'    => $roomId,
            'user_id'    => $userId,
            'nickname'   => $nickname,
            'access'     => $access,
            'concurrent' => 1,
            'language'   => 'fa',
            'ttl'        => $ttl,
        ]);
    }

    protected function getSettingKey(): SettingKeyEnum
    {
        return SettingKeyEnum::SKYROOM;
    }

    protected function getConfigFallbackPath(): string
    {
        return 'provisioning.providers.skyroom';
    }

    protected function validateConfig(): bool
    {
        // Deliberately does NOT throw — just returns false. assertConfigured() throws.
        return ! empty($this->config['api_key']);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function request(string $action, array $params = []): mixed
    {
        $endpoint = ($this->config['base_url'] ?? '').'/'.$this->config['api_key'];
        $body     = array_filter(['action' => $action, 'params' => $params ?: null]);

        try {
            $response = Http::timeout(30)->acceptJson()->post($endpoint, $body);
        } catch (ConnectionException $e) {
            throw new RecoverableProvisioningException(
                __('messages.integration.skyroom.network_error', ['action' => $action, 'message' => $e->getMessage()]),
                previous: $e,
            );
        }

        if ($response->failed()) {
            // HTTP-level failure from Skyroom's infrastructure — recoverable
            throw new RecoverableProvisioningException(
                __('messages.integration.skyroom.http_error', ['action' => $action, 'status' => $response->status()]),
                $response->status(),
                null,
                [
                    'action'           => $action,
                    'http_status'      => $response->status(),
                    'endpoint'         => $endpoint,
                    'raw_body_snippet' => ProvisioningErrorContext::sanitizeBody($response->body()),
                ],
            );
        }

        $json = $response->json();

        if (! ($json['ok'] ?? false)) {
            $code    = filter_var($json['error_code'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $message = (string) ($json['error_message'] ?? __('messages.integration.skyroom.unknown_error'));
            $context = [
                'action'             => $action,
                'http_status'        => $response->status(),
                'endpoint'           => $endpoint,
                'skyroom_error_code' => $code,
                'raw_body_snippet'   => ProvisioningErrorContext::sanitizeBody($response->body()),
            ];

            $failure = __('messages.integration.skyroom.action_error', ['action' => $action, 'code' => $code, 'message' => $message]);
            if ($action === 'getUser' && $code === self::NOT_FOUND) {
                throw UnrecoverableProvisioningException::unknownLearner($failure, metadata: $context);
            }

            if ($code >= 1 && $code <= 10) {
                throw new UnrecoverableProvisioningException($failure, 0, null, $context);
            }

            throw new RecoverableProvisioningException($failure, 0, null, $context);
        }

        return $json['result'] ?? null;
    }
}
