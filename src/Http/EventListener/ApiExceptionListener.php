<?php

declare(strict_types=1);

namespace App\Http\EventListener;

use App\Domain\Exception\ApiException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Translates all uncaught exceptions into consistent, non-leaking JSON error responses.
 *
 * Runs at priority 0 so Symfony Security's ExceptionListener (priority 1) still runs first:
 * anonymous requests trigger JwtAuthenticator::start() (401), while authenticated denials
 * become AccessDeniedHttpException and flow here as clean 403 JSON responses.
 */
final readonly class ApiExceptionListener
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: ListenerPriority::API_EXCEPTION)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $throwable = $event->getThrowable();
        $request = $event->getRequest();

        if ($throwable instanceof ApiException) {
            $this->handleApiException($event, $request, $throwable);

            return;
        }

        if ($throwable instanceof HttpExceptionInterface) {
            $this->handleHttpException($event, $request, $throwable);

            return;
        }

        $this->logger->error('Unhandled application exception.', [
            'event' => 'api.unhandled_exception',
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'exception' => $throwable,
        ]);

        $event->setResponse($this->buildJsonError(
            request: $request,
            statusCode: Response::HTTP_INTERNAL_SERVER_ERROR,
            errorCode: 'INTERNAL_SERVER_ERROR',
            message: 'An unexpected internal error occurred.',
        ));
    }

    private function handleApiException(ExceptionEvent $event, Request $request, ApiException $exception): void
    {
        $context = [
            'event' => 'api.domain_exception',
            'error_code' => $exception->errorCode,
            'status_code' => $exception->statusCode,
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'details' => $exception->details,
        ];

        if ($exception->statusCode >= 500) {
            $this->logger->error($exception->getMessage(), $context);
        } else {
            $this->logger->warning($exception->getMessage(), $context);
        }

        $event->setResponse($this->buildJsonError(
            request: $request,
            statusCode: $exception->statusCode,
            errorCode: $exception->errorCode,
            message: $exception->getMessage(),
            details: $exception->details,
        ));
    }

    private function handleHttpException(
        ExceptionEvent $event,
        Request $request,
        HttpExceptionInterface $exception,
    ): void {
        $previous = $exception->getPrevious();
        if ($previous instanceof ValidationFailedException) {
            $fields = [];
            foreach ($previous->getViolations() as $violation) {
                $field = $violation->getPropertyPath() !== '' ? $violation->getPropertyPath() : '_request';
                $fields[$field][] = (string) $violation->getMessage();
            }

            $this->logger->warning('Request validation failed.', [
                'event' => 'api.validation_failed',
                'method' => $request->getMethod(),
                'path' => $request->getPathInfo(),
                'fields' => array_keys($fields),
            ]);

            $event->setResponse($this->buildJsonError(
                request: $request,
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'VALIDATION_FAILED',
                message: 'Request validation failed.',
                details: ['fields' => $fields],
            ));

            return;
        }

        $statusCode = $exception->getStatusCode();
        [$errorCode, $message] = match ($statusCode) {
            Response::HTTP_BAD_REQUEST => ['BAD_REQUEST', 'Malformed request payload.'],
            Response::HTTP_UNAUTHORIZED => ['UNAUTHORIZED', 'Authentication is required.'],
            Response::HTTP_FORBIDDEN => ['FORBIDDEN', 'You are not allowed to perform this action.'],
            Response::HTTP_NOT_FOUND => ['NOT_FOUND', 'Resource not found.'],
            Response::HTTP_METHOD_NOT_ALLOWED => ['METHOD_NOT_ALLOWED', 'HTTP method not allowed.'],
            Response::HTTP_UNSUPPORTED_MEDIA_TYPE => ['UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json.'],
            Response::HTTP_UNPROCESSABLE_ENTITY => ['VALIDATION_FAILED', 'Request validation failed.'],
            default => ['HTTP_ERROR', 'Request could not be processed.'],
        };

        $this->logger->warning('HTTP exception handled.', [
            'event' => 'api.http_exception',
            'error_code' => $errorCode,
            'status_code' => $statusCode,
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
        ]);

        $event->setResponse($this->buildJsonError(
            request: $request,
            statusCode: $statusCode,
            errorCode: $errorCode,
            message: $message,
            headers: $exception->getHeaders(),
        ));
    }

    /**
     * @param array<string, mixed> $details
     * @param array<string, string|string[]> $headers
     */
    private function buildJsonError(
        Request $request,
        int $statusCode,
        string $errorCode,
        string $message,
        array $details = [],
        array $headers = [],
    ): JsonResponse {
        $error = [
            'code' => $errorCode,
            'message' => $message,
        ];

        if ($details !== []) {
            $error['details'] = $details;
        }

        $requestId = $request->attributes->get(RequestIdListener::ATTRIBUTE_NAME);
        if (is_string($requestId) && $requestId !== '') {
            $error['request_id'] = $requestId;
        }

        return new JsonResponse(
            data: ['error' => $error],
            status: $statusCode,
            headers: $headers,
        );
    }
}
