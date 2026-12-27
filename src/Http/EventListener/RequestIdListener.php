<?php

declare(strict_types=1);

namespace App\Http\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Generates or propagates a correlation ID (X-Request-Id) across the full HTTP lifecycle.
 */
final readonly class RequestIdListener
{
    public const string HEADER_NAME = 'X-Request-Id';
    public const string ATTRIBUTE_NAME = 'request_id';

    private const string VALID_HEADER_PATTERN = '/^[A-Za-z0-9._-]{8,64}$/';

    #[AsEventListener(event: KernelEvents::REQUEST, priority: ListenerPriority::REQUEST_ID)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $incoming = trim((string) $request->headers->get(self::HEADER_NAME, ''));

        $requestId = preg_match(self::VALID_HEADER_PATTERN, $incoming) === 1
            ? $incoming
            : bin2hex(random_bytes(16));

        $request->attributes->set(self::ATTRIBUTE_NAME, $requestId);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: ListenerPriority::RESPONSE_ID)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $requestId = $event->getRequest()->attributes->get(self::ATTRIBUTE_NAME);
        if (is_string($requestId) && $requestId !== '') {
            $event->getResponse()->headers->set(self::HEADER_NAME, $requestId);
        }
    }
}
