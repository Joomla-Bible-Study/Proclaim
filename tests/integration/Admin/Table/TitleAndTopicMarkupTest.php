<?php

/**
 * Integration tests for the markup a message title or a topic name is saved with.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Table;

use CWM\Component\Proclaim\Administrator\Table\CwmmessageTable;
use CWM\Component\Proclaim\Administrator\Table\CwmtopicTable;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A message title and a topic name are saved as plain text: their markup is
 * stripped, and one made of nothing but markup counts as missing.
 *
 * Only check() runs; nothing is stored.
 *
 * @since  __DEPLOY_VERSION__
 */
class TitleAndTopicMarkupTest extends IntegrationTestCase
{
    /**
     * Skip without a test database.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }
    }

    /**
     * A message title loses its markup and keeps its words.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a message title loses its markup and keeps its words')]
    public function testAMessageTitleLosesItsMarkupAndKeepsItsWords(): void
    {
        $db                = $this->db();
        $table             = new CwmmessageTable($db);
        $table->studytitle = 'Faith & Works <img src=x onerror=alert(1)><em>today</em>';

        $this->assertTrue($table->check());
        $this->assertSame('Faith & Works today', $table->studytitle);
    }

    /**
     * A topic name loses its markup and keeps its words.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a topic name loses its markup and keeps its words')]
    public function testATopicNameLosesItsMarkupAndKeepsItsWords(): void
    {
        $db                = $this->db();
        $table             = new CwmtopicTable($db);
        $table->topic_text = '<script>alert(1)</script>Prayer';

        $this->assertTrue($table->check());
        $this->assertSame('alert(1)Prayer', $table->topic_text);
    }

    /**
     * A title made of nothing but markup is refused as missing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a title of nothing but markup counts as missing')]
    public function testATitleOfNothingButMarkupCountsAsMissing(): void
    {
        $db                = $this->db();
        $table             = new CwmmessageTable($db);
        $table->studytitle = '<img src=x onerror=alert(1)>';

        $this->expectException(\UnexpectedValueException::class);

        $table->check();
    }

    /**
     * The database.
     *
     * @return  DatabaseInterface  The connection the tables use
     *
     * @since   __DEPLOY_VERSION__
     */
    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}
