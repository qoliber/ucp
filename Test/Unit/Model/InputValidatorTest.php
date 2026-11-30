<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\InputValidator;
use Qoliber\Ucp\Model\RequestValidationException;

class InputValidatorTest extends TestCase
{
    /** @dataProvider invalidRequests */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRequests')]
    public function testMalformedAndUnboundedRequestsAreRejected(string $body): void
    {
        $this->expectException(RequestValidationException::class);
        (new InputValidator())->decode($body);
    }
    /** @return list<array{string}> */
    public static function invalidRequests(): array
    {
        return [
            ['[]'],
            ['{broken}'],
            ['{"pagination":{"limit":0}}'],
            ['{"pagination":{"limit":51}}'],
            ['{"ids":[2]}'],
            ['{"filters":{"price":{"min":20,"max":10}}}'],
            ['{"selected":[{"name":"Color"}]}'],
            ['{"query":[]}'],
        ];
    }
    public function testRequestPreservesMinorUnitFiltersAndOptionSelections(): void
    {
        $input = (new InputValidator())->decode(
            '{"query":"shoe","filters":{"price":{"max":1234}},"selected":[{"name":"Color","label":"Blue"}]}',
        );
        self::assertSame(1234, $input['filters']['price']['max']);
        self::assertSame('Blue', $input['selected'][0]['label']);
    }

    public function testSelectionsAreNormalizedToNameThenLabel(): void
    {
        $input = (new InputValidator())->decode(
            '{"selected":[{"label":"M","name":"Size"},{"name":"Color","note":"x","label":"Blue"}]}',
        );
        self::assertSame(
            [['name' => 'Size', 'label' => 'M'], ['name' => 'Color', 'label' => 'Blue']],
            $input['selected'],
        );
    }

    public function testSelectionsKeepTheOptionValueIdAndCountIdenticalRepeatsOnce(): void
    {
        $input = (new InputValidator())->decode(
            '{"id":"p","selected":[{"label":"Blue","name":"Color"},{"name":"Color","label":"Blue"},'
            . '{"label":"M","id":"12","name":"Size","extension":"ignored"}]}',
        );
        self::assertSame(
            [['name' => 'Color', 'label' => 'Blue'], ['name' => 'Size', 'id' => '12', 'label' => 'M']],
            $input['selected'],
        );
    }

    /**
     * @return array<string,array{string}>
     */
    public static function invalidSelections(): array
    {
        return [
            'missing label' => ['{"name":"Size"}'],
            'missing name' => ['{"label":"M"}'],
            'numeric id' => ['{"name":"Size","label":"M","id":12}'],
            'null id' => ['{"name":"Size","label":"M","id":null}'],
            'empty id' => ['{"name":"Size","label":"M","id":""}'],
            'long id' => ['{"name":"Size","label":"M","id":"' . str_repeat('1', 257) . '"}'],
            'two values of one option' => ['{"name":"Size","label":"M"},{"name":"Size","label":"S"}'],
        ];
    }

    /**
     * @dataProvider invalidSelections
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSelections')]
    public function testSelectionsRequireNameAndLabelAndAStringValueId(string $selected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new InputValidator())->decode('{"id":"p","selected":[' . $selected . ']}');
    }
}
