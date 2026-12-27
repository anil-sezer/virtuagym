<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use Closure;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Lightweight Doctrine DBAL 4 middleware emitting PostgreSQL child spans for SQL
 * statements and transactions without ever recording bound parameter values.
 *
 * Only emits spans when a parent span is already active (skipping ignored probe
 * traffic like /health/ready so Jaeger stays free of orphan SELECT 1 traces).
 */
#[AsMiddleware]
final readonly class DbalTracingMiddleware implements Middleware
{
    private const string INSTRUMENTATION_SCOPE = 'gymbilling.dbal';

    public function __construct(
        private ?TracerInterface $tracer = null,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        $trace = $this->trace(...);

        return new class ($driver, $trace) extends AbstractDriverMiddleware {
            /**
             * @param Closure(string, ?string, callable(): mixed): mixed $trace
             */
            public function __construct(
                Driver $wrappedDriver,
                private readonly Closure $trace,
            ) {
                parent::__construct($wrappedDriver);
            }

            public function connect(
                #[SensitiveParameter]
                array $params,
            ): DriverConnection {
                $connection = parent::connect($params);
                $trace = $this->trace;

                return new class ($connection, $trace) extends AbstractConnectionMiddleware {
                    /**
                     * @param Closure(string, ?string, callable(): mixed): mixed $trace
                     */
                    public function __construct(
                        DriverConnection $wrappedConnection,
                        private readonly Closure $trace,
                    ) {
                        parent::__construct($wrappedConnection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $statement = parent::prepare($sql);
                        $trace = $this->trace;

                        return new class ($statement, $sql, $trace) extends AbstractStatementMiddleware {
                            /**
                             * @param Closure(string, ?string, callable(): mixed): mixed $trace
                             */
                            public function __construct(
                                Statement $wrappedStatement,
                                private readonly string $sql,
                                private readonly Closure $trace,
                            ) {
                                parent::__construct($wrappedStatement);
                            }

                            public function execute(): Result
                            {
                                /** @var Result $result */
                                $result = ($this->trace)(
                                    DbalTracingMiddleware::extractOperation($this->sql),
                                    $this->sql,
                                    fn (): Result => parent::execute(),
                                );

                                return $result;
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        /** @var Result $result */
                        $result = ($this->trace)(
                            DbalTracingMiddleware::extractOperation($sql),
                            $sql,
                            fn (): Result => parent::query($sql),
                        );

                        return $result;
                    }

                    public function exec(string $sql): int|string
                    {
                        /** @var int|numeric-string $affected */
                        $affected = ($this->trace)(
                            DbalTracingMiddleware::extractOperation($sql),
                            $sql,
                            fn (): int|string => parent::exec($sql),
                        );

                        return $affected;
                    }

                    public function beginTransaction(): void
                    {
                        ($this->trace)('BEGIN', 'BEGIN', function (): null {
                            parent::beginTransaction();

                            return null;
                        });
                    }

                    public function commit(): void
                    {
                        ($this->trace)('COMMIT', 'COMMIT', function (): null {
                            parent::commit();

                            return null;
                        });
                    }

                    public function rollBack(): void
                    {
                        ($this->trace)('ROLLBACK', 'ROLLBACK', function (): null {
                            parent::rollBack();

                            return null;
                        });
                    }
                };
            }
        };
    }

    /**
     * @internal
     */
    public static function extractOperation(string $sql): string
    {
        if (preg_match('/^\s*([A-Za-z]+)/', $sql, $matches) === 1) {
            return strtoupper($matches[1]);
        }

        return 'SQL';
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function trace(string $operation, ?string $sql, callable $callback): mixed
    {
        if (!Span::getCurrent()->getContext()->isValid()) {
            return $callback();
        }

        $spanBuilder = $this->tracer()
            ->spanBuilder(sprintf('postgresql %s', $operation))
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('db.system', 'postgresql')
            ->setAttribute('db.operation.name', $operation);

        if ($sql !== null) {
            $spanBuilder->setAttribute('db.query.text', $sql);
        }

        $span = $spanBuilder->startSpan();

        try {
            return $callback();
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

            throw $exception;
        } finally {
            $span->end();
        }
    }

    private function tracer(): TracerInterface
    {
        return $this->tracer ?? Globals::tracerProvider()->getTracer(self::INSTRUMENTATION_SCOPE);
    }
}
