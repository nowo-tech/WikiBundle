<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Api;

use InvalidArgumentException;
use Nowo\WikiBundle\Api\Hook\ConfiguredWikiApiCommentLevelPolicy;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiCapability;
use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.8 (WK-API-READ-COMMENT): `api.read_level_comments` opens `Comment` to Read tokens and nothing else.
 */
final class WikiApiCommentLevelPolicyTest extends TestCase
{
    public function testTheFlagOpensOnlyCommentToReadTokens(): void
    {
        foreach (WikiAction::cases() as $action) {
            foreach ([WikiApiLevel::Read, WikiApiLevel::Edit, WikiApiLevel::Full] as $level) {
                $expected = $action === WikiAction::Comment ? true : WikiApiCapability::allows($level, $action);
                self::assertSame($expected, WikiApiCapability::allows($level, $action, true), $action->value . ' at ' . $level->value);
            }
        }
        self::assertFalse(WikiApiCapability::allows(WikiApiLevel::Read, WikiAction::Comment));
        // Resolving and moderating never follow the flag.
        self::assertFalse(WikiApiCapability::allows(WikiApiLevel::Read, WikiAction::ResolveComment, true));
        self::assertFalse(WikiApiCapability::allows(WikiApiLevel::Read, WikiAction::ModerateComments, true));
        self::assertFalse(WikiApiCapability::allows(WikiApiLevel::Edit, WikiAction::ModerateComments, true));
    }

    public function testTheDefaultPolicyFollowsTheOption(): void
    {
        $wiki = new WikiApiWiki('eng', null, 'Engineering');

        $off = new ConfiguredWikiApiCommentLevelPolicy();
        self::assertFalse($off->allowsComment($this->principal(WikiApiLevel::Read), $wiki));
        self::assertFalse($off->allowsComment($this->principal(WikiApiLevel::Read, 'mcp'), $wiki));
        self::assertTrue($off->allowsComment($this->principal(WikiApiLevel::Edit), $wiki));
        self::assertTrue($off->allowsComment($this->principal(WikiApiLevel::Full), $wiki));

        $on = new ConfiguredWikiApiCommentLevelPolicy(true);
        self::assertTrue($on->allowsComment($this->principal(WikiApiLevel::Read), $wiki));
        self::assertTrue($on->allowsComment($this->principal(WikiApiLevel::Read, 'mcp'), $wiki));
        self::assertTrue($on->allowsComment($this->principal(WikiApiLevel::Edit), $wiki));
    }

    public function testThePrincipalChannelIsALowercaseSlug(): void
    {
        foreach (['api', 'mcp', 'cli', 'web', 'a', 'my_agent-2', 'a' . str_repeat('b', 31)] as $channel) {
            self::assertSame($channel, $this->principal(WikiApiLevel::Read, $channel)->channel);
        }
        foreach (['', 'MCP', 'Api', '2mcp', '-mcp', '_mcp', 'mcp ', ' mcp', "mcp\n", 'mc p', 'mcp/rest', 'mcp.x', 'é', 'a' . str_repeat('b', 32)] as $channel) {
            try {
                $this->principal(WikiApiLevel::Read, $channel);
                self::fail('Channel accepted: ' . $channel);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('lowercase slug', $e->getMessage());
            }
        }
    }

    private function principal(WikiApiLevel $level, string $channel = 'api'): WikiApiPrincipal
    {
        return WikiApiPrincipal::of(WikiUserRefs::fromUser(new TestUser()), $level, WikiApiWhere::everything(), 'tok-1', 'token', $channel);
    }
}
