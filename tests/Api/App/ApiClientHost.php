<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\App;

use Doctrine\Persistence\ManagerRegistry;
use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientContextPolicyInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientPrincipalResolverInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientTokenRevokerInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientWebUrlResolverInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientContext;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientRequest;
use Nowo\WikiBundle\ClientApi\Model\WikiClientWebUrlTarget;
use Nowo\WikiBundle\ClientApi\WikiClientApiException;
use Nowo\WikiBundle\ClientApi\WikiClientModuleForbiddenException;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use RuntimeException;
use SensitiveParameter;

use function array_keys;
use function hash;
use function hash_equals;
use function in_array;

/**
 * The host side of the client API tests (static: the kernel boots per request): family tokens with their scopes, the
 * people's contexts and the *where* of each, and the web URLs. Tokens are looked up by hash and compared in constant time,
 * as a host should.
 */
final class ApiClientHost implements WikiClientPrincipalResolverInterface, WikiClientContextPolicyInterface, WikiClientWebUrlResolverInterface, WikiClientTokenRevokerInterface
{
    /** @var array<string, array{user: string, scopes: list<string>, context?: string, module_forbidden?: true, family?: string}> token hash => token */
    public static array $tokens = [];

    /** @var array<string, array<string, WikiApiWhere>> user id => context key => where */
    public static array $contexts = [];

    /** @var list<string> token ids revoked since they were issued */
    public static array $revoked = [];

    /** The resolver's answer to every call: the requests it saw (no token). @var list<WikiClientRequest> */
    public static array $seen = [];

    /** The resolver's own limiter answers 429 with this Retry-After (null: not limited). */
    public static ?string $resolverRetryAfter = null;

    /** The resolver throws a refusal other than 429 (a host error). */
    public static bool $resolverMisbehaves = false;

    /** The revoker fails (a transient storage error). */
    public static bool $revokerFails = false;

    /** `none`: no web URL; `bad`: a relative URL; `throw`: the resolver fails; `ok`: absolute URLs. */
    public static string $webUrls = 'ok';

    public function __construct(private readonly ManagerRegistry $doctrine)
    {
    }

    public static function reset(): void
    {
        self::$tokens             = [];
        self::$contexts           = [];
        self::$revoked            = [];
        self::$seen               = [];
        self::$webUrls            = 'ok';
        self::$revokerFails       = false;
        self::$resolverRetryAfter = null;
        self::$resolverMisbehaves = false;
    }

    /**
     * Issues a token of the wiki family.
     *
     * @param list<string> $scopes
     */
    public static function issue(string $secret, string $user, array $scopes, ?string $context = null, bool $moduleForbidden = false, string $family = 'wiki'): void
    {
        $token = ['user' => $user, 'scopes' => $scopes, 'family' => $family];
        if ($context !== null) {
            $token['context'] = $context;
        }
        if ($moduleForbidden) {
            $token['module_forbidden'] = true;
        }
        self::$tokens[hash('sha256', $secret)] = $token;
    }

    public function resolve(#[SensitiveParameter] string $bearer, WikiClientRequest $request): ?WikiClientPrincipal
    {
        self::$seen[] = $request;
        if (self::$resolverRetryAfter !== null) {
            throw new WikiClientApiException('rate_limited', 429, [], self::$resolverRetryAfter === '' ? [] : ['Retry-After' => self::$resolverRetryAfter]);
        }
        if (self::$resolverMisbehaves) {
            throw new WikiClientApiException('teapot', 418);
        }
        $hash = hash('sha256', $bearer);
        foreach (self::$tokens as $known => $token) {
            if (!hash_equals($known, $hash)) {
                continue;
            }
            $id = 'wct-' . $token['user'] . '-' . $hash[0] . $hash[1] . $hash[2] . $hash[3];
            if (($token['family'] ?? 'wiki') !== 'wiki' || in_array($id, self::$revoked, true)) {
                return null;
            }
            $user = $this->doctrine->getManager()->find(TestUserEntity::class, $token['user']);
            if (!$user instanceof TestUserEntity) {
                return null;
            }
            $principal = new WikiClientPrincipal(WikiUserRefs::fromUser($user), $token['scopes'], $id, "Desktop \u{202E}laptop", $token['context'] ?? null);
            if (isset($token['module_forbidden'])) {
                throw new WikiClientModuleForbiddenException($principal);
            }

            return $principal;
        }

        return null;
    }

    public function revoke(#[SensitiveParameter] string $bearer, WikiClientPrincipal $principal, WikiClientRequest $request): void
    {
        if (self::$revokerFails) {
            throw new RuntimeException('token store down');
        }
        if (!in_array($principal->tokenId, self::$revoked, true)) {
            self::$revoked[] = $principal->tokenId;
        }
    }

    public function contextsFor(WikiClientPrincipal $principal): array
    {
        $contexts = [];
        foreach (array_keys(self::$contexts[(string) $principal->user->id] ?? []) as $key) {
            $contexts[] = new WikiClientContext($key, 'Context ' . $key);
        }

        return $contexts;
    }

    public function allows(WikiClientPrincipal $principal, string $contextKey): bool
    {
        return isset(self::$contexts[(string) $principal->user->id][$contextKey]);
    }

    public function whereFor(WikiClientPrincipal $principal, string $contextKey): WikiApiWhere
    {
        return self::$contexts[(string) $principal->user->id][$contextKey] ?? WikiApiWhere::limitedTo([], []);
    }

    public function urlFor(WikiClientWebUrlTarget $target): ?string
    {
        return match (self::$webUrls) {
            'none'  => null,
            'bad'   => '/relative/' . $target->wikiSlug,
            'throw' => throw new RuntimeException('web url resolver down'),
            default => 'https://beacon.example/' . $target->contextKey . '/wiki/' . $target->wikiSlug
                . ($target->pageId !== null ? '/' . $target->pageId : '')
                . ($target->threadId !== null ? '#thread-' . $target->threadId : '')
                . ($target->commentId !== null ? '-' . $target->commentId : ''),
        };
    }
}
