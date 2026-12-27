<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use RuntimeException;

/**
 * 2.15 (audit ZQS-L4): thrown inside the unit that stores an imported file when its page was archived (or moved to the
 * trash) meanwhile, so the unit rolls back (no row, no stored file) and attachFile() answers `skipped`. Never leaves
 * {@see WikiImporter}.
 *
 * @internal
 */
final class WikiImportSkipped extends RuntimeException
{
}
