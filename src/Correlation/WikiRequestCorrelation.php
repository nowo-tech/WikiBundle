<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Correlation;

use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\CorrelationContract\NullCorrelationIdProvider;
use Throwable;

/**
 * 2.2 (spec 004): the id of the request an API error answers, for the `request_id` field of its JSON body. It
 * is the current id of the host's `CorrelationIdProviderInterface` service (nowo-tech/correlation-contract), or none
 * when the host registers no provider ({@see NullCorrelationIdProvider}), the provider has no id, or it fails: the
 * field is then left out, never null and never made up. An inbound header is never read or echoed.
 *
 * Stateless (worker safe): the provider is asked at every call and nothing is kept between requests.
 */
final readonly class WikiRequestCorrelation
{
    public const FIELD = 'request_id';

    private CorrelationIdProviderInterface $provider;

    public function __construct(?CorrelationIdProviderInterface $provider = null)
    {
        $this->provider = $provider ?? new NullCorrelationIdProvider();
    }

    /** The id of the request being answered, or null when there is none. */
    public function requestId(): ?string
    {
        try {
            return $this->provider->current()?->value;
        } catch (Throwable) {
            return null; // a failing host provider never turns an error answer into another failure
        }
    }

    /**
     * The error body with the current `request_id` added (and any `request_id` it already holds removed, e.g. a stored
     * answer that is replayed), or without the field when there is no id.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function stamp(array $body): array
    {
        unset($body[self::FIELD]);
        $id = $this->requestId();

        return $id === null ? $body : $body + [self::FIELD => $id];
    }
}
