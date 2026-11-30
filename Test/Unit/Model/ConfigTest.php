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

use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Qoliber\Ucp\Model\Config;

class ConfigTest extends TestCase
{
    public function testUnreadableProfilesAreLoggedAndRefuseEveryAgent(): void
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        // What MySQL keeps of an over-long value: a truncated JSON document.
        $scope->method('getValue')->willReturn('{"https://agent.test/.well-known/ucp":{"ucp":{"vers');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('not valid JSON'),
            self::callback(static fn(array $context): bool => $context['store_id'] === 3),
        );
        self::assertSame([], (new Config($scope, $logger))->profiles(3));
    }

    public function testValidProfilesAreReturnedWithoutLogging(): void
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn('{"https://agent.test/.well-known/ucp":{"ucp":{}}}');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        self::assertSame(
            ['https://agent.test/.well-known/ucp' => ['ucp' => []]],
            (new Config($scope, $logger))->profiles(1),
        );
    }

    /**
     * @return array<string,array{string}>
     */
    public static function valuesThatAreNotAnObject(): array
    {
        return ['list' => ['[]'], 'string' => ['"profiles"'], 'number' => ['12']];
    }

    /**
     * @dataProvider valuesThatAreNotAnObject
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('valuesThatAreNotAnObject')]
    public function testProfilesThatAreNotAJsonObjectAreLoggedForTheOperator(string $value): void
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn($value);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('not a JSON object'),
            self::callback(static fn(array $context): bool => $context['store_id'] === 3),
        );
        self::assertSame([], (new Config($scope, $logger))->profiles(3));
    }

    public function testUnsetAndEmptyProfilesAreReadSilently(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        foreach ([null, '', '  ', '{}'] as $value) {
            $scope = $this->createMock(ScopeConfigInterface::class);
            $scope->method('getValue')->willReturn($value);
            self::assertSame([], (new Config($scope, $logger))->profiles(1));
        }
    }
}
