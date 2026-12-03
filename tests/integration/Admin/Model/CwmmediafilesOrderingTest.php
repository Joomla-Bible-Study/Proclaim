<?php

/**
 * Integration tests for the media files list's ORDER BY.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The media files list orders only by a column it knows, even when a caller
 * builds the model with ignore_request and sets its state directly, so that
 * populateState() never checks it.
 *
 * Only the query is built; nothing is run.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmediafilesOrderingTest extends IntegrationTestCase
{
    /**
     * The application's identity before the test, put back after it.
     *
     * @var    ?User
     * @since  __DEPLOY_VERSION__
     */
    private ?User $savedIdentity = null;

    /**
     * Skip without a test database, and give the application a guest, whom
     * the list's access filter needs.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $app                 = Factory::getApplication();
        $this->savedIdentity = $app->getIdentity();
        $app->loadIdentity(new User());
    }

    /**
     * Put the application's identity back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if (\defined('PROCLAIM_TEST_DB_AVAILABLE') && PROCLAIM_TEST_DB_AVAILABLE) {
            Factory::getApplication()->loadIdentity($this->savedIdentity);
        }

        parent::tearDown();
    }

    /**
     * Orderings a caller could set that name no known column.
     *
     * @return  array<string, array{string}>  The ordering
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function unknownOrderings(): array
    {
        return [
            'a subquery after a column'  => ['mediafile.id,(SELECT SLEEP(3))'],
            'a subquery alone'           => ['(SELECT SLEEP(3))'],
            'a column and a comment'     => ['mediafile.id -- '],
            'a column that is not there' => ['mediafile.nope'],
            'an empty ordering'          => [''],
        ];
    }

    /**
     * An ordering that names no known column falls back to the default.
     *
     * @param   string  $ordering  The ordering set on the model's state
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('unknownOrderings')]
    #[TestDox('$_dataName falls back to the default ordering')]
    public function testAnUnknownOrderingFallsBackToTheDefault(string $ordering): void
    {
        $orderBy = $this->orderBy($ordering, 'DESC');

        $this->assertSame($this->quoted('`mediafile`.`createdate` DESC'), $orderBy);
        $this->assertStringNotContainsString('SLEEP', $orderBy);
    }

    /**
     * Known orderings and directions, with the ORDER BY each gives, its
     * identifiers written in backticks.
     *
     * @return  array<string, array{string, string, string}>  Ordering, direction, ORDER BY
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function knownOrderings(): array
    {
        return [
            'the default'         => ['mediafile.createdate', 'DESC', '`mediafile`.`createdate` DESC'],
            'a message title'     => ['study.studytitle', 'ASC', '`study`.`studytitle` ASC'],
            'the id'              => ['id', 'ASC', '`mediafile`.`id` ASC'],
            'published'           => ['published', 'DESC', '`mediafile`.`published` DESC'],
            'the grid ordering'   => ['ordering', 'ASC', '`mediafile`.`study_id`, `mediafile`.`ordering` ASC'],
            'the media ordering'  => ['mediafile.ordering', 'DESC', '`mediafile`.`study_id` DESC, `mediafile`.`ordering` DESC'],
            'a message id'        => ['study_id', 'ASC', '`mediafile`.`study_id` ASC'],
            'an empty direction'  => ['mediafile.id', '', '`mediafile`.`id` ASC'],
            'a crafted direction' => ['mediafile.id', 'DESC, (SELECT SLEEP(3))', '`mediafile`.`id` ASC'],
        ];
    }

    /**
     * A known ordering gives the sort it always did, with its identifiers
     * quoted.
     *
     * @param   string  $ordering   The ordering set on the model's state
     * @param   string  $direction  The direction set on the model's state
     * @param   string  $expected   The ORDER BY, identifiers in backticks
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('knownOrderings')]
    #[TestDox('$_dataName orders as it should')]
    public function testAKnownOrderingOrdersAsItShould(string $ordering, string $direction, string $expected): void
    {
        $this->assertSame($this->quoted($expected), $this->orderBy($ordering, $direction));
    }

    /**
     * The ORDER BY the model builds for an ordering and a direction set
     * directly on its state, as a caller using ignore_request would.
     *
     * @param   string  $ordering   The ordering
     * @param   string  $direction  The direction
     *
     * @return  string  Everything after ORDER BY
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    private function orderBy(string $ordering, string $direction): string
    {
        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase(Factory::getContainer()->get(DatabaseInterface::class));

        $model = $factory->createModel('Cwmmediafiles', 'Administrator', ['ignore_request' => true]);
        $model->setState('list.ordering', $ordering);
        $model->setState('list.direction', $direction);

        $sql = (string) (new \ReflectionMethod($model, 'getListQuery'))->invoke($model);
        $at  = strrpos($sql, 'ORDER BY');

        $this->assertNotFalse($at, 'The query has no ORDER BY.');

        return trim(substr($sql, $at + 8));
    }

    /**
     * Writes each backticked identifier the way the database quotes it.
     *
     * @param   string  $text  Text with identifiers in backticks
     *
     * @return  string  The text with the database's own quoting
     *
     * @since   __DEPLOY_VERSION__
     */
    private function quoted(string $text): string
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        return (string) preg_replace_callback('/`([^`]+)`/', static fn (array $m): string => $db->quoteName($m[1]), $text);
    }
}
