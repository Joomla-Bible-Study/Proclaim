<?php

/**
 * Integration tests for the message links in the statistics.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Lib\Cwmstats;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Each statistic that lists messages links each one to the message editor,
 * task=cwmmessage.edit, and builds that link without a router.
 *
 * The suite runs under the console application, which has no router for
 * links, as an API request has none. Each test inserts a message and a media
 * file whose counts and dates put them first in every list, and runs as a
 * super user, whom the location and access filters let see everything. Both
 * of Cwmstats' caches are cleared before and after each test, so none reads
 * another's result, and tearDown() deletes the rows by ID.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(Cwmstats::class)]
class CwmstatsEditLinkTest extends IntegrationTestCase
{
    /**
     * The database the message and media file are written to.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The message the test inserted.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $studyId = 0;

    /**
     * The media file the test inserted.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $mediaId = 0;

    /**
     * Whether setUp() replaced the application's identity.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    private bool $identitySwapped = false;

    /**
     * The application's identity before setUp() replaced it.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousIdentity = null;

    /**
     * The statistics that list messages.
     *
     * @return  array<string, array{string}>  Each one's method, by a readable name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function statistics(): array
    {
        return [
            'most viewed'                         => ['getTopStudies'],
            'most viewed in the last thirty days' => ['getTopThirtyDays'],
            'most downloaded'                     => ['getTopDownloads'],
            'most downloaded lately'              => ['getDownloadsLastThreeMonths'],
            'top score'                           => ['getTopScore'],
        ];
    }

    /**
     * Run as a super user, clear the caches, and insert the message and media file.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->clearCaches();

        $root = new User();
        (new \ReflectionProperty($root, 'isRoot'))->setValue($root, true);

        $app                    = Factory::getApplication();
        $identity               = new \ReflectionProperty($app, 'identity');
        $this->previousIdentity = $identity->getValue($app);
        $identity->setValue($app, $root);
        $this->identitySwapped = true;

        $now   = gmdate('Y-m-d H:i:s');
        $study = (object) [
            'studytitle' => 'Zz stats link ' . uniqid(),
            'alias'      => $this->uniqueAlias('stats'),
            'studydate'  => $now,
            'hits'       => 2000000000,
            'published'  => 1,
            'access'     => 1,
            'language'   => '*',
        ];

        $this->db->insertObject('#__bsms_studies', $study);
        $this->studyId = (int) $this->db->insertid();

        $media = (object) [
            'study_id'   => $this->studyId,
            'createdate' => $now,
            'downloads'  => 2000000000,
            'plays'      => 0,
            'published'  => 1,
            'access'     => 1,
            'language'   => '*',
            'metadata'   => '',
        ];

        $this->db->insertObject('#__bsms_mediafiles', $media);
        $this->mediaId = (int) $this->db->insertid();
    }

    /**
     * Restore the identity, delete the rows, and clear the caches again.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    protected function tearDown(): void
    {
        if ($this->identitySwapped) {
            $app = Factory::getApplication();
            (new \ReflectionProperty($app, 'identity'))->setValue($app, $this->previousIdentity);
        }

        if ($this->db !== null) {
            $this->deleteRow('#__bsms_mediafiles', $this->mediaId);
            $this->deleteRow('#__bsms_studies', $this->studyId);
            $this->clearCaches();
        }

        parent::tearDown();
    }

    /**
     * The statistic links the test's message to the message editor.
     *
     * @param   string  $method  The statistic's method on Cwmstats
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('statistics')]
    #[TestDox('$method links its message to the message editor')]
    public function testTheStatisticLinksItsMessageToTheEditor(string $method): void
    {
        $html = Cwmstats::$method();

        $this->assertStringContainsString(
            'href="index.php?option=com_proclaim&amp;task=cwmmessage.edit&amp;id=' . $this->studyId . '"',
            $html
        );
        $this->assertStringNotContainsString('task=message.edit', $html);
    }

    /**
     * Clear Cwmstats' cache for this request and the cache it keeps across requests.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function clearCaches(): void
    {
        $this->resetStaticCache(Cwmstats::class, 'cache', []);

        Factory::getContainer()
            ->get(CacheControllerFactoryInterface::class)
            ->createCacheController('callback', ['defaultgroup' => 'com_proclaim', 'caching' => true])
            ->clean('com_proclaim');
    }

    /**
     * Delete a row the test inserted.
     *
     * @param   string  $table  The table
     * @param   int     $id     The row's ID, or 0 for none
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function deleteRow(string $table, int $id): void
    {
        if ($id <= 0) {
            return;
        }

        $this->db->setQuery(
            $this->db->createQuery()
                ->delete($this->db->quoteName($table))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->execute();
    }
}
