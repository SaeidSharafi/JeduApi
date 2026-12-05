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

        return $host !== null && in_array($host, self::allowedLinkHosts(), true);
    }

    public static function isLearningHost(?string $host): bool
    {
        return $host !== null && mb_strtolower($host) === self::LEARNING_HOST;
    }
}
