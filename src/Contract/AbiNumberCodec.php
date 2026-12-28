<?php

declare(strict_types=1);

/**
 * TronAPI 6.0
 *
 * Copyright (c) 2018-2026 iEXBase.
 *
 * @author  Shamsudin Serderov <steein.shamsudin@gmail.com>
 * @license https://github.com/iexexchanger/tron-api-php/blob/6.x/LICENSE MIT License
 * @link    https://github.com/iexexchanger/tron-api-php
 */

namespace IEXBase\TronAPI\Contract;

use GMP;
use IEXBase\TronAPI\Exception\ContractException;

/**
 * Converts exact decimal values to and from 32-byte ABI words without using floats.
 *
 * @internal
 */
final class AbiNumberCodec
{
    private const int WORD_HEX_LENGTH = 64;

    /**
     * Encodes a numeric argument after checking its declared scale and width.
     *
     * @throws ContractException When a value would require rounding or overflow.
     */
    public static function encode(AbiType $type, mixed $value): string
    {
        $signed = $type->kind === 'int' || $type->kind === 'fixed';
        if ($type->precision !== null) {
            $value = self::scaledInteger($value, $type->precision, $signed);
        }

        return $signed
            ? self::encodeSignedInteger($value, $type->requiredSize())
            : self::encodeUnsignedInteger($value, $type->requiredSize());
    }

    /**
     * Decodes one full ABI word and restores the exact declared decimal scale.
     *
     * @throws ContractException When high bits or sign extension are inconsistent.
     */
    public static function decode(AbiType $type, string $word): string
    {
        $signed = $type->kind === 'int' || $type->kind === 'fixed';
        $integer = $signed
            ? self::decodeSignedInteger($word, $type->requiredSize())
            : self::decodeUnsignedInteger($word, $type->requiredSize());

        return $type->precision === null ? $integer : self::decimalFromScaledInteger($integer, $type->precision);
    }

    /**
     * Encodes a non-negative integer after checking its declared bit width.
     */
    public static function encodeUnsignedInteger(mixed $value, int $bits): string
    {
        $number = self::integer($value, false);
        if (gmp_cmp($number, gmp_sub(gmp_pow(2, $bits), 1)) > 0) {
            throw new ContractException(sprintf('The ABI uint%d value is out of range.', $bits));
        }

        return self::word($number);
    }

    /**
     * Encodes a signed integer with 256-bit sign extension.
     */
    private static function encodeSignedInteger(mixed $value, int $bits): string
    {
        $number = self::integer($value, true);
        $limit = gmp_pow(2, $bits - 1);
        if (gmp_cmp($number, gmp_neg($limit)) < 0 || gmp_cmp($number, gmp_sub($limit, 1)) > 0) {
            throw new ContractException(sprintf('The ABI int%d value is out of range.', $bits));
        }

        if (gmp_cmp($number, 0) < 0) {
            $number = gmp_add(gmp_pow(2, 256), $number);
        }

        return self::word($number);
    }

    /**
     * Parses a strict base-10 integer without accepting floats or exponents.
     */
    private static function integer(mixed $value, bool $signed): GMP
    {
        if (!is_int($value) && !is_string($value)) {
            throw new ContractException('An ABI integer argument must be an integer or exact decimal string.');
        }

        $decimal = (string) $value;
        $pattern = $signed ? '/^-?(0|[1-9][0-9]*)$/D' : '/^(0|[1-9][0-9]*)$/D';
        if (preg_match($pattern, $decimal) !== 1) {
            throw new ContractException('An ABI integer argument must use canonical base-10 notation.');
        }

        return gmp_init($decimal, 10);
    }

    /**
     * Converts an exact fixed-point decimal into its scaled integer value.
     */
    private static function scaledInteger(mixed $value, int $precision, bool $signed): string
    {
        if (!is_int($value) && !is_string($value)) {
            throw new ContractException('An ABI fixed-point argument must be an integer or exact decimal string.');
        }

        $decimal = (string) $value;
        $pattern = $signed
            ? '/^(-?)([0-9]+)(?:\.([0-9]+))?$/D'
            : '/^()([0-9]+)(?:\.([0-9]+))?$/D';
        if (preg_match($pattern, $decimal, $matches) !== 1) {
            throw new ContractException('An ABI fixed-point argument must use plain decimal notation.');
        }

        $fraction = $matches[3] ?? '';
        if (strlen($fraction) > $precision && trim(substr($fraction, $precision), '0') !== '') {
            throw new ContractException(sprintf('The ABI fixed-point value exceeds %d decimal places.', $precision));
        }

        $fraction = str_pad(substr($fraction, 0, $precision), $precision, '0');
        $atomic = ltrim($matches[2] . $fraction, '0');
        $atomic = $atomic === '' ? '0' : $atomic;

        return $matches[1] === '-' && $atomic !== '0' ? '-' . $atomic : $atomic;
    }

    /**
     * Encodes a non-negative GMP value as one 32-byte word.
     */
    private static function word(GMP $number): string
    {
        $hex = gmp_strval($number, 16);
        if (strlen($hex) > self::WORD_HEX_LENGTH) {
            throw new ContractException('The ABI integer exceeds one 32-byte word.');
        }

        return str_pad($hex, self::WORD_HEX_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * Decodes an unsigned integer and validates unused high bits.
     */
    private static function decodeUnsignedInteger(string $word, int $bits): string
    {
        $number = gmp_init($word, 16);
        if (gmp_cmp($number, gmp_pow(2, $bits)) >= 0) {
            throw new ContractException(sprintf('Decoded ABI uint%d has non-zero unused high bits.', $bits));
        }

        return gmp_strval($number, 10);
    }

    /**
     * Decodes a sign-extended two's-complement integer.
     */
    private static function decodeSignedInteger(string $word, int $bits): string
    {
        $number = gmp_init($word, 16);
        $positiveLimit = gmp_pow(2, $bits - 1);
        if (gmp_cmp($number, $positiveLimit) < 0) {
            return gmp_strval($number, 10);
        }

        $negativeBoundary = gmp_sub(gmp_pow(2, 256), $positiveLimit);
        if (gmp_cmp($number, $negativeBoundary) < 0) {
            throw new ContractException(sprintf('Decoded ABI int%d has invalid sign extension.', $bits));
        }

        return gmp_strval(gmp_sub($number, gmp_pow(2, 256)), 10);
    }

    /**
     * Inserts a fixed-point decimal separator into a signed integer string.
     */
    private static function decimalFromScaledInteger(string $integer, int $precision): string
    {
        $negative = str_starts_with($integer, '-');
        $digits = $negative ? substr($integer, 1) : $integer;
        $digits = str_pad($digits, $precision + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, -$precision);
        $fraction = substr($digits, -$precision);

        return ($negative ? '-' : '') . $whole . '.' . $fraction;
    }
}
