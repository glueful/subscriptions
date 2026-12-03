<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions\Tests\Integration\Concurrency;

use Glueful\Database\Connection;
use Glueful\Extensions\Subscriptions\Tests\Support\PostgresLane;
use PHPUnit\Framework\TestCase;

/**
 * Two sessions writing the same subscription row on a real PostgreSQL server: the projector must
 * decide on the row as it is once it holds the row's lock, not on an earlier snapshot.
 *
 * The parent opens a transaction that cancels the subscription and holds it open, standing in for
 * a `subscription.canceled` projection that is still running. A child process then projects a late
 * `subscription.created` for the same subscription. Under READ COMMITTED a plain read does not
 * wait, so without a row lock the child decides on the stale `incomplete` row, its UPDATE waits
 * for the parent, and once the parent commits the UPDATE lands and turns the canceled subscription
 * back to `active`. With the read locked, the child waits for the parent, then sees `canceled` and
 * projects nothing.
 *
 * Gated on SUBSCRIPTIONS_TEST_PG_DSN / _USER / _PASS; needs proc_open.
 */
final class PostgresRowLockRaceTest extends TestCase
{
    private const GATEWAY = 'paystack';
    private const PROVIDER_SUBSCRIPTION = 'SUB_race_001';

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = PostgresLane::settings();
        if ($settings === null) {
            self::markTestSkipped('Set SUBSCRIPTIONS_TEST_PG_DSN (+ _USER/_PASS) to run the PostgreSQL race tests.');
        }
        if (!function_exists('proc_open')) {
            self::markTestSkipped('The race tests need proc_open to run a second session.');
        }

        $this->connection = PostgresLane::connect($settings);
        PostgresLane::resetSchema($this->connection);
        $this->seedPlan();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->getPDO()->inTransaction()) {
            $this->connection->getPDO()->rollBack();
        }
        parent::tearDown();
    }

    public function testALateCreatedEventCannotResurrectASubscriptionCanceledConcurrently(): void
    {
        $this->connection->table('subscriptions')->insert([
            'uuid' => 'race-sub-001',
            'tenant_uuid' => 'tenantA',
            'subject_type' => 'tenant',
            'subject_uuid' => 'tenantA',
            'plan_uuid' => 'planv2pro001',
            'plan_key' => 'pro',
            'status' => 'incomplete',
            'provider_gateway' => self::GATEWAY,
            'provider_subscription_id' => self::PROVIDER_SUBSCRIPTION,
        ]);

        // The in-flight cancellation: the row is canceled but not yet committed.
        $pdo = $this->connection->getPDO();
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE subscriptions SET status = ? WHERE uuid = ?')->execute(['canceled', 'race-sub-001']);

        $child = $this->launchChild([
            'gateway' => self::GATEWAY,
            'type' => 'subscription.created',
            'key' => 'evt_created_late',
            'normalized' => ['gateway_subscription_id' => self::PROVIDER_SUBSCRIPTION, 'status' => 'active'],
        ]);

        // The child is now blocked on the row the parent holds (on its locked read with the fix,
        // on its UPDATE without it). Let the cancellation commit.
        $this->awaitChildBlockedOnALock($child);
        $pdo->commit();

        $result = $this->collectChild($child);
        self::assertTrue($result['ok'] ?? false, 'child failed: ' . ($result['error'] ?? 'no output'));

        $row = $this->connection->table('subscriptions')->where('uuid', '=', 'race-sub-001')->first();
        self::assertSame('canceled', $row['status'] ?? null, 'the late created event resurrected the subscription');

        // The event is still recorded, against the status the projection actually saw.
        $event = $this->connection->table('subscription_events')
            ->where('provider_logical_event_key', '=', 'evt_created_late')
            ->first();
        self::assertSame(['canceled', 'canceled'], [$event['from_status'] ?? null, $event['to_status'] ?? null]);
    }

    private function seedPlan(): void
    {
        $this->connection->table('subscription_plans')->insert([
            'uuid' => 'planv2pro001',
            'plan_key' => 'pro',
            'display_name' => 'Pro',
            'description' => null,
            'entitlements' => '{}',
            'provider_price_id' => null,
            'status' => 'active',
            'sort_order' => 0,
            'audience' => 'tenant',
            'owner_tenant_uuid' => '',
        ]);
    }

    /**
     * @param array<string,mixed> $event
     * @return array{process: resource, pipes: array<int, resource>, signal: string}
     */
    private function launchChild(array $event): array
    {
        $signal = tempnam(sys_get_temp_dir(), 'subs-race-');
        self::assertIsString($signal);
        unlink($signal);

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/project-event.php', $signal, json_encode($event, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        $deadline = microtime(true) + 10;
        while (!file_exists($signal)) {
            if (microtime(true) > $deadline || !proc_get_status($process)['running']) {
                self::fail(
                    'The race child did not start: ' . stream_get_contents($pipes[1]) . stream_get_contents($pipes[2])
                );
            }
            usleep(10_000);
        }

        return ['process' => $process, 'pipes' => $pipes, 'signal' => $signal];
    }

    /**
     * Waits until the child's backend is waiting on a lock, so the parent only commits once the
     * child is genuinely racing it.
     *
     * @param array{process: resource, pipes: array<int, resource>, signal: string} $child
     */
    private function awaitChildBlockedOnALock(array $child): void
    {
        $probe = $this->connection->getPDO()->prepare(
            "SELECT count(*) FROM pg_stat_activity
             WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock'"
        );

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $probe->execute();
            if ((int) $probe->fetchColumn() > 0) {
                return;
            }
            if (!proc_get_status($child['process'])['running']) {
                self::fail(
                    'The race child finished without waiting on the row lock: '
                    . json_encode($this->collectChild($child))
                );
            }
            usleep(10_000);
        }

        self::fail('The race child never blocked on the row lock.');
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>, signal: string} $child
     * @return array<string,mixed>
     */
    private function collectChild(array $child): array
    {
        $deadline = microtime(true) + 15;
        while (proc_get_status($child['process'])['running'] && microtime(true) < $deadline) {
            usleep(10_000);
        }
        if (proc_get_status($child['process'])['running']) {
            proc_terminate($child['process'], 9);
        }

        $stdout = (string) stream_get_contents($child['pipes'][1]);
        $stderr = (string) stream_get_contents($child['pipes'][2]);
        foreach ($child['pipes'] as $pipe) {
            fclose($pipe);
        }
        proc_close($child['process']);
        @unlink($child['signal']);

        $decoded = json_decode($stdout, true);

        return is_array($decoded) ? $decoded : ['ok' => false, 'error' => trim($stdout . "\n" . $stderr)];
    }
}
