<?php

declare(strict_types=1);

namespace App\Http\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Central registry of Symfony HttpKernel event listener priorities.
 *
 * Higher values execute first; lower (including negative) values execute later.
 * Built-in Symfony anchor priorities for reference:
 * - kernel.request:   RouterListener (32), FirewallListener (8)
 * - kernel.exception: Security ExceptionListener (1), RouterListener (-64), ErrorListener (-128)
 */
#[Exclude]
final class ListenerPriority
{
    // kernel.request: runs ahead of RouterListener (32) and FirewallListener (8)
    public const int REQUEST_ID = 256;

    // kernel.request: runs immediately after REQUEST_ID so spans carry app.request_id
    public const int TELEMETRY_REQUEST = 250;

    // kernel.exception: runs before Security ExceptionListener (1) and ApiExceptionListener (0)
    public const int TELEMETRY_EXCEPTION = 64;

    // kernel.exception: runs after Security ExceptionListener (1) and before Symfony ErrorListener (-128)
    public const int API_EXCEPTION = 0;

    // kernel.response: appends X-Request-Id header to outgoing responses
    public const int RESPONSE_ID = 0;

    // kernel.response: runs late so final status code and _route are already resolved
    public const int TELEMETRY_RESPONSE = -256;

    // kernel.finish_request: always detaches active span scope and ends root HTTP span
    public const int TELEMETRY_FINISH = -256;

    private function __construct()
    {
    }
}
