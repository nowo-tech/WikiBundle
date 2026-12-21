<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\ClientApi;

use InvalidArgumentException;
use LogicException;
use Nowo\WikiBundle\Api\Hook\WikiApiRateLimiterInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientPrincipalResolverInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientWebUrlResolverInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientContext;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientWebUrlTarget;
use Nowo\WikiBundle\ClientApi\Security\WikiClientApiListener;
use Nowo\WikiBundle\ClientApi\Security\WikiClientAuthenticator;
use Nowo\WikiBundle\ClientApi\WikiClientFileLinks;
use Nowo\WikiBundle\ClientApi\WikiClientLogout;
use Nowo\WikiBundle\ClientApi\WikiClientWebUrls;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\Request;

use function str_repeat;

/**
 * The client API's value objects and small services.
 */
final class WikiClientValuesTest extends TestCase
{
    /**
     * @return iterable<string, array{0: callable(): mixed}>
     */
    public static function invalid(): iterable
    {
        $user = WikiUserRefs::fromUser(new TestUserEntity('u-1'));

        yield 'context key' => [static fn (): WikiClientContext => new WikiClientContext('org one', 'x')];
        yield 'token id' => [static fn (): WikiClientPrincipal => new WikiClientPrincipal($user, [], 'tok en')];
        yield 'bound context' => [static fn (): WikiClientPrincipal => new WikiClientPrincipal($user, [], 'tok', '', 'org one')];
    }

    #[DataProvider('invalid')]
    public function testInvalidKeysAreRefused(callable $build): void
    {
        $this->expectException(InvalidArgumentException::class);
        $build();
    }

    public function testWebUrlsKeepOnlyAbsoluteHttpUrls(): void
    {
        $target = new WikiClientWebUrlTarget(WikiClientWebUrlTarget::KIND_WIKI, WikiUserRefs::fromUser(new TestUserEntity('u-1')), 'org:one', 'eng');
        $urls   = static fn (?string $url): WikiClientWebUrls => new WikiClientWebUrls(new class($url) implements WikiClientWebUrlResolverInterface {
            public function __construct(private readonly ?string $url)
            {
            }

            public function urlFor(WikiClientWebUrlTarget $target): ?string
            {
                return $this->url;
            }
        });

        self::assertSame('https://wiki.example/eng', $urls('https://wiki.example/eng')->of($target));
        foreach ([null, '', 'javascript:alert(1)', 'https://', 'https://wiki.example/a b', 'mailto:x@wiki.example', 'https://wiki.example/' . str_repeat('a', 2048)] as $bad) {
            self::assertNull($urls($bad)->of($target), (string) $bad);
        }

        $logged = new class extends AbstractLogger {
            /** @var list<array<mixed>> */
            public array $contexts = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->contexts[] = $context;
            }
        };
        $failing = new WikiClientWebUrls(new class implements WikiClientWebUrlResolverInterface {
            public function urlFor(WikiClientWebUrlTarget $target): ?string
            {
                throw new RuntimeException('secret detail');
            }
        }, $logged);
        self::assertNull($failing->of($target));
        self::assertSame(RuntimeException::class, $logged->contexts[0]['exception_class']);
    }

    public function testFileLinksPointToTheResolvingWiki(): void
    {
        $links = new WikiClientFileLinks('https://wiki.example/api/wiki-client/v1');
        $ops   = new WikiSpace('ops', 'Operations', WikiSpaceOwnerScope::Team, 'owner-2');

        self::assertSame('https://wiki.example/api/wiki-client/v1/wikis/ops/files/22222222-2222-4222-8222-000000000001', $links->urlFor('beacon-file:22222222-2222-4222-8222-000000000001', $ops));
        self::assertSame('https://wiki.example/api/wiki-client/v1/wikis/ops/files/22222222-2222-4222-8222-00000000000a', $links->urlFor('beacon-file:22222222-2222-4222-8222-00000000000A', $ops));
        self::assertNull($links->urlFor('beacon-file:../../etc', $ops));
        self::assertNull($links->urlFor('no-colon', $ops));
    }

    public function testTheEntryPointAndTheNetwork(): void
    {
        $authenticator = new WikiClientAuthenticator($this->createStub(WikiClientPrincipalResolverInterface::class), $this->createStub(WikiApiRateLimiterInterface::class), '/api/wiki-client/v1');

        self::assertSame(401, $authenticator->start(new Request())->getStatusCode());
        // 2.14.1: a request is the client API's by its route's scopes, else by the path decoded once.
        $routed = Request::create('/mounted/elsewhere/me');
        self::assertFalse($authenticator->supports($routed));
        $routed->attributes->set(WikiClientApiListener::ROUTE_SCOPE, WikiClientApiListener::NO_SCOPE);
        self::assertTrue($authenticator->supports($routed));
        self::assertTrue($authenticator->supports(Request::create('/api/w%69ki-client/v1/me')));
        self::assertFalse($authenticator->supports(Request::create('/api/w%2569ki-client/v1/me')));
        self::assertNull(WikiClientAuthenticator::network(null));
        self::assertNull(WikiClientAuthenticator::network('not-an-ip'));
        self::assertSame('10.1.2.0/24', WikiClientAuthenticator::network('10.1.2.3'));
        self::assertSame('2001:db8:1:2::/64', WikiClientAuthenticator::network('2001:db8:1:2:3:4:5:6'));
    }

    public function testLogoutNeedsTheFirewall(): void
    {
        $this->expectException(LogicException::class);
        (new WikiClientLogout())->signOut(new Request());
    }
}
