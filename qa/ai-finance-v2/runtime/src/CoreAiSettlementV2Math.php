<?php
declare(strict_types=1);

/**
 * Dormant AI pricing and funded-carry arithmetic. No database or wallet effects.
 *
 * V2 units are deliberately explicit: 1 minor = 1 IRT (toman) and 1,000
 * minor = 1 whole MAGIC. Native provider currency conversion must occur before
 * passing a verified, normalized decimal IRT amount here. The old ledger's
 * integer MAGIC balances are NOT reinterpreted as minor units.
 */
final class CoreAiSettlementV2Math
{
    public const MINOR_PER_MAGIC = 1000;
    public const IRT_PRECISION = 1000000;
    public const BPS_BASE = 10000;
    public const MAX_MARKUP_BPS = 100000;

    private static function require64Bit(): void
    {
        if (PHP_INT_SIZE !== 8) {
            throw new RuntimeException('ai_settlement_requires_64_bit_integer');
        }
    }

    /** Exact normalized IRT, zero to six decimal places, in micro-toman. */
    public static function irtMicros(string $irt): int
    {
        self::require64Bit();
        if (!preg_match('/\A(0|[1-9][0-9]{0,12})(?:\.([0-9]{1,6}))?\z/D', $irt, $parts)) {
            throw new InvalidArgumentException('ai_settlement_invalid_irt');
        }
        // Bound each multiplication before it happens. A 13-digit whole
        // component fits int64 even if its scaled value would overflow.
        $fraction = (int)str_pad($parts[2] ?? '', 6, '0', STR_PAD_RIGHT);
        $whole = (int)$parts[1];
        if ($whole > intdiv(PHP_INT_MAX - $fraction, self::IRT_PRECISION)) {
            throw new OverflowException('ai_settlement_irt_overflow');
        }
        return $whole * self::IRT_PRECISION + $fraction;
    }

    /**
     * Quote or calculate the sale price from a normalized IRT decimal.
     * Markup means an increase above cost, not a percent of sale proceeds.
     * Round half-up once, after markup, at the customer minor-unit boundary.
     */
    public static function priceMinor(string $irt, int $markupBps): int
    {
        $micros = self::irtMicros($irt);
        if ($markupBps < 0 || $markupBps > self::MAX_MARKUP_BPS) {
            throw new InvalidArgumentException('ai_settlement_markup_out_of_range');
        }
        $factor = self::BPS_BASE + $markupBps;
        $denominator = self::BPS_BASE * self::IRT_PRECISION;
        // Split before multiplying: micros * factor could overflow. The
        // remainder product is bounded by 10^10 * 110,000 (< PHP_INT_MAX),
        // and the quotient product is checked separately.
        $quotient = intdiv($micros, $denominator);
        $remainder = $micros % $denominator;
        $roundedTail = intdiv($remainder * $factor + intdiv($denominator, 2), $denominator);
        if ($quotient > intdiv(PHP_INT_MAX - $roundedTail, $factor)) {
            throw new OverflowException('ai_settlement_price_overflow');
        }
        return self::assertMinor($quotient * $factor + $roundedTail);
    }

    /**
     * A final charge must be based on a settled receipt, never an estimate.
     * The caller is responsible for authenticating/reconciling that receipt.
     * This pure method validates its normalized status and the agreed cap.
     */
    public static function settledPriceMinor(string $source, ?string $irt, int $markupBps, int $capMinor): int
    {
        self::assertMinor($capMinor);
        if ($source !== 'settled' || $irt === null) {
            throw new InvalidArgumentException('ai_settlement_cost_unverified');
        }
        $actual = self::priceMinor($irt, $markupBps);
        if ($actual > $capMinor) {
            throw new DomainException('ai_settlement_cap_exceeded');
        }
        return $actual;
    }

    /** The largest accepted minor amount can still be rounded up to whole MAGIC safely. */
    public static function assertMinor(int $minor): int
    {
        self::require64Bit();
        $max = intdiv(PHP_INT_MAX, self::MINOR_PER_MAGIC) * self::MINOR_PER_MAGIC;
        if ($minor < 0 || $minor > $max) {
            throw new InvalidArgumentException('ai_settlement_minor_out_of_range');
        }
        return $minor;
    }

    private static function assertCarry(int $minor): int
    {
        if ($minor < 0 || $minor >= self::MINOR_PER_MAGIC) {
            throw new InvalidArgumentException('ai_settlement_carry_not_normalized');
        }
        return $minor;
    }

    private static function wholeCeiling(int $minor): int
    {
        self::assertMinor($minor);
        return intdiv($minor, self::MINOR_PER_MAGIC) + (($minor % self::MINOR_PER_MAGIC) !== 0 ? 1 : 0);
    }

    /**
     * Proposed reservation only; the actual balance/ownership/lock checks and
     * journal writes must later live in a single wallet-domain transaction.
     * @return array{cap_minor:int,carry_reserved_minor:int,whole_magic_reserved:int}
     */
    public static function reserve(int $capMinor, int $availableFundedCarryMinor): array
    {
        self::assertMinor($capMinor);
        self::assertCarry($availableFundedCarryMinor);
        $carryReserved = min($capMinor, $availableFundedCarryMinor);
        return [
            'cap_minor' => $capMinor,
            'carry_reserved_minor' => $carryReserved,
            'whole_magic_reserved' => self::wholeCeiling($capMinor - $carryReserved),
        ];
    }

    /**
     * Proposed capture only, based on the exact reservation snapshot. Spend
     * already-funded carry first; only debit further whole MAGIC as required.
     * The excess whole-unit funding becomes carry, not another charged fee.
     * Never debit beyond the reserved whole amount. No wallet is modified.
     * @return array{actual_minor:int,carry_used_minor:int,carry_created_minor:int,carry_released_minor:int,whole_magic_debit:int,whole_magic_released:int}
     */
    public static function capture(int $actualMinor, int $capMinor, int $reservedCarryMinor, int $reservedWholeMagic): array
    {
        self::assertMinor($actualMinor);
        self::assertMinor($capMinor);
        self::assertCarry($reservedCarryMinor);
        if ($reservedCarryMinor > $capMinor || $reservedWholeMagic !== self::wholeCeiling($capMinor - $reservedCarryMinor)) {
            throw new InvalidArgumentException('ai_settlement_reservation_mismatch');
        }
        if ($actualMinor > $capMinor) {
            throw new DomainException('ai_settlement_cap_exceeded');
        }
        $carryUsed = min($actualMinor, $reservedCarryMinor);
        $remaining = $actualMinor - $carryUsed;
        $wholeDebit = self::wholeCeiling($remaining);
        if ($wholeDebit > $reservedWholeMagic) {
            throw new LogicException('ai_settlement_capture_invariant');
        }
        // Equivalent to wholeDebit * 1000 - remaining, without a multiply.
        $remainder = $remaining % self::MINOR_PER_MAGIC;
        $carryCreated = ($remainder === 0) ? 0 : self::MINOR_PER_MAGIC - $remainder;
        return [
            'actual_minor' => $actualMinor,
            'carry_used_minor' => $carryUsed,
            'carry_created_minor' => $carryCreated,
            'carry_released_minor' => $reservedCarryMinor - $carryUsed,
            'whole_magic_debit' => $wholeDebit,
            'whole_magic_released' => $reservedWholeMagic - $wholeDebit,
        ];
    }

    /**
     * Proposed normalization for combined carry/refund amounts. Any whole
     * amount returned here would require a separately journaled wallet credit.
     * @return array{whole_magic_credit:int,carry_minor:int}
     */
    public static function normalizeCarry(int $minor): array
    {
        self::assertMinor($minor);
        return [
            'whole_magic_credit' => intdiv($minor, self::MINOR_PER_MAGIC),
            'carry_minor' => $minor % self::MINOR_PER_MAGIC,
        ];
    }
}
