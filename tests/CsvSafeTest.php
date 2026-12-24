<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/src/helpers.php';

final class CsvSafeTest extends TestCase
{
    public function testLeavesSafeStringsUnchanged(): void
    {
        $this->assertSame('Acme Corp', csvSafe('Acme Corp'));
        $this->assertSame('INV-2026-001', csvSafe('INV-2026-001'));
        $this->assertSame('hello=world', csvSafe('hello=world'));
        $this->assertSame('  =1+1', csvSafe('  =1+1'));
        $this->assertSame('12.34', csvSafe('12.34'));
    }

    public function testLeavesEmptyStringUnchanged(): void
    {
        $this->assertSame('', csvSafe(''));
    }

    public function testPrefixesDangerousFirstCharacters(): void
    {
        $this->assertSame("'=1+1", csvSafe('=1+1'));
        $this->assertSame("'+123", csvSafe('+123'));
        $this->assertSame("'-123", csvSafe('-123'));
        $this->assertSame("'@SUM(A1:A2)", csvSafe('@SUM(A1:A2)'));
        $this->assertSame("'\tvalue", csvSafe("\tvalue"));
        $this->assertSame("'\rvalue", csvSafe("\rvalue"));
    }
}
