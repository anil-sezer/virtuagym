<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Observability;

use App\Infrastructure\Observability\DbalTracingMiddleware;
use ArrayObject;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DbalTracingMiddlewareTest extends TestCase
{
    #[Test]
    public function emitsChildDbSpansForPreparedStatementsAndTransactionsWithoutBoundValues(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($spanStorage)));
        $tracer = $tracerProvider->getTracer('test.dbal');

        $result = $this->createStub(Result::class);
        $statement = $this->createStub(Statement::class);
        $statement->method('execute')->willReturn($result);

        $connection = $this->createStub(Connection::class);
        $connection->method('prepare')->willReturn($statement);

        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($connection);

        $wrappedDriver = (new DbalTracingMiddleware($tracer))->wrap($driver);
        $wrappedConnection = $wrappedDriver->connect([]);

        $parentSpan = $tracer->spanBuilder('POST api_invoices_pay')->startSpan();
        $scope = $parentSpan->activate();

        try {
            $wrappedConnection->beginTransaction();
            $stmt = $wrappedConnection->prepare('SELECT * FROM invoices WHERE id = ? FOR UPDATE');
            $stmt->bindValue(1, 'secret-pii-value-should-not-appear', ParameterType::STRING);
            $stmt->execute();
            $wrappedConnection->commit();
        } finally {
            $scope->detach();
            $parentSpan->end();
        }

        // 3 child DB spans + 1 parent span
        self::assertCount(4, $spanStorage);

        $beginSpan = $spanStorage[0];
        $selectSpan = $spanStorage[1];
        $commitSpan = $spanStorage[2];
        $rootSpan = $spanStorage[3];

        self::assertInstanceOf(ImmutableSpan::class, $beginSpan);
        self::assertInstanceOf(ImmutableSpan::class, $selectSpan);
        self::assertInstanceOf(ImmutableSpan::class, $commitSpan);
        self::assertInstanceOf(ImmutableSpan::class, $rootSpan);

        self::assertSame('postgresql BEGIN', $beginSpan->getName());
        self::assertSame('postgresql SELECT', $selectSpan->getName());
        self::assertSame('postgresql COMMIT', $commitSpan->getName());

        self::assertSame(SpanKind::KIND_CLIENT, $selectSpan->getKind());
        self::assertSame($rootSpan->getSpanId(), $selectSpan->getParentSpanId());
        self::assertSame('postgresql', $selectSpan->getAttributes()->get('db.system'));
        self::assertSame('SELECT', $selectSpan->getAttributes()->get('db.operation.name'));
        self::assertSame('SELECT * FROM invoices WHERE id = ? FOR UPDATE', $selectSpan->getAttributes()->get('db.query.text'));

        // Ensure bound parameter values never leak into any span attribute.
        foreach ($selectSpan->getAttributes()->toArray() as $value) {
            if (is_string($value)) {
                self::assertStringNotContainsString('secret-pii-value-should-not-appear', $value);
            }
        }
    }

    #[Test]
    public function skipsEmittingSpansWhenNoParentSpanIsActive(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($spanStorage)));

        $result = $this->createStub(Result::class);
        $connection = $this->createStub(Connection::class);
        $connection->method('query')->willReturn($result);

        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($connection);

        $wrappedConnection = (new DbalTracingMiddleware($tracerProvider->getTracer('test.dbal')))
            ->wrap($driver)
            ->connect([]);

        $wrappedConnection->query('SELECT 1');

        self::assertCount(0, $spanStorage);
    }

    #[Test]
    public function recordsExceptionAndErrorStatusWhenQueryFails(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($spanStorage)));
        $tracer = $tracerProvider->getTracer('test.dbal');

        $connection = $this->createStub(Connection::class);
        $connection->method('exec')->willThrowException(new RuntimeException('deadlock detected'));

        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($connection);

        $wrappedConnection = (new DbalTracingMiddleware($tracer))->wrap($driver)->connect([]);

        $parentSpan = $tracer->spanBuilder('POST api_invoices_pay')->startSpan();
        $scope = $parentSpan->activate();

        try {
            $wrappedConnection->exec('UPDATE invoices SET status = \'PAID\'');
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
        } finally {
            $scope->detach();
            $parentSpan->end();
        }

        self::assertCount(2, $spanStorage);
        $updateSpan = $spanStorage[0];
        self::assertInstanceOf(ImmutableSpan::class, $updateSpan);
        self::assertSame('postgresql UPDATE', $updateSpan->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $updateSpan->getStatus()->getCode());
        self::assertCount(1, $updateSpan->getEvents());
    }
}
