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
 * Decodes and bounds UCP catalog request bodies before any catalog work.
 */
class InputValidator
{
    /**
     * Decode and validate a bounded catalog request object.
     *
     * @param string $body
     * @return array<string,mixed>
     */
    public function decode(string $body): array
    {
        if (strlen($body) > 65536 || !str_starts_with(ltrim($body), '{')) {
            throw new RequestValidationException('Request must be a JSON object no larger than 64 KiB.');
        }
        try {
            $objects = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
            $input = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RequestValidationException('Malformed JSON request.');
        }
        if (!is_array($input) || !($objects instanceof \stdClass)) {
            throw new RequestValidationException('Request must be a JSON object.');
        }
        foreach (['context', 'filters', 'pagination', 'signals', 'attribution'] as $key) {
            if (property_exists($objects, $key) && !($objects->{$key} instanceof \stdClass)) {
                throw new RequestValidationException('Invalid ' . $key . ' object.');
            }
        }
        // An associative decode turns {} into an empty list, so list shapes are read from the object decode.
        $lists = [
            [$objects, 'ids'],
            [$objects, 'preferences'],
            [$objects, 'selected'],
            [$objects->filters ?? null, 'categories'],
        ];
        foreach ($lists as [$parent, $key]) {
            if ($parent instanceof \stdClass && property_exists($parent, $key) && !is_array($parent->{$key})) {
                throw new RequestValidationException('Invalid ' . $key . ' list.');
            }
        }
        if (array_key_exists('currency', $input['context'] ?? []) &&
            !is_string($input['context']['currency'])
        ) {
            throw new RequestValidationException('Invalid context currency.');
        }
        if (array_key_exists('query', $input) &&
            (!is_string($input['query']) || strlen($input['query']) > 500)
        ) {
            throw new RequestValidationException('Invalid search query.');
        }
        if (array_key_exists('limit', $input['pagination'] ?? []) &&
            (!is_int($input['pagination']['limit']) ||
                $input['pagination']['limit'] < 1 ||
                $input['pagination']['limit'] > 50)
        ) {
            throw new RequestValidationException('Pagination limit must be between 1 and 50.');
        }
        if (array_key_exists('cursor', $input['pagination'] ?? []) &&
            !is_string($input['pagination']['cursor'])
        ) {
            throw new RequestValidationException('Invalid pagination cursor.');
        }
        if (array_key_exists('id', $input) &&
            (!is_string($input['id']) || strlen($input['id']) > 256 || $input['id'] === '')
        ) {
            throw new RequestValidationException('Invalid product identifier.');
        }
        foreach (['ids' => 50, 'preferences' => 10, 'filters.categories' => 20] as $key => $limit) {
            $value =
                $key === 'filters.categories'
                    ? $input['filters']['categories'] ?? null
                    : $input[$key] ?? null;
            $present =
                $key === 'filters.categories'
                    ? array_key_exists('categories', $input['filters'] ?? [])
                    : array_key_exists($key, $input);
            if (!$present) {
                continue;
            }
            if ($key === 'ids' && is_array($value) && count($value) > $limit) {
                throw new ProtocolException('request_too_large', 'Lookup accepts at most 50 identifiers.', 400);
            }
            if (!is_array($value) || !array_is_list($value) || count($value) > $limit ||
                ($value === [] && $key !== 'preferences')
            ) {
                throw new RequestValidationException('Invalid ' . $key . ' list.');
            }
            foreach ($value as $item) {
                if (!is_string($item) || $item === '' || strlen($item) > 256) {
                    throw new RequestValidationException('Invalid identifier or option value.');
                }
            }
        }
        if (array_key_exists('price', $input['filters'] ?? [])) {
            if (!(($objects->filters->price ?? null) instanceof \stdClass)) {
                throw new RequestValidationException('Invalid price filter.');
            }
            foreach (['min', 'max'] as $bound) {
                $value = $input['filters']['price'][$bound] ?? null;
                if (array_key_exists($bound, $input['filters']['price']) && (!is_int($value) || $value < 0)) {
                    throw new RequestValidationException('Price filters use nonnegative integer minor units.');
                }
            }
            if (($input['filters']['price']['min'] ?? 0) >
                ($input['filters']['price']['max'] ?? PHP_INT_MAX)
            ) {
                throw new RequestValidationException('Price filter minimum exceeds maximum.');
            }
        }
        if (array_key_exists('selected', $input)) {
            if (!is_array($input['selected']) ||
                !array_is_list($input['selected']) ||
                count($input['selected']) > 10
            ) {
                throw new RequestValidationException('Invalid option selections.');
            }
            foreach ($input['selected'] as $selection) {
                if (!is_array($selection) ||
                    !is_string($selection['name'] ?? null) ||
                    !is_string($selection['label'] ?? null) ||
                    strlen($selection['name']) > 128 ||
                    strlen($selection['label']) > 256 ||
                    (array_key_exists('id', $selection) &&
                        (!is_string($selection['id']) || $selection['id'] === '' || strlen($selection['id']) > 256))
                ) {
                    throw new RequestValidationException('Invalid option selection.');
                }
            }
            // JSON member order carries no meaning: one canonical shape (name, the option value id when sent,
            // label), and a selection repeated identically counts once.
            $selected = [];
            foreach ($input['selected'] as $selection) {
                $canonical = ['name' => $selection['name']]
                    + (isset($selection['id']) ? ['id' => $selection['id']] : [])
                    + ['label' => $selection['label']];
                if (!in_array($canonical, $selected, true)) {
                    $selected[] = $canonical;
                }
            }
            $names = array_column($selected, 'name');
            if (count(array_unique($names)) !== count($names)) {
                throw new RequestValidationException('Each selected option name must appear at most once.');
            }
            $input['selected'] = $selected;
        }
        return $input;
    }
}
