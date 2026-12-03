<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions\Tests\Unit\Resolution;

use Glueful\Extensions\Subscriptions\Resolution\EffectivePlanResolver;
use PHPUnit\Framework\TestCase;

final class EffectivePlanResolverTest extends TestCase
{
    private EffectivePlanResolver $resolver;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new EffectivePlanResolver();
        $this->now = new \DateTimeImmutable('2026-06-10 12:00:00');
    }

    /** @param array<string,mixed> $overrides */
    private function sub(array $overrides = []): array
    {
        return array_merge([
            'tenant_uuid' => 'tenantA',
            'plan_key' => 'pro',
            'status' => 'active',
            'grace_ends_at' => null,
        ], $overrides);
    }

    public function testNoSubscriptionResolvesDefaultPlan(): void
    {
        self::assertSame('free', $this->resolver->resolve(null, 'free', $this->now));
    }

    public function testActiveResolvesPlanKey(): void
    {
        self::assertSame('pro', $this->resolver->resolve($this->sub(), 'free', $this->now));
    }

    public function testTrialingResolvesPlanKey(): void
    {
        // S11 plan-as-trialed: trial entitlements are the trialed plan's entitlements.
        self::assertSame('pro', $this->resolver->resolve($this->sub(['status' => 'trialing']), 'free', $this->now));
    }

    public function testPastDueWithFutureGraceKeepsPlan(): void
    {
        $sub = $this->sub(['status' => 'past_due', 'grace_ends_at' => '2026-06-11 12:00:00']);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testPastDueWithPassedGraceDowngrades(): void
    {
        $sub = $this->sub(['status' => 'past_due', 'grace_ends_at' => '2026-06-09 12:00:00']);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testPastDueWithNullGraceDowngrades(): void
    {
        $sub = $this->sub(['status' => 'past_due', 'grace_ends_at' => null]);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testIncompleteResolvesDefaultPlan(): void
    {
        // Created but never activated -- no paid access.
        self::assertSame('free', $this->resolver->resolve($this->sub(['status' => 'incomplete']), 'free', $this->now));
    }

    public function testCanceledResolvesDefaultPlan(): void
    {
        self::assertSame('free', $this->resolver->resolve($this->sub(['status' => 'canceled']), 'free', $this->now));
    }

    public function testUnknownStatusResolvesDefaultPlan(): void
    {
        self::assertSame('free', $this->resolver->resolve($this->sub(['status' => 'bogus']), 'free', $this->now));
    }

    // ===========================================
    // Task 11 (design spec §3.7/§4.3) -- non_renewing entitles only until its
    // boundary. Every case below asserts the EFFECTIVE plan immediately BEFORE
    // and AFTER `current_period_end`, not merely that a column was stored.
    // ===========================================

    public function testNonRenewingImmediatelyBeforeBoundaryKeepsPlan(): void
    {
        $sub = $this->sub(['status' => 'non_renewing', 'current_period_end' => '2026-06-10 12:00:01']);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testNonRenewingImmediatelyAfterBoundaryDowngrades(): void
    {
        $sub = $this->sub(['status' => 'non_renewing', 'current_period_end' => '2026-06-10 11:59:59']);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testNonRenewingExactlyAtBoundaryDowngrades(): void
    {
        // The boundary itself is exclusive -- "> now", not ">=" -- so the exact
        // instant of current_period_end no longer entitles.
        $sub = $this->sub(['status' => 'non_renewing', 'current_period_end' => '2026-06-10 12:00:00']);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testNonRenewingWithNullPeriodEndDowngrades(): void
    {
        $sub = $this->sub(['status' => 'non_renewing', 'current_period_end' => null]);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testNonRenewingWithInvalidPeriodEndDowngrades(): void
    {
        $sub = $this->sub(['status' => 'non_renewing', 'current_period_end' => 'not-a-date']);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    // ---------------------------------------------------------------
    // Operator-billed periods (2.6): no provider subscription behind the row
    // ---------------------------------------------------------------

    public function testUnbilledTrialKeepsThePlanUntilTrialEndsAt(): void
    {
        $sub = $this->sub(['status' => 'trialing', 'trial_ends_at' => '2026-06-10 12:00:01']);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testUnbilledTrialDropsToTheDefaultPlanOnceTrialEndsAtPasses(): void
    {
        $sub = $this->sub(['status' => 'trialing', 'trial_ends_at' => '2026-06-10 12:00:00']);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testUndatedTrialNeverLapses(): void
    {
        $sub = $this->sub(['status' => 'trialing', 'trial_ends_at' => null]);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testProviderBackedTrialIsLeftToItsProvider(): void
    {
        $sub = $this->sub([
            'status' => 'trialing',
            'trial_ends_at' => '2026-05-01 00:00:00',
            'provider_subscription_id' => 'SUB_123',
        ]);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testUnbilledActivePeriodActsAsPastDueForGraceDays(): void
    {
        // Period ended 2 days ago; grace_days 3 -> still entitled.
        $sub = $this->sub(['current_period_end' => '2026-06-08 12:00:00']);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testUnbilledActivePeriodDropsToTheDefaultPlanAfterGrace(): void
    {
        // Period ended exactly grace_days (3) ago.
        $sub = $this->sub(['current_period_end' => '2026-06-07 12:00:00']);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testZeroGraceDropsTheMomentThePeriodEnds(): void
    {
        $resolver = new EffectivePlanResolver(lapseUnbilled: true, graceDays: 0);
        $sub = $this->sub(['current_period_end' => '2026-06-10 11:59:59']);

        self::assertSame('free', $resolver->resolve($sub, 'free', $this->now));
    }

    public function testCancelAtPeriodEndGetsNoGrace(): void
    {
        $sub = $this->sub([
            'current_period_end' => '2026-06-10 11:00:00',
            'metadata' => json_encode(['cancel_at_period_end' => true], JSON_THROW_ON_ERROR),
        ]);

        self::assertSame('free', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testUndatedActiveNeverLapses(): void
    {
        $sub = $this->sub(['current_period_end' => null]);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testProviderBackedActiveIsLeftToItsProvider(): void
    {
        $sub = $this->sub(['current_period_end' => '2026-01-01 00:00:00', 'provider_subscription_id' => 'SUB_123']);

        self::assertSame('pro', $this->resolver->resolve($sub, 'free', $this->now));
    }

    public function testLapsingOffKeepsThePre26Behaviour(): void
    {
        $resolver = new EffectivePlanResolver(lapseUnbilled: false);

        self::assertSame('pro', $resolver->resolve(
            $this->sub(['status' => 'trialing', 'trial_ends_at' => '2026-01-01 00:00:00']),
            'free',
            $this->now
        ));
        self::assertSame('pro', $resolver->resolve(
            $this->sub(['current_period_end' => '2026-01-01 00:00:00']),
            'free',
            $this->now
        ));
        self::assertNull(
            $resolver->nextChangeAt($this->sub(['current_period_end' => '2026-07-01 00:00:00']), $this->now)
        );
    }

    public function testNextChangeAtIsWhenTheResolvedPlanCanNextChange(): void
    {
        self::assertEquals(
            new \DateTimeImmutable('2026-06-20 00:00:00'),
            $this->resolver->nextChangeAt(
                $this->sub(['status' => 'trialing', 'trial_ends_at' => '2026-06-20 00:00:00']),
                $this->now
            )
        );
        // Active: the period end plus grace_days.
        self::assertEquals(
            new \DateTimeImmutable('2026-06-23 00:00:00'),
            $this->resolver->nextChangeAt($this->sub(['current_period_end' => '2026-06-20 00:00:00']), $this->now)
        );
        self::assertEquals(
            new \DateTimeImmutable('2026-06-11 00:00:00'),
            $this->resolver->nextChangeAt(
                $this->sub(['status' => 'past_due', 'grace_ends_at' => '2026-06-11 00:00:00']),
                $this->now
            )
        );
        // Nothing left to change: provider-backed, undated, or already lapsed.
        self::assertNull($this->resolver->nextChangeAt(
            $this->sub(['current_period_end' => '2026-06-20 00:00:00', 'provider_subscription_id' => 'SUB_1']),
            $this->now
        ));
        self::assertNull($this->resolver->nextChangeAt($this->sub(), $this->now));
        self::assertNull(
            $this->resolver->nextChangeAt($this->sub(['current_period_end' => '2026-06-01 00:00:00']), $this->now)
        );
        self::assertNull($this->resolver->nextChangeAt(null, $this->now));
    }
}
