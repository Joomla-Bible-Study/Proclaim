<?php

/**
 * A message, and the media played from it, honour the view level of the series it belongs to
 * as well as its own. A message without a series is unaffected.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * @since __DEPLOY_VERSION__
 */

namespace CWM\Component\Proclaim\Tests\Integration\Site\Model;

use CWM\Component\Proclaim\Site\Helper\Cwmmedia;
use CWM\Component\Proclaim\Site\Model\CwmsermonModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Series, message and media view levels combine, for a guest, on the message page and in the popup.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmsermonSeriesAccessTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseInterface|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseInterface $db = null;

    /**
     * Factory's language before the test replaced it to silence date warnings.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * The identity before the test switched to a guest.
     *
     * @var    User|null
     * @since  __DEPLOY_VERSION__
     */
    private ?User $savedIdentity = null;

    /**
     * Skip without a test database. Otherwise act as a guest and open a transaction.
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

        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        $app                 = Factory::getApplication();
        $this->savedIdentity = $app->getIdentity();
        $app->loadIdentity(new User());

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->db->transactionStart(true);
    }

    /**
     * Roll back, and restore the identity and language.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection may have gone away.
            }
        }

        if ($this->savedIdentity !== null) {
            Factory::getApplication()->loadIdentity($this->savedIdentity);
        }

        Factory::$language = $this->previousFactoryLanguage;

        parent::tearDown();
    }

    /**
     * A message in a series the guest may not view is not returned.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('A message in a restricted series is not returned to a guest')]
    public function testMessageInRestrictedSeriesIsRefused(): void
    {
        $seriesId = $this->seedSeries(3);
        $studyId  = $this->seedStudy(1, $seriesId);

        $model = $this->createModel();
        $model->setState('study.id', $studyId);

        $this->assertNull($model->getItem());
    }

    /**
     * A message in a public series is returned.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('A message in a public series is returned to a guest')]
    public function testMessageInPublicSeriesLoads(): void
    {
        $seriesId = $this->seedSeries(1);
        $studyId  = $this->seedStudy(1, $seriesId);

        $model = $this->createModel();
        $model->setState('study.id', $studyId);
        $model->setState('params', new Registry());

        $item = $model->getItem();

        $this->assertIsObject($item);
        $this->assertSame($studyId, (int) $item->id);
    }

    /**
     * A message with no series still loads.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('A message with no series still loads for a guest')]
    public function testMessageWithoutSeriesLoads(): void
    {
        $studyId = $this->seedStudy(1, 0);

        $model = $this->createModel();
        $model->setState('study.id', $studyId);
        $model->setState('params', new Registry());

        $item = $model->getItem();

        $this->assertIsObject($item);
        $this->assertSame($studyId, (int) $item->id);
    }

    /**
     * The popup lookup refuses media whose series, message or own level the guest lacks.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('The popup lookup refuses media above the guest view level at any link of the chain')]
    public function testPopupLookupRefusesRestrictedChain(): void
    {
        $helper = new Cwmmedia();

        $restrictedSeries = $this->seedSeries(3);
        $this->assertFalse(
            $helper->getMediaRows2($this->seedMedia($this->seedStudy(1, $restrictedSeries), 1)),
            'Media in a restricted series must not be returned'
        );
        $this->assertFalse(
            $helper->getMediaRows2($this->seedMedia($this->seedStudy(3, 0), 1)),
            'Media on a restricted message must not be returned'
        );
        $this->assertFalse(
            $helper->getMediaRows2($this->seedMedia($this->seedStudy(1, 0), 3)),
            'A restricted media file must not be returned'
        );
    }

    /**
     * The popup lookup still returns visible media, with or without a series.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('The popup lookup still returns public media, with and without a series')]
    public function testPopupLookupReturnsPublicMedia(): void
    {
        $helper = new Cwmmedia();

        $inSeries = $this->seedMedia($this->seedStudy(1, $this->seedSeries(1)), 1);
        $loose    = $this->seedMedia($this->seedStudy(1, 0), 1);

        $this->assertIsObject($helper->getMediaRows2($inSeries));
        $this->assertIsObject($helper->getMediaRows2($loose));
    }

    /**
     * The batch lookup drops media the guest may not see and keeps the rest.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('The batch media lookup returns only media the guest may see')]
    public function testBatchLookupFiltersByViewLevel(): void
    {
        $helper = new Cwmmedia();

        $hiddenByMessage = $this->seedMedia($this->seedStudy(3, 0), 1);
        $hiddenBySeries  = $this->seedMedia($this->seedStudy(1, $this->seedSeries(3)), 1);
        $hiddenByMedia   = $this->seedMedia($this->seedStudy(1, 0), 3);
        $visible         = $this->seedMedia($this->seedStudy(1, 0), 1);

        $rows = $helper->getMediaRowsBatch([$hiddenByMessage, $hiddenBySeries, $hiddenByMedia, $visible]);

        $this->assertSame([$visible], array_keys($rows));
    }

    /**
     * Insert a series.
     *
     * @param   int  $access  View level of the series
     *
     * @return  int  Seeded series id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function seedSeries(int $access): int
    {
        $row = (object) [
            'series_text' => 'zz series ' . uniqid('', true),
            'alias'       => $this->uniqueAlias('zz-series'),
            'published'   => 1,
            'access'      => $access,
            'language'    => '*',
            'ordering'    => 0,
        ];

        $this->db->insertObject('#__bsms_series', $row);

        return (int) $this->db->insertid();
    }

    /**
     * Insert a published message.
     *
     * @param   int  $access    View level of the message
     * @param   int  $seriesId  Series the message belongs to, 0 for none
     *
     * @return  int  Seeded message id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function seedStudy(int $access, int $seriesId): int
    {
        $row = (object) [
            'studytitle' => 'zz access study ' . uniqid('', true),
            'alias'      => $this->uniqueAlias('zz-access-study'),
            'studydate'  => '2026-01-15 10:00:00',
            'booknumber' => 101,
            'series_id'  => $seriesId,
            'published'  => 1,
            'access'     => $access,
            'language'   => '*',
            'ordering'   => 0,
            'params'     => '{}',
        ];

        $this->db->insertObject('#__bsms_studies', $row);

        return (int) $this->db->insertid();
    }

    /**
     * Insert a published media file on a message, served from a throwaway server.
     *
     * @param   int  $studyId  Message the media belongs to
     * @param   int  $access   View level of the media file
     *
     * @return  int  Seeded media file id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function seedMedia(int $studyId, int $access): int
    {
        $server = (object) [
            'server_name' => 'zz server ' . uniqid('', true),
            'published'   => 1,
            'type'        => 'local',
            'params'      => '{}',
            'media'       => '{}',
        ];

        $this->db->insertObject('#__bsms_servers', $server);

        $row = (object) [
            'study_id'  => $studyId,
            'server_id' => (int) $this->db->insertid(),
            'metadata'  => '{}',
            'published' => 1,
            'access'    => $access,
            'language'  => '*',
            'params'    => '{}',
        ];

        $this->db->insertObject('#__bsms_mediafiles', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A site CwmsermonModel built through the MVC factory, ignoring the request.
     *
     * @return  CwmsermonModel  The model under test
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function createModel(): CwmsermonModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        /** @var CwmsermonModel $model */
        $model = $factory->createModel('Cwmsermon', 'Site', ['ignore_request' => true]);

        $this->assertInstanceOf(CwmsermonModel::class, $model);

        return $model;
    }
}
