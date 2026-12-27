<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use Lanlist\Api\V1\OpenApi;
use Lanlist\Api\V1\Routes;
use PHPUnit\Framework\TestCase;

/** docs/openapi.json (OpenApi.php) describes every /api/v1/ route, and nothing else. */
final class OpenApiSpecTest extends TestCase
{
    /** @return list<string> "METHOD /path" with {id:...} written {id}, relative to /api/v1 */
    private static function routes(): array
    {
        $collector = new class (new Std(), new GroupCountBased()) extends RouteCollector {
            /** @var list<string> */
            public array $seen = [];

            public function addRoute($httpMethod, $route, $handler): void
            {
                $this->seen[] = $httpMethod . ' ' . preg_replace('/\{(\w+):[^}]+\}/', '{$1}', $this->currentGroupPrefix . $route);
                parent::addRoute($httpMethod, $route, $handler);
            }
        };
        Routes::register($collector);

        return array_map(static fn (string $r): string => str_replace(' /api/v1/', ' /', $r), $collector->seen);
    }

    public function testEveryRouteIsDocumented(): void
    {
        $documented = [];
        foreach (OpenApi::spec()['paths'] as $path => $operations) {
            foreach (array_keys($operations) as $method) {
                $documented[] = strtoupper($method) . ' ' . $path;
            }
        }

        $routes = self::routes();
        sort($routes);
        sort($documented);
        $this->assertSame($routes, $documented);
    }

    public function testOperationsAreWellFormed(): void
    {
        $ids = [];
        foreach (OpenApi::spec()['paths'] as $path => $operations) {
            preg_match_all('/\{(\w+)\}/', $path, $m);
            foreach ($operations as $method => $op) {
                $label = $method . ' ' . $path;
                $ids[] = $op['operationId'];
                $this->assertNotEmpty($op['summary'], $label);
                $this->assertSame($m[1], array_column(array_filter($op['parameters'] ?? [], static fn (array $p): bool => ($p['in'] ?? '') === 'path'), 'name'), $label . ': path parameters');

                $public = ($op['security'] ?? null) === [];
                $this->assertSame(!$public, isset($op['responses']['401']), $label . ': 401 unless public');
                if (isset($op['x-lanlist-permission'])) {
                    $this->assertArrayHasKey('403', $op['responses'], $label);
                }
                if ($method !== 'get' && !$public) {
                    $this->assertContains(['sessionCookie' => [], 'csrfToken' => []], $op['security'], $label . ': sessions need the CSRF token');
                }
            }
        }
        $this->assertSame(array_unique($ids), $ids, 'operationIds are unique');
    }

    public function testReferencesResolve(): void
    {
        $spec = OpenApi::spec();
        preg_match_all('~"\$ref":"#/components/(\w+)/(\w+)"~', (string) json_encode($spec, JSON_UNESCAPED_SLASHES), $m, PREG_SET_ORDER);

        $this->assertNotEmpty($m);
        foreach ($m as [, $kind, $name]) {
            $this->assertArrayHasKey($name, $spec['components'][$kind], $kind . '/' . $name);
        }
    }

    public function testEventWriteFieldsMatchTheApi(): void
    {
        $accepted = (new \ReflectionClassConstant(\Lanlist\Api\V1\ContentController::class, 'EVENT_FIELDS'))->getValue();
        $schemas = OpenApi::spec()['components']['schemas'];

        foreach (['EventCreate', 'EventPatch'] as $schema) {
            $documented = array_keys($schemas[$schema]['properties']);
            sort($documented);
            sort($accepted);
            $this->assertSame($accepted, $documented, $schema);
        }
    }

    public function testVenueWriteFieldsMatchTheApi(): void
    {
        $accepted = (new \ReflectionClassConstant(\Lanlist\Api\V1\ContentController::class, 'VENUE_FIELDS'))->getValue();
        $schemas = OpenApi::spec()['components']['schemas'];
        sort($accepted);

        foreach (['VenueCreate', 'VenuePatch'] as $schema) {
            $documented = array_keys($schemas[$schema]['properties']);
            sort($documented);
            $this->assertSame($accepted, $documented, $schema);
        }
    }

    public function testTheCopyInDocsIsUpToDate(): void
    {
        $this->assertSame(OpenApi::json(), file_get_contents(dirname(__DIR__, 3) . '/docs/openapi.json'), 'Run make openapi');
    }
}
