<?php

declare(strict_types=1);

namespace App\Domain\ValueObject;

use InvalidArgumentException;
use Stringable;

/**
 * Immutable monetary value represented in integer minor units (e.g., cents).
 *
 * Billing systems must never use binary floating-point numbers for money
 * because values like 0.1 + 0.2 cannot be represented accurately in IEEE-754.
 */
final readonly class Money implements Stringable
{
    public int $amountCents;

    /** @var non-empty-string */
    public string $currency;

    public function __construct(int $amountCents, string $currency)
    {
        if ($amountCents < 0) {
            throw new InvalidArgumentException('Money amount in minor units cannot be negative.');
        }

        $normalizedCurrency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $normalizedCurrency) !== 1) {
            throw new InvalidArgumentException('Currency must be a 3-letter ISO-4217 code.');
        }

        $this->amountCents = $amountCents;
        $this->currency = $normalizedCurrency;
    }

    public static function positive(int $amountCents, string $currency): self
    {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Money amount in minor units must be positive.');
        }

        return new self($amountCents, $currency);
    }

    public function isPositive(): bool
    {
        return $this->amountCents > 0;
    }

    public function equals(self $other): bool
    {
        return $this->amountCents === $other->amountCents
            && $this->currency === $other->currency;
    }

    /**
     * Human-readable display format assuming 2-decimal currencies (EUR, USD, GBP).
     */
    public function format(): string
    {
        return sprintf('%.2f %s', $this->amountCents / 100, $this->currency);
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
