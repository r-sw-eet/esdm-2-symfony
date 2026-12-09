<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\EventStore\EventStore;
use App\Shared\Http\ErrorAnswer;
use MongoDB\Client;
use MongoDB\Database;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The stores and every event subscription, read from the store, so it answers while the worker is down.
 * Every store gets Health::DEADLINE_MS: a store that accepts and never answers reads as down.
 */
final class HealthController extends AbstractController
{
    public function __construct(
        private readonly StatusBoard $board,
        private readonly EventStore $eventStore,
        private readonly string $readStoreUrl,
        private readonly string $readStoreName,
    ) {
    }

    public const READY = '/health/ready';

    /** Until the worker has prepared the read store, Readiness answers in its place. */
    #[Route(self::READY, name: 'health_ready', methods: ['GET'])]
    public function ready(): JsonResponse
    {
        return new JsonResponse(['ready' => true]);
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        $began = microtime(true);
        // both probes run at once under one deadline: the event store's goes out before the read store's
        $eventStore = $this->eventStore->startPing(Health::DEADLINE_MS);
        $database = $this->readStore();
        $reachable = $this->answers($database);
        $stores = ['eventStore' => $eventStore() ? 'OK' : 'ERROR', 'readStore' => $reachable ? 'OK' : 'ERROR'];

        // without the read store the lists cannot be read: ERROR, without waiting on it again
        return new JsonResponse($reachable ? $this->board->reportWithin($stores, self::handles($this->readStoreUrl, $this->readStoreName, $began)) : Health::report($stores, null, null, null));
    }

    /**
     * Read-store handles that wait only the time left of the deadline begun at $began. The wait is
     * rounded down to a step, so a worker keeps a few clients, not one per request.
     *
     * @return \Closure(): ?Database
     */
    public static function handles(string $url, string $name, float $began): \Closure
    {
        return static function () use ($url, $name, $began): ?Database {
            $left = Health::DEADLINE_MS - (int) ((microtime(true) - $began) * 1000);
            $wait = intdiv($left, self::WAIT_STEP_MS) * self::WAIT_STEP_MS;

            return $wait <= 0 ? null : self::database($url, $name, $wait);
        };
    }

    private const WAIT_STEP_MS = 250;

    private static function database(string $url, string $name, int $waitMs): Database
    {
        // a read sent again after a timeout would wait a second time
        return (new Client($url, ['serverSelectionTimeoutMS' => $waitMs, 'connectTimeoutMS' => $waitMs, 'socketTimeoutMS' => $waitMs, 'retryReads' => false]))
            ->selectDatabase($name, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    #[Route('/health/subscriptions', name: 'health_subscriptions', methods: ['GET'])]
    public function healthSubscriptions(): JsonResponse
    {
        try {
            $statuses = array_map(Health::entry(...), $this->board->on($this->readStore())->statuses());
        } catch (\Throwable $e) {
            return ErrorAnswer::unavailable('/health/subscriptions', $e);
        }

        return new JsonResponse(['subscriptions' => $statuses]);
    }

    private function readStore(): Database
    {
        return self::database($this->readStoreUrl, $this->readStoreName, Health::DEADLINE_MS);
    }

    private function answers(Database $database): bool
    {
        try {
            // a ping needs no credential; listing the app's collections does, as the boot probe
            iterator_to_array($database->listCollectionNames());

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
