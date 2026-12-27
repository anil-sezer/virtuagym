<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use App\Http\EventListener\RequestIdListener;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use OpenTelemetry\API\Trace\Span;
use Stringable;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * Monolog processor that attaches request_id, active trace_id/span_id, and recursively scrubs secrets/PII from every log record.
 */
#[AsMonologProcessor]
final readonly class RedactingProcessor implements ProcessorInterface
{
    public const string REDACTED = '[REDACTED]';

    private const int MAX_DEPTH = 10;

    /** @var list<string> */
    private const array EXACT_SENSITIVE_KEYS = [
        'pass',
        'pwd',
        'pan',
    ];

    /** @var list<string> */
    private const array SENSITIVE_KEY_FRAGMENTS = [
        'password',
        'passwd',
        'passphrase',
        'secret',
        'token',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
        'card_number',
        'cardnumber',
        'cvv',
        'cvc',
        'iban',
        'dsn',
        'database_url',
        'email',
    ];

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $sanitizedMessage = $this->sanitizeString($record->message);
        $sanitizedContext = $this->sanitizeArray($record->context);
        $sanitizedExtra = $this->sanitizeArray($record->extra);

        $request = $this->requestStack->getMainRequest();
        if ($request !== null) {
            $requestId = $request->attributes->get(RequestIdListener::ATTRIBUTE_NAME);
            if (is_string($requestId) && $requestId !== '') {
                $sanitizedExtra['request_id'] = $requestId;
            }
        }

        $spanContext = Span::getCurrent()->getContext();
        if ($spanContext->isValid()) {
            $sanitizedExtra['trace_id'] = $spanContext->getTraceId();
            $sanitizedExtra['span_id'] = $spanContext->getSpanId();
        }

        return $record->with(
            message: $sanitizedMessage,
            context: $sanitizedContext,
            extra: $sanitizedExtra,
        );
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function sanitizeArray(array $data, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['_truncated' => true];
        }

        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$key] = self::REDACTED;
                continue;
            }

            $sanitized[$key] = $this->sanitizeValue($value, $depth + 1);
        }

        return $sanitized;
    }

    private function sanitizeValue(mixed $value, int $depth): mixed
    {
        if (is_string($value)) {
            return $this->sanitizeString($value);
        }

        if (is_array($value)) {
            return $this->sanitizeArray($value, $depth);
        }

        if ($value instanceof Throwable) {
            return [
                'class' => $value::class,
                'message' => $this->sanitizeString($value->getMessage()),
                'code' => $value->getCode(),
                'file' => basename($value->getFile()),
                'line' => $value->getLine(),
            ];
        }

        if ($value instanceof Stringable) {
            return $this->sanitizeString((string) $value);
        }

        return $value;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key));
        if (in_array($normalized, self::EXACT_SENSITIVE_KEYS, true)) {
            return true;
        }

        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeString(string $value): string
    {
        $patterns = [
            // Bearer tokens in Authorization headers or error strings
            '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i' => 'Bearer ' . self::REDACTED,
            // Credentials embedded in connection URIs (e.g. postgresql://user:pass@host)
            '/\b([a-z][a-z0-9+.-]*:\/\/)[^\/\s@]+@/i' => '$1' . self::REDACTED . '@',
            // Compact JWTs (header.payload.signature)
            '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/' => self::REDACTED,
            // Email addresses (PII)
            '/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i' => self::REDACTED,
        ];

        $result = $value;
        foreach ($patterns as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $result);
            if ($replaced !== null) {
                $result = $replaced;
            }
        }

        return $result;
    }
}
