<?php

/**
 * Unit tests for the sort direction the landing page and page builder accept
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Site\Helper;

use CWM\Component\Proclaim\Site\Helper\Cwmlanding;
use CWM\Component\Proclaim\Site\Helper\Cwmpagebuilder;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A sort direction taken from the settings is ASC or DESC and nothing else.
 *
 * @since  __DEPLOY_VERSION__
 */
class SortDirectionClampTest extends ProclaimTestCase
{
    /**
     * Stored default orders and the direction each must come out as.
     *
     * @return  array<string, array{0: string, 1: string}>  Cases keyed by description
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function storedOrders(): array
    {
        return [
            'DESC'                => ['DESC', 'DESC'],
            'lower case desc'     => ['desc', 'DESC'],
            'ASC'                 => ['ASC', 'ASC'],
            'injected expression' => ['ASC, (SELECT SLEEP(5))', 'ASC'],
            'injected after DESC' => ['DESC; DROP TABLE x', 'ASC'],
        ];
    }

    /**
     * The landing page sort direction is clamped to ASC or DESC.
     *
     * @param   string  $stored    The stored default order
     * @param   string  $expected  The direction the helper must return
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('storedOrders')]
    #[TestDox('the landing sort direction is only ASC or DESC')]
    public function testLandingSortOrderIsClamped(string $stored, string $expected): void
    {
        $reflection = new \ReflectionClass(Cwmlanding::class);
        $instance   = $reflection->newInstanceWithoutConstructor();
        $method     = $reflection->getMethod('getSortOrder');

        $params = new Registry(['landing_default_order' => $stored]);

        $this->assertSame($expected, $method->invoke($instance, $params, 'teachers_order'));
    }

    /**
     * The page builder adds only a clamped direction to its ORDER BY.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('the page builder clamps the direction of its ORDER BY')]
    public function testPagebuilderClampsDirection(): void
    {
        $reflection = new \ReflectionMethod(Cwmpagebuilder::class, 'studyBuilder');
        $lines      = file($reflection->getFileName());
        $body       = implode('', \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

        $this->assertStringNotContainsString("'studydate') . ' ' . \$order)", $body);
        $this->assertStringContainsString("=== 'ASC' ? 'ASC' : 'DESC'", $body);
    }
}
