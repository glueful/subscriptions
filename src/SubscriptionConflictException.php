<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions;

/**
 * Stable domain conflict: the subscription's current state refuses the write.
 *
 * Raised by SubscriptionService::startFor() when a concurrent caller won the
 * `UNIQUE (tenant_uuid, subject_type, subject_uuid)` race with a DIFFERENT plan
 * (spec §8). A lost race against the SAME plan_uuid is idempotent and returns the
 * winner row instead; only a genuine divergence raises this. `startFor()` never
 * silently becomes `changePlanFor()`, and the losing call changes nothing.
 *
 * Raised by SubscriptionService::extendPeriodFor() when the row is not the operator's
 * to extend: a payment provider manages its periods, or a provider checkout is pending.
 */
final class SubscriptionConflictException extends \RuntimeException
{
    public static function forSubject(Subject $subject, string $requestedPlanUuid, string $winningPlanUuid): self
    {
        return new self(sprintf(
            "Subscription for subject '%s:%s' in tenant '%s' already exists on plan '%s'; "
            . "refusing to start it on plan '%s'.",
            $subject->type,
            $subject->uuid,
            $subject->tenantUuid,
            $winningPlanUuid,
            $requestedPlanUuid
        ));
    }

    public static function providerManaged(Subject $subject): self
    {
        return new self(sprintf(
            "Subscription for subject '%s:%s' in tenant '%s' is managed by its payment provider; "
            . 'its periods follow the provider, so an operator payment cannot extend it.',
            $subject->type,
            $subject->uuid,
            $subject->tenantUuid
        ));
    }

    public static function checkoutPending(Subject $subject): self
    {
        return new self(sprintf(
            "Subscription for subject '%s:%s' in tenant '%s' has a provider checkout pending (incomplete); "
            . 'release the reservation before recording an operator payment.',
            $subject->type,
            $subject->uuid,
            $subject->tenantUuid
        ));
    }
}
