<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Subscriptions\Database\Migrations\CheckoutReservations;
use Glueful\Extensions\Subscriptions\Database\Migrations\CreateSubscriptionEventsTable;
use Glueful\Extensions\Subscriptions\Database\Migrations\CreateSubscriptionOverridesTable;
use Glueful\Extensions\Subscriptions\Database\Migrations\CreateSubscriptionPlansTable;
use Glueful\Extensions\Subscriptions\Database\Migrations\CreateSubscriptionsTable;
use Glueful\Extensions\Subscriptions\Database\Migrations\CreateV2PreparationState;
use Glueful\Extensions\Subscriptions\Database\Migrations\PlanDisplayPrice;
use Glueful\Extensions\Subscriptions\Database\Migrations\PlanProviderIdentifiers;
use Glueful\Extensions\Subscriptions\Database\Migrations\SubjectModel;
use Psr\Container\ContainerInterface;

/**
 * The real-PostgreSQL lane shared by the race tests and their child processes. Gated on
 * SUBSCRIPTIONS_TEST_PG_DSN / _USER / _PASS (see README "Testing against PostgreSQL").
 */
final class PostgresLane
{
    /**
     * The lane's connection settings, or null when the lane is not configured.
     *
     * @return array{dsn:string,user:string,pass:string}|null
     */
    public static function settings(): ?array
    {
        $dsn = getenv('SUBSCRIPTIONS_TEST_PG_DSN');
        $user = getenv('SUBSCRIPTIONS_TEST_PG_USER');
        $pass = getenv('SUBSCRIPTIONS_TEST_PG_PASS');

        if ($dsn === false || $dsn === '' || $user === false || $pass === false) {
            return null;
        }

        return ['dsn' => $dsn, 'user' => $user, 'pass' => $pass];
    }

    /** @param array{dsn:string,user:string,pass:string} $settings */
    public static function connect(array $settings): Connection
    {
        return new Connection([
            'engine' => 'pgsql',
            'pgsql' => array_merge(self::parseDsn($settings['dsn']), [
                'user' => $settings['user'],
                'pass' => $settings['pass'],
            ]),
            'pooling' => ['enabled' => false],
        ]);
    }

    public static function context(Connection $connection): ApplicationContext
    {
        $container = new class ($connection) implements ContainerInterface {
            public function __construct(private readonly Connection $connection)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === 'database' || $id === Connection::class) {
                    return $this->connection;
                }

                throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === 'database' || $id === Connection::class;
            }
        };

        $context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        $context->setContainer($container);
        $context->mergeConfigDefaults('subscriptions', require __DIR__ . '/../../config/subscriptions.php');

        return $context;
    }

    /** Drops the suite's tables and applies every migration, so each run starts clean. */
    public static function resetSchema(Connection $connection): void
    {
        $pdo = $connection->getPDO();
        foreach (
            [
                'subscription_provider_event_receipts',
                'subscription_events',
                'subscription_overrides',
                'subscriptions',
                'subscription_plans',
                'subscription_v2_preparation',
            ] as $table
        ) {
            $pdo->exec("DROP TABLE IF EXISTS \"{$table}\" CASCADE");
        }

        $schema = $connection->getSchemaBuilder();
        (new CreateSubscriptionsTable())->up($schema);
        (new CreateSubscriptionOverridesTable())->up($schema);
        (new CreateSubscriptionEventsTable())->up($schema);
        (new CreateSubscriptionPlansTable())->up($schema);
        (new CreateV2PreparationState())->up($schema);
        (new SubjectModel())->up($schema);
        (new CheckoutReservations())->up($schema);
        (new PlanProviderIdentifiers())->up($schema);
        (new PlanDisplayPrice())->up($schema);
    }

    /**
     * Parses a PDO pgsql DSN (`pgsql:host=..;port=..;dbname=..`) into the host/port/db keys the
     * framework Connection's pgsql config expects.
     *
     * @return array{host:string,port:int,db:string}
     */
    public static function parseDsn(string $dsn): array
    {
        $dsn = preg_replace('/^pgsql:/', '', $dsn) ?? $dsn;

        $parts = [];
        foreach (explode(';', $dsn) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $parts[trim($key)] = trim($value);
        }

        return [
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => isset($parts['port']) ? (int) $parts['port'] : 5432,
            'db' => $parts['dbname'] ?? $parts['db'] ?? '',
        ];
    }
}
