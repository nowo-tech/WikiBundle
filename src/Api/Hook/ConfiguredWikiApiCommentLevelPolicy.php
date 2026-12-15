<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Api\Hook;

use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiCapability;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\Enum\WikiAction;

/**
 * 2.8: the default comment level policy: Edit and Full comment, Read too with `api.read_level_comments: true` (default
 * false, the 1.24 table). Holds only the configured flag, so it is safe to keep across requests in worker mode.
 */
final readonly class ConfiguredWikiApiCommentLevelPolicy implements WikiApiCommentLevelPolicyInterface
{
    public function __construct(private bool $readLevelComments = false)
    {
    }

    public function allowsComment(WikiApiPrincipal $principal, WikiApiWiki $wiki): bool
    {
        return WikiApiCapability::allows($principal->level, WikiAction::Comment, $this->readLevelComments);
    }
}
