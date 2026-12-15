<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use Nowo\WikiBundle\ClientApi\Contract\WikiClientPrincipalResolverInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use RuntimeException;

/**
 * 2.10.0 (client API v1): the explicit host signal "this token is valid, but this person lost the wiki". Thrown by
 * {@see WikiClientPrincipalResolverInterface::resolve()} only, with the principal of the valid token. The client API
 * answers `403 module_forbidden` (`module: wiki`, no `WWW-Authenticate`), so a client hides the module and keeps its
 * session. An inactive account is still `401 invalid_token`, even when the resolver signals.
 */
final class WikiClientModuleForbiddenException extends RuntimeException
{
    public function __construct(public readonly WikiClientPrincipal $principal)
    {
        parent::__construct('wiki_module_forbidden');
    }
}
