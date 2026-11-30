<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Model;

/**
 * RFC 8941 Structured Field Dictionary parser for the UCP-Agent request header.
 *
 * Follows the RFC parsing algorithms for every member type, so quoted strings, parameters and inner lists of
 * other members can never be mistaken for the profile. Any syntax error fails the whole field, as the RFC
 * requires. Duplicate keys are rejected instead of letting the last one win, so the negotiated profile never
 * depends on member order.
 */
class StructuredField
{
    private const KEY_START = 'abcdefghijklmnopqrstuvwxyz*';
    private const KEY_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789_-.*';
    private const TOKEN_CHARS = "!#$%&'*+-.^_`|~:/0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ";

    /**
     * Parse a Dictionary field into its members.
     *
     * Each member is `['type' => string|integer|decimal|token|binary|boolean|inner_list, 'value' => mixed,
     * 'params' => array<string, mixed>]`.
     *
     * @param string $field the field value, as received
     * @return array<string, array{type: string, value: mixed, params: array<string, mixed>}>
     * @throws \InvalidArgumentException When the field is not a valid Dictionary or repeats a key.
     */
    public function parseDictionary(string $field): array
    {
        $input = ltrim($field, ' ');
        $members = [];
        while ($input !== '') {
            $key = $this->key($input);
            if (array_key_exists($key, $members)) {
                throw new \InvalidArgumentException('Duplicate dictionary key.');
            }
            if (($input[0] ?? '') === '=') {
                $input = substr($input, 1);
                $members[$key] = ($input[0] ?? '') === '(' ? $this->innerList($input) : $this->item($input);
            } else {
                $members[$key] = ['type' => 'boolean', 'value' => true, 'params' => $this->parameters($input)];
            }
            $input = ltrim($input, " \t");
            if ($input === '') {
                return $members;
            }
            if ($input[0] !== ',') {
                throw new \InvalidArgumentException('Dictionary members must be separated by commas.');
            }
            $input = ltrim(substr($input, 1), " \t");
            if ($input === '') {
                throw new \InvalidArgumentException('Dictionary cannot end with a comma.');
            }
        }
        return $members;
    }

    /**
     * Parse an Item: a bare item and its parameters.
     *
     * @param string &$input the remaining field, consumed
     * @return array{type: string, value: mixed, params: array<string, mixed>}
     * @throws \InvalidArgumentException
     */
    private function item(string &$input): array
    {
        $item = $this->bareItem($input);
        return ['type' => $item['type'], 'value' => $item['value'], 'params' => $this->parameters($input)];
    }

    /**
     * Parse an Inner List with its parameters.
     *
     * @param string &$input the remaining field, consumed
     * @return array{type: string, value: mixed, params: array<string, mixed>}
     * @throws \InvalidArgumentException
     */
    private function innerList(string &$input): array
    {
        $input = substr($input, 1);
        $items = [];
        while ($input !== '') {
            $input = ltrim($input, ' ');
            if (($input[0] ?? '') === ')') {
                $input = substr($input, 1);
                return ['type' => 'inner_list', 'value' => $items, 'params' => $this->parameters($input)];
            }
            $items[] = $this->item($input);
            if ($input !== '' && $input[0] !== ' ' && $input[0] !== ')') {
                throw new \InvalidArgumentException('Inner list items must be separated by spaces.');
            }
        }
        throw new \InvalidArgumentException('Unterminated inner list.');
    }

    /**
     * Parse the parameters that follow an item or inner list.
     *
     * @param string &$input the remaining field, consumed
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    private function parameters(string &$input): array
    {
        $parameters = [];
        while (($input[0] ?? '') === ';') {
            $input = ltrim(substr($input, 1), ' ');
            $key = $this->key($input);
            $value = true;
            if (($input[0] ?? '') === '=') {
                $input = substr($input, 1);
                $value = $this->bareItem($input)['value'];
            }
            $parameters[$key] = $value;
        }
        return $parameters;
    }

    /**
     * Parse a dictionary or parameter key.
     *
     * @param string &$input the remaining field, consumed
     * @return string
     * @throws \InvalidArgumentException
     */
    private function key(string &$input): string
    {
        if ($input === '' || !str_contains(self::KEY_START, $input[0])) {
            throw new \InvalidArgumentException('Invalid dictionary key.');
        }
        $length = strspn($input, self::KEY_CHARS);
        $key = substr($input, 0, $length);
        $input = substr($input, $length);
        return $key;
    }

    /**
     * Parse a bare item: integer, decimal, string, token, byte sequence or boolean.
     *
     * @param string &$input the remaining field, consumed
     * @return array{type: string, value: mixed}
     * @throws \InvalidArgumentException
     */
    private function bareItem(string &$input): array
    {
        $first = $input[0] ?? '';
        if ($first === '-' || ($first !== '' && ctype_digit($first))) {
            return $this->number($input);
        }
        if ($first === '"') {
            return ['type' => 'string', 'value' => $this->quotedString($input)];
        }
        if ($first === '*' || ($first !== '' && ctype_alpha($first))) {
            $length = strspn($input, self::TOKEN_CHARS);
            $token = substr($input, 0, $length);
            $input = substr($input, $length);
            return ['type' => 'token', 'value' => $token];
        }
        if ($first === ':' && preg_match('#^:([A-Za-z0-9+/=]*):#', $input, $match) === 1) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- RFC 8941 byte sequences are base64 by definition
            $bytes = base64_decode($match[1], true);
            if ($bytes === false) {
                throw new \InvalidArgumentException('Invalid byte sequence.');
            }
            $input = substr($input, strlen($match[0]));
            return ['type' => 'binary', 'value' => $bytes];
        }
        if ($first === '?' && in_array($input[1] ?? '', ['0', '1'], true)) {
            $value = $input[1] === '1';
            $input = substr($input, 2);
            return ['type' => 'boolean', 'value' => $value];
        }
        throw new \InvalidArgumentException('Invalid structured field item.');
    }

    /**
     * Parse an Integer or Decimal within the RFC's digit limits.
     *
     * @param string &$input the remaining field, consumed
     * @return array{type: string, value: int|float}
     * @throws \InvalidArgumentException
     */
    private function number(string &$input): array
    {
        if (preg_match('/^-?(\d{1,15})(\.\d{1,3})?/', $input, $match) !== 1) {
            throw new \InvalidArgumentException('Invalid structured field number.');
        }
        $next = $input[strlen($match[0])] ?? '';
        if (ctype_digit($next) || $next === '.' || (isset($match[2]) && strlen($match[1]) > 12)) {
            throw new \InvalidArgumentException('Structured field number is out of range.');
        }
        $input = substr($input, strlen($match[0]));
        return isset($match[2])
            ? ['type' => 'decimal', 'value' => (float) $match[0]]
            : ['type' => 'integer', 'value' => (int) $match[0]];
    }

    /**
     * Parse a quoted String, refusing escapes and characters the RFC does not allow.
     *
     * @param string &$input the remaining field, consumed
     * @return string
     * @throws \InvalidArgumentException
     */
    private function quotedString(string &$input): string
    {
        $value = '';
        $length = strlen($input);
        for ($index = 1; $index < $length; $index++) {
            $char = $input[$index];
            if ($char === '\\') {
                $next = $input[++$index] ?? '';
                if ($next !== '"' && $next !== '\\') {
                    throw new \InvalidArgumentException('Invalid string escape.');
                }
                $value .= $next;
            } elseif ($char === '"') {
                $input = substr($input, $index + 1);
                return $value;
            } elseif (ord($char) < 0x20 || ord($char) > 0x7e) {
                throw new \InvalidArgumentException('Invalid string character.');
            } else {
                $value .= $char;
            }
        }
        throw new \InvalidArgumentException('Unterminated string.');
    }
}
