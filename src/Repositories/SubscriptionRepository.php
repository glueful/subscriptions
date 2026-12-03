<?php

declare(strict_types=1);

namespace Glueful\Extensions\Subscriptions\Repositories;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Subscriptions\Subject;
use Glueful\Extensions\Subscriptions\SubjectType;

/**
 * Intentionally NON-final: the receipts-first projector's test suite subclasses
 * updateBySubject() to simulate a transient (non-unique-violation) database
 * failure, proving the whole projection transaction -- including the just-claimed
 * pending receipt -- rolls back on a genuine error rather than swallowing it.
 */
class SubscriptionRepository
{
    /**
     * 1.x facade: the workspace's OWN subscription, i.e. the tenant self-subject
     * (tenant_uuid, 'tenant', tenant_uuid). Since 2.0 a tenant can also hold user
     * membership rows, so an unscoped `WHERE tenant_uuid = ?` would be ambiguous --
     * this delegates to the subject finder instead.
     *
     * @param bool $forUpdate lock the row until the surrounding transaction ends -- see findBySubject()
     * @return array<string,mixed>|null
     */
    public function findByTenant(ApplicationContext $context, string $tenantUuid, bool $forUpdate = false): ?array
    {
        return $this->findBySubject($context, Subject::tenant($tenantUuid), $forUpdate);
    }

    /**
     * Subject-aware finder: triple match on (tenant_uuid, subject_type, subject_uuid),
     * which is exactly the `uniq_subscriptions_subject` unique -- at most one row.
     *
     * Pass `$forUpdate` when the caller decides on the row and then writes it, inside a
     * transaction: the row is locked until that transaction ends, so a concurrent writer waits
     * and the decision is made on the row as last committed (PostgreSQL / MySQL; SQLite already
     * serialises writers on the whole database).
     *
     * @return array<string,mixed>|null
     */
    public function findBySubject(ApplicationContext $context, Subject $subject, bool $forUpdate = false): ?array
    {
        $query = db($context)->table('subscriptions')
            ->where('tenant_uuid', '=', $subject->tenantUuid)
            ->where('subject_type', '=', $subject->type)
            ->where('subject_uuid', '=', $subject->uuid)
            ->limit(1);
        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Bulk trusted read (spec §6.1): ONE `whereIn` query over
     * `subject_type='tenant' AND tenant_uuid IN (...)`, rows returned exactly as
     * `findBySubject()` returns its single row -- no per-row decode step exists on
     * that path (JSON columns like `metadata` come back as the raw driver value),
     * so none is introduced here either. The caller (SubscriptionService::
     * currentForTenants()) is responsible for normalization/dedup and the
     * empty-input short-circuit; this method only guards against issuing a
     * `whereIn` with no values.
     *
     * @param list<string> $tenantUuids
     * @return list<array<string,mixed>>
     */
    public function findTenantSubjectsAmong(ApplicationContext $context, array $tenantUuids): array
    {
        if ($tenantUuids === []) {
            return [];
        }

        return db($context)->table('subscriptions')
            ->where('subject_type', '=', SubjectType::TENANT)
            ->whereIn('tenant_uuid', $tenantUuids)
            ->get();
    }

    /**
     * @param bool $forUpdate lock the row until the surrounding transaction ends -- see findBySubject()
     * @return array<string,mixed>|null
     */
    public function findByProviderSubscription(
        ApplicationContext $context,
        string $gateway,
        string $providerSubscriptionId,
        bool $forUpdate = false,
    ): ?array {
        $query = db($context)->table('subscriptions')
            ->where('provider_gateway', '=', $gateway)
            ->where('provider_subscription_id', '=', $providerSubscriptionId)
            ->limit(1);
        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /** @param array<string,mixed> $data */
    public function insert(ApplicationContext $context, array $data): void
    {
        db($context)->table('subscriptions')->insert($this->normalizeJson($data));
    }

    /**
     * 1.x facade: updates the workspace's OWN subscription only. Delegating to the
     * subject updater is what keeps a workspace write from sweeping every user
     * membership row that shares its tenant_uuid.
     *
     * @param array<string,mixed> $changes
     */
    public function updateByTenant(ApplicationContext $context, string $tenantUuid, array $changes): void
    {
        $this->updateBySubject($context, Subject::tenant($tenantUuid), $changes);
    }

    /**
     * Subject-aware updater: triple match, so a write can only ever touch the one
     * row identified by `uniq_subscriptions_subject`.
     *
     * @param array<string,mixed> $changes
     */
    public function updateBySubject(ApplicationContext $context, Subject $subject, array $changes): void
    {
        $changes['updated_at'] = $this->now($context);

        db($context)->table('subscriptions')
            ->where('tenant_uuid', '=', $subject->tenantUuid)
            ->where('subject_type', '=', $subject->type)
            ->where('subject_uuid', '=', $subject->uuid)
            ->update($this->normalizeJson($changes));
    }

    /**
     * Compare-and-delete guard for `SubscriptionService::releaseCheckoutReservation()`
     * (design spec §4.1): deletes the row identified by the exact subject triple ONLY
     * when it is STILL the exact reservation being released -- `status = 'incomplete'`,
     * the SAME `checkout_origination_uuid`, and NONE of the four provider fields
     * `reservationChanges()` nulls out (`provider_gateway`, `provider_customer_id`,
     * `provider_subscription_id`, `provider_price_id`) has been written yet. A caller
     * releasing a stale/mismatched origination, or one the projector has since
     * activated (any `provider_*` field present), matches zero rows.
     *
     * Returns the affected row count so the caller can distinguish "nothing to
     * release" from "refused: the row is settled" -- both are zero here, but the
     * distinction matters one level up (see `SubscriptionService::
     * releaseCheckoutReservation()`'s own docblock for why a bare void return isn't
     * enough for Payvia's reconciliation continuation or Thallo's abandon flow).
     */
    public function deleteIncompleteReservation(
        ApplicationContext $context,
        Subject $subject,
        string $originationUuid,
    ): int {
        return db($context)->table('subscriptions')
            ->where('tenant_uuid', '=', $subject->tenantUuid)
            ->where('subject_type', '=', $subject->type)
            ->where('subject_uuid', '=', $subject->uuid)
            ->where('status', '=', 'incomplete')
            ->where('checkout_origination_uuid', '=', $originationUuid)
            ->whereNull('provider_gateway')
            ->whereNull('provider_customer_id')
            ->whereNull('provider_subscription_id')
            ->whereNull('provider_price_id')
            ->delete();
    }

    /** @return list<array<string,mixed>> */
    public function allWithProvider(ApplicationContext $context): array
    {
        return db($context)->table('subscriptions')
            ->whereRaw('provider_subscription_id IS NOT NULL')
            ->orderBy(['created_at' => 'ASC'])
            ->get();
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function normalizeJson(array $row): array
    {
        foreach (['metadata'] as $column) {
            if (isset($row[$column]) && is_array($row[$column])) {
                $row[$column] = json_encode($row[$column], JSON_THROW_ON_ERROR);
            }
        }

        return $row;
    }

    private function now(ApplicationContext $context): string
    {
        return db($context)->getDriver()->formatDateTime();
    }
}
