<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Rows\ReadTable;
use App\Shared\Rows\ReadTables;
use App\Shared\Subscription\MongoSubscriptions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuses requests until the worker has prepared the read store: rows without the fields of this release would miss
 * in answers, and a command taken before the start positions would miss the policies that start at the end.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 64)]
final class Readiness
{
    private const ALWAYS = ['/health', '/health/subscriptions'];

    private bool $upgraded = false;

    private bool $started = false;

    /** @param list<string> $subscriptions every subscription id the worker runs */
    public function __construct(
        private readonly ReadTables $tables,
        private readonly MongoSubscriptions $cursors,
        private readonly array $subscriptions,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || in_array($request->getPathInfo(), self::ALWAYS, true)) {
            return;
        }
        $this->upgraded = $this->upgraded || array_filter($this->tables->all(), static fn (ReadTable $table): bool => !$table->isUpgraded()) === [];
        if (!$this->upgraded) {
            $event->setResponse(self::starting('the worker has not upgraded the read models yet'));

            return;
        }
        $this->started = $this->started || count($this->cursors->all($this->subscriptions)) === count($this->subscriptions);
        if (!$this->started && ($request->isMethod('POST') || $request->getPathInfo() === HealthController::READY)) {
            $event->setResponse(self::starting('the worker has not started its subscriptions yet'));
        }
    }

    private static function starting(string $message): JsonResponse
    {
        return new JsonResponse(['error' => 'SERVICE_UNAVAILABLE', 'message' => $message, 'details' => ['errorCode' => 'STARTING']], 503, ['Retry-After' => '1']);
    }
}
