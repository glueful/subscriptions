<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions\Tests\Integration;

use Glueful\Cache\CacheStore;
use Glueful\Extensions\Subscriptions\Catalog\PlanCatalog;
use Glueful\Extensions\Subscriptions\Repositories\OverrideRepository;
use Glueful\Extensions\Subscriptions\Repositories\SubscriptionEventRepository;
use Glueful\Extensions\Subscriptions\Repositories\SubscriptionRepository;
use Glueful\Extensions\Subscriptions\Resolution\DefaultSubjectResolver;
use Glueful\Extensions\Subscriptions\Resolution\EffectivePlanResolver;
use Glueful\Extensions\Subscriptions\Resolution\EntitlementResolver;
use Glueful\Extensions\Subscriptions\Subject;
use Glueful\Extensions\Subscriptions\SubscriptionConflictException;
use Glueful\Extensions\Subscriptions\SubscriptionService;
use Glueful\Extensions\Subscriptions\Tests\Support\SubscriptionsTestCase;

/**
 * Operator-billed periods (2.6): subscriptions with no payment provider behind them lapse
 * on their own dates, and SubscriptionService::extendPeriodFor() records the operator's
 * payment for the next period.
 */
final class OperatorBilledPeriodTest extends SubscriptionsTestCase
{
    private const PLATFORM_PRO = 'planv2pro001';

    private function service(): SubscriptionService
    {
        return new SubscriptionService(
            new SubscriptionRepository(),
            new SubscriptionEventRepository(),
            PlanCatalog::fromContext($this->appContext()),
            $this->appContext(),
            new DefaultSubjectResolver(),
        );
    }

    private function resolver(?CacheStore $cache = null): EntitlementResolver
    {
        return new EntitlementResolver(
            PlanCatalog::fromContext($this->appContext()),
            new SubscriptionRepository(),
            new OverrideRepository(),
            new EffectivePlanResolver(lapseUnbilled: true, graceDays: 3),
            $cache,
            $cache !== null,
            300
        );
    }

    private function planFor(string $tenantUuid = 'tenantA'): bool
    {
        // 'reports.export' is true on pro and false on free (config/subscriptions.php seed).
        return $this->resolver()->resolveMap($this->appContext(), $tenantUuid)['reports.export'] === true;
    }

    private static function at(string $modifier): string
    {
        return (new \DateTimeImmutable($modifier))->format('Y-m-d H:i:s');
    }

    /** @return list<array<string,mixed>> */
    private function events(): array
    {
        return $this->connection()->table('subscription_events')->where('tenant_uuid', '=', 'tenantA')->get();
    }

    // ---------------------------------------------------------------
    // Lapsing, end to end through the entitlement resolver
    // ---------------------------------------------------------------

    public function testAnUnbilledTrialLosesItsPlanOnceTheTrialEnds(): void
    {
        $this->seedSubscription([
            'plan_key' => 'pro',
            'status' => 'trialing',
            'trial_ends_at' => self::at('-1 minute'),
        ]);

        self::assertFalse($this->planFor());
    }

    public function testAnUnbilledPeriodKeepsThePlanThroughGraceThenLosesIt(): void
    {
        $this->seedSubscription(['plan_key' => 'pro', 'current_period_end' => self::at('-2 days')]);
        self::assertTrue($this->planFor(), 'within grace_days the plan is kept');

        $this->connection()->table('subscriptions')->where('tenant_uuid', '=', 'tenantA')
            ->update(['current_period_end' => self::at('-4 days')]);
        self::assertFalse($this->planFor(), 'after grace_days the plan is lost');
    }

    public function testAProviderBackedPeriodIsLeftToItsProvider(): void
    {
        $this->seedSubscription([
            'plan_key' => 'pro',
            'current_period_end' => self::at('-30 days'),
            'provider_gateway' => 'paystack',
            'provider_subscription_id' => 'SUB_live',
        ]);

        self::assertTrue($this->planFor());
    }

    // ---------------------------------------------------------------
    // extendPeriodFor()
    // ---------------------------------------------------------------

    public function testRecordingAPaymentRestoresALapsedPlanAndRecordsTheHistory(): void
    {
        $this->seedSubscription(['plan_key' => 'pro', 'current_period_end' => self::at('-10 days')]);
        self::assertFalse($this->planFor());

        $until = new \DateTimeImmutable('+30 days');
        $row = $this->service()->extendPeriodFor(Subject::tenant('tenantA'), $until);

        self::assertSame('active', $row['status']);
        self::assertSame($until->format('Y-m-d H:i:s'), substr((string) $row['current_period_end'], 0, 19));
        self::assertTrue($this->planFor());

        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame('period_extended', $events[0]['type']);
        self::assertSame('active', $events[0]['from_status']);
        self::assertSame('active', $events[0]['to_status']);
        self::assertSame('manual', $events[0]['source']);
        $data = json_decode((string) $events[0]['data'], true);
        self::assertSame('pro', $data['from_plan']);
        self::assertSame('pro', $data['to_plan']);
        self::assertNotSame($data['from_period_end'], $data['to_period_end']);
    }

    public function testATrialConvertsToActive(): void
    {
        $this->seedSubscription(['plan_key' => 'pro', 'status' => 'trialing', 'trial_ends_at' => self::at('-1 day')]);

        $row = $this->service()->extendPeriodFor(Subject::tenant('tenantA'), new \DateTimeImmutable('+30 days'));

        self::assertSame('active', $row['status']);
        self::assertSame('trialing', $this->events()[0]['from_status']);
        self::assertTrue($this->planFor());
    }

    public function testACanceledSubscriptionIsReactivated(): void
    {
        $this->seedSubscription([
            'plan_key' => 'pro',
            'status' => 'canceled',
            'canceled_at' => self::at('-5 days'),
            'grace_ends_at' => self::at('-1 day'),
            'metadata' => json_encode(['cancel_at_period_end' => true, 'note' => 'kept'], JSON_THROW_ON_ERROR),
        ]);

        $row = $this->service()->extendPeriodFor(Subject::tenant('tenantA'), new \DateTimeImmutable('+30 days'));

        self::assertSame('active', $row['status']);
        self::assertNull($row['canceled_at']);
        self::assertNull($row['grace_ends_at']);
        $metadata = is_array($row['metadata']) ? $row['metadata'] : json_decode((string) $row['metadata'], true);
        self::assertSame(['note' => 'kept'], $metadata);
        self::assertSame('canceled', $this->events()[0]['from_status']);
        self::assertTrue($this->planFor());
    }

    public function testThePlanCanChangeWithThePayment(): void
    {
        $this->seedSubscription(['plan_key' => 'free', 'current_period_end' => self::at('-1 day')]);

        $row = $this->service()->extendPeriodFor(
            Subject::tenant('tenantA'),
            new \DateTimeImmutable('+30 days'),
            self::PLATFORM_PRO
        );

        self::assertSame('pro', $row['plan_key']);
        self::assertSame(self::PLATFORM_PRO, $row['plan_uuid']);
        $data = json_decode((string) $this->events()[0]['data'], true);
        self::assertSame(['free', 'pro'], [$data['from_plan'], $data['to_plan']]);
    }

    public function testTheTenantFacadeTakesAPlanKey(): void
    {
        $this->seedSubscription(['plan_key' => 'free']);

        $row = $this->service()->extendPeriod('tenantA', new \DateTimeImmutable('+30 days'), 'pro');

        self::assertSame('pro', $row['plan_key']);
    }

    public function testAProviderManagedSubscriptionIsRefusedAndUnchanged(): void
    {
        $this->seedSubscription(['plan_key' => 'pro', 'provider_subscription_id' => 'SUB_live']);

        try {
            $this->service()->extendPeriodFor(Subject::tenant('tenantA'), new \DateTimeImmutable('+30 days'));
            self::fail('a provider-managed subscription must not be extended by the operator');
        } catch (SubscriptionConflictException $e) {
            self::assertStringContainsString('managed by its payment provider', $e->getMessage());
        }
        self::assertSame([], $this->events());
    }

    public function testAPendingCheckoutIsRefused(): void
    {
        $this->seedSubscription(['plan_key' => 'pro', 'status' => 'incomplete']);

        $this->expectException(SubscriptionConflictException::class);
        $this->expectExceptionMessage('checkout pending');
        $this->service()->extendPeriodFor(Subject::tenant('tenantA'), new \DateTimeImmutable('+30 days'));
    }

    public function testAPeriodEndInThePastIsRefused(): void
    {
        $this->seedSubscription(['plan_key' => 'pro']);

        $this->expectException(\InvalidArgumentException::class);
        $this->service()->extendPeriodFor(Subject::tenant('tenantA'), new \DateTimeImmutable('-1 minute'));
    }

    public function testASubjectWithNoSubscriptionIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No subscription');
        $this->service()->extendPeriodFor(Subject::tenant('tenantA'), new \DateTimeImmutable('+30 days'));
    }

    // ---------------------------------------------------------------
    // The entitlement cache
    // ---------------------------------------------------------------

    public function testTheCacheEntryExpiresWhenTheUnbilledPeriodLapses(): void
    {
        $this->seedSubscription([
            'plan_key' => 'pro',
            'status' => 'trialing',
            'trial_ends_at' => self::at('+90 seconds'),
        ]);

        $ttl = null;
        $cache = $this->createMock(CacheStore::class);
        $cache->method('remember')->willReturnCallback(
            static function (string $key, callable $callback, ?int $seconds) use (&$ttl): mixed {
                $ttl = $seconds;
                return $callback();
            }
        );

        $this->resolver($cache)->resolveMap($this->appContext(), 'tenantA');

        self::assertIsInt($ttl);
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(90, $ttl, 'the configured 300s TTL is capped at the trial end');
    }

    public function testRecordingAPaymentMissesAMapCachedWhileLapsed(): void
    {
        $this->seedSubscription(['plan_key' => 'pro', 'current_period_end' => self::at('-10 days')]);

        $keys = [];
        $cache = $this->createMock(CacheStore::class);
        $cache->method('remember')->willReturnCallback(
            static function (string $key, callable $callback) use (&$keys): mixed {
                $keys[] = $key;
                return $callback();
            }
        );
        $resolver = $this->resolver($cache);

        $resolver->resolveMap($this->appContext(), 'tenantA');
        $this->service()->extendPeriodFor(Subject::tenant('tenantA'), new \DateTimeImmutable('+30 days'));
        $resolver->resolveMap($this->appContext(), 'tenantA');

        self::assertCount(2, $keys);
        self::assertNotSame($keys[0], $keys[1], 'same status and plan; the new period must miss the lapsed entry');
    }
}
