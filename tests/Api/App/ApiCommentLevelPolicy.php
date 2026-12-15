<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\App;

use Nowo\WikiBundle\Api\Hook\WikiApiCommentLevelPolicyInterface;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiPrincipal;

use function in_array;

/**
 * 2.8: a host's comment level policy: Read tokens comment through the channels listed (MCP by default), Edit and Full
 * everywhere; the wikis listed in {@see self::$closed} refuse every level. Records what it was asked.
 */
final class ApiCommentLevelPolicy implements WikiApiCommentLevelPolicyInterface
{
    /** @var list<string> */
    public static array $readChannels = ['mcp'];

    /** @var list<string> wiki slugs where no token comments */
    public static array $closed = [];

    /** @var list<string> "channel:level:slug" per question */
    public static array $asked = [];

    public static function reset(): void
    {
        self::$readChannels = ['mcp'];
        self::$closed       = [];
        self::$asked        = [];
    }

    public function allowsComment(WikiApiPrincipal $principal, WikiApiWiki $wiki): bool
    {
        self::$asked[] = $principal->channel . ':' . $principal->level->value . ':' . $wiki->slug;
        if (in_array($wiki->slug, self::$closed, true)) {
            return false;
        }

        return $principal->level !== WikiApiLevel::Read || in_array($principal->channel, self::$readChannels, true);
    }
}
