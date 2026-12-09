<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The window of an external domain console onto the app (1003): `/_dev/*`, and CORS so that it can call every route.
 * Both are there only with `DEV_CONSOLE=true`, which `compose.override.yaml` sets for local work.
 */
final class DevConsole implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => [['onPreflight', 250], ['onRequest', 48]], KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onPreflight(RequestEvent $event): void
    {
        if (self::isOn() && $event->getRequest()->getMethod() === 'OPTIONS') {
            $event->setResponse(new Response('', Response::HTTP_NO_CONTENT));
        }
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!self::isOn() && str_starts_with(rawurldecode($event->getRequest()->getPathInfo()), '/_dev/')) {
            throw new NotFoundHttpException();
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!self::isOn()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $headers->set('Access-Control-Allow-Origin', '*');
        $headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $headers->set('Access-Control-Allow-Headers', 'Content-Type');
    }

    private static function isOn(): bool
    {
        return getenv('DEV_CONSOLE') === 'true';
    }
}
