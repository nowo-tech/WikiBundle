<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\ClientApi;

use Nowo\WikiBundle\Api\Hook\WikiApiIdempotencyStoreInterface;
use Nowo\WikiBundle\Api\Security\WikiApiIdempotencyListener;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientTokenRevokerInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientRequest;
use Nowo\WikiBundle\ClientApi\Security\WikiClientAuthenticator;
use Nowo\WikiBundle\ClientApi\WikiClientLogout;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;

/**
 * Audit ZKR-L-2: logout forgets the token's kept answers before it revokes, so no failure leaves them behind a 500.
 */
final class WikiClientLogoutTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    public function testTheKeptAnswersGoBeforeTheRevocation(): void
    {
        $response = (new WikiClientLogout($this->revoker(), $this->store()))->signOut($this->request());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(['forget:' . WikiApiIdempotencyListener::scopeOfToken('wct-1'), 'revoke'], $this->calls);
    }

    public function testAFailingRevokerLeavesNoKeptAnswer(): void
    {
        try {
            (new WikiClientLogout($this->revoker(fails: true), $this->store()))->signOut($this->request());
            self::fail('The revoker failure must propagate (500, the client retries).');
        } catch (RuntimeException) {
        }

        self::assertSame(['forget:' . WikiApiIdempotencyListener::scopeOfToken('wct-1'), 'revoke'], $this->calls);
    }

    public function testAFailingStoreDoesNotRevokeAndPropagates(): void
    {
        $this->expectException(RuntimeException::class);
        try {
            (new WikiClientLogout($this->revoker(), $this->store(fails: true)))->signOut($this->request());
        } finally {
            // The token stays valid and its answers stay kept together: a retry of the logout does both.
            self::assertSame(['forget-failed'], $this->calls);
        }
    }

    private function request(): Request
    {
        $request = Request::create('/api/wiki-client/v1/logout', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer client-token-1']);
        $request->attributes->set(WikiClientAuthenticator::ATTRIBUTE, new WikiClientPrincipal(WikiUserRefs::fromUser(new TestUserEntity('u-1')), [WikiClientPrincipal::SCOPE_READ], 'wct-1'));

        return $request;
    }

    private function revoker(bool $fails = false): WikiClientTokenRevokerInterface
    {
        $calls = &$this->calls;

        return new class($calls, $fails) implements WikiClientTokenRevokerInterface {
            /** @param list<string> $calls */
            public function __construct(private array &$calls, private readonly bool $fails)
            {
            }

            public function revoke(#[SensitiveParameter] string $bearer, WikiClientPrincipal $principal, WikiClientRequest $request): void
            {
                $this->calls[] = 'revoke';
                if ($this->fails) {
                    throw new RuntimeException('revoker down');
                }
            }
        };
    }

    private function store(bool $fails = false): WikiApiIdempotencyStoreInterface
    {
        $store = $this->createMock(WikiApiIdempotencyStoreInterface::class);
        $store->method('forget')->willReturnCallback(function (string $scope) use ($fails): void {
            if ($fails) {
                $this->calls[] = 'forget-failed';

                throw new RuntimeException('store down');
            }
            $this->calls[] = 'forget:' . $scope;
        });

        return $store;
    }
}
