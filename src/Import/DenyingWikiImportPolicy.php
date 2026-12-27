<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.15: the import policy without `import_api.policy`: nobody may import (deny by default).
 */
final readonly class DenyingWikiImportPolicy implements WikiImportPolicyInterface
{
    public function mayImport(?WikiUserRef $actor, WikiSpaceSnapshot $space, string $source): bool
    {
        return false;
    }
}
