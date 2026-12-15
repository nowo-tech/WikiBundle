<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Markdown;

use Nowo\WikiBundle\Entity\WikiSpace;

/**
 * 2.10.0 (client API, Beacon spec 281 D1): where the host files a viewer render shows point to. The client API renders
 * with one, so a file the host's contextual resolver let through links to the client API's own download
 * (`<prefix>/wikis/{wiki}/files/{uuid}`) instead of the host's web URL, which needs a browser session. A reference it
 * answers null for is dropped from the render (*Content not visible*, as a refused file).
 *
 * Lives only for one render ({@see WikiRenderFrame}); never a shared service.
 *
 * @internal implemented by the bundle only (the client API); not a host port (REQ-ARCH-001)
 */
interface WikiRenderFileLinks
{
    /**
     * The URL of a host file the render shows.
     *
     * @param string $reference the `scheme:id` reference the host's resolver resolved
     * @param WikiSpace $space the wiki of the frame that resolved it (a nested render of another wiki's page: that wiki)
     *
     * @return string|null an absolute `https:` or `http:` URL; null drops the file from the render
     */
    public function urlFor(string $reference, WikiSpace $space): ?string;
}
