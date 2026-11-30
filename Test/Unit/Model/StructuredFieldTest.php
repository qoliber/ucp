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
use Qoliber\Ucp\Model\Protocol;
use Qoliber\Ucp\Model\ProtocolException;
use Qoliber\Ucp\Model\StructuredField;

class StructuredFieldTest extends TestCase
{
    public function testDictionaryMembersKeepTheirTypesAndParameters(): void
    {
        $members = (new StructuredField())->parseDictionary(
            ' a=1, b=-2.5;unit=x, c="say \"hi\", d=2", d=token/x:y, e, f=?0, g=:aGk=:, h=(1 "x");q=2'
        );
        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], array_keys($members));
        self::assertSame(['type' => 'integer', 'value' => 1, 'params' => []], $members['a']);
        self::assertSame(['type' => 'decimal', 'value' => -2.5, 'params' => ['unit' => 'x']], $members['b']);
        self::assertSame(['type' => 'string', 'value' => 'say "hi", d=2', 'params' => []], $members['c']);
        self::assertSame(['type' => 'token', 'value' => 'token/x:y', 'params' => []], $members['d']);
        self::assertSame(['type' => 'boolean', 'value' => true, 'params' => []], $members['e']);
        self::assertSame(['type' => 'boolean', 'value' => false, 'params' => []], $members['f']);
        self::assertSame(['type' => 'binary', 'value' => 'hi', 'params' => []], $members['g']);
        self::assertSame('inner_list', $members['h']['type']);
        self::assertSame(['q' => 2], $members['h']['params']);
        self::assertCount(2, $members['h']['value']);
    }

    /** @dataProvider malformedFields */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedFields')]
    public function testMalformedDictionariesFailAsAWhole(string $field): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new StructuredField())->parseDictionary($field);
    }

    /** @return array<string, array{string}> */
    public static function malformedFields(): array
    {
        return [
            'trailing comma' => ['a=1,'], 'missing comma' => ['a=1 b=2'], 'uppercase key' => ['Profile="x"'],
            'unterminated string' => ['a="x'], 'bad escape' => ['a="\\x"'], 'control character' => ["a=\"x\ny\""],
            'non-ASCII string' => ["a=\"\xc3\xa9\""], 'unterminated list' => ['a=(1 2'], 'bad boolean' => ['a=?2'],
            'long integer' => ['a=1234567890123456'], 'long decimal fraction' => ['a=1.2345'],
            'dangling decimal point' => ['a=1.'],
            'space around equals' => ['a = 1'], 'duplicate key' => ['a=1, a=2'], 'empty member' => ['a=1,,b=2'],
        ];
    }

    /** @dataProvider acceptedAgents */
    #[\PHPUnit\Framework\Attributes\DataProvider('acceptedAgents')]
    public function testConformantAgentHeadersNegotiateTheCachedProfile(string $agent): void
    {
        $url = 'https://agent.test/.well-known/ucp';
        (new Protocol())->negotiate($agent, 'id-1', [$url => ['ucp' => ['version' => Protocol::VERSION,
            'capabilities' => [Protocol::SEARCH => [['version' => Protocol::VERSION]]]]]], Protocol::SEARCH);
        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{string}> */
    public static function acceptedAgents(): array
    {
        $profile = 'profile="https://agent.test/.well-known/ucp"';
        return [
            'profile only' => [$profile], 'profile last' => ['agent="Shopper/2.0", ' . $profile],
            'profile with parameters' => [$profile . ';v=1;signed'], 'tab after comma' => ["sig=?1,\t" . $profile],
            'other member quotes a comma and profile text' => [
                'note="x, profile=\"https://evil.test/.well-known/ucp\"", ' . $profile,
            ],
            'surrounding spaces' => ['  ' . $profile . '  '],
        ];
    }

    /** @dataProvider rejectedAgents */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedAgents')]
    public function testProfileMustBeOneStringMemberOfAValidDictionary(string $agent): void
    {
        try {
            (new Protocol())->negotiate($agent, 'id-1', [], Protocol::SEARCH);
            self::fail('The agent header must be rejected.');
        } catch (ProtocolException $error) {
            self::assertSame(400, $error->httpStatus);
            self::assertSame('invalid_profile_url', $error->protocolCode);
        }
    }

    /** @return array<string, array{string}> */
    public static function rejectedAgents(): array
    {
        return [
            'token instead of string' => ['profile=https://agent.test/.well-known/ucp'],
            'profile as parameter only' => ['agent="x";profile="https://agent.test/.well-known/ucp"'],
            'inner list' => ['profile=("https://agent.test/.well-known/ucp")'],
            'malformed other member' => ['profile="https://agent.test/.well-known/ucp", broken="'],
            'duplicate profile' => [
                'profile="https://agent.test/.well-known/ucp", profile="https://agent.test/.well-known/ucp"',
            ],
            'oversized' => ['profile="https://agent.test/.well-known/ucp", pad="' . str_repeat('x', 2048) . '"'],
        ];
    }
}
