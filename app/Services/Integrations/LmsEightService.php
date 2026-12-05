<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Integrations\LmsEightLoginUrlData;
use App\Enums\System\SettingKeyEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Services\Provisioning\AccessWindow;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * LMS Eight integration boundary.
 *
 * Every call shares one pipeline: Accept, Bearer, the configured Origin, a
 * caller-supplied X-Request-ID and the configured timeout. The provider's
 * error envelope is classified here rather than by the shared
 * `AbstractIntegrationService::handleHttpErrors()`, because that helper maps
 * every 4xx to an unrecoverable failure and reads Laravel's `errors` shape
 * instead of Eight's `error.details.fields`.
 */
final class LmsEightService extends AbstractIntegrationService implements LmsEightClientContract
{
    /**
     * The provider limits one API key to sixty requests per minute. The budget
     * is consumed here, per outgoing call, because a single provisioning flow
     * can make three calls (user sync, grant, active-course read).
     */
    public const string RATE_LIMIT_KEY = 'lms-eight-api';

    public const int RATE_LIMIT_PER_MINUTE = 60;

    /**
     * Hosts an issued link may point at. The retired `lms.eight.ir` host is
     * deliberately absent: no endpoint of this API connects to it.
     *
     * @var list<string>
     */
    private const array ALLOWED_LINK_HOSTS = [
        'apiwindow.eight.ir',
        'window.eight.ir',
    ];

    public function health(): bool
    {
        if (! $this->isReady()) {
            return false;
        }

        try {
            $response = $this->request('GET', '/health', null, 'lms-eight-health', authenticated: false);

            return data_get($response->json(), 'data.status') === 'ok';
        } catch (Throwable) {
            return false;
        }
    }

    public function createOrSyncUser(
        string $username,
        string $firstName,
        string $lastName,
        string $idempotencyKey,
        string $requestId,
    ): void {
        // Never send email or phone: the provider links an existing platform
        // account when either matches, which would attach this learner to it.
        $this->request('POST', '/users', [
            'username'   => $username,
            'first_name' => $firstName,
            'last_name'  => $lastName,
        ], $requestId, extraHeaders: ['Idempotency-Key' => $idempotencyKey]);
    }

    public function grantCourseAccess(
        string $username,
        string $courseId,
        AccessWindow $window,
        string $requestId,
    ): void {
        $payload = $this->windowPayload($window);

        $this->request(
            'PUT',
            $this->coursePath($username, $courseId),
            // An unlimited window is the JSON object `{}`, not an empty array.
            $payload === [] ? (object) [] : $payload,
            $requestId,
        );
    }

    public function revokeCourseAccess(string $username, string $courseId, string $requestId): void
    {
        $this->request('DELETE', $this->coursePath($username, $courseId), null, $requestId);
    }

    public function listActiveCourses(string $username, string $requestId): array
    {
        $response = $this->request('GET', '/users/'.rawurlencode($username).'/courses', null, $requestId);

        return $this->listData($response);
    }

    public function listCourseModules(string $courseId, string $username, ?string $type, string $requestId): array
    {
        $query = ['username' => $username];
        if ($type !== null && $type !== '') {
            $query['type'] = $type;
        }

        $response = $this->request(
            'GET',
            '/courses/'.rawurlencode($courseId).'/modules',
            $query,
            $requestId,
        );

        return $this->listData($response);
    }

    public function getCourseProgress(string $username, string $courseId, string $requestId): array
    {
        $response = $this->request(
            'GET',
            $this->coursePath($username, $courseId).'/progress',
            null,
            $requestId,
        );

        $data = data_get($response->json(), 'data');

        return is_array($data) ? $data : [];
    }

    public function createLoginUrl(string $username, ?string $redirectUrl, string $requestId): LmsEightLoginUrlData
    {
        $payload = ['username' => $username];
        if ($redirectUrl !== null && $redirectUrl !== '') {
            $payload['redirect_url'] = $redirectUrl;
        }

        $response = $this->request('POST', '/sso/login-url', $payload, $requestId);

        $url = (string) data_get($response->json(), 'data.url');
        $this->assertAllowedLink($url);

        return new LmsEightLoginUrlData(
            url: $url,
            expires_at: (string) data_get($response->json(), 'data.expires_at'),
        );
    }

    protected function getSettingKey(): SettingKeyEnum
    {
        return SettingKeyEnum::LMS_EIGHT;
    }

    protected function getConfigFallbackPath(): string
    {
        return 'provisioning.providers.lms_eight';
    }

    protected function validateConfig(): bool
    {
        // Deliberately does NOT throw — just returns false. assertConfigured() throws.
        return ! empty($this->config['base_url'])
            && ! empty($this->config['api_key'])
            && ! empty($this->config['origin']);
    }

    /**
     * @param  array<string, mixed>|object|null  $payload
     * @param  array<string, string>  $extraHeaders
     */
    private function request(
        string $method,
        string $endpoint,
        array|object|null $payload,
        string $requestId,
        bool $authenticated = true,
        array $extraHeaders = [],
    ): Response {
        $this->assertConfigured();
        $this->consumeRateLimit($endpoint);

        $headers = array_merge([
            'Origin'       => (string) $this->config['origin'],
            'X-Request-ID' => $requestId,
        ], $extraHeaders);

        $http = Http::baseUrl(mb_rtrim((string) $this->config['base_url'], '/'))
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withHeaders($headers);

        if ($authenticated) {
            $http = $http->withToken((string) $this->config['api_key']);
        }

        try {
            $response = match ($method) {
                'GET'    => $http->get($endpoint, $payload ?? []),
                'POST'   => $http->post($endpoint, $payload ?? []),
                'PUT'    => $http->put($endpoint, $payload ?? []),
                'DELETE' => $http->delete($endpoint, $payload ?? []),
                default  => throw new UnrecoverableProvisioningException(
                    __('messages.integration.http_error', ['status' => 0, 'endpoint' => $endpoint])
                ),
            };
        } catch (ConnectionException $exception) {
            throw new RecoverableProvisioningException(
                __('messages.integration.http_error', ['status' => 0, 'endpoint' => $endpoint]),
                0,
                $exception,
                ['endpoint' => $endpoint, 'transport' => true],
            );
        }

        $this->assertSuccessful($response, $endpoint);

        return $response;
    }

    private function assertSuccessful(Response $response, string $endpoint): void
    {
        if ($response->successful()) {
            return;
        }

        $status  = $response->status();
        $error   = (array) data_get($response->json(), 'error', []);
        $code    = (string) ($error['code'] ?? '');
        $message = __('messages.integration.http_error', ['status' => $status, 'endpoint' => $endpoint]);

        $metaData = array_filter([
            'http_status'      => $status,
            'endpoint'         => $endpoint,
            'errorcode'        => $code !== '' ? $code : null,
            'retry_after'      => $this->retryAfter($response),
            'provider_message' => mb_substr((string) ($error['message'] ?? ''), 0, 500),
            'raw_body_snippet' => $this->sanitizeBody($response->body()),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        if ($status === 429 || $status >= 500) {
            throw new RecoverableProvisioningException($message, $status, null, $metaData);
        }

        if ($status === 403 && $code === 'course_access_denied') {
            // The ordinary "no live access" answer while reading modules or
            // progress; readers degrade instead of turning it into manual action.
            throw new ResourceNotProvisionedException($message, $status, null, $metaData);
        }

        $fields = data_get($error, 'details.fields');
        if (is_array($fields) && $fields !== []) {
            $metaData['validation_errors'] = $fields;
        }

        throw new UnrecoverableProvisioningException($message, $status, null, $metaData);
    }

    /**
     * Spend one token of the provider's per-key budget for this call.
     *
     * A request that would exceed the budget is refused before it leaves the
     * process, as a recoverable failure carrying the wait the queue job needs.
     * It never sleeps here: a worker must not block a request cycle.
     */
    private function consumeRateLimit(string $endpoint): void
    {
        if (RateLimiter::tooManyAttempts(self::RATE_LIMIT_KEY, self::RATE_LIMIT_PER_MINUTE)) {
            throw new RecoverableProvisioningException(
                __('messages.integration.http_error', ['status' => 429, 'endpoint' => $endpoint]),
                429,
                null,
                [
                    'endpoint'    => $endpoint,
                    'retry_after' => max(1, RateLimiter::availableIn(self::RATE_LIMIT_KEY)),
                ],
            );
        }

        RateLimiter::hit(self::RATE_LIMIT_KEY, 60);
    }

    /**
     * The response header block carries Retry-After, so read it defensively:
     * a non-numeric value (an HTTP date) is ignored rather than cast to zero.
     */
    private function retryAfter(Response $response): ?int
    {
        $value = $response->header('Retry-After');
        if (! is_string($value) || ! is_numeric($value)) {
            return null;
        }

        return max(1, (int) $value);
    }

    /**
     * @return array<string, string>
     */
    private function windowPayload(AccessWindow $window): array
    {
        $start = $window->startTimestamp();
        $end   = $window->endTimestamp();

        if ($start === null && $end !== null) {
            // The guide documents both-empty (unlimited) and both-present; an
            // end without a start is an undocumented shape. Refuse it instead
            // of guessing which boundary the provider would apply.
            throw new UnrecoverableProvisioningException(__('messages.provisioning.invalid_access_window'));
        }

        if ($start === null) {
            return [];
        }

        $payload = ['starts_at' => CarbonImmutable::createFromTimestampUTC($start)->toISOString()];
        if ($end !== null) {
            $payload['ends_at'] = CarbonImmutable::createFromTimestampUTC($end)->toISOString();
        }

        return $payload;
    }

    private function coursePath(string $username, string $courseId): string
    {
        return '/users/'.rawurlencode($username).'/courses/'.rawurlencode($courseId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listData(Response $response): array
    {
        $data = data_get($response->json(), 'data');

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private function assertAllowedLink(string $url): void
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || ! in_array(mb_strtolower($host), self::ALLOWED_LINK_HOSTS, true)) {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.lms_eight_link_host_invalid'),
                0,
                null,
                ['errorcode' => 'link_host_invalid'],
            );
        }
    }
}
