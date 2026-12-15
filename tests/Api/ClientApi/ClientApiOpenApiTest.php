<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\ClientApi\Security\WikiClientApiListener;
use Nowo\WikiBundle\Tests\Api\App\ApiTestFiles;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Yaml\Yaml;

use function array_diff;
use function array_is_list;
use function array_keys;
use function array_merge;
use function array_values;
use function file_get_contents;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match_all;
use function sort;
use function strlen;
use function strtolower;
use function substr;

/**
 * 2.10.0: docs/openapi-client.yaml documents every client API route and only those, every `$ref` resolves, and the
 * answers carry exactly the fields the document requires (and no field it does not name).
 */
final class ClientApiOpenApiTest extends ClientApiTestCase
{
    public function testTheDocumentHasEveryRouteAndNothingElse(): void
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $routes = [];
        foreach ($router->getRouteCollection()->all() as $route) {
            if (is_array($route->getDefault(WikiClientApiListener::ROUTE_SCOPE))) {
                foreach ($route->getMethods() as $method) {
                    $routes[] = strtolower($method) . ' ' . substr($route->getPath(), strlen(self::PREFIX));
                }
            }
        }
        $documented = [];
        foreach ($this->document()['paths'] as $path => $operations) {
            foreach (array_keys($operations) as $method) {
                $documented[] = $method . ' ' . $path;
            }
        }
        sort($routes);
        sort($documented);

        self::assertSame($routes, $documented);
    }

    public function testEveryReferenceResolves(): void
    {
        $text     = (string) file_get_contents(__DIR__ . '/../../../docs/openapi-client.yaml');
        $document = $this->document();
        preg_match_all("~\\\$ref: '#/components/([a-zA-Z]+)/([a-zA-Z]+)'~", $text, $matches);
        self::assertNotEmpty($matches[0]);
        foreach ($matches[1] as $index => $section) {
            self::assertTrue(is_array($document['components'][$section][$matches[2][$index]] ?? null), $section . '/' . $matches[2][$index]);
        }
        self::assertSame('3.1.0', $document['openapi']);
    }

    public function testAnswersMatchTheirSchemas(): void
    {
        ApiTestFiles::$wikis = ['22222222-2222-4222-8222-000000000002' => 'eng'];
        $root                = $this->page($this->eng, 'Guide', "# Guide\n\nbackup ![d](/files/22222222-2222-4222-8222-000000000002/preview)");
        $this->page($this->eng, 'Child', 'x', $root);
        $path    = '/wikis/eng/pages/' . $root->getId();
        $created = $this->client('POST', $path . '/threads', body: ['body' => 'Q', 'extra' => 1]);
        $thread  = $this->json($created);
        $this->assertShape('Thread', $thread);
        self::assertSame(201, $created->getStatusCode());

        $this->assertShape('Me', $this->json($this->client('GET', '/me')));
        $this->assertShape('WikiList', $this->json($this->client('GET', '/wikis')));
        $this->assertShape('Wiki', $this->json($this->client('GET', '/wikis/eng')));
        $this->assertShape('PageList', $this->json($this->client('GET', '/wikis/eng/pages')));
        $this->assertShape('PageBody', $this->json($this->client('GET', $path)));
        $this->assertShape('ThreadList', $this->json($this->client('GET', $path . '/threads')));
        $this->assertShape('Thread', $this->json($this->client('GET', $path . '/threads/' . $thread['id'])));
        $this->assertShape('Thread', $this->json($this->client('PATCH', $path . '/comments/' . $thread['comments'][0]['id'], body: ['body' => 'Q2'])));
        $this->assertShape('SearchResult', $this->json($this->client('GET', '/search?q=backup')));
        foreach ([$this->client('GET', '/wikis/ops'), $this->client('GET', '/wikis', 'nope'), $this->client('GET', '/wikis', context: 'org:ghost')] as $error) {
            $this->assertShape('Error', $this->json($error));
        }
    }

    /**
     * Required fields present, no unnamed field, each value of the type its property declares, nested objects and list
     * items checked the same way.
     */
    private function assertShape(string $schema, mixed $answer, string $at = ''): void
    {
        $this->assertValue(['$ref' => '#/components/schemas/' . $schema], $answer, $at === '' ? $schema : $at);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function assertValue(array $definition, mixed $value, string $at): void
    {
        if (is_string($definition['$ref'] ?? null)) {
            $this->assertValue($this->document()['components']['schemas'][substr($definition['$ref'], strlen('#/components/schemas/'))], $value, $at);

            return;
        }
        if (isset($definition['oneOf'])) {
            $value === null ? $this->addToAssertionCount(1) : $this->assertValue($definition['oneOf'][0], $value, $at);

            return;
        }
        if (isset($definition['allOf']) || ($definition['type'] ?? null) === 'object') {
            self::assertIsArray($value, $at);
            [$required, $properties, $open] = $this->objectOf($definition);
            self::assertSame([], array_values(array_diff($required, array_keys($value))), $at . ': missing required fields');
            if (!$open) {
                self::assertSame([], array_values(array_diff(array_keys($value), array_keys($properties))), $at . ': fields the document does not name');
            }
            foreach ($value as $key => $item) {
                if (isset($properties[$key])) {
                    $this->assertValue($properties[$key], $item, $at . '.' . $key);
                }
            }

            return;
        }
        $types = (array) ($definition['type'] ?? []);
        if ($types === []) {
            return;
        }
        $actual = match (true) {
            $value === null                           => 'null',
            is_bool($value)                           => 'boolean',
            is_int($value)                            => 'integer',
            is_string($value)                         => 'string',
            is_array($value) && array_is_list($value) => 'array',
            default                                   => 'object',
        };
        self::assertContains($actual, $types, $at . ': type');
        if ($actual === 'array' && isset($definition['items'])) {
            foreach ($value as $index => $item) {
                $this->assertValue($definition['items'], $item, $at . '[' . $index . ']');
            }
        }
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return array{0: list<string>, 1: array<string, array<string, mixed>>, 2: bool}
     */
    private function objectOf(array $definition): array
    {
        $required   = [];
        $properties = [];
        $open       = ($definition['additionalProperties'] ?? false) === true;
        foreach ($definition['allOf'] ?? [$definition] as $part) {
            if (is_string($part['$ref'] ?? null)) {
                $part = $this->document()['components']['schemas'][substr($part['$ref'], strlen('#/components/schemas/'))];
            }
            $required   = array_merge($required, $part['required'] ?? []);
            $properties = array_merge($properties, $part['properties'] ?? []);
            $open       = $open || ($part['additionalProperties'] ?? false) === true;
        }

        return [$required, $properties, $open];
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $document = Yaml::parseFile(__DIR__ . '/../../../docs/openapi-client.yaml');
        self::assertIsArray($document);

        return $document;
    }
}
