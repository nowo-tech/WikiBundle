<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use Nowo\WikiBundle\Api\Security\WikiApiGuard;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Markdown\WikiRenderFileLinks;

use function explode;
use function preg_match;
use function rawurlencode;
use function strtolower;

/**
 * 2.10.0 (client API v1, Beacon spec 281 D1 point 2): the host files of a client API render point to the client API's
 * download of the rendered page's wiki, `<base><prefix>/wikis/{wiki}/files/{uuid}` (absolute). Only files the host's
 * contextual resolver let through (the person's access and the context's reach) are asked; a reference whose id is not
 * a UUID cannot be downloaded there and is dropped (*Content not visible*). Made per render, never shared.
 */
final readonly class WikiClientFileLinks implements WikiRenderFileLinks
{
    /**
     * @param string $base the scheme, host, base path and client API prefix (`https://app.example/api/wiki-client/v1`)
     */
    public function __construct(
        private string $base,
    ) {
    }

    /**
     * The download of the wiki that resolved the file: a nested render of another wiki's page points to that wiki, whose
     * download checks the principal's reach again (an unreachable one answers 404).
     */
    public function urlFor(string $reference, WikiSpace $space): ?string
    {
        $id = strtolower(explode(':', $reference, 2)[1] ?? '');

        return preg_match('/^' . WikiApiGuard::UUID . '$/D', $id) === 1 ? $this->base . '/wikis/' . rawurlencode($space->getSlug()) . '/files/' . $id : null;
    }
}
