<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Enum;

/**
 * Supported wiki document interchange layouts (Outline, Notion, auto-detect).
 *
 * 2.11.0: {@see self::OutlineJson} reads the JSON outline export (a ZIP with `metadata.json`, one JSON file per
 * collection holding ProseMirror documents, and `uploads/` with the files), attachments included. Import only: exports
 * stay Markdown.
 */
enum WikiInterchangeFormat: string
{
    case Auto    = 'auto';
    case Outline = 'outline';
    case Notion  = 'notion';
    /** 2.11.0: JSON outline export (import only). */
    case OutlineJson = 'outline_json';
}
