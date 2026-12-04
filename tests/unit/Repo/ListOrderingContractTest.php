<?php

/**
 * Part of Proclaim Package
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Repo;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A list model checks its ordering where it builds the ORDER BY, not only in
 * populateState().
 *
 * A caller that builds a model with ignore_request skips populateState() and
 * sets the state itself, so a getListQuery() that trusted it would put that
 * value into the SQL. Each list query either orders through
 * CwmdbHelper::orderByWhitelisted() or checks the column against an allow-list
 * itself.
 *
 * @since  __DEPLOY_VERSION__
 */
class ListOrderingContractTest extends ProclaimTestCase
{
    /**
     * The folders that hold list models, relative to the repository root.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array FOLDERS = ['admin/src/Model', 'site/src/Model'];

    /**
     * Every getListQuery() that reads the list ordering checks it there, and
     * the scan finds enough of them to mean something.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('every list query checks the ordering it reads')]
    public function testEveryListQueryChecksTheOrderingItReads(): void
    {
        $root      = \dirname(__DIR__, 3);
        $reading   = 0;
        $unchecked = [];

        foreach (self::FOLDERS as $folder) {
            foreach (glob($root . '/' . $folder . '/*.php') ?: [] as $file) {
                $body = self::listQueryBody((string) file_get_contents($file));

                if ($body === null || !preg_match('/list\.(?:full)?ordering/', $body)) {
                    continue;
                }

                $reading++;

                if (!str_contains($body, 'orderByWhitelisted(') && !preg_match('/\\\\?in_array\(\s*\$orderCol\s*,/', $body)) {
                    $unchecked[] = substr($file, \strlen($root) + 1);
                }
            }
        }

        $this->assertGreaterThan(10, $reading, 'Too few list queries were found for the check to mean anything.');
        $this->assertSame([], $unchecked, 'These list queries order by list.ordering without checking it.');
    }

    /**
     * The body of a class's getListQuery(), from its signature to the closing
     * brace at the method's indent.
     *
     * @param   string  $source  The class's source
     *
     * @return  ?string  The body, or null if the class has no getListQuery()
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function listQueryBody(string $source): ?string
    {
        $start = strpos($source, 'function getListQuery(');

        if ($start === false) {
            return null;
        }

        $end = strpos($source, "\n    }\n", $start);

        return substr($source, $start, $end === false ? null : $end - $start);
    }
}
