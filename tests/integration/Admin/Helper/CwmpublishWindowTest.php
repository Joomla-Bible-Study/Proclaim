<?php

/**
 * Integration tests for the publish rule shared by downloads, streams and feeds.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmpodcastTrackHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmpublishHelper;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A media file is only served while its message, and the series that message
 * is in, are published and inside their publish dates, as in the message list.
 *
 * Exercised against the real database inside a transaction that is rolled back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmpublishHelper::class)]
class CwmpublishWindowTest extends IntegrationTestCase
{
    /**
     * Factory::$language as it was before silenceDateLanguageWarnings() replaced it.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Skip without a test database, otherwise open a transaction.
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

        // Table stores stamp dates through Factory::getDate().
        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);
    }

    /**
     * Roll back what the test inserted.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection lost; nothing to roll back.
            }
        }

        Factory::$language = $this->previousFactoryLanguage;

        parent::tearDown();
    }

    /**
     * Insert a row and return its id.
     *
     * @param   string                $table  Table name.
     * @param   array<string, mixed>  $row    Column values.
     *
     * @return  int  The new row's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insert(string $table, array $row): int
    {
        $object = (object) $row;
        $this->db->insertObject($table, $object, 'id');

        return (int) $this->db->insertid();
    }

    /**
     * Build a series, message and media file, and return the media id.
     *
     * @param   array<string, mixed>  $state  Overrides for the chain's fields.
     *
     * @return  int  The media file's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function makeChain(array $state = []): int
    {
        $state += [
            'in_series'        => 1,
            'series_published' => 1,
            'series_up'        => null,
            'series_down'      => null,
            'study_published'  => 1,
            'study_up'         => null,
            'study_down'       => null,
        ];

        $seriesId = 0;

        if ($state['in_series']) {
            $seriesId = $this->insert('#__bsms_series', [
                'series_text'  => 'publish fixture series',
                'alias'        => $this->uniqueAlias('publish-series'),
                'published'    => $state['series_published'],
                'publish_up'   => $state['series_up'],
                'publish_down' => $state['series_down'],
                'access'       => 1,
                'language'     => '*',
            ]);
        }

        $studyId = $this->insert('#__bsms_studies', [
            'studytitle'   => 'publish fixture message',
            'alias'        => $this->uniqueAlias('publish-study'),
            'series_id'    => $seriesId,
            'published'    => $state['study_published'],
            'publish_up'   => $state['study_up'],
            'publish_down' => $state['study_down'],
            'access'       => 1,
            'language'     => '*',
        ]);

        return $this->insert('#__bsms_mediafiles', [
            'study_id'  => $studyId,
            'server_id' => 0,
            'published' => 1,
            'access'    => 1,
            'params'    => '{"filename":"publish-fixture.mp3"}',
            'metadata'  => '',
            'language'  => '*',
        ]);
    }

    /**
     * Whether the podcast endpoints reach the media file for a guest.
     *
     * @param   int  $mediaId  Media file id.
     *
     * @return  bool  Whether a guest can reach the media file
     *
     * @since   __DEPLOY_VERSION__
     */
    private function reachable(int $mediaId): bool
    {
        return CwmpodcastTrackHelper::findPublishedMedia($this->db, $mediaId, [1]) !== null;
    }

    /**
     * Whether the shared condition passes for the media file's message.
     *
     * @param   int   $mediaId  Media file id.
     * @param   bool  $dates    Whether the publish dates apply.
     *
     * @return  bool  Whether the media file passes the publish rule
     *
     * @since   __DEPLOY_VERSION__
     */
    private function passes(int $mediaId, bool $dates): bool
    {
        $query = $this->db->createQuery()
            ->select('1')
            ->from($this->db->quoteName('#__bsms_mediafiles', 'mf'))
            ->join('LEFT', $this->db->quoteName('#__bsms_studies', 's') . ' ON s.id = mf.study_id')
            ->join('LEFT', $this->db->quoteName('#__bsms_series', 'se') . ' ON se.id = s.series_id')
            ->where($this->db->quoteName('mf.id') . ' = ' . $mediaId)
            ->where(CwmpublishHelper::messageSql($this->db, 's', 'se', $dates, true));

        return $this->db->setQuery($query)->loadResult() !== null;
    }

    /**
     * The ordinary configuration still works: an undated, published chain is served.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('A published message with no publish dates is reachable, in or out of a series')]
    public function testOrdinaryChainIsServed(): void
    {
        $this->assertTrue($this->reachable($this->makeChain()));
        $this->assertTrue($this->reachable($this->makeChain(['in_series' => 0])));
    }

    /**
     * A message or series scheduled for the future, or already ended, is not served.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('A message or series outside its publish dates is refused')]
    public function testOutsideTheDatesIsRefused(): void
    {
        $future = '2099-01-01 00:00:00';
        $past   = '2001-01-01 00:00:00';

        $this->assertFalse($this->reachable($this->makeChain(['study_up' => $future])));
        $this->assertFalse($this->reachable($this->makeChain(['study_down' => $past])));
        $this->assertFalse($this->reachable($this->makeChain(['series_up' => $future])));
        $this->assertFalse($this->reachable($this->makeChain(['series_down' => $past])));
    }

    /**
     * A window that is open now is served.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('A message inside its publish dates is reachable')]
    public function testInsideTheDatesIsServed(): void
    {
        $id = $this->makeChain([
            'study_up'    => '2001-01-01 00:00:00',
            'study_down'  => '2099-01-01 00:00:00',
            'series_up'   => '2001-01-01 00:00:00',
            'series_down' => '2099-01-01 00:00:00',
        ]);

        $this->assertTrue($this->reachable($id));
    }

    /**
     * Those who see scheduled messages skip the dates but never the published state.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('Without the dates a scheduled message passes, an unpublished one does not')]
    public function testDatesCanBeSkippedButNotTheState(): void
    {
        $scheduled   = $this->makeChain(['study_up' => '2099-01-01 00:00:00']);
        $unpublished = $this->makeChain(['study_published' => 0]);

        $this->assertFalse($this->passes($scheduled, true));
        $this->assertTrue($this->passes($scheduled, false));
        $this->assertFalse($this->passes($unpublished, false));
    }

    /**
     * A media file with no message passes when the caller allows it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('A media file with no message is not filtered out when allowed')]
    public function testMediaWithoutMessagePasses(): void
    {
        $id = $this->insert('#__bsms_mediafiles', [
            'study_id'  => 0,
            'server_id' => 0,
            'published' => 1,
            'access'    => 1,
            'params'    => '{}',
            'metadata'  => '',
            'language'  => '*',
        ]);

        $this->assertTrue($this->passes($id, true));
    }
}
