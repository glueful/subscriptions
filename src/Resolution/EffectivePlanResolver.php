<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions\Resolution;

/**
 * Which plan a subscription row entitles its subject to, at a given moment.
 *
 * Operator-billed periods (2.6): a row with no provider subscription behind it
 * (`provider_subscription_id` empty -- free, trial, comp, or billed by the operator
 * through bank transfer, mobile money or an invoice) has nothing that would ever move
 * its status, so its stored dates decide instead, when `$lapseUnbilled` is on:
 *  - `trialing` keeps the plan until `trial_ends_at`, then falls to the default plan;
 *  - `active` keeps the plan until `current_period_end`, then acts as past due for
 *    `$graceDays` more days, then falls to the default plan. One flagged
 *    `cancel_at_period_end` gets no grace: the subject asked to stop at that date.
 *
 * An absent date never lapses (a trial or comp with no end). The stored status is left
 * alone: this is worked out when read, so it needs no scheduled job and takes effect the
 * moment the date passes. {@see \Glueful\Extensions\Subscriptions\SubscriptionService::extendPeriodFor()}
 * records the operator's next payment. A provider-backed row is unchanged: its provider's
 * webhooks move the status.
 */
final class EffectivePlanResolver
{
    public function __construct(
        private readonly bool $lapseUnbilled = true,
        private readonly int $graceDays = 3,
    ) {
    }

    /** @param array<string,mixed>|null $subscription */
    public function resolve(?array $subscription, string $defaultPlan, \DateTimeImmutable $now): string
    {
        if ($subscription === null) {
            return $defaultPlan;
        }

        $plan = (string) ($subscription['plan_key'] ?? $defaultPlan);

        return match ((string) ($subscription['status'] ?? '')) {
            'trialing' => $this->unbilledLapsed($subscription, 'trial_ends_at', 0, $now) ? $defaultPlan : $plan,
            'active' => $this->unbilledLapsed(
                $subscription,
                'current_period_end',
                $this->activeGraceDays($subscription),
                $now
            ) ? $defaultPlan : $plan,
            'past_due' => $this->isFuture($subscription['grace_ends_at'] ?? null, $now) ? $plan : $defaultPlan,
            // 'non_renewing' (design spec §3.7/§4.3, Task 11): Paystack's
            // stop_renewal disable stops future charges but the already-paid
            // period runs to its end -- the plan stays entitled only while
            // `current_period_end` is still ahead of $now. Absent/invalid/past
            // fails closed to the default plan, exactly like past_due's grace
            // window above.
            'non_renewing' => $this->isFuture($subscription['current_period_end'] ?? null, $now) ? $plan : $defaultPlan,
            default => $defaultPlan,
        };
    }

    /**
     * The next moment after `$now` at which {@see resolve()} can give a different answer
     * for this row, or null when no stored date can change it. Entitlement caches cap
     * their TTL by it, so a lapse takes effect on time rather than when the entry expires.
     *
     * @param array<string,mixed>|null $subscription
     */
    public function nextChangeAt(?array $subscription, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if ($subscription === null) {
            return null;
        }

        $at = match ((string) ($subscription['status'] ?? '')) {
            'trialing' => $this->isUnbilled($subscription)
                ? $this->lapseAt($subscription, 'trial_ends_at', 0)
                : null,
            'active' => $this->isUnbilled($subscription)
                ? $this->lapseAt($subscription, 'current_period_end', $this->activeGraceDays($subscription))
                : null,
            'past_due' => $this->parse($subscription['grace_ends_at'] ?? null),
            'non_renewing' => $this->parse($subscription['current_period_end'] ?? null),
            default => null,
        };

        return $at !== null && $at > $now ? $at : null;
    }

    /**
     * Whether an operator-billed row's `$dateColumn` (+ `$graceDays`) has passed. False
     * when lapsing is off, the row is provider-backed, or the date is absent or
     * unparseable: an undated trial or period simply has no end.
     *
     * @param array<string,mixed> $subscription
     */
    private function unbilledLapsed(
        array $subscription,
        string $dateColumn,
        int $graceDays,
        \DateTimeImmutable $now
    ): bool {
        if (!$this->isUnbilled($subscription)) {
            return false;
        }
        $lapseAt = $this->lapseAt($subscription, $dateColumn, $graceDays);

        return $lapseAt !== null && $lapseAt <= $now;
    }

    /** @param array<string,mixed> $subscription */
    private function lapseAt(array $subscription, string $dateColumn, int $graceDays): ?\DateTimeImmutable
    {
        $at = $this->parse($subscription[$dateColumn] ?? null);

        return $at === null || $graceDays <= 0 ? $at : $at->modify("+{$graceDays} days");
    }

    /** @param array<string,mixed> $subscription */
    private function isUnbilled(array $subscription): bool
    {
        if (!$this->lapseUnbilled) {
            return false;
        }
        $providerSubscriptionId = $subscription['provider_subscription_id'] ?? null;

        return !is_scalar($providerSubscriptionId) || trim((string) $providerSubscriptionId) === '';
    }

    /** @param array<string,mixed> $subscription */
    private function activeGraceDays(array $subscription): int
    {
        return self::cancelsAtPeriodEnd($subscription) ? 0 : max(0, $this->graceDays);
    }

    /** @param array<string,mixed> $subscription */
    private static function cancelsAtPeriodEnd(array $subscription): bool
    {
        $metadata = $subscription['metadata'] ?? null;
        if (is_string($metadata) && $metadata !== '') {
            $metadata = json_decode($metadata, true);
        }

        return is_array($metadata) && ($metadata['cancel_at_period_end'] ?? false) === true;
    }

    /**
     * Shared defensive-parse boundary check for both past_due's grace window
     * and non_renewing's period-end boundary: an absent, non-scalar, or
     * unparseable timestamp is simply "not in the future", never a thrown
     * error -- entitlement resolution must stay fail-closed-not-fatal.
     */
    private function isFuture(mixed $timestamp, \DateTimeImmutable $now): bool
    {
        $at = $this->parse($timestamp);

        return $at !== null && $at > $now;
    }

    private function parse(mixed $timestamp): ?\DateTimeImmutable
    {
        if (!is_scalar($timestamp) || (string) $timestamp === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable((string) $timestamp);
        } catch (\Throwable) {
            return null;
        }
    }
}
