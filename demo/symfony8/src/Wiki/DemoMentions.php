<?php

declare(strict_types=1);

namespace App\Wiki;

use Nowo\MilkdownEditorBundle\Markdown\Resolver\ResolvedUser;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\UserResolverInterface;

use function in_array;

/**
 * 2.12 demo: the Milkdown dialect renders `@demo` as a mention chip (unknown handles stay plain text), so the hover
 * preview can show its person card ({@see DemoPersonCards}).
 */
final readonly class DemoMentions implements UserResolverInterface
{
    public function resolveUsers(array $handles): array
    {
        return in_array('demo', $handles, true) ? ['demo' => new ResolvedUser('Demo User')] : [];
    }
}
