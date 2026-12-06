<?php

declare(strict_types=1);

namespace App\Services\Integrations;

/**
 * The single source of the LMS Eight host policy.
 *
 * issued entry URLs may point at either the API host that consumes the SSO
 * ticket or the learning application. The retired `lms.eight.ir` host is
 * deliberately absent: no endpoint of this integration connects to it, and a
 * link on it must never be stored or emitted.
 */
final class LmsEightHostPolicy
{
    public const string API_HOST = 'apiwindow.eight.ir';

    public const string LEARNING_HOST = 'window.eight.ir';

    /** The retired LMS host. Never use it for an API call, link or fixture. */
    public const string RETIRED_HOST = 'lms.eight.ir';

    /**
     * @return list<string>
     */
    public static function allowedLinkHosts(): array
    {
        return [self::API_HOST, self::LEARNING_HOST];
    }

    public static function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower($host) : null;
    }

    public static function allowsIssuedLink(string $url): bool
    {
        $host = self::hostOf($url);

        return self::isHttpsUrl($url) && in_array($host, self::allowedLinkHosts(), true);
    }

    public static function allowsLearningLink(string $url): bool
    {
        return self::isHttpsUrl($url) && self::isLearningHost(self::hostOf($url));
    }

    public static function allowsApiBaseUrl(string $url): bool
    {
        return self::isHttpsUrl($url)
            && self::hostOf($url) === self::API_HOST
            && ! str_contains($url, '?')
            && ! str_contains($url, '#');
    }

    public static function allowsOrigin(string $origin): bool
    {
        return self::isHttpsUrl($origin, allowCustomPort: true)
            && self::hostOf($origin) !== self::RETIRED_HOST
            && parse_url($origin, PHP_URL_PATH) === null
            && ! str_contains($origin, '?')
            && ! str_contains($origin, '#');
    }

    public static function isLearningHost(?string $host): bool
    {
        return $host !== null && mb_strtolower($host) === self::LEARNING_HOST;
    }

    private static function isHttpsUrl(string $url, bool $allowCustomPort = false): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || str_contains($url, '\\')) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && mb_strtolower($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ($allowCustomPort || ($parts['port'] ?? 443) === 443);
    }
}
