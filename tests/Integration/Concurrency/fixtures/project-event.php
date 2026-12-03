<?php

/**
 * Race child for PostgresRowLockRaceTest: projects one provider event on its own PostgreSQL
 * session. It touches the signal file first, so the parent knows the projection has started,
 * then prints a JSON result on stdout.
 *
 *     php project-event.php <signal-file> <event-json>
 */

declare(strict_types=1);

use Glueful\Extensions\Subscriptions\Catalog\PlanCatalog;
use Glueful\Extensions\Subscriptions\Projection\ProviderSubscriptionEvent;
use Glueful\Extensions\Subscriptions\Projection\SubscriptionEventProjector;
use Glueful\Extensions\Subscriptions\Repositories\ProviderEventReceiptRepository;
use Glueful\Extensions\Subscriptions\Repositories\SubscriptionEventRepository;
use Glueful\Extensions\Subscriptions\Repositories\SubscriptionRepository;
use Glueful\Extensions\Subscriptions\Resolution\DefaultSubjectResolver;
use Glueful\Extensions\Subscriptions\Tests\Support\PostgresLane;

require __DIR__ . '/../../../../vendor/autoload.php';

try {
    $settings = PostgresLane::settings() ?? throw new RuntimeException('PostgreSQL lane is not configured.');
    $event = json_decode((string) ($argv[2] ?? ''), true, 512, JSON_THROW_ON_ERROR);

    $context = PostgresLane::context(PostgresLane::connect($settings));
    $projector = new SubscriptionEventProjector(
        new SubscriptionRepository(),
        new SubscriptionEventRepository(),
        new ProviderEventReceiptRepository(),
        PlanCatalog::fromContext($context),
        $context,
        new DefaultSubjectResolver(),
    );

    touch((string) $argv[1]);
    $outcome = $projector->projectWithOutcome(new ProviderSubscriptionEvent(
        gateway: (string) $event['gateway'],
        type: (string) $event['type'],
        logicalEventKey: (string) $event['key'],
        normalized: (array) $event['normalized'],
    ));

    echo json_encode(['ok' => true, 'outcome' => $outcome->outcome]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()]);
}
