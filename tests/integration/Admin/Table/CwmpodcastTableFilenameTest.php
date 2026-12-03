<?php

/**
 * Integration tests for the feed filename a podcast is saved with.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Table;

use CWM\Component\Proclaim\Administrator\Table\CwmpodcastTable;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A podcast whose feed filename isn't a feed's name can't be saved.
 *
 * Only check() runs; nothing is stored.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmpodcastTable::class)]
class CwmpodcastTableFilenameTest extends IntegrationTestCase
{
    /**
     * Skip without a test database, and load Proclaim's strings.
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

        Factory::getApplication()->getLanguage()->load('com_proclaim', \dirname(__DIR__, 4) . '/admin', 'en-GB', true);
    }

    /**
     * Feed filenames a save refuses.
     *
     * @return  array<string, array{0: string}>  The filename
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedFilenames(): array
    {
        return [
            'an extension manifest' => ['administrator/components/com_proclaim/access.xml'],
            'a parent folder'       => ['../feed.xml'],
            'a PHP file'            => ['index.php'],
        ];
    }

    /**
     * A save refuses a filename that isn't a feed's name, saying why.
     *
     * @param   string  $filename  The filename
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[DataProvider('refusedFilenames')]
    #[TestDox('a save refuses a feed filename that is not a feed\'s name')]
    public function testASaveRefusesAFeedFilenameThatIsNotAFeedsName(string $filename): void
    {
        $table = $this->podcast($filename);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(Text::_('JBS_PDC_VALIDATE_FILENAME_INVALID'));

        $table->check();
    }

    /**
     * A save accepts an ordinary feed name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a save accepts an ordinary feed name')]
    public function testASaveAcceptsAnOrdinaryFeedName(): void
    {
        $this->assertTrue($this->podcast('audio.xml')->check());
    }

    /**
     * A podcast table with what a save needs, and the given feed filename.
     *
     * @param   string  $filename  The feed filename
     *
     * @return  CwmpodcastTable  The table, bound but not checked
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     */
    private function podcast(string $filename): CwmpodcastTable
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $table = new CwmpodcastTable($db);

        $this->assertTrue($table->bind(['title' => 'Feed name test', 'website' => 'example.org', 'filename' => $filename]));

        return $table;
    }
}
