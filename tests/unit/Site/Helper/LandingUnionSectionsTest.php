<?php

/**
 * Unit tests for which sections the landing page's union query fetches
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Site\Helper;

use CWM\Component\Proclaim\Site\Helper\Cwmlanding;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The union leaves out the sections whose builders always run their own query.
 *
 * @since  __DEPLOY_VERSION__
 */
class LandingUnionSectionsTest extends ProclaimTestCase
{
    /**
     * The sections that build their rows with a query of their own.
     *
     * @return  array<string, array{0: string}>  Each section id
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function selfQueriedSections(): array
    {
        return [
            'teachers' => ['teachers'],
            'series'   => ['series'],
        ];
    }

    /**
     * The union builder gives no subquery for a section that queries its own rows.
     *
     * @param   string  $section  The section id
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('selfQueriedSections')]
    #[TestDox('the landing union leaves out the $section section')]
    public function testUnionLeavesOutSection(string $section): void
    {
        $query = $this->createStub(DatabaseQuery::class);
        $db    = $this->createStub(DatabaseDriver::class);
        $db->method('createQuery')->willReturn($query);
        $db->method('quote')->willReturn("''");

        $reflection = new \ReflectionClass(Cwmlanding::class);
        $instance   = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($instance, $db);

        $this->assertNull(
            $reflection->getMethod('buildQueryForType')->invoke($instance, $section, "'*'"),
            'The landing union still fetches ' . $section . ' rows that its section builder discards.'
        );
    }
}
