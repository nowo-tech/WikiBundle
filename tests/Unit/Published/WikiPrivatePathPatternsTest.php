<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Published;

use Nowo\WikiBundle\Published\WikiPrivatePathPatterns;
use Nowo\WikiBundle\Published\WikiPrivatePathsException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

use function file_put_contents;
use function getmypid;
use function is_dir;
use function microtime;
use function mkdir;
use function preg_match;
use function str_repeat;
use function sys_get_temp_dir;

/**
 * 2.3 (audit ZEM-v-M1): the private mounts come from the routes of the bundle's private and API controllers; the pattern
 * finds a reference in any form (host, `www.`, `//`, case, percent-encoding, trailing slash, query, fragment).
 */
final class WikiPrivatePathPatternsTest extends TestCase
{
    public function testMountsOfPrivateRoutesOnly(): void
    {
        $routes = new RouteCollection();
        $routes->add('page', new Route('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}', ['_controller' => 'Nowo\WikiBundle\Controller\WikiManageController::pageView']));
        $routes->add('tenant', new Route('/projects/{project}/wiki/spaces/{spaceSlug}', ['_controller' => 'Nowo\WikiBundle\Controller\WikiManageController::space']));
        $routes->add('api', new Route('/api/wiki/v1/pages/{id}', ['_controller' => 'Nowo\WikiBundle\Api\Controller\WikiApiPagesController::get']));
        $routes->add('locale', new Route('/{_locale}/kb-wiki/spaces/{spaceSlug}', ['_controller' => 'Nowo\WikiBundle\Controller\WikiManageController::space']));
        $routes->add('host', new Route('/tools/other', ['_controller' => 'App\Controller\Other::index']));
        $routes->add('closure', new Route('/tools/closure', ['_controller' => [self::class, 'x']]));

        $patterns = WikiPrivatePathPatterns::compute($routes);

        self::assertSame(['page' => true, 'tenant' => true, 'api' => true, 'locale' => true], $patterns['routes']);
        $regex = $patterns['regex'];
        self::assertNotNull($regex);
        foreach ([
            'https://app.example/tools/wiki/spaces/hr/pages/plan',
            'see www.app.example/tools/wiki/spaces/hr/pages/plan/',
            '//app.example/tools/wiki/spaces/hr',
            'app.example/TOOLS/Wiki/spaces/hr?x=1#y',
            'WWW.APP.EXAMPLE/%74ools/wiki/spaces/hr/',
            '../projects/6f0e/wiki/spaces/hr/pages/x',
            '/api/wiki/v1/pages/1',
            '"https://app.example/tools/wiki/spaces/hr/pages/plan"',
            // Audit ZEM-v2-M1: a mount whose first segment is a placeholder (locale prefix).
            'https://app.example/en/kb-wiki/spaces/hr/pages/plan',
            'see /fr/kb-wiki/spaces/hr',
        ] as $text) {
            self::assertSame(1, preg_match($regex, $text), $text);
        }
        foreach (['/tools/other', '/tools/wikipedia/x', 'https://example.org/x', '/projects/6f0e'] as $text) {
            self::assertSame(0, preg_match($regex, $text), $text);
        }
        self::assertSame(['regex' => null, 'routes' => []], WikiPrivatePathPatterns::compute(new RouteCollection()));
    }

    public function testARouteWithoutFixedTextIsRefused(): void
    {
        $routes = new RouteCollection();
        $routes->add('root', new Route('/{_locale}/{spaceSlug}/x', ['_controller' => 'Nowo\WikiBundle\Controller\WikiManageController::x']));
        $this->expectException(WikiPrivatePathsException::class);
        $this->expectExceptionMessage('"root"');
        WikiPrivatePathPatterns::compute($routes);
    }

    public function testWarmingWithoutPrivateRoutesIsRefused(): void
    {
        $routes = new RouteCollection();
        $routes->add('host', new Route('/x', ['_controller' => 'App\Controller\X::index']));
        $this->expectException(WikiPrivatePathsException::class);
        (new WikiPrivatePathPatterns(new Router(new ClosureLoader(), static fn (): RouteCollection => $routes), sys_get_temp_dir()))->warmUp(sys_get_temp_dir() . '/wiki-refuse-' . getmypid());
    }

    public function testLongTokensRunInLinearTime(): void
    {
        $routes = new RouteCollection();
        $routes->add('page', new Route('/tools/wiki/spaces/{spaceSlug}', ['_controller' => 'Nowo\WikiBundle\Controller\WikiManageController::space']));
        $regex = WikiPrivatePathPatterns::compute($routes)['regex'];
        self::assertNotNull($regex);
        foreach ([str_repeat('a', 1_000_000), str_repeat('a.', 500_000), str_repeat('a-', 500_000) . '/tools/wiki/spaces/x', str_repeat('a.', 500_000) . '/tools/wiki/spaces/x', 'https://' . str_repeat('a.', 500_000) . ':8080/x'] as $text) {
            $start  = microtime(true);
            $result = preg_match($regex, $text);
            self::assertNotFalse($result, 'no backtracking limit hit');
            self::assertLessThan(1.0, microtime(true) - $start, 'audit ZEM-v2-L1: linear time');
        }
    }

    public function testLongEncodedSlashRunsRunInLinearTime(): void
    {
        $routes = new RouteCollection();
        $routes->add('tenant', new Route('/projects/{project}/wiki/spaces/{spaceSlug}', ['_controller' => 'Nowo\WikiBundle\Controller\WikiManageController::space']));
        $regex = WikiPrivatePathPatterns::compute($routes)['regex'];
        self::assertNotNull($regex);
        foreach (['/projects/' . str_repeat('%2F', 300_000), '/projects/' . str_repeat('%2f', 300_000) . 'x/wiki/spaces', '/projects/a' . str_repeat('%2F', 300_000) . '/wiki/spaces/x'] as $text) {
            $start  = microtime(true);
            $result = preg_match($regex, $text);
            self::assertSame(0, $result, 'an encoded slash never belongs to a placeholder segment');
            self::assertLessThan(1.0, microtime(true) - $start, 'audit ZEM-v3-L2: linear time');
        }
        self::assertSame(1, preg_match($regex, '/projects/a%41b/wiki/spaces/x'), 'other escapes stay inside the segment');
    }

    public function testWithoutRouterOrFileThereIsNoPattern(): void
    {
        $patterns = new WikiPrivatePathPatterns(null, sys_get_temp_dir() . '/wiki-none-' . getmypid());
        self::assertSame(['regex' => null, 'routes' => []], $patterns->patterns());
        self::assertSame([], $patterns->warmUp(sys_get_temp_dir()));
        self::assertFalse($patterns->isOptional());

        // A file of another shape is ignored.
        $dir = sys_get_temp_dir() . '/wiki-bad-' . getmypid();
        if (!is_dir($dir . '/nowo_wiki')) {
            mkdir($dir . '/nowo_wiki', 0o775, true);
        }
        file_put_contents($dir . '/nowo_wiki/private_paths.php', '<?php return 1;');
        self::assertSame(['regex' => null, 'routes' => []], (new WikiPrivatePathPatterns(null, $dir))->patterns());
    }
}
