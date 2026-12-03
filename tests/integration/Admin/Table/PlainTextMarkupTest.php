<?php

/**
 * Integration tests for the markup stored plain text is saved with.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Table;

use CWM\Component\Proclaim\Administrator\Table\CwmlocationTable;
use CWM\Component\Proclaim\Administrator\Table\CwmmessageTable;
use CWM\Component\Proclaim\Administrator\Table\CwmmessagetypeTable;
use CWM\Component\Proclaim\Administrator\Table\CwmserieTable;
use CWM\Component\Proclaim\Administrator\Table\CwmteacherTable;
use CWM\Component\Proclaim\Administrator\Table\CwmtopicTable;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A message title, a topic name, a teacher name, and a series, location or
 * message type name are saved as plain text: their markup is stripped, and one
 * made of nothing but markup counts as missing. A message's secondary
 * reference loses its markup too, and may still be left empty.
 *
 * Only check() runs; nothing is stored.
 *
 * @since  __DEPLOY_VERSION__
 */
class PlainTextMarkupTest extends IntegrationTestCase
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
     * The required names, each with the table that saves it.
     *
     * @return  array<string, array{class-string<Table>, string}>  Table class, property
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function names(): array
    {
        return [
            'a message title' => [CwmmessageTable::class, 'studytitle'],
            'a topic name'    => [CwmtopicTable::class, 'topic_text'],
            'a teacher name'  => [CwmteacherTable::class, 'teachername'],
            'a series name'   => [CwmserieTable::class, 'series_text'],
            'a location name' => [CwmlocationTable::class, 'location_text'],
            'a message type'  => [CwmmessagetypeTable::class, 'message_type'],
        ];
    }

    /**
     * The name loses its markup and keeps its words.
     *
     * @param   class-string<Table>  $class     The table that saves the name
     * @param   string               $property  The name's property
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[DataProvider('names')]
    #[TestDox('$_dataName loses its markup and keeps its words')]
    public function testTheNameLosesItsMarkupAndKeepsItsWords(string $class, string $property): void
    {
        $db               = $this->db();
        $table            = new $class($db);
        $table->$property = 'Faith & Works <img src=x onerror=alert(1)><em>today</em>';

        $this->assertTrue($table->check());
        $this->assertSame('Faith & Works today', $table->$property);
    }

    /**
     * A "<" that opens nothing is text, and the name keeps it and everything
     * after it.
     *
     * @param   class-string<Table>  $class     The table that saves the name
     * @param   string               $property  The name's property
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[DataProvider('names')]
    #[TestDox('$_dataName keeps a less-than sign that opens nothing')]
    public function testTheNameKeepsALessThanSignThatOpensNothing(string $class, string $property): void
    {
        $db               = $this->db();
        $table            = new $class($db);
        $table->$property = 'Love<3, and why 1<2 matters';

        $this->assertTrue($table->check());
        $this->assertSame('Love<3, and why 1<2 matters', $table->$property);
    }

    /**
     * A name made of nothing but markup is refused as missing.
     *
     * @param   class-string<Table>  $class     The table that saves the name
     * @param   string               $property  The name's property
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[DataProvider('names')]
    #[TestDox('$_dataName of nothing but markup counts as missing')]
    public function testANameOfNothingButMarkupCountsAsMissing(string $class, string $property): void
    {
        $db               = $this->db();
        $table            = new $class($db);
        $table->$property = '<img src=x onerror=alert(1)>';

        $this->expectException(\UnexpectedValueException::class);

        $table->check();
    }

    /**
     * A secondary reference loses its markup and keeps its words.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a secondary reference loses its markup and keeps its words')]
    public function testASecondaryReferenceLosesItsMarkupAndKeepsItsWords(): void
    {
        $db                         = $this->db();
        $table                      = new CwmmessageTable($db);
        $table->studytitle          = 'Grace';
        $table->secondary_reference = 'John 3:16 <script>alert(1)</script>';

        $this->assertTrue($table->check());
        $this->assertSame('John 3:16 alert(1)', $table->secondary_reference);
    }

    /**
     * A "<" in a secondary reference that opens nothing is text, and the
     * reference keeps it and everything after it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a secondary reference keeps a less-than sign that opens nothing')]
    public function testASecondaryReferenceKeepsALessThanSignThatOpensNothing(): void
    {
        $db                         = $this->db();
        $table                      = new CwmmessageTable($db);
        $table->studytitle          = 'Grace';
        $table->secondary_reference = 'Psalm 23 <3, Romans 8:28';

        $this->assertTrue($table->check());
        $this->assertSame('Psalm 23 <3, Romans 8:28', $table->secondary_reference);
    }

    /**
     * A message with no secondary reference still passes its check, and the
     * reference stays empty.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a message without a secondary reference still passes')]
    public function testAMessageWithoutASecondaryReferenceStillPasses(): void
    {
        $db                = $this->db();
        $table             = new CwmmessageTable($db);
        $table->studytitle = 'Grace';

        $this->assertTrue($table->check());
        $this->assertNull($table->secondary_reference);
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
