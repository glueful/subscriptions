# Changelog

All notable changes to `glueful/subscriptions` are documented here.

## [Unreleased]

## [2.6.1] - 2026-12-03

### Fixed
- **Rate-limited routes no longer answer 500.** The provider bound `TierResolverInterface` to
  `EntitlementTierResolver` by autowiring, but the framework `TierResolver` it wraps is not a
  container service of its own (core binds it only behind `TierResolverInterface`, which this
  entry replaces), so the container could not build it and every request through rate limiting
  failed. It is now built by a named factory (`SubscriptionsServiceProvider::makeTierResolver`)
  from the framework's `TierManager`. Apps that registered `TierResolver` themselves as a
  workaround can remove that registration.

## [2.6.0] - 2026-12-03 — Operator-billed periods

**Theme: subscriptions paid outside a provider.** A subscription with no payment provider
behind it now lapses on its own dates, and the operator records a payment with
`extendPeriodFor()`. The managed plan API can be switched off.

### Upgrade notes
- **Subscriptions with no payment provider now lapse on their own dates.** On upgrade, any such
  `trialing` row whose `trial_ends_at` has passed, and any `active` row whose
  `current_period_end` is more than `grace_days` in the past, resolves to the default plan
  straight away. Before upgrading, find these rows (`provider_subscription_id` empty) and
  extend or clear their dates. Alternatively, set `SUBSCRIPTIONS_LAPSE_UNBILLED_PERIODS=false`
  to keep the old behaviour while you do. Rows without the date, and provider-backed rows, are
  unaffected.
- `EffectivePlanResolver` now takes `(bool $lapseUnbilled = true, int $graceDays = 3)` and is
  built by `SubscriptionsServiceProvider::makeEffectivePlanResolver()`. Code that constructs it
  directly gets the new behaviour with the default 3-day grace.

### Added
- **Operator-billed periods.** A subscription with no provider subscription behind it
  (`provider_subscription_id` empty) lapses on its stored dates:
  - `trialing` resolves to the default plan once `trial_ends_at` passes;
  - `active` acts as past due once `current_period_end` passes, keeps its plan for
    `grace_days`, then resolves to the default plan, or straight away if it was set to cancel
    at period end.

  This is worked out when entitlements are read, so the stored status doesn't change and no
  scheduled job is needed. A row without the date never lapses, and provider-backed rows are
  unchanged. `subscriptions.lapse_unbilled_periods` (`SUBSCRIPTIONS_LAPSE_UNBILLED_PERIODS`,
  default `true`) turns it off.
- **`SubscriptionService::extendPeriodFor(Subject, DateTimeInterface $until, ?string $planUuid)`**
  (tenant facade `extendPeriod($tenantUuid, $until, ?$planKey)`) records a payment the operator
  took. The subscription becomes `active` until `$until`, optionally on another plan, with a
  `period_extended` event (source `manual`). A trial converts, a lapsed or past-due period
  renews, and a canceled subscription is reactivated. The grace window, `canceled_at` and the
  cancel-at-period-end flag are cleared. It refuses a past `$until`, a provider-managed
  subscription, and a pending checkout, using the new
  `SubscriptionConflictException::providerManaged()` / `::checkoutPending()`.
- **`subscriptions.routes.plans` (`SUBSCRIPTIONS_PLAN_ROUTES_ENABLED`, default `true`) switches
  off the managed plan API** (`/subscriptions/plans*`) for applications that manage plans
  another way. Switched off, the routes are not registered (`404`).
  `SubscriptionsServiceProvider::ROUTE_SWITCHES` lists it.

### Changed
- **Entitlement cache entries expire when the plan can next change.** The TTL is capped at the
  next trial end, period end plus grace, `grace_ends_at` or `non_renewing` period end. Before,
  a `past_due` or `non_renewing` subscription could keep its cached plan for up to the TTL
  (300s) after its date passed. The cache key also covers the dates, the provider link and the
  cancel flag, so recording a payment always misses a map cached while the subscription was
  lapsed.
- **Requires glueful/framework 1.96 or later**, for its route switches
  (`declareRouteSwitch()` / `whenEnabled()`): the switch's value is part of the cached route
  table's signature, so a change in config or `.env` takes effect under the route cache.

## [2.5.0] - 2026-12-03 — Row locks

### Fixed
- **Concurrent writers no longer act on a stale subscription row.** Every read that decides a write
  now locks the row for its transaction (framework row locks): the provider-event projector's
  target lookup and tenant relink, `changePlanFor()`, `cancelFor()`, and the checkout reservation's
  lost-race path. On PostgreSQL and MySQL a plain read does not wait for an uncommitted write, so
  a late `subscription.created` racing a cancellation could decide on the old row and set a
  canceled subscription back to `active`; a manual plan change or cancel could likewise record the
  wrong history or drop a concurrent metadata change.
- **`reconcileFor()` no longer overwrites a newer write.** The provider is asked outside any
  transaction; the drift is now applied only if the row, re-read under a lock, is unchanged since
  it was computed. Otherwise the newer write stands, no `reconciled` event is recorded, and the
  next reconcile recomputes.

### Changed
- Requires `glueful/framework ^1.95.0` (row locks in the query builder).
- `SubscriptionRepository::findBySubject()`, `findByTenant()` and `findByProviderSubscription()`
  take an optional `bool $forUpdate = false`. A subclass overriding one must add the parameter.

### Tests
- `PostgresRowLockRaceTest` reproduces the cancellation race between two real PostgreSQL sessions
  (on the existing `SUBSCRIPTIONS_TEST_PG_*` lane); it fails without the locks.

## [2.4.0] - 2026-09-22

### Added
- **A plan can carry a display price.** Migration `009` adds `price_amount` (minor units),
  `price_currency` (ISO 4217) and `billing_interval` (day, week, month, year) to
  `subscription_plans`, accepted on create, patch and config import, all three or none. For a
  pricing page or plan picker to say what a plan costs; the gateway still decides what is charged.
- `PlanPurchasability::forGateway()` returns each plan's `price_amount`, `price_currency` and
  `billing_interval` (null when unset), so a plan picker can show the cost.
- **A plan changed at the provider follows locally.** A `subscription.updated` event whose price
  (`gateway_price_id`) belongs to another plan in the subscription's scope, by that plan's
  `provider_identifiers` for the gateway, moves the subscription to that plan and its entitlements.
  An unknown price changes nothing.

## [2.3.0] - 2026-08-17

### Added
- Declares the Glueful schema manifest (migration descriptors, requires.extensions, structural
  verifier); requires framework >=1.79.0 for schema-on-enable participation. Migrations are now
  registered by the manifest, not by provider boot.

## 2.2.0 -- 2026-08-04

Four additive seams for the self-serve workspace checkout program (design
spec `docs/internal/superpowers/specs/2026-08-03-workspace-checkout-design.md`
§4). **No behavior changes for existing 2.0/2.1 callers** -- every prior
API keeps its exact signature and semantics; every new column is nullable
and every new status/outcome is additive to an existing vocabulary.

### Added

- **`SubscriptionService::reserveCheckoutFor(Subject $subject, string $planUuid, string $originationUuid, array $opts = []): array`**
  (migration `007`, `subscriptions.checkout_origination_uuid`). The ONLY way
  self-serve checkout may create a local `status = 'incomplete'` row for the
  provider projector to later relink onto -- `SubscriptionEventProjector`
  only relinks EXISTING rows, it never creates one. The row is
  NON-ENTITLING (the entitlement resolver treats `incomplete` as no
  entitlements), carries no provider fields, and is audit-stamped via
  `$opts['actor']`. Idempotent for the same origination + plan; a different
  origination/plan may replace an existing `incomplete` reservation only
  with `$opts['replace'] = true`, from inside a checkout continuation that
  has already won the database's live guard -- direct/ad-hoc replacement is
  refused (`checkout_reservation_replace_refused`). Refuses
  (`already_subscribed`) when the subject already has an entitling
  subscription (active/trialing/past_due, or an unexpired `non_renewing`
  row); an expired `non_renewing` row may be replaced. Never entitles,
  never activates -- activation authority remains the existing
  `subscription.created` webhook projection, which now also verifies the
  event's `origination_uuid` matches the bound reservation (see
  `origination_mismatch` below).
- **`SubscriptionService::releaseCheckoutReservation(Subject $subject, string $originationUuid): bool`.**
  Reservation cleanup for an origination that reached a terminal,
  non-dispatched state: a compare-and-delete guarded by the exact
  origination, `status = 'incomplete'`, and no provider field present.
  `false` is deliberately overloaded (no such reservation, OR refused
  because the row already carries provider fields) -- callers that need to
  react differently must branch on the boolean, never re-query state to
  infer which case occurred. See [Checkout
  reservations](README.md#checkout-reservations-self-serve-checkout-seam).
- **`non_renewing` joins the subscription status vocabulary** (design spec
  §3.7/§4.3). Paystack's `stop_renewal` cancellation mode (a disable that
  stops future charges but honors the already-paid period) now projects
  `non_renewing` with `current_period_end` preserved, instead of the
  previous immediate `canceled`. `EffectivePlanResolver` grants the
  subscription's plan only while `current_period_end > now`; an
  absent/invalid/past period end fails closed to the default plan. This is
  a genuine boundary-entitling state, not a terminal one, but it is also
  never resurrected: both `subscription.created` and `subscription.canceled`
  refuse to re-touch a row that has already reached terminal `canceled`
  (a late/replayed event is claimed/recorded but projects nothing), and
  `reserveCheckoutFor()`'s `already_subscribed` guard treats an unexpired
  `non_renewing` row as entitling. `canceled_at` is stamped once, at the
  first disable event, and never re-stamped by a redelivery.
- **`SubscriptionEventProjectorInterface::projectWithOutcome(): ProjectionOutcome`**
  (design spec §4.3), additive alongside the existing void `project()`.
  Outcomes are `accepted` or a deterministic `rejected(code)`
  (`subject_mismatch`, `plan_scope_mismatch`, `origination_mismatch`,
  `missing_subject`, `invalid_subject`); unmapped/transient failures still
  throw uncaught. A duplicate logical key returns the already-stored
  receipt's outcome rather than an ambiguous no-op --
  `ProviderEventReceiptRepository::findOutcomeByLogicalKey()` is the new
  exact-key read both the early-duplicate path and a unique-insert-race
  re-read go through, so neither can drift from what actually settled.
  `origination_uuid` joins `ProviderEventData`'s safe opaque allowlist.
  `StrictPayviaSubscriptionEventBridge` (the opt-in strict payvia lane) uses
  this to write payvia's `SubscriptionProjectionAcknowledger` acknowledgement
  (payvia `^2.5`) AFTER the receipt transaction commits -- scoped to
  `subscription.created` ONLY, matching payvia's own
  `finalizeOrigination()` scope, so a later event for the same subscription
  is never acknowledged against an origination that has already settled.
  A missing acknowledger binding is a hard, uncaught failure (fail closed,
  event retryable); payvia `<2.5` (no `SubscriptionProjectionAcknowledger`
  contract) is a silent no-op. `subscription.created`'s new
  `origination_mismatch` rejection fires when a reserved row's
  `checkout_origination_uuid` disagrees with the event's own
  `origination_uuid` metadata -- a mismatched/late/historical origination
  never overwrites the reservation. See [Consumes
  Payvia](README.md#consumes-payvia-when-installed).
- **`PlanPurchasability::forGateway(ApplicationContext $context, string $gateway): array`**
  (migration `008`, `subscription_plans.provider_identifiers`, design spec
  §4.2). The ONE declared authority for checkout purchasability: a closed
  `{gateway_key: identifier}` JSON map, validated on every plan write path
  (create/update/import-config) -- keys `/^[a-z0-9_-]{1,50}$/`, identifiers
  non-empty strings ≤191 chars. Returns
  `list<array{plan_uuid, plan_key, name, provider_identifier}>` for
  platform-scope (`audience='tenant'`), `status='active'` plans carrying an
  identifier for the requested gateway. **The pre-existing scalar
  `provider_price_id` remains compatibility-only** (webhook correlation for
  pre-existing provider-managed rows) **and is never read for
  purchasability** -- a plan configured with only the scalar is not
  purchasable through this projection. There is **no automatic migration**
  of the scalar into the map: every pre-existing plan's
  `provider_identifiers` stays `NULL`/empty after upgrading, and becomes
  purchasable for a gateway only once an operator explicitly configures it.
  **`PATCH`ing `provider_identifiers` is a full-map replacement, not a
  merge** (same as `entitlements`) -- sending `null` or `{}` explicitly
  clears the map. See [Per-gateway
  purchasability](README.md#per-gateway-purchasability).

## 2.1.0 -- 2026-08-03

Four additive host-integration seams for platform-authority callers (an
admin console, a background job, another extension acting on the platform's
behalf) that need to read across subjects/tenants without going through the
tenant-scoped facade one UUID at a time. **No behavior changes for existing
callers** -- every 1.x/2.0 API keeps its exact signature and semantics.

Two contracts these seams share, worth naming once:

- **Trusted-projection contract.** `SubscriptionService::currentForTenants()`
  does not call `SubjectResolverInterface::validate()` per UUID -- that would
  reintroduce the N+1 the batch exists to avoid. Its tenant UUIDs are
  therefore assumed **server-derived and already authorized** by the caller's
  own authoritative directory, never taken raw from client input, and it must
  never be mounted directly as an HTTP batch-by-UUID endpoint. Callers are
  platform-authority code, not arbitrary request handlers.
- **Host-context contract.** Reads that resolve or enumerate across subjects
  outside the ambient tenant (`OverrideRepository::listForSubject()`) perform
  no tenancy switching themselves -- a cross-workspace caller MUST wrap the
  call in `TenantIntegration::runAsTenantOr()` itself. Trusted administrative
  reads that must run before or across any single tenant context
  (`currentForTenants()`, the purger's counts, schema readiness) instead run
  through `TenantIntegration::runAsSystemOr()` internally, so ambient tenant
  scoping cannot narrow an administrative projection.

### Added

- **`SubscriptionService::currentForTenants(array $tenantUuids): array`.**
  Trusted administrative bulk read: one query,
  `WHERE subject_type='tenant' AND tenant_uuid IN (...)`, regardless of how
  many UUIDs are requested, bounded by `MAX_TENANT_BATCH` (100). Input is
  normalized (string-cast, trimmed, empties dropped, deduplicated) before the
  bound is measured. Returns `array<string,array<string,mixed>>` keyed by
  tenant UUID; an absent key means that tenant has no subscription, never a
  null value. Runs through `TenantIntegration::runAsSystemOr()`. See
  [Bulk administrative reads](README.md#bulk-administrative-reads).
- **`OverrideRepository::listForSubject(ApplicationContext $context, Subject $subject): array`.**
  The detailed, administrative counterpart to `activeForSubject()`: every row
  for the subject's exact triple, expired rows included, ordered by
  `entitlement ASC`, each projected to `{entitlement, value, expires_at,
  reason, created_at, updated_at}` -- no storage identity field. A plain
  subject-scoped read with no tenancy opinion of its own; cross-workspace
  callers wrap it in `TenantIntegration::runAsTenantOr()`. See
  [Administrative override reads](README.md#administrative-override-reads).
- **`SubscriptionSubjectDataPurger::countSubjectRows(Subject $subject): array`.**
  Non-mutating preview of `purgeSubject()`: a `SELECT COUNT(*)` per table
  (`subscriptions`, `subscription_overrides`, `subscription_events`,
  `subscription_provider_event_receipts`, and, for a tenant subject,
  `subscription_plans`), built from the exact same per-table predicates
  `purgeSubject()` deletes with, so a count can never drift from what a
  subsequent purge actually removes. Same `assertPurgeableSubject` guard and
  `runAsSystemOr` wrap as the mutating call.
- **`SubscriptionSchemaReadiness::isReady(): bool`.** Extension-owned
  readiness authority: probes the live database directly for the complete
  minimum 2.x runtime shape (every table and column migration `006`
  introduces), so a hand-rolled, partially migrated, or downgraded database
  is caught the same as one never migrated at all. Never fatal -- any thrown
  DB error while probing resolves to `false`, never propagates. Registered
  shared/autowired by the service provider. See
  [Schema readiness](README.md#schema-readiness).

## 2.0.0 -- 2026-08-02

Subscriptions 2.0 generalizes the workspace-only 1.x lifecycle engine to two
coexisting, never-crossing products: **workspace subscriptions** (unchanged
tenant billing) and **user memberships** (a user's paid relationship to a
single workspace). See the design spec
(`docs/superpowers/specs/2026-08-02-subscriptions-v2-subject-model-design.md`)
for the full rationale.

### Breaking changes

- **Subject-model schema (migration `006_SubjectModel.php`).** `subscriptions`,
  `subscription_overrides`, and `subscription_events` each gain
  `subject_type`/`subject_uuid`, backfilled to `('tenant', tenant_uuid)` for
  every existing row. `subscriptions.plan_uuid` becomes a **NOT NULL**
  reference to `subscription_plans.uuid` in the same migration -- a row whose
  `plan_key` cannot be resolved aborts the migration rather than admitting a
  partially upgraded catalog. `UNIQUE(tenant_uuid)` is replaced by
  `UNIQUE(tenant_uuid, subject_type, subject_uuid)` (one subscription row per
  subject); `subscription_overrides`' unique becomes
  `UNIQUE(tenant_uuid, subject_type, subject_uuid, entitlement)`. A new
  `subscription_provider_event_receipts` table becomes the first claim
  authority for inbound provider events (see "Projector rejection semantics"
  below); every pre-2.0 provider lifecycle event is backfilled into an
  `accepted` receipt during `006` so a post-upgrade replay of a pre-2.0 event
  loses at the new claim authority instead of the legacy event-table backstop.
  A populated `subscriptions` table requires exactly one 1.4.0 preparation
  marker before `006` makes its first schema change; missing or duplicate
  state throws before any DDL runs.
- **Direct `subscription_overrides` inserts MUST now supply `subject_type` and
  `subject_uuid`.** 1.x shipped no writer for this table, so hosts insert into
  it directly. Migration `006` adds the two subject columns with defaults
  `'tenant'` / `''`, and every read (`OverrideRepository::activeForSubject()`,
  which `activeForTenant()` delegates to) matches on the **full triple**
  `(tenant_uuid, subject_type, subject_uuid)`. A 1.x-shaped insert therefore
  lands with `subject_uuid = ''`, matches no subject, and is **silently
  ignored** -- so a *deny* override written that way stops denying and the plan
  value GRANTS. For a workspace's own override write
  `subject_type = 'tenant'`, `subject_uuid = <tenant_uuid>`; for a member,
  `subject_type = 'user'`, `subject_uuid = <user_uuid>`. 2.0 ships the
  supported writer so this never has to be hand-rolled:
  `OverrideRepository::upsertForSubject($context, $subject, $entitlement,
  $value, $expiresAt = null, $reason = null)` and
  `OverrideRepository::deleteForSubject($context, $subject, $entitlement)` --
  see [Entitlement overrides](README.md#entitlement-overrides).
- **DB-authoritative plan catalog -- config plans are seeds only.**
  `config('subscriptions.plans')` is no longer overlaid onto the database at
  resolve time; the database is the single authority for `PlanCatalog`. A new
  config plan added after upgrading to 2.0 has **no effect** until it is
  imported: run `subscriptions:plans:import-config` (create-missing, safe to
  re-run). There is no boot-time or request-time auto-import. This also makes
  the import a **required install step on a fresh install**, not just on
  upgrade: with an empty `subscription_plans` table every entitlement resolves
  to an empty map. `EntitlementResolver` logs an explicit
  `subscriptions.default_plan_unresolvable` error (naming the unresolvable
  `default_plan` and the import command) when the platform catalog has no row
  for `default_plan`; it deliberately does not throw -- entitlement checks stay
  fail-closed-not-fatal.
- **Tenancy hosts: entitlement reads now run in system mode.** Boot registers
  `subscriptions`, `subscription_overrides`, and `subscription_events` with a
  bound `TenantTableRegistry`, so a tenancy layer scopes/stamps/purges them.
  Because of that registration, `EntitlementResolver::resolveMap()` and
  `MemberEntitlementResolver::resolveMap()` run their repository reads through
  `TenantContextRunner::runAsSystem()` (as `SubscriptionEventProjector::project()`
  already did): both APIs are explicitly *parameterized* by tenant, and their
  `WHERE` clauses already pin the exact subject triple, so ambient tenant
  injection could only narrow a legitimate cross-tenant read
  (`DefaultEntitlementChecker::allows($otherTenant, ...)` from a job, a CLI, or
  another tenant's request) to a silently empty map. Writes still run through
  `runAsTenant($subject->tenantUuid, ...)`. No change for hosts without a
  tenancy package -- both helpers degrade to a direct call.
- **Scoped plan keys + immutable `plan_key` + `plan_uuid` references.**
  `subscription_plans` drops `UNIQUE(plan_key)` for
  `UNIQUE(audience, owner_tenant_uuid, plan_key)`, so a workspace's member
  plan named `pro` no longer collides with the platform `pro`. Subscriptions
  now reference plans by immutable `plan_uuid`; `plan_key` on the subscription
  row is a denormalized, immutable display/compat column refreshed on plan
  change, not a live foreign key. Any future plan-key rename is a separately
  designed operation -- an ordinary patch cannot do it.
- **Projector rejection semantics -- five outcomes, four committed + one
  retryable.** Every inbound provider event is claimed as a `pending` receipt
  before resolution. Four deterministic validation failures --
  `missing_subject`, `invalid_subject`, `plan_scope_mismatch`, and
  `subject_mismatch` -- commit a `rejected` receipt and write no lifecycle
  event; redelivering the identical event will not help. The fifth outcome,
  `UnmappedProviderSubscriptionException` (no local row yet, or a relink
  conflict), rolls back the **entire** transaction including the just-claimed
  receipt and is retryable once the local side catches up. **Webhook
  endpoints MUST let `UnmappedProviderSubscriptionException` propagate as a
  retry-inducing response** (5xx or your provider's redelivery trigger) --
  catching it and returning 2xx silently discards the event. See
  `docs/BRING_YOUR_OWN_PROVIDER.md` §6 for the full outcome table.
- **`subscription_events.data` is now sanitized.** All provider-sourced event
  data is normalized through `ProviderEventData::sanitize()` before storage,
  including **historical rows**, which migration `006` rewrites in place via
  `SubjectModel::sanitizeHistoricalProviderEventData()`. Code or tooling that
  read raw, unsanitized `data` payloads from `subscription_events` will see
  the sanitized shape after upgrading.
- **Stricter subject validation on read paths.** `SubscriptionService::current('')`
  and the other `...For()`/tenant-facade calls now throw
  `InvalidArgumentException('invalid subject')` on an empty or incoherent
  subject identity, where 1.x silently returned `null`. Callers that relied on
  a `null` result for a blank/invalid tenant UUID must catch the exception (or
  validate the UUID before calling).

### Upgrade instructions

1.x installations cannot migrate directly to 2.0 -- migrations receive only a
schema builder, not the application context needed to read the effective plan
config. Upgrade through the 1.4.0 bridge:

1. Put subscription writes into a maintenance window.
2. Install and run the final 1.x release, then the preparation command:
   ```bash
   composer require "glueful/subscriptions:^1.4"
   php glueful migrate:run
   php glueful subscriptions:prepare-v2
   ```
   This idempotent command imports configuration plans into the database,
   synthesizes archived empty-entitlement plans for any dangling subscription
   keys, and writes the preparation marker required by migration `006`. It
   fails safely (no writes) if any subscription cannot be resolved and can be
   re-run after fixing the underlying data.
3. Install 2.0 and migrate:
   ```bash
   composer require "glueful/subscriptions:^2.0"
   php glueful migrate:run
   ```
4. Import anything added to `subscriptions.plans` since step 2 -- the catalog
   is database-authoritative, so an unimported plan does not exist:
   ```bash
   php glueful subscriptions:plans:import-config
   ```
5. If you write `subscription_overrides` directly, update those inserts to
   supply `subject_type` + `subject_uuid` (or switch to
   `OverrideRepository::upsertForSubject()`) -- see the breaking-changes entry
   above. A 1.x-shaped insert is silently ignored after `006`.
6. End the maintenance window. Every 1.x call (`current()`, `start()`,
   `changePlan()`, `cancel()`, `reconcile()`) is preserved as a facade over the
   new subject-aware core with unchanged signatures and behavior, and the
   default `SubjectResolverInterface` rejects every `user` subject, so 2.0
   alone changes nothing about the existing tenant-facing **API**. Two
   integration-level changes do land for hosts running a tenancy package --
   tenant-table registration and system-mode entitlement reads; see the
   "Tenancy hosts" breaking-changes entry above.
7. (Optional) Enable workspace memberships by binding your own
   `SubjectResolverInterface` that can vouch for real users -- **binding the
   resolver is the enablement switch**; there is no config flag. See
   [Enabling memberships](README.md#enabling-memberships).

Full details in [Upgrading to 2.0](README.md#upgrading-to-20).

### Added

- **Strict payment event lane (payvia 2.4+).** Payvia 2.4.0+ ships a
  `StrictPayviaSubscriptionEventBridge` that implements the strict payment
  event lane with ownership-aware event filtering (closed six-type set +
  non-empty `gateway_subscription_id`, plus a
  local-mapping-or-`glueful_consumer`-marker ownership proof for every type
  EXCEPT `subscription.created`, which is routed on shape alone so the legacy
  tenant-metadata relink flow still recovers) and **at-least-once** delivery
  semantics: payvia redelivers whenever a strict listener throws, so the bridge
  and everything downstream of it MUST be idempotent — the projector's
  claim-first receipt gate is what discharges that obligation. Lane
  registration supports three modes (strict|bus|none) with a boot-time skew
  guard that checks for a compiled-container tag; when the tag is missing in
  strict mode, the framework logs a CRITICAL diagnostic and degrades to
  fault-isolated bus delivery (cache invalidation via
  `di:container:compile --force`). **Under that bus/fallback delivery the
  retryable-unmapped signal is swallowed by fault-isolated dispatch, so unmapped
  events are PERMANENTLY LOST rather than retried later.** Payvia ≤2.3 degrades
  to bus delivery when installed alongside subscriptions 2.0+; the strict
  guarantee requires payvia ≥2.4.
- **Subject model.** A `Subject` value object
  (`Subject::tenant($tenantUuid)` / `Subject::user($tenantUuid, $userUuid)`)
  and `SubjectResolverInterface` (`currentTenant`/`currentUser`/`validate`)
  are the only place host identity knowledge enters the engine. The shipped
  `DefaultSubjectResolver` preserves 1.x tenant-self-subject behavior and
  rejects every `user` subject until a host binds its own resolver.
- **User memberships via resolver binding.** `SubscriptionService` gains a
  subject-aware core (`currentFor`/`startFor`/`changePlanFor`/`cancelFor`/
  `reconcileFor`) alongside the preserved 1.x tenant facade. `PlanManagementService`
  and `PlanPayloadValidator` become scope-aware
  (`audience`/`owner_tenant_uuid`) and enforce subject/plan-audience matching
  on every write.
- **Member entitlement resolution + middleware.** `MemberEntitlementResolver`
  resolves a user's membership in a workspace plus user-subject overrides,
  entirely separate from the unchanged tenant `EntitlementResolver`/
  `DefaultEntitlementChecker`. New `RequireMemberEntitlement` middleware
  (alias `require_member_entitlement`) resolves the current workspace and
  user via the subject resolver and fails closed (403) when either is
  missing, subject to the existing `permissive_middleware` escape hatch
  (which now governs both middlewares). `rate.tier.*` entitlements are
  stripped from member resolution -- rate tiers stay tenant-only.
- **Provider-event receipts.** `subscription_provider_event_receipts` records
  every inbound provider event -- candidate and resolved identity, outcome,
  and an allowlisted rejection code -- as a durable audit trail independent
  of the validated `subscription_events` lifecycle table.
  `ProviderEventReceiptRepository` is registered shared/autowired.
- **Subject data purger.** `SubscriptionSubjectDataPurger::purgeSubject(Subject $subject)`
  is a host-neutral purge primitive: a user-subject purge removes that user's
  subscription, overrides, events, and receipts (matched by resolved or
  candidate triple) while leaving the workspace's plans intact; a
  tenant-subject purge removes an entire workspace's subject rows plus its
  `audience='user'` plans, never touching platform plans. Both forms are
  idempotent and transactionally ordered. No purge runs automatically.
- **Tenant-table registration.** When the optional contracts package and a
  `TenantTableRegistry` binding are present, the provider registers
  `subscriptions`, `subscription_overrides`, and `subscription_events` for
  tenant query enforcement. `subscription_plans` and the provider-event
  receipts table are deliberately not registered (mixed platform/workspace
  ownership; candidates may have no valid tenant). Subject-scoped service
  work runs through `TenantContextRunner::runAsTenant(...)` when available;
  trusted provider projection, preparation, and purge operations that must
  discover or remove rows before a tenant context is known run through
  `runAsSystem(...)`.
- **Console subject/scope options.** `subscriptions:show`, `subscriptions:set-plan`,
  and `subscriptions:reconcile` gain `--subject-type`/`--subject-uuid` options
  for operating on memberships (tenant-oriented signatures and defaults
  unchanged). `subscriptions:plans:*` commands gain `--audience`/`--owner`,
  defaulting to the platform scope. New `subscriptions:plans:import-config`
  command performs the create-missing config import for fresh installs and
  later config-plan additions.
- **PostgreSQL savepoint proof.** An env-gated integration test
  (`PostgresSavepointTest`, `SUBSCRIPTIONS_TEST_PG_*` variables — see the
  README's testing section) exercises the poisoned-transaction path against a
  real PostgreSQL server; it skips cleanly when no DSN is provided. Run it with
  `--fail-on-skipped` in any environment that must guarantee it executed
  `SubscriptionService::startFor()`'s savepoint isolation exists to prevent.
- `SubscriptionsServiceProvider::services()` registers `MemberEntitlementResolver`
  (non-shared factory -- its ctor-injected `PlanCatalog` is scoped to exactly
  one workspace, so a cached singleton would leak one tenant's entitlement
  scope into another's request), `ProviderEventReceiptRepository` and
  `SubscriptionSubjectDataPurger` (shared, autowired), and `RequireMemberEntitlement`
  under the new `require_member_entitlement` middleware alias.
  `SubjectResolverInterface` remains bound to `DefaultSubjectResolver`, shared
  and host-overridable -- binding a host resolver that can vouch for real users
  is what enables workspace memberships; there is no config flag for it.
- **A supported override writer.** `OverrideRepository::upsertForSubject()`
  (insert-or-update on the subject-scoped unique; generates the `uuid`,
  json-encodes the value, optional `expiresAt`/`reason`) and
  `deleteForSubject()` (no-op when absent). 1.x shipped no writer at all, which
  is why post-`006` hand-rolled inserts are a documented breaking change.
- **A fresh-install diagnostic.** `EntitlementResolver` logs an
  `subscriptions.default_plan_unresolvable` **error** when the platform catalog
  cannot resolve `default_plan`, naming the key and
  `subscriptions:plans:import-config`. Logged once per resolve (cache-miss path),
  via the same defensive logger lookup used elsewhere -- never a throw, never a
  hard dependency on a logger binding.

### Fixed

- **Provider-sourced strings are clamped to their column widths at the
  projector boundary.** `SubscriptionEventProjector` writes raw provider
  metadata into deliberately narrow columns (`candidate_subject_type`
  VARCHAR(10), `candidate_plan_uuid` VARCHAR(12), `candidate_tenant_uuid`/
  `candidate_subject_uuid` VARCHAR(64), `provider_gateway` VARCHAR(50),
  `event_type` VARCHAR(40), `provider_logical_event_key` /
  `provider_subscription_id` VARCHAR(191)). On strict MySQL and on PostgreSQL an
  over-length value raised a data error *inside* the receipt-claim transaction,
  rolling back the claim and propagating -- so a hostile or merely verbose
  provider payload produced no receipt, no diagnosis, and an infinite webhook
  retry loop. Every such string is now truncated (`mb_substr`, character-safe)
  to its declared width before any read or write, so the value is clamped
  consistently across the idempotency probe, the receipt, and the
  `subscription_events` row.
- **Migration `006` down() -> up() round trip on PostgreSQL.** `down()` restored
  the three 1.x uniques through the fluent `unique()`, which compiles to
  `CREATE UNIQUE INDEX` on pgsql; the next `up()` then failed at
  `ALTER TABLE ... DROP CONSTRAINT`, which finds no constraint of that name.
  `down()` now emits a real `ADD CONSTRAINT ... UNIQUE (...)` on pgsql
  (`subscriptions_tenant_uuid_unique`, `uniq_override_tenant_entitlement`,
  `subscription_plans_plan_key_unique`), and `up()`'s drop is tolerant of both
  shapes (`DROP CONSTRAINT IF EXISTS` followed by `DROP INDEX IF EXISTS`) so an
  install carrying a pre-fix `down()`'s index artifact still upgrades. MySQL and
  SQLite are unchanged.

### Documentation

- README: the two-layer product model (workspace subscriptions vs. user
  memberships, which never share a catalog or an entitlement map), the
  "Memberships" section (enabling the resolver, resolving member entitlements,
  the `require_member_entitlement` middleware, the provider metadata contract
  `tenant_uuid`/`subject_type`/`subject_uuid`/`plan_uuid`), and the retryable
  `UnmappedProviderSubscriptionException` webhook contract.
- `docs/BRING_YOUR_OWN_PROVIDER.md`: a new "Receipts and rejection semantics"
  section tabulating all five provider-event outcomes and which commit a
  `rejected` receipt versus which roll back the whole claim for a provider
  retry.
- `config/subscriptions.php`: comments only, no key changes -- documents that
  `plans` are seed-only (no runtime overlay), `rate_tiers` is tenant-only, and
  `permissive_middleware` now governs both route middlewares.
- README: `subscriptions:plans:import-config` is now part of the **Install**
  steps (with the reason: the catalog is DB-authoritative, config plans are
  seeds); a new "Entitlement overrides" section documents the subject-scoped
  writer plus the columns a direct insert must supply; and a "Note for tenancy
  hosts" section documents the tenant-table registration and the system-mode
  entitlement reads.

## 1.4.0 -- 2026-08-02

### Added

- Preparation-state migration (`005_CreateV2PreparationState.php`): creates the
  `subscription_v2_preparation` table to track upgrade bridge execution.
- `subscriptions:prepare-v2` console command: idempotent upgrade bridge that runs
  on the final 1.x installation before migrating to 2.0. Imports configuration
  plans into the database, synthesizes archived empty-entitlement plans for any
  dangling subscription keys, and writes a preparation marker (required by 2.0
  migration `006`). Details in the [Upgrading to 2.0](#upgrading-to-20) section.

### Changed

- None. Release 1.4.0 is additive with no behavior changes to existing 1.x APIs
  or lifecycle.

## 1.3.1 -- 2026-06-16

### Fixed

- Register migration paths during provider boot so `migrate:run` sees the
  subscriptions schema through the same CLI lifecycle used by other extension
  migrations.

## 1.3.0 -- 2026-06-14

### Changed

- Migrated OpenAPI documentation to the framework 1.57.0 reflect generator. Route
  documentation (summaries, query parameters, request-body fields and response codes)
  is now expressed as typed `#[ApiOperation]`, `#[QueryParam]` and `#[ApiResponse]`
  attributes on the controller methods; the now-inert route-file docblocks were removed.
  Docs-only — no runtime behaviour changes.
- Raised the minimum framework requirement to `^1.57.0`.

## 1.2.0 -- 2026-06-13

### Added

- Provider-agnostic subscription event projection. A new
  `SubscriptionEventProjectorInterface` + `ProviderSubscriptionEvent` DTO own all
  projection rules (claim-first idempotency, tenant relink, the status state
  machine, period/grace), and a `ProviderStatePullerInterface` drives reconcile.
  Third-party payment providers can now project subscription state and reconcile
  drift by mapping their events into the DTO and (optionally) binding their own
  puller -- with no payvia present and no subscriptions internals touched. See
  `docs/BRING_YOUR_OWN_PROVIDER.md`.

### Fixed

- Harden boot/registration against partial failures. Each independent
  registration step (migrations, command discovery, route loading, and the
  optional payvia event listener) is now wrapped in its own try/catch that logs
  a `[Subscriptions] ...` message and re-throws outside production -- so a single
  failing step degrades gracefully in production instead of aborting app boot,
  while still failing fast during development. The existing `registerMeta` guard
  is unchanged.
- Cap plan `description` at 255 characters in the payload validator (matching the
  `subscription_plans.description` `VARCHAR(255)` column) on both the create and
  patch paths. An over-long description now raises a clean validation error (HTTP
  422) instead of a confusing 500 (strict MySQL) or silent truncation. Only
  `description` is capped; other `nullableString` fields are unaffected.
- Fail closed when an entitlement value has an unrecognized type. Plan values are
  validated (`bool` | `int >= 0` | `null`) but override values are JSON-decoded
  and unvalidated, so a malformed value could reach the checker. `allows()` now
  denies (and `limit()` returns `0`) for any non-bool/non-numeric/non-null type --
  previously the JSON string `"false"` `(bool)`-coerced to a grant and an
  unrecognized type read as an unlimited (`null`) limit. The intentional
  `null = unlimited/allow` semantics are unchanged.
- Derive the entitlement cache key from the resolved content rather than from
  `updated_at` timestamps. The key now folds in a stable hash of the
  resolved-plan inputs (`status`, `plan_key`, `grace_ends_at`) and of the active
  override map, so a status/plan downgrade or an override edit invalidates the
  cache immediately even when a writer fails to bump `updated_at` -- closing a
  window (up to the cache TTL) in which a downgraded tenant kept elevated
  entitlements. The active override map is now read once and reused for both the
  key and the merge (no extra query).
- Only relink unlinked tenant subscriptions on provider `subscription.created`
  events. The provider-echoed `metadata.tenant_uuid` is now treated as a recovery
  HINT used solely to attach an as-yet-unlinked subscription -- never to move an
  existing link. A `subscription.created` naming a tenant whose row is already
  linked to a different provider subscription is logged as an anomaly
  (`subscriptions.relink_conflict_skipped`, no payload) and no-ops instead of
  silently stealing the link.
- Do not resurrect a canceled subscription on a late or replayed
  `subscription.created` event. When the stored status is already `canceled`, the
  event is still recorded/claimed but no status change is projected, so a
  delayed creation event can no longer flip a terminal subscription back to
  active.

### Changed

- Read plan write payloads (`store`/`update`) from the JSON body and POST form
  only -- query-string params are no longer merged into the body. Validation
  already gated every field, so this is a logging-hygiene change: plan fields
  (e.g. `entitlements`/`status`) passed via the query string for a write are no
  longer copied into the request body (and thus access logs). `importConfig`
  reads its `force`/`status` query params explicitly and is unaffected. Callers
  that relied on passing plan write fields via the query string must move them
  into the request body.
- Payvia is now a thin optional integration rather than the projection owner. The
  former `PaymentProviderEventListener` (which both adapted payvia's event shape
  AND owned the projection rules) is replaced by a generic
  `SubscriptionEventProjector` plus a thin `PayviaSubscriptionEventBridge`
  (event adapter) and `PayviaProviderStatePuller` (reconcile adapter), each
  registered only when payvia is installed. All subscriptions-owned `payvia_*`
  storage/options/config/CLI vocabulary is renamed to `provider_*`:
  `provider_gateway`, `provider_customer_id`, `provider_subscription_id`,
  `provider_price_id` (generalized from the 12-char `payvia_priced_plan_uuid` to
  a `VARCHAR(191)` provider price/plan identifier), and
  `provider_logical_event_key`; the event `source` value `payvia_event` becomes
  `provider_event`, the unique index `uniq_subscriptions_payvia_sub` becomes
  `uniq_subscriptions_provider_sub`, and the plan CLI flag `--payvia-priced-plan`
  becomes `--provider-price-id`. No backward-compat shim or dual-read (the
  extension is pre-release); the columns are renamed directly in the base
  migrations.
- An unknown provider event type that maps to an existing subscription is now
  recorded (the idempotency claim is taken) with no projected status change,
  instead of being dropped before the claim. This keeps every delivered event
  auditable and idempotent even when its type is not in the handled set.

## 1.1.1 -- 2026-06-11

### Fixed

- Load plan catalog, entitlement resolver, and subscription service factories
  through the framework extension service DSL so the provider boots through the
  real `DefaultServicesLoader` in production. (Also keeps the provider compatible
  with the framework 1.55.0 load-time non-instantiable-binding guard.)
- Return denied entitlement and plan-management permission checks through the
  framework `Response` error envelope instead of raw/manual JSON responses.

### Changed

- Require `glueful/framework ^1.55.0` (was `^1.54.0`) as the security-hardened
  baseline. The entitlement seam and container-precedence fix this extension
  relies on shipped in 1.54.0; 1.55.0 adds the security/correctness hardening
  pass (permission-attribute enforcement, signed-URL fail-closed, fail-loud
  extension loading, etc.).

## 1.1.0 -- 2026-06-10

### Added

- Managed subscription plan catalog with DB-backed plans, config fallback, HTTP
  management API, and CLI commands.

### Changed

- Plan resolution now prefers active/archived DB plans over config plans while
  keeping config as seed/fallback.

## 1.0.0 -- 2026-06-10

Initial release.

### Added

- **Entitlement checker over the core seam:** `DefaultEntitlementChecker`
  implements framework-core `Glueful\Entitlements\Contracts\EntitlementCheckerInterface`
  and is bound over core's allow-all `NullEntitlementChecker` default (relies on
  the framework container-precedence fix; requires `glueful/framework ^1.54.0`).
  S3 value semantics: absent key denies; `false`/`0` deny; `true`/explicit
  `null` allow unlimited; positive int is the limit; non-positive ints deny
  with `limit() === 0` (`allows()` and `limit()` always agree).
- **Schema (3 tables at DEPENDENT priority):** `subscriptions` (one current
  subscription per tenant, unique `tenant_uuid`, nullable `payvia_*` link
  columns, unique `(payvia_gateway, payvia_subscription_id)`),
  `subscription_overrides` (per-tenant entitlement overrides with optional
  expiry, unique `(tenant_uuid, entitlement)`), and `subscription_events`
  (audit log with DB-enforced per-gateway logical-event-key dedupe via unique
  `(payvia_gateway, payvia_logical_event_key)` -- multiple all-NULL rows allowed
  for manual/reconcile events).
- **Config plan catalog** (`config/subscriptions.php`): `default_plan`, plans
  with entitlement maps, optional `payvia_priced_plan` links, `grace_days`,
  resolver cache settings, `permissive_middleware`, `rate_tiers`, and the
  opt-in reconcile scheduler flag.
- **Status-gated resolution with cache:** `EffectivePlanResolver` (lapsed /
  incomplete / paused / expired-grace tenants downgrade to `default_plan`;
  `past_due` keeps paid access only while `grace_ends_at` is in the future;
  trials resolve plan-as-trialed; `paused` is accepted from payvia's
  provider-status vocabulary and treated as not entitled to paid features)
  + `EntitlementResolver` (catalog + overrides merge) with a
  naturally-keyed cache (tenant + catalog fingerprint + row timestamps -- any
  change invalidates by key). `CacheStore` is optional; zero-infra installs
  resolve uncached.
- **`RequireEntitlement` route middleware**, fail-closed 403 with an
  `entitlement` error code; `permissive_middleware` opt-in allows requests with
  no tenant context. Registered under the `require_entitlement` alias
  (middleware-string form `require_entitlement:<entitlement>`).
  *The `#[RequireEntitlement]` route attribute is NOT shipped in v1* -- the
  framework has no generic attribute->middleware bridge for extension
  attributes (B1); the attribute form is deferred until a sanctioned hook
  exists.
- **`EntitlementTierResolver` rate-limit bridge** over the framework's default
  `TierResolver` (tier-flag mapping: boolean `rate.tier.{tier}` entitlements
  pick the bucket, `TierManager` config owns the numbers). Inert without
  tenancy; lookup failures degrade to the default resolver.
- **`SubscriptionService` lifecycle:** `current` / `start` / `changePlan` /
  `cancel` (at period end via metadata flag, or immediate) / `reconcile` --
  works fully with NO payvia installed (free/trial/comp). Every transition
  appends a `subscription_events` row.
- **Conditional payvia listener (S7):** when payvia's `PaymentProviderEvent`
  exists, `PaymentProviderEventListener` self-registers (lazy `@serviceId`)
  and projects normalized provider events onto subscription state --
  claim-first in ONE transaction (the event-row insert is the atomic gate), so
  duplicate/concurrent deliveries never re-project and `past_due` grace is set
  exactly once. A swallowed duplicate claim emits a debug-level log line
  (logger resolved defensively -- never a hard dependency) so a misclassified
  integrity error stays observable. Unmapped provider subscriptions no-op;
  `subscription.created` can recover the tenant link from provider metadata
  `tenant_uuid`.
- **Reconcile (soft payvia seam):** pulls authoritative state through payvia's
  `GatewaySubscriptionService::reconcile()` only when the class exists
  (injectable puller seam for tests); applies status/period drift and appends a
  `reconciled` event with a NULL logical key. Drifting into `past_due` grants
  the same dunning grace as the event path (`grace_ends_at = now + grace_days`;
  an already-past_due row is never re-extended), and settling to `active`
  clears grace.
- **CLI:** `subscriptions:reconcile [--tenant=]`, `subscriptions:show
  --tenant=`, `subscriptions:set-plan --tenant= --plan=` (validates the plan
  against the catalog).

### Tooling

- PHPStan at **level 6** via a committed `phpstan.neon` (`composer analyze` is
  config-driven); all array docblocks carry value types. PHPUnit suite and
  PSR-12 (`phpcs`) gates ship green.

### Guarantees

- Soft dependencies only: no payvia and no tenancy class is referenced without
  a `class_exists` guard; the package installs, boots, and passes its suite
  with neither package present.
- `tenant_uuid` is an opaque external id (no FK) -- works with any tenant
  source, not just `glueful/tenancy`.
- Entitlement checks are stateless reads (allow/deny + optional numeric
  limit); usage metering / quota consumption is a non-goal for v1 (roadmap:
  v1.1+).
