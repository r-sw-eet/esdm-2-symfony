<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/** The router sends a path with one slash too many to the route without it; the app does not have that path. */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 31)]
final class KnownPath
{
    public function __invoke(RequestEvent $event): void
    {
        $controller = $event->getRequest()->attributes->get('_controller');
        if (is_string($controller) && str_starts_with($controller, RedirectController::class)) {
            throw new NotFoundHttpException();
        }
    }
}
