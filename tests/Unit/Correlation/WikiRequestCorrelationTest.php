<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Correlation;

use Nowo\CorrelationContract\NullCorrelationIdProvider;
use Nowo\WikiBundle\Correlation\WikiRequestCorrelation;
use Nowo\WikiBundle\Tests\Support\MutableCorrelationIdProvider;
use PHPUnit\Framework\TestCase;

/**
 * 2.2 (spec 004): the id of an API error answer comes from the host's provider, asked at every call.
 */
final class WikiRequestCorrelationTest extends TestCase
{
    public function testTheProvidersCurrentIdIsUsed(): void
    {
        $provider    = new MutableCorrelationIdProvider('req-1');
        $correlation = new WikiRequestCorrelation($provider);

        self::assertSame('req-1', $correlation->requestId());
        self::assertSame(['err' => 'x', 'request_id' => 'req-1'], $correlation->stamp(['err' => 'x']));
    }

    public function testNoProviderOrNoIdMeansNoField(): void
    {
        foreach ([new WikiRequestCorrelation(), new WikiRequestCorrelation(new NullCorrelationIdProvider()), new WikiRequestCorrelation(new MutableCorrelationIdProvider())] as $correlation) {
            self::assertNull($correlation->requestId());
            self::assertSame(['err' => 'x'], $correlation->stamp(['err' => 'x']));
        }
    }

    public function testAFailingProviderGivesNoId(): void
    {
        $correlation = new WikiRequestCorrelation(new MutableCorrelationIdProvider('req-1', true));

        self::assertNull($correlation->requestId());
        self::assertSame(['err' => 'x'], $correlation->stamp(['err' => 'x']));
    }

    public function testAStoredIdIsReplacedOrDropped(): void
    {
        $provider    = new MutableCorrelationIdProvider('req-new');
        $correlation = new WikiRequestCorrelation($provider);

        self::assertSame(['err' => 'x', 'request_id' => 'req-new'], $correlation->stamp(['request_id' => 'req-old', 'err' => 'x']));

        $none = new WikiRequestCorrelation();
        self::assertSame(['err' => 'x'], $none->stamp(['request_id' => 'req-old', 'err' => 'x']));
    }

    /** Worker mode (kernel reset false): nothing is kept between two requests of one kernel. */
    public function testTheIdOfOneRequestNeverLeaksIntoTheNext(): void
    {
        $provider    = new MutableCorrelationIdProvider('req-a');
        $correlation = new WikiRequestCorrelation($provider);
        self::assertSame('req-a', $correlation->requestId());

        $provider->id = 'req-b';
        self::assertSame('req-b', $correlation->requestId());

        $provider->id = null;
        self::assertNull($correlation->requestId());
    }
}
