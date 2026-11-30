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
use Qoliber\Ucp\Model\Cursor;
use Qoliber\Ucp\Model\RequestValidationException;

class CursorTest extends TestCase
{
    public function testCursorCannotCrossStoreOrSearchCriteria(): void
    {
        $cursor = new Cursor();
        $token = $cursor->encode(40, 2, 'search-one');
        self::assertSame(40, $cursor->decode($token, 2, 'search-one'));
        $this->expectException(RequestValidationException::class);
        $cursor->decode($token, 3, 'search-one');
    }
    public function testDifferentQueryIsRejected(): void
    {
        $cursor = new Cursor();
        $this->expectException(RequestValidationException::class);
        $cursor->decode($cursor->encode(40, 2, 'one'), 2, 'two');
    }
    public function testMalformedCursorIsRejected(): void
    {
        $this->expectException(RequestValidationException::class);
        (new Cursor())->decode('malformed!', 2, 'query');
    }

    public function testCursorWithATrailingNewlineIsRejected(): void
    {
        $cursor = new Cursor();
        $this->expectException(RequestValidationException::class);
        $cursor->decode($cursor->encode(40, 2, 'query') . "\n", 2, 'query');
    }
}
