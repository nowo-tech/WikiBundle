<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\DependencyInjection;

use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\WikiBundle\Correlation\WikiRequestCorrelation;
use Nowo\WikiBundle\DependencyInjection\WikiExtension;
use Nowo\WikiBundle\Transaction\WikiStorageFailureConflictFormatter;
use Nowo\WikiBundle\Transaction\WikiStorageFailureSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * 2.2 (spec 004): the request id of the API's error answers is wired to the host's provider when it registers
 * one (an alias of `CorrelationIdProviderInterface`), and to nothing otherwise (the null fallback of the service).
 */
final class WikiExtensionCorrelationTest extends TestCase
{
    public function testTheProviderIsOptionalAndSharedByEveryErrorAnswer(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', true);
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new WikiExtension())->load([['user_class' => 'App\\Entity\\User']], $container);

        $provider = $container->getDefinition(WikiRequestCorrelation::class)->getArgument(0);
        self::assertInstanceOf(Reference::class, $provider);
        self::assertSame(CorrelationIdProviderInterface::class, (string) $provider);
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $provider->getInvalidBehavior(), 'a host without a provider keeps working');

        foreach ([WikiStorageFailureSubscriber::class, WikiStorageFailureConflictFormatter::class] as $id) {
            $argument = $container->getDefinition($id)->getArgument('$correlation');
            self::assertInstanceOf(Reference::class, $argument, $id);
            self::assertSame(WikiRequestCorrelation::class, (string) $argument, $id);
        }
    }
}
