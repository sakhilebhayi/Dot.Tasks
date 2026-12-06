<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * R-81 phase 0: the platform list's default addresses must be the live ones. They pointed at
 * the retired infodot.app domain, so any link built without a DOT_*_URL override went nowhere.
 */
class PlatformAddressesTest extends TestCase
{
    public function test_no_default_platform_address_uses_the_retired_domain(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/config/ecosystem.php');

        $this->assertStringNotContainsString('infodot.app', $source);
        $this->assertStringContainsString("env('DOT_SHEET_URL', 'https://sheets.infodot.co.za')", $source);
        $this->assertStringContainsString("env('DOT_DOCS_URL', 'https://doc.infodot.co.za')", $source);
    }
}
