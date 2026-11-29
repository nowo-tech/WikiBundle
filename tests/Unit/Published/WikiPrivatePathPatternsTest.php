<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Published;

use Nowo\WikiBundle\Published\WikiPrivatePathPatterns;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function file_put_contents;
use function getmypid;
use function is_dir;
use function mkdir;
use function preg_match;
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
        $routes->add('root', new Route('/{spaceSlug}/x', ['_controller' => 'Nowo\WikiBundle\Controller\WikiManageController::x']));
        $routes->add('host', new Route('/tools/other', ['_controller' => 'App\Controller\Other::index']));
        $routes->add('closure', new Route('/tools/closure', ['_controller' => [self::class, 'x']]));

        $patterns = WikiPrivatePathPatterns::compute($routes);

        self::assertSame(['page' => true, 'tenant' => true, 'api' => true, 'root' => true], $patterns['routes']);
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
        ] as $text) {
            self::assertSame(1, preg_match($regex, $text), $text);
        }
        foreach (['/tools/other', '/tools/wikipedia/x', 'https://example.org/x', '/projects/6f0e'] as $text) {
            self::assertSame(0, preg_match($regex, $text), $text);
        }
        self::assertSame(['regex' => null, 'routes' => []], WikiPrivatePathPatterns::compute(new RouteCollection()));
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
