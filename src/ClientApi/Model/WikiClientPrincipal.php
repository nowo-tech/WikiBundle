<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Model;

use InvalidArgumentException;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientPrincipalResolverInterface;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

use function in_array;
use function is_string;
use function preg_match;

/**
 * 2.10.0 (client API v1, Beacon spec 281 D1): who calls the client API, as the host's
 * {@see WikiClientPrincipalResolverInterface} answers for one Bearer token — the shape of the task board's and chat's
 * client principals: the person, the scopes the token holds, a stable non-secret id of the token, the host's label of
 * the device and, for a token bound to one tenant at approval, its context key. Built per request and never stored
 * (FrankenPHP worker mode, kernel reset false).
 */
final readonly class WikiClientPrincipal
{
    /** Every read of the client API (`wiki:read`). */
    public const SCOPE_READ = 'wiki:read';

    /** The comment writes of the client API (`wiki:comment`), on top of {@see self::SCOPE_READ}. */
    public const SCOPE_COMMENT = 'wiki:comment';

    /** A token id or a context key: 1–128 visible ASCII characters (letters, digits, `.`, `_`, `:`, `-`), starting with a letter or digit. */
    public const KEY_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';

    /** Longest device label kept (characters). */
    public const TOKEN_NAME_MAX = 120;

    /** @var list<string> */
    public array $scopes;

    /** The host's label of the device, plain text without control or bidirectional characters. */
    public string $tokenName;

    /**
     * @param WikiUserRef $user the person the token belongs to; the firewall's security user is built from it
     * @param array<array-key, mixed> $scopes scopes the token holds (non-string values are dropped)
     * @param string $tokenId a stable, non-secret id of the token ({@see self::KEY_PATTERN})
     * @param string $tokenName the host's label of the device (cut at {@see self::TOKEN_NAME_MAX})
     * @param string|null $contextKey the tenant the token is bound to; null when the client names it per request
     *
     * @throws InvalidArgumentException when the token id or the context key does not match {@see self::KEY_PATTERN}
     */
    public function __construct(
        public WikiUserRef $user,
        array $scopes,
        public string $tokenId,
        string $tokenName = '',
        public ?string $contextKey = null,
    ) {
        if (preg_match(self::KEY_PATTERN, $tokenId) !== 1) {
            throw new InvalidArgumentException('A wiki client token id must match ' . self::KEY_PATTERN . '.');
        }
        if ($contextKey !== null && preg_match(self::KEY_PATTERN, $contextKey) !== 1) {
            throw new InvalidArgumentException('A wiki client context key must match ' . self::KEY_PATTERN . '.');
        }
        $kept = [];
        foreach ($scopes as $scope) {
            if (is_string($scope) && !in_array($scope, $kept, true)) {
                $kept[] = $scope;
            }
        }
        $this->scopes    = $kept;
        $this->tokenName = WikiClientContext::clean($tokenName, self::TOKEN_NAME_MAX);
    }

    /** Whether the token holds the scope (exact, case-sensitive). */
    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
