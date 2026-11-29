<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Support;

use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use RuntimeException;

/**
 * A host correlation provider whose current id the test changes (null = outside any unit of work). `$failing`: the
 * provider throws, as a broken host service would.
 */
final class MutableCorrelationIdProvider implements CorrelationIdProviderInterface
{
    public function __construct(public ?string $id = null, public bool $failing = false)
    {
    }

    public function current(): ?CorrelationId
    {
        if ($this->failing) {
            throw new RuntimeException('provider down');
        }

        return $this->id === null ? null : new CorrelationId($this->id);
    }

    public function currentOrGenerate(): CorrelationId
    {
        return $this->current() ?? CorrelationId::generate();
    }
}
