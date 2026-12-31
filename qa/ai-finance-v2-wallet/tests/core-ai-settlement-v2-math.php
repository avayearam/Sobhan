<?php
declare(strict_types=1);
require_once __DIR__.'/../runtime/src/CoreAiSettlementV2Math.php';

function checkSettlementValue(mixed $actual, mixed $expected, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($label.': expected '.var_export($expected, true).', got '.var_export($actual, true));
    }
}

function checkSettlementReject(callable $fn, string $exceptionClass, string $error): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        checkSettlementValue(get_class($e), $exceptionClass, 'exception category');
        checkSettlementValue($e->getMessage(), $error, 'exception reason');
        return;
    }
    throw new RuntimeException('Expected rejection: '.$error);
}

checkSettlementValue(CoreAiSettlementV2Math::irtMicros('3200.123456'), 3200123456, 'six decimal places');
checkSettlementValue(CoreAiSettlementV2Math::irtMicros('0.000001'), 1, 'one micro-toman');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('3200', 2000), 3840, '3200 IRT plus 20 percent');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('0.499999', 0), 0, 'half-up below half');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('0.500000', 0), 1, 'half-up exact half');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('0.499999', 2000), 1, 'apply markup before rounding');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('0.416666', 2000), 0, 'do not pre-round amounts up');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('0.416667', 2000), 1, 'round once after markup');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('0', 100000), 0, 'zero provider cost');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('1', 100000), 11, 'maximum documented markup bps');
checkSettlementValue(CoreAiSettlementV2Math::irtMicros('9223372036854.775807'), PHP_INT_MAX, 'int64 exact maximum micros');
checkSettlementValue(CoreAiSettlementV2Math::priceMinor('9223372036854.775807', 100000), 101457092405403, 'large markup without intermediate overflow');
checkSettlementReject(fn() => CoreAiSettlementV2Math::irtMicros('9223372036854.775808'), OverflowException::class, 'ai_settlement_irt_overflow');
checkSettlementReject(fn() => CoreAiSettlementV2Math::irtMicros('9999999999999'), OverflowException::class, 'ai_settlement_irt_overflow');
foreach (['', '-1', '+1', '.1', '1.', '1e3', ' 1', '1 ', '00.1', '1.0000001', '1,2', '۱۲', "1\n"] as $bad) {
    checkSettlementReject(fn() => CoreAiSettlementV2Math::irtMicros($bad), InvalidArgumentException::class, 'ai_settlement_invalid_irt');
}
checkSettlementReject(fn() => CoreAiSettlementV2Math::priceMinor('0', -1), InvalidArgumentException::class, 'ai_settlement_markup_out_of_range');
checkSettlementReject(fn() => CoreAiSettlementV2Math::priceMinor('1', 100001), InvalidArgumentException::class, 'ai_settlement_markup_out_of_range');
checkSettlementValue(CoreAiSettlementV2Math::settledPriceMinor('settled', '3200', 2000, 3840), 3840, 'exact cap succeeds');
checkSettlementValue(CoreAiSettlementV2Math::settledPriceMinor('settled', '0', 1000, 0), 0, 'verified zero distinct from unknown');
foreach (['unknown', 'estimated', 'reported', 'pending_settlement', ''] as $source) {
    checkSettlementReject(fn() => CoreAiSettlementV2Math::settledPriceMinor($source, '0', 2000, 3840), InvalidArgumentException::class, 'ai_settlement_cost_unverified');
}
checkSettlementReject(fn() => CoreAiSettlementV2Math::settledPriceMinor('settled', null, 2000, 3840), InvalidArgumentException::class, 'ai_settlement_cost_unverified');
checkSettlementReject(fn() => CoreAiSettlementV2Math::settledPriceMinor('settled', '3200', 2000, 3839), DomainException::class, 'ai_settlement_cap_exceeded');

checkSettlementValue(CoreAiSettlementV2Math::reserve(5000, 0), ['cap_minor'=>5000,'carry_reserved_minor'=>0,'whole_magic_reserved'=>5], 'quote cap exact whole');
checkSettlementValue(CoreAiSettlementV2Math::reserve(3840, 0), ['cap_minor'=>3840,'carry_reserved_minor'=>0,'whole_magic_reserved'=>4], 'quote cap rounded for funding only');
checkSettlementValue(CoreAiSettlementV2Math::capture(3840, 5000, 0, 5), ['actual_minor'=>3840,'carry_used_minor'=>0,'carry_created_minor'=>160,'carry_released_minor'=>0,'whole_magic_debit'=>4,'whole_magic_released'=>1], 'fractional debit/change and unused hold');
checkSettlementValue(CoreAiSettlementV2Math::reserve(50, 160), ['cap_minor'=>50,'carry_reserved_minor'=>50,'whole_magic_reserved'=>0], 'hold carry only');
checkSettlementValue(CoreAiSettlementV2Math::capture(40, 50, 50, 0), ['actual_minor'=>40,'carry_used_minor'=>40,'carry_created_minor'=>0,'carry_released_minor'=>10,'whole_magic_debit'=>0,'whole_magic_released'=>0], 'subsequent carry-only capture');
checkSettlementValue(CoreAiSettlementV2Math::capture(1250, 2300, 160, 3), ['actual_minor'=>1250,'carry_used_minor'=>160,'carry_created_minor'=>910,'carry_released_minor'=>0,'whole_magic_debit'=>2,'whole_magic_released'=>1], 'carry then whole funding');
checkSettlementValue(CoreAiSettlementV2Math::capture(0, 1500, 160, 2), ['actual_minor'=>0,'carry_used_minor'=>0,'carry_created_minor'=>0,'carry_released_minor'=>160,'whole_magic_debit'=>0,'whole_magic_released'=>2], 'zero capture returns all reserved carry and units');
checkSettlementValue(CoreAiSettlementV2Math::normalizeCarry(2250), ['whole_magic_credit'=>2,'carry_minor'=>250], 'normalize funded carry/refund');
checkSettlementValue(CoreAiSettlementV2Math::normalizeCarry(0), ['whole_magic_credit'=>0,'carry_minor'=>0], 'zero carry');
checkSettlementReject(fn() => CoreAiSettlementV2Math::reserve(-1, 0), InvalidArgumentException::class, 'ai_settlement_minor_out_of_range');
checkSettlementReject(fn() => CoreAiSettlementV2Math::reserve(100, 1000), InvalidArgumentException::class, 'ai_settlement_carry_not_normalized');
checkSettlementReject(fn() => CoreAiSettlementV2Math::reserve(100, -1), InvalidArgumentException::class, 'ai_settlement_carry_not_normalized');
checkSettlementReject(fn() => CoreAiSettlementV2Math::reserve(PHP_INT_MAX, 0), InvalidArgumentException::class, 'ai_settlement_minor_out_of_range');
checkSettlementReject(fn() => CoreAiSettlementV2Math::capture(1501, 1500, 0, 2), DomainException::class, 'ai_settlement_cap_exceeded');
checkSettlementReject(fn() => CoreAiSettlementV2Math::capture(500, 1000, 0, 0), InvalidArgumentException::class, 'ai_settlement_reservation_mismatch');
checkSettlementReject(fn() => CoreAiSettlementV2Math::capture(100, 200, 201, 0), InvalidArgumentException::class, 'ai_settlement_reservation_mismatch');

// A deterministic matrix checks exact minor conservation, no over-debit and
// full accounting for every reserved component, across rounding boundaries.
foreach ([0, 1, 159, 999, 1000, 1001, 3840, 5000] as $cap) {
    foreach ([0, 1, 159, 500, 999] as $carry) {
        $hold = CoreAiSettlementV2Math::reserve($cap, $carry);
        foreach (array_unique([0, intdiv($cap, 2), max(0, $cap-1), $cap]) as $charge) {
            $cash = CoreAiSettlementV2Math::capture($charge, $cap, $hold['carry_reserved_minor'], $hold['whole_magic_reserved']);
            checkSettlementValue($cash['whole_magic_debit'] * 1000 + $cash['carry_used_minor'] - $cash['carry_created_minor'], $charge, 'exact cash/carry conservation');
            checkSettlementValue($cash['whole_magic_debit'] + $cash['whole_magic_released'], $hold['whole_magic_reserved'], 'whole unit accounting');
            checkSettlementValue($cash['carry_used_minor'] + $cash['carry_released_minor'], $hold['carry_reserved_minor'], 'reserved carry accounting');
        }
    }
}

echo "OK AI settlement V2 pure integer math\n";
