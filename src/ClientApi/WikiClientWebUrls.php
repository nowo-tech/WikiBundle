<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use Nowo\WikiBundle\ClientApi\Contract\WikiClientWebUrlResolverInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientWebUrlTarget;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function in_array;
use function is_string;
use function parse_url;
use function preg_match;
use function strlen;
use function strtolower;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * 2.10.0 (client API v1): the `web_url` of an answer, from the host's {@see WikiClientWebUrlResolverInterface}. Only an
 * absolute `https:` or `http:` URL with a host, at most {@see self::MAX_LENGTH} bytes and without control characters or
 * whitespace, is kept; anything else, or a resolver that throws (logged by class name only), is null. Stateless.
 */
final readonly class WikiClientWebUrls
{
    /** Longest URL kept (bytes). */
    public const MAX_LENGTH = 2048;

    public function __construct(
        private WikiClientWebUrlResolverInterface $resolver,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function of(WikiClientWebUrlTarget $target): ?string
    {
        try {
            $url = $this->resolver->urlFor($target);
        } catch (Throwable $failure) {
            $this->logger->error('Wiki client API: the web URL resolver failed.', ['bundle' => 'nowo_wiki', 'exception_class' => $failure::class]);

            return null;
        }

        return $url !== null && self::isAbsolute($url) ? $url : null;
    }

    /** Whether a URL is an absolute `https:` or `http:` URL with a host, short and free of whitespace and controls. */
    public static function isAbsolute(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host   = parse_url($url, PHP_URL_HOST);

        return is_string($scheme) && in_array(strtolower($scheme), ['https', 'http'], true) && is_string($host) && $host !== '';
    }
}
