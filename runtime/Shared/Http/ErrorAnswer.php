<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Shared\Errors;
use App\Shared\Subscription\Failure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The answer to every error in the family envelope (1002 section 3). Ahead of the listener of the framework,
 * which would log it a second time.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 16)]
final class ErrorAnswer
{
    public function __invoke(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        if ($error instanceof NotFoundHttpException || $error instanceof MethodNotAllowedHttpException) {
            [$status, $body] = Errors::notFound();
            $event->setResponse(new JsonResponse($body, $status));

            return;
        }
        if ($error instanceof HttpExceptionInterface) {
            // a refusal of the framework keeps its status, named by its reason
            $status = $error->getStatusCode();
            $name = strtoupper((string) preg_replace('/[^A-Za-z]+/', '_', Response::$statusTexts[$status] ?? 'ERROR'));
            $event->setResponse(new JsonResponse([
                'error' => $name,
                'message' => $error->getMessage() !== '' ? $error->getMessage() : (Response::$statusTexts[$status] ?? 'Error'),
                'details' => ['errorCode' => $name],
            ], $status, $error->getHeaders()));

            return;
        }
        [$status, $body] = Errors::toHttp($error);
        if ($status >= 500 && Failure::isTransient($error)) {
            $event->setResponse(self::unavailable($event->getRequest()->getPathInfo(), $error));

            return;
        }
        if ($status >= 500) {
            // the cause goes to the log only, never into the answer
            error_log(sprintf('CRITICAL unanswered error on %s: %s', $event->getRequest()->getPathInfo(), Failure::describe($error)));
        }
        $event->setResponse(new JsonResponse($body, $status));
    }

    /** Which store it is, and what its driver says, goes to the log only. */
    public static function unavailable(string $path, \Throwable $error): JsonResponse
    {
        error_log(sprintf('WARN no answer of a store on %s: %s', $path, Failure::describe($error)));

        return new JsonResponse([
            'error' => 'SERVICE_UNAVAILABLE',
            'message' => 'A store gave no answer in time',
            'details' => ['errorCode' => 'STORE_UNAVAILABLE'],
        ], 503);
    }
}
