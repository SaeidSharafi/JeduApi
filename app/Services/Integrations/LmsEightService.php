<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Admin\Settings\Provisioning\LmsEightProviderSettingData;
use App\Data\Integrations\LmsEightLoginUrlData;
use App\Enums\System\SettingKeyEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Services\Cache\ProviderRateLimitLock;
use App\Services\Provisioning\AccessWindow;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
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

    public function __construct(SettingsService $settings, private readonly ProviderRateLimitLock $rateLimitLock)
    {
        parent::__construct($settings);
    }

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
        ?string $email,
        ?string $phone,
        string $idempotencyKey,
        string $requestId,
    ): void {
        $existing = $this->findUser($username, $requestId);

        $payload = [
            'username'   => $username,
            'first_name' => $firstName,
            'last_name'  => $lastName,
        ];

        // An existing provider account keeps its contact fields: sending a
        // different email/phone could link or overwrite the account. Fill only
        // a field the provider left empty; a new learner gets both.
        if ($email !== null && ($existing === null || blank($existing['email'] ?? null))) {
            $payload['email'] = $email;
        }

        if ($phone !== null && ($existing === null || blank($existing['phone'] ?? null))) {
            $payload['phone'] = $phone;
        }

        // The provider replays the cached response for a reused key. Include a
        // stable payload fingerprint so a later call that adds contact fields
        // is not answered from an earlier names-only creation response.
        $idempotencyKey .= ':'.mb_substr(hash('sha256', (string) json_encode($payload)), 0, 12);

        $this->request('POST', '/users', $payload, $requestId, extraHeaders: ['Idempotency-Key' => $idempotencyKey]);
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

        $rawUrl = data_get($response->json(), 'data.url');
        $url    = is_string($rawUrl) ? $rawUrl : '';
        $this->assertAllowedLink($url);

        return new LmsEightLoginUrlData(
            url: $url,
            expires_at: $this->validateLoginExpiry(data_get($response->json(), 'data.expires_at')),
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
        return LmsEightProviderSettingData::isConfigured($this->config);
    }

    /**
     * Read the existing provider learner, or null when the username is unknown.
     *
     * @return array<string, mixed>|null
     */
    private function findUser(string $username, string $requestId): ?array
    {
        try {
            $response = $this->request('GET', '/users/'.rawurlencode($username), null, $requestId);
        } catch (UnrecoverableProvisioningException $exception) {
            if ($exception->getCode() === 404) {
                return null;
            }

            throw $exception;
        }

        $data = data_get($response->json(), 'data');

        return is_array($data) ? $data : [];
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
            ->withoutRedirecting()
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
        $bucket = self::RATE_LIMIT_KEY.':'.hash('sha256', $this->config['api_key']);

        // The lock spans only the shared check and reservation, never the HTTP call.
        $retryAfter = $this->rateLimitLock->get($bucket.':reserve', static function () use ($bucket): int {
            if (RateLimiter::tooManyAttempts($bucket, self::RATE_LIMIT_PER_MINUTE)) {
                return max(1, RateLimiter::availableIn($bucket));
            }

            RateLimiter::hit($bucket, 60);

            return 0;
        });

        if ($retryAfter !== 0) {
            throw new RecoverableProvisioningException(
                __('messages.integration.http_error', ['status' => 429, 'endpoint' => $endpoint]),
                429,
                null,
                [
                    'endpoint'    => $endpoint,
                    'retry_after' => $retryAfter === false ? 1 : $retryAfter,
                ],
            );
        }
    }

    private function retryAfter(Response $response): ?int
    {
        $value = mb_trim($response->header('Retry-After') ?? '');
        if (ctype_digit($value)) {
            return max(1, (int) $value);
        }

        $format = 'D, d M Y H:i:s \\G\\M\\T';
        $date   = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format($format) !== $value) {
            return null;
        }

        return max(1, $date->getTimestamp() - now()->getTimestamp());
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

        if (! is_array($data)) {
            return [];
        }

        return array_values(array_map(static function (array $row): array {
            $url = $row['url'] ?? null;
            if (! is_string($url) || ! LmsEightHostPolicy::allowsLearningLink($url)) {
                unset($row['url']);
            }

            return $row;
        }, array_filter($data, 'is_array')));
    }

    private function validateLoginExpiry(mixed $value): string
    {
        if (is_string($value)
            && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value) === 1
        ) {
            $parsed = date_parse($value);
            if ($parsed['warning_count'] === 0 && $parsed['error_count'] === 0
                                               && CarbonImmutable::parse($value)->isFuture()) {
                return $value;
            }
        }

        throw new UnrecoverableProvisioningException(
            __('messages.integration.http_error', ['status' => 502, 'endpoint' => '/sso/login-url']),
            502,
            null,
            ['errorcode' => 'invalid_sso_expiry'],
        );
    }

    private function assertAllowedLink(string $url): void
    {
        if (LmsEightHostPolicy::allowsIssuedLink($url)) {
            return;
        }

        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.lms_eight_link_host_invalid'),
            0,
            null,
            ['errorcode' => 'link_host_invalid'],
        );
    }
}
