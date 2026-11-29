<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

/**
 * 2.3: names, paths and requirements of the anonymous routes of the `nowo_wiki_published` resource (the host imports it
 * with its own prefix, outside any firewall that requires a login).
 */
final class WikiPublishedRoutes
{
    /** The owner's published spaces; with `?q=` the search over their public pages. */
    public const SPACES = 'nowo_wiki_published_spaces';

    /** A published space and its public pages. */
    public const SPACE = 'nowo_wiki_published_space';

    /** A public page. */
    public const PAGE = 'nowo_wiki_published_page';

    /** @var array<string, array{0: string, 1: string}> route name => [path, controller method] */
    public const ROUTES = [
        self::SPACES => ['/{scope}', 'spaces'],
        self::SPACE  => ['/{scope}/{spaceSlug}', 'space'],
        self::PAGE   => ['/{scope}/{spaceSlug}/{pageSlug}', 'page'],
    ];

    /** Space and page slugs as the bundle makes them. */
    public const SLUG = '[a-z0-9]+(?:-[a-z0-9]+)*';
}
