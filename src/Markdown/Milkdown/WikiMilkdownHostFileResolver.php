<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Markdown\Milkdown;

use Nowo\MilkdownEditorBundle\Markdown\Resolver\ContextualHostFileResolverInterface;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\HostFileResolverInterface;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\ResolvedFile;
use Nowo\WikiBundle\Markdown\WikiRenderFileLinks;
use Nowo\WikiBundle\Markdown\WikiRenderFrame;
use Nowo\WikiBundle\Markdown\WikiRenderReach;

/**
 * 1.25: the host's Milkdown file resolver (`HostFileResolverInterface`: `scheme:<id>` references and, with Milkdown's
 * `host_url_patterns`, plain file URLs) as the wiki's per-viewer render calls it.
 *
 * A {@see ContextualHostFileResolverInterface} gets the {@see WikiRenderFrame} of the render (space, page, reach) and
 * must refuse a file whose space the frame's reach does not reach. A resolver that cannot see the frame cannot honour a
 * reach, so under one (the REST API's *where*) it resolves nothing: those files read *Content not visible*. Without a
 * reach (the UI) it is called as before.
 *
 * 2.10.0 (client API): a frame with {@see WikiRenderFileLinks} rewrites every file the resolver let through to the URL
 * those links give (the client API's download), image and link alike; a file they give no URL for is dropped (*Content
 * not visible*). Only files the host resolved are rewritten, so the rewrite never shows a file the resolver refused.
 */
final readonly class WikiMilkdownHostFileResolver implements ContextualHostFileResolverInterface
{
    public function __construct(
        private HostFileResolverInterface $inner,
    ) {
    }

    public function resolveFiles(array $references): array
    {
        return $this->inner->resolveFiles($references);
    }

    public function resolveFilesInContext(array $references, ?object $context): array
    {
        if ($this->inner instanceof ContextualHostFileResolverInterface) {
            return $this->linked($this->inner->resolveFilesInContext($references, $context), $context);
        }
        if ($context instanceof WikiRenderFrame && $context->reach instanceof WikiRenderReach) {
            return [];
        }

        return $this->linked($this->inner->resolveFiles($references), $context);
    }

    /**
     * 2.10.0: the resolved files pointed at the frame's file links, when it has some.
     *
     * @param array<string, ResolvedFile> $resolved
     *
     * @return array<string, ResolvedFile>
     */
    private function linked(array $resolved, ?object $context): array
    {
        $links = $context instanceof WikiRenderFrame ? $context->fileLinks : null;
        if (!$links instanceof WikiRenderFileLinks || !$context instanceof WikiRenderFrame) {
            return $resolved;
        }
        $linked = [];
        foreach ($resolved as $reference => $file) {
            $url = $links->urlFor((string) $reference, $context->space);
            if ($url !== null) {
                $linked[$reference] = new ResolvedFile($url, $url, $file->width, $file->height, $file->name, $file->type);
            }
        }

        return $linked;
    }
}
