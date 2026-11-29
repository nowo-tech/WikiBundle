<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\App;

use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use RuntimeException;

/**
 * The host kernel's correlation provider (2.2): its id is a static the test sets between requests (the kernel is
 * reused without a reset, as in worker mode). `$failing`: the provider throws.
 */
final class ApiCorrelationProvider implements CorrelationIdProviderInterface
{
    public static ?string $currentId = null;

    public static bool $failing = false;

    public function current(): ?CorrelationId
    {
        if (self::$failing) {
            throw new RuntimeException('provider down');
        }

        return self::$currentId === null ? null : new CorrelationId(self::$currentId);
    }

    public function currentOrGenerate(): CorrelationId
    {
        return $this->current() ?? CorrelationId::generate();
    }
}
