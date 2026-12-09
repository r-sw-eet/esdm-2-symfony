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
use Symfony\Component\Uid\Ulid;

/**
 * The server span of every request from outside (`HTTP <METHOD> <path>`, blueprint R3-5); a command a
 * reaction sends through the kernel is a sub-request and gets its router span only.
 */
final class HttpSpans implements EventSubscriberInterface
{
    /** Where a caller may give its correlation id, the first one that counts wins; the answer has it in the first. */
    private const HEADERS = ['x-correlation-id', 'x-request-id', 'request-id'];

    /** A header that counts: 1 to 200 visible ASCII characters. */
    private const PLAIN = '/^[!-~]{1,200}$/D';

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
        $correlationId = null;
        foreach (self::HEADERS as $header) {
            $given = (string) $request->headers->get($header);
            $correlationId ??= preg_match(self::PLAIN, $given) === 1 ? $given : null;
        }
        $correlationId ??= Ulid::generate();
        $request->attributes->set(Telemetry::CORRELATION, $correlationId);
        $this->span = Telemetry::request($request->getMethod(), $request->getPathInfo(), $correlationId);
        $this->scope = $this->span->activate();
    }

    public function answered(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $this->span === null) {
            return;
        }
        $event->getResponse()->headers->set(self::HEADERS[0], (string) $event->getRequest()->attributes->get(Telemetry::CORRELATION));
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
