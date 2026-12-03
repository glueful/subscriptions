<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions\Tests\Integration\Http;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Subscriptions\SubscriptionsServiceProvider;
use Glueful\Routing\Router;
use Glueful\Routing\RouteSwitches;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * `subscriptions.routes.plans` (default on) is a framework route switch: off, the managed plan
 * API (/subscriptions/plans*) is not registered, and its value is part of the cached route
 * table's signature.
 */
final class PlanRouteSwitchTest extends TestCase
{
    private const PLAN_ROUTES = [
        'GET /subscriptions/plans',
        'GET /subscriptions/plans/{key}',
        'PATCH /subscriptions/plans/{key}',
        'POST /subscriptions/plans',
        'POST /subscriptions/plans/import-config',
        'POST /subscriptions/plans/{key}/archive',
    ];

    public function testThePlanRoutesRegisterByDefault(): void
    {
        [$routes] = $this->load();

        self::assertSame(self::PLAN_ROUTES, $routes);
    }

    public function testSwitchedOffThePlanRoutesAreNotRegistered(): void
    {
        [$routes, $context] = $this->load(false);

        self::assertSame([], $routes);
        self::assertSame(
            '0',
            $context->routeSignatureInputs()[RouteSwitches::SIGNATURE_PREFIX . 'subscriptions.routes.plans'] ?? null
        );
    }

    public function testTheProviderDeclaresTheSwitchWithTheConfigDefault(): void
    {
        $defaults = require __DIR__ . '/../../../config/subscriptions.php';

        self::assertSame(
            ['subscriptions.routes.plans' => $defaults['routes']['plans']],
            SubscriptionsServiceProvider::ROUTE_SWITCHES
        );
    }

    /** @return array{0: list<string>, 1: ApplicationContext} sorted "METHOD /path" routes */
    private function load(?bool $plans = null): array
    {
        $context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        if ($plans !== null) {
            $context->overrideConfig('subscriptions.routes.plans', $plans);
        }
        $switches = RouteSwitches::forContext($context);
        foreach (SubscriptionsServiceProvider::ROUTE_SWITCHES as $key => $default) {
            $switches->declare($key, $default);
        }
        // Only the route switches: no ApplicationContext binding keeps the route cache off.
        $container = new class ($switches) implements ContainerInterface {
            public function __construct(private RouteSwitches $switches)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === RouteSwitches::class) {
                    return $this->switches;
                }

                throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === RouteSwitches::class;
            }
        };

        $router = new Router($container);
        require __DIR__ . '/../../../routes.php';

        $routes = array_map(
            static fn (array $route): string => $route['method'] . ' ' . $route['path'],
            $router->getAllRoutes()
        );
        sort($routes);

        return [$routes, $context];
    }
}
