<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Observability;

use App\Http\EventListener\RequestIdListener;
use App\Infrastructure\Observability\RedactingProcessor;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class RedactingProcessorTest extends TestCase
{
    #[Test]
    public function recursivelyScrubsSensitiveKeysWhilePreservingSafeFields(): void
    {
        $processor = new RedactingProcessor(new RequestStack());
        $record = new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'app',
            level: Level::Info,
            message: 'Payment attempt logged.',
            context: [
                'invoice_id' => 12,
                'password' => 'SuperSecret123!',
                'pass' => 'short-secret',
                'nested' => [
                    'authorization' => 'Bearer abc.def.ghi',
                    'card_number' => '4111-1111-1111-1111',
                    'cvv' => '123',
                    'email' => 'alice@amsterdamfit.test',
                    'database_url' => 'postgresql://admin:secret@postgres:5432/gymbilling',
                    'safe_status' => 'OPEN',
                ],
            ],
        );

        $processed = $processor($record);

        self::assertSame(12, $processed->context['invoice_id']);
        self::assertSame(RedactingProcessor::REDACTED, $processed->context['password']);
        self::assertSame(RedactingProcessor::REDACTED, $processed->context['pass']);
        self::assertIsArray($processed->context['nested']);
        self::assertSame(RedactingProcessor::REDACTED, $processed->context['nested']['authorization']);
        self::assertSame(RedactingProcessor::REDACTED, $processed->context['nested']['card_number']);
        self::assertSame(RedactingProcessor::REDACTED, $processed->context['nested']['cvv']);
        self::assertSame(RedactingProcessor::REDACTED, $processed->context['nested']['email']);
        self::assertSame(RedactingProcessor::REDACTED, $processed->context['nested']['database_url']);
        self::assertSame('OPEN', $processed->context['nested']['safe_status']);
    }

    #[Test]
    public function scrubsBearerTokensJwtsDatabaseUrisAndEmailsFromMessagesAndExceptions(): void
    {
        $processor = new RedactingProcessor(new RequestStack());
        $fakeJwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c';
        $exception = new RuntimeException(
            'Failed connecting to postgresql://admin:s3cr3t@192.168.1.120:5432/gymbilling for alice@amsterdamfit.test',
        );

        $record = new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'app',
            level: Level::Error,
            message: sprintf('Auth header Bearer my-raw-token-123 failed with JWT %s for bob@amsterdamfit.test', $fakeJwt),
            context: [
                'exception' => $exception,
            ],
        );

        $processed = $processor($record);

        self::assertStringContainsString('Bearer [REDACTED]', $processed->message);
        self::assertStringNotContainsString('my-raw-token-123', $processed->message);
        self::assertStringNotContainsString($fakeJwt, $processed->message);
        self::assertStringNotContainsString('bob@amsterdamfit.test', $processed->message);

        self::assertIsArray($processed->context['exception']);
        self::assertSame(RuntimeException::class, $processed->context['exception']['class']);
        self::assertIsString($processed->context['exception']['message']);
        self::assertStringContainsString('postgresql://[REDACTED]@192.168.1.120:5432/gymbilling', $processed->context['exception']['message']);
        self::assertStringNotContainsString('s3cr3t', $processed->context['exception']['message']);
        self::assertStringNotContainsString('alice@amsterdamfit.test', $processed->context['exception']['message']);
    }

    #[Test]
    public function attachesRequestIdFromMainRequest(): void
    {
        $request = Request::create('/api/invoices/1/payments', 'POST');
        $request->attributes->set(RequestIdListener::ATTRIBUTE_NAME, 'req-correlation-12345');

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $processor = new RedactingProcessor($requestStack);
        $record = new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'app',
            level: Level::Info,
            message: 'Processing payment.',
        );

        $processed = $processor($record);

        self::assertSame('req-correlation-12345', $processed->extra['request_id']);
    }

    #[Test]
    public function attachesTraceAndSpanIdsWhenValidSpanIsActive(): void
    {
        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $spanId = '00f067aa0ba902b7';
        $scope = Span::wrap(SpanContext::create($traceId, $spanId))->activate();

        try {
            $processor = new RedactingProcessor(new RequestStack());
            $record = new LogRecord(
                datetime: new DateTimeImmutable(),
                channel: 'app',
                level: Level::Info,
                message: 'Processing payment.',
            );

            $processed = $processor($record);
        } finally {
            $scope->detach();
        }

        self::assertSame($traceId, $processed->extra['trace_id']);
        self::assertSame($spanId, $processed->extra['span_id']);
    }

    #[Test]
    public function omitsTraceAndSpanIdsWhenNoValidSpanIsActive(): void
    {
        $processor = new RedactingProcessor(new RequestStack());
        $record = new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'app',
            level: Level::Info,
            message: 'Background task.',
        );

        $processed = $processor($record);

        self::assertArrayNotHasKey('trace_id', $processed->extra);
        self::assertArrayNotHasKey('span_id', $processed->extra);
    }

    #[Test]
    public function capsRecursionDepthToPreventRunawayNesting(): void
    {
        $processor = new RedactingProcessor(new RequestStack());

        $deep = ['leaf' => 'value'];
        for ($i = 0; $i < 12; ++$i) {
            $deep = ['level' => $deep];
        }

        $record = new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'app',
            level: Level::Debug,
            message: 'Deep payload.',
            context: $deep,
        );

        $processed = $processor($record);

        $cursor = $processed->context;
        for ($i = 0; $i < 10; ++$i) {
            self::assertIsArray($cursor);
            self::assertArrayHasKey('level', $cursor);
            $cursor = $cursor['level'];
        }

        self::assertSame(['_truncated' => true], $cursor);
    }
}
