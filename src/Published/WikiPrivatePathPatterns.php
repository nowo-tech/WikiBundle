<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

use function array_key_exists;
use function array_keys;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function ord;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_split;
use function rtrim;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function usort;
use function var_export;

use const PREG_SPLIT_DELIM_CAPTURE;
use const PREG_SPLIT_NO_EMPTY;

/**
 * 2.3 (audit ZEM-v-M1): where the private wiki and its REST API are mounted, from the application's routes — never from
 * a request. Every route of the bundle's private controllers gives a mount: its path up to the `{spaceSlug}` placeholder
 * (else the whole path), placeholders as one segment. The mounts become one case-insensitive pattern that also accepts
 * percent-encoded characters, and the names of those routes are kept (a reference resolves only through one of them).
 *
 * Computed once per kernel by the cache warmer into `<cache_dir>/nowo_wiki/private_paths.php` (an OPcache-friendly
 * file); without that file (a cache not warmed, debug) it is computed from the router's collection. Stateless.
 */
final readonly class WikiPrivatePathPatterns implements CacheWarmerInterface
{
    /** Controller namespaces of the private wiki (pages and the REST API). */
    public const PRIVATE_CONTROLLERS = ['Nowo\\WikiBundle\\Controller\\', 'Nowo\\WikiBundle\\Api\\'];

    /**
     * What a placeholder of a mount matches: one path segment — no slash, encoded or not (`%2F`; the pattern is
     * case-insensitive, so `%2f` too), possessive (audit ZEM-v3-L2: linear on long `%2F` runs).
     */
    private const SEGMENT = '(?:[^/?#\\s"\'<>%]|%(?!2F)[0-9A-F]{2})++';

    public function __construct(
        private ?RouterInterface $router,
        private string $cacheDir,
    ) {
    }

    public function isOptional(): bool
    {
        return false;
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if (!$this->router instanceof RouterInterface) {
            return [];
        }
        $patterns = self::compute($this->router->getRouteCollection());
        if ($patterns['regex'] === null) {
            throw WikiPrivatePathsException::noPrivateRoutes(); // audit ZEM-v2-M1: fail closed at cache warm
        }
        // Audit ZEM-v2-I3: written atomically (a concurrent reader never sees half a file).
        (new Filesystem())->dumpFile($this->file($cacheDir), '<?php return ' . var_export($patterns, true) . ';' . "\n");

        return [];
    }

    /**
     * The pattern of every reference into the private wiki (named group `path` from the mount on), or null when the
     * application has no private wiki route; and the private route names.
     *
     * @return array{regex: string|null, routes: array<string, true>}
     */
    public function patterns(): array
    {
        $file = $this->file($this->cacheDir);
        if (is_file($file)) {
            $patterns = require $file;
            if (is_array($patterns) && array_key_exists('regex', $patterns) && (is_string($patterns['regex']) || $patterns['regex'] === null) && is_array($patterns['routes'] ?? null)) {
                /* @var array{regex: string|null, routes: array<string, true>} $patterns */
                return $patterns;
            }
        }

        return $this->router instanceof RouterInterface ? self::compute($this->router->getRouteCollection()) : ['regex' => null, 'routes' => []];
    }

    /**
     * @return array{regex: string|null, routes: array<string, true>}
     */
    public static function compute(RouteCollection $routes): array
    {
        $mounts = [];
        $names  = [];
        foreach ($routes->all() as $name => $route) {
            $controller = $route->getDefault('_controller');
            if (!is_string($controller) || !self::isPrivate($controller)) {
                continue;
            }
            $names[$name]                                           = true;
            $mounts[self::mount((string) $name, $route->getPath())] = true;
        }
        if ($mounts === []) {
            return ['regex' => null, 'routes' => $names];
        }
        $list = array_keys($mounts);
        usort($list, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        // An optional scheme / `//` / `www.` and host, then the mount (group `path`, to the end of the reference).
        // Audit ZEM-v2-L1: the host part starts only at the edge of a host-like run and is one possessive character class
        // (no repeated group: linear time, and no JIT stack exhaustion on a long `a.a.a…` run).
        $regex = '~(?:(?:https?:)?//|www\.)?(?:(?<![a-z0-9.-])[a-z0-9-][a-z0-9.-]*+(?::\d++)?)?(?<path>(?:' . implode('|', $list) . ')(?![\w-])(?:[/?#%][^\s"\'<>]*)?)~i';

        return ['regex' => $regex, 'routes' => $names];
    }

    public static function isPrivate(string $controller): bool
    {
        foreach (self::PRIVATE_CONTROLLERS as $namespace) {
            if (str_starts_with($controller, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The mount pattern of a route path: the whole path up to `{spaceSlug}` (else the whole path), every placeholder one
     * segment (`/{_locale}/wiki/spaces` → `/SEG/wiki/spaces`).
     *
     * @throws WikiPrivatePathsException when the path has no fixed text at all (audit ZEM-v2-M1: it would match every
     *                                   path; never a silent pass)
     */
    private static function mount(string $name, string $path): string
    {
        $cut  = strpos($path, '{spaceSlug}');
        $path = rtrim($cut === false ? $path : substr($path, 0, $cut), '/');
        if (preg_match('/[A-Za-z0-9]/', (string) preg_replace('/\{[^}]*\}/', '', $path)) !== 1) {
            throw WikiPrivatePathsException::noFixedText($name, $path);
        }
        $pattern = '';
        foreach (preg_split('/(\{[^}]*\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (str_starts_with($part, '{')) {
                $pattern .= self::SEGMENT;
                continue;
            }
            for ($i = 0, $n = strlen($part); $i < $n; ++$i) {
                $char = $part[$i];
                $hex  = sprintf('%%%02X', ord($char));
                $pattern .= '(?:' . preg_quote($char, '~') . '|' . $hex . ')';
            }
        }

        return $pattern;
    }

    private function file(string $cacheDir): string
    {
        return $cacheDir . '/nowo_wiki/private_paths.php';
    }
}
