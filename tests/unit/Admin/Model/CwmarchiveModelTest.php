<?php

/**
 * Unit tests for CwmarchiveModel
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmarchiveModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The archive writes its time unit into the SQL, so only the three units the
 * archive form offers get through. Tested on the pure lookup, so no value here
 * ever reaches a database.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmarchiveModelTest extends ProclaimTestCase
{
    /**
     * Each unit the form offers, in the cases a request might send it, with
     * its SQL spelling.
     *
     * @return  array<string, array{0: string, 1: string}>  The unit and its SQL spelling
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function offeredUnits(): array
    {
        return [
            'year'          => ['year', 'YEAR'],
            'month'         => ['month', 'MONTH'],
            'day'           => ['day', 'DAY'],
            'capital first' => ['Year', 'YEAR'],
            'upper case'    => ['DAY', 'DAY'],
        ];
    }

    /**
     * Values the form never sends.
     *
     * @return  array<string, array{0: mixed}>  The value
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedUnits(): array
    {
        return [
            'a unit SQL has but the form does not offer' => ['week'],
            'a plural'                                   => ['years'],
            'SQL after the unit'                         => ['year) OR (1 = 1'],
            'a leading space'                            => [' year'],
            'empty'                                      => [''],
            'an array'                                   => [['year']],
            'null'                                       => [null],
        ];
    }

    /**
     * Each unit the form offers comes back in its SQL spelling.
     *
     * @param   string  $unit      The unit from the request
     * @param   string  $expected  Its SQL spelling
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('offeredUnits')]
    #[TestDox('each unit the archive form offers is accepted')]
    public function testEachOfferedUnitIsAccepted(string $unit, string $expected): void
    {
        $this->assertSame($expected, self::intervalUnit($unit));
    }

    /**
     * Any other value comes back as null, which doArchive() refuses before it
     * builds any SQL.
     *
     * @param   mixed  $unit  The value from the request
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('refusedUnits')]
    #[TestDox('any other value is refused')]
    public function testAnyOtherValueIsRefused(mixed $unit): void
    {
        $this->assertNull(self::intervalUnit($unit));
    }

    /**
     * Call the model's private intervalUnit().
     *
     * @param   mixed  $unit  The value to pass
     *
     * @return  string|null  What it returned
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private static function intervalUnit(mixed $unit): ?string
    {
        return (new \ReflectionMethod(CwmarchiveModel::class, 'intervalUnit'))->invoke(null, $unit);
    }
}
