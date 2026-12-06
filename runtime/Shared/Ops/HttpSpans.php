<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\ScopeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Uid\Uuid;

/**
 * The server span of every request from outside (`HTTP <METHOD> <path>`, blueprint R3-5); a command a
 * reaction sends through the kernel is a sub-request and gets its router span only.
 */
final class HttpSpans implements EventSubscriberInterface
{
    private ?SpanInterface $span = null;
    private ?ScopeInterface $scope = null;

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['opened', 4096],
            KernelEvents::RESPONSE => ['answered', -4096],
            KernelEvents::TERMINATE => ['finished', -4096],
        ];
    }

    public function opened(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $correlationId = Uuid::v4()->toRfc4122();
        $request->attributes->set(Telemetry::CORRELATION, $correlationId);
        $this->span = Telemetry::request($request->getMethod(), $request->getPathInfo(), $request->getUri(), $correlationId);
        $this->scope = $this->span->activate();
    }

    public function answered(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $this->span === null) {
            return;
        }
        $this->scope?->detach();
        Telemetry::answered($this->span, $event->getResponse()->getStatusCode());
        $this->span = null;
        $this->scope = null;
    }

    public function finished(TerminateEvent $event): void
    {
        Telemetry::exportIfDue();
    }
}
