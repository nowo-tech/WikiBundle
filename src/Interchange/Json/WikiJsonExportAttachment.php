<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

/**
 * 2.11.0: one attachment of a JSON outline export, as read by {@see WikiJsonExportReader}. The file itself is the
 * member {@see self::$key} of the export (under `uploads/`), resolved by {@see WikiJsonExportReader::resolveFile()}.
 */
final readonly class WikiJsonExportAttachment
{
    /**
     * @param string $id attachment id of the export (the id that image and attachment URLs carry)
     * @param string $name file name given by the export (sanitized again when stored)
     * @param string $key path of the file inside the export
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $key,
    ) {
    }
}
