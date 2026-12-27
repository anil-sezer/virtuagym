<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\ValueObject\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    #[Test]
    public function constructsZeroAndPositiveAmountsAndNormalizesCurrency(): void
    {
        $zero = new Money(0, ' eur ');
        self::assertSame(0, $zero->amountCents);
        self::assertSame('EUR', $zero->currency);
        self::assertFalse($zero->isPositive());

        $positive = Money::positive(4999, 'usd');
        self::assertSame(4999, $positive->amountCents);
        self::assertSame('USD', $positive->currency);
        self::assertTrue($positive->isPositive());
    }

    #[Test]
    public function rejectsNegativeAmountInConstructor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be negative');

        new Money(-1, 'EUR');
    }

    #[Test]
    #[DataProvider('nonPositiveAmountsProvider')]
    public function positiveFactoryRejectsZeroAndNegativeAmounts(int $amountCents): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be positive');

        Money::positive($amountCents, 'EUR');
    }

    /** @return iterable<string, array{int}> */
    public static function nonPositiveAmountsProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-500];
    }

    #[Test]
    #[DataProvider('invalidCurrencyProvider')]
    public function rejectsInvalidIsoCurrencyCodes(string $currency): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('3-letter ISO-4217');

        new Money(100, $currency);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCurrencyProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ['   '];
        yield 'too short' => ['EU'];
        yield 'too long' => ['EURO'];
        yield 'contains digits' => ['E1R'];
        yield 'digits only' => ['978'];
    }

    #[Test]
    public function comparesEqualityByAmountAndNormalizedCurrency(): void
    {
        $eur = Money::positive(4999, 'eur');
        $sameEur = Money::positive(4999, ' EUR ');
        $differentAmount = Money::positive(5000, 'EUR');
        $differentCurrency = Money::positive(4999, 'USD');

        self::assertTrue($eur->equals($sameEur));
        self::assertFalse($eur->equals($differentAmount));
        self::assertFalse($eur->equals($differentCurrency));
    }

    #[Test]
    public function formatsMinorUnitsToDecimalString(): void
    {
        $money = Money::positive(4999, 'eur');
        self::assertSame('49.99 EUR', $money->format());
        self::assertSame('49.99 EUR', (string) $money);

        self::assertSame('0.05 USD', Money::positive(5, 'USD')->format());
        self::assertSame('0.00 GBP', (new Money(0, 'GBP'))->format());
    }
}
