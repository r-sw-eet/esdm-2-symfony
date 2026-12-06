<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Shared\Subscription\Failure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * An error no controller answered, in the family envelope (1002 section 3): a framework refusal keeps its
 * status, a store that gave no answer in time is 503 SERVICE_UNAVAILABLE with errorCode STORE_UNAVAILABLE,
 * anything else the family's fixed 500.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -64)]
final class StoreUnavailable
{
    public function __invoke(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        if ($error instanceof HttpExceptionInterface) {
            // the framework's own refusal (no route, wrong method) keeps its status, named by its reason
            $status = $error->getStatusCode();
            $name = strtoupper((string) preg_replace('/[^A-Za-z]+/', '_', Response::$statusTexts[$status] ?? 'ERROR'));
            $event->setResponse(new JsonResponse([
                'error' => $name,
                'message' => $error->getMessage() !== '' ? $error->getMessage() : (Response::$statusTexts[$status] ?? 'Error'),
                'details' => ['errorCode' => $name],
            ], $status, $error->getHeaders()));

            return;
        }
        if (Failure::classify($error) === Failure::TRANSIENT) {
            $event->setResponse(new JsonResponse([
                'error' => 'SERVICE_UNAVAILABLE',
                'message' => 'a store gave no answer in time: ' . Failure::describe($error),
                'details' => ['errorCode' => 'STORE_UNAVAILABLE'],
            ], 503));

            return;
        }
        // the cause goes to the log only, never into the answer
        error_log(sprintf('CRITICAL unanswered error on %s: %s', $event->getRequest()->getPathInfo(), Failure::describe($error)));
        $event->setResponse(new JsonResponse([
            'error' => 'INTERNAL_SERVER_ERROR',
            'message' => 'Internal server error',
            'details' => ['errorCode' => 'INTERNAL_SERVER_ERROR'],
        ], 500));
    }
}
