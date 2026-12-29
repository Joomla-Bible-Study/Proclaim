<?php

/**
 * Unit tests for CwmcsvHelper
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmcsvHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmanalyticsModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests that CSV cells starting with a formula character are neutralised.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmcsvHelperTest extends ProclaimTestCase
{
    /**
     * Values that a spreadsheet would read as a formula.
     *
     * @return  array<string, array{0: string}>  Cells that must be prefixed.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function formulaProvider(): array
    {
        return [
            'equals'    => ['=1+1'],
            'plus'      => ['+cmd|calc'],
            'minus'     => ['-2+3'],
            'at'        => ['@SUM(A1)'],
            'hyperlink' => ['=HYPERLINK("http://x","y")'],
            'tab'       => ["\t=1"],
            'cr'        => ["\r=1"],
        ];
    }

    /**
     * A cell that starts with a formula character gets an apostrophe prefix.
     *
     * @param   string  $value  The cell value.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('formulaProvider')]
    public function testFormulaCellIsPrefixed(string $value): void
    {
        $this->assertSame("'" . $value, CwmcsvHelper::safeCell($value));
    }

    /**
     * Numbers and ordinary text are not changed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testNumbersAndTextAreUnchanged(): void
    {
        $this->assertSame('-5', CwmcsvHelper::safeCell('-5'));
        $this->assertSame('-5.25', CwmcsvHelper::safeCell('-5.25'));
        $this->assertSame('+3', CwmcsvHelper::safeCell('+3'));
        $this->assertSame(-5, CwmcsvHelper::safeCell(-5));
        $this->assertSame(1.5, CwmcsvHelper::safeCell(1.5));
        $this->assertNull(CwmcsvHelper::safeCell(null));
        $this->assertSame('', CwmcsvHelper::safeCell(''));
        $this->assertSame('google', CwmcsvHelper::safeCell('google'));
        $this->assertSame('a=b', CwmcsvHelper::safeCell('a=b'));
    }

    /**
     * The analytics export routes every row through the helper.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testAnalyticsExportUsesTheHelper(): void
    {
        $reflection = new \ReflectionMethod(CwmanalyticsModel::class, 'exportCsvString');
        $lines      = file($reflection->getFileName());
        $body       = implode(
            '',
            \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
        );

        $this->assertStringContainsString('fputcsv($tmp, CwmcsvHelper::safeRow($row)', $body);
        $this->assertStringContainsString('CwmcsvHelper::safeRow(array_keys($rows[0]))', $body);
    }
}
