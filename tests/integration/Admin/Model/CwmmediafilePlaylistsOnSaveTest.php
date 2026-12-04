<?php

/**
 * Integration tests for a media file's playlists when it is saved.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmmediafileModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\Form\FormHelper;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A media file's playlists change only when a save sends playlist_id. A save
 * without it, such as an API PATCH that changes the title, leaves them as they
 * are. The edit form always sends it, with an empty value when no playlist is
 * chosen, so clearing every playlist in the form still clears them.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmediafilePlaylistsOnSaveTest extends IntegrationTestCase
{
    /**
     * A playlist ID no real playlist uses. The junction has no foreign key.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private const int PLAYLIST = 990000017;

    /**
     * The database. Each test runs inside a transaction, but an asset-tracked
     * save can commit it, so the rows a test creates are deleted by id as well.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The identity before the test switched to a Super User.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedIdentity = null;

    /**
     * Factory's language before the test replaced it to silence date warnings.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * The media files a test created, deleted afterwards with their playlist
     * rows.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $createdMediaFiles = [];

    /**
     * The servers a test created, deleted afterwards.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $createdServers = [];

    /**
     * The playlist rows a test's fixture created, deleted afterwards by ID.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $createdPlaylistRows = [];

    /**
     * PluginHelper's static plugin cache, which setUp primes empty and tearDown
     * resets.
     *
     * @var    \ReflectionProperty|null
     * @since  __DEPLOY_VERSION__
     */
    private ?\ReflectionProperty $pluginCacheProperty = null;

    /**
     * Skip without a test database or a Super User. Otherwise silence date
     * language warnings, act as that Super User, open a transaction, register
     * the real Proclaim component, and keep content plugins from booting.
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

        $db        = Factory::getContainer()->get(DatabaseDriver::class);
        $superUser = (int) $db->setQuery(
            'SELECT ' . $db->quoteName('user_id') . ' FROM ' . $db->quoteName('#__user_usergroup_map')
            . ' WHERE ' . $db->quoteName('group_id') . ' = 8',
            0,
            1
        )->loadResult();

        if ($superUser === 0) {
            $this->markTestSkipped('No Super User available to authorise the save');
        }

        $app->loadIdentity(User::getInstance($superUser));

        $this->db = $db;
        $this->db->transactionStart(true);

        // save() boots com_proclaim and fires content events, which this harness
        // can't resolve on its own; the legacy-server guard test explains both
        $container = Factory::getContainer()->createChild();

        /** @var ServiceProviderInterface $provider */
        $provider = require \dirname(__DIR__, 4) . '/admin/services/provider.php';
        $provider->register($container);

        ExtensionHelper::$extensions[ComponentInterface::class]['proclaim'] = $container->get(ComponentInterface::class);

        $this->pluginCacheProperty = new \ReflectionProperty(PluginHelper::class, 'plugins');
        $this->pluginCacheProperty->setValue(null, []);
    }

    /**
     * Delete what the test created, roll back, restore the identity and
     * language, and reset PluginHelper's plugin cache.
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
                // A save that points the media file at another video unlinks the
                // fixture's row from it, so that row is deleted by its own ID.
                foreach ($this->createdPlaylistRows as $id) {
                    $this->db->setQuery(
                        'DELETE FROM ' . $this->db->quoteName('#__bsms_playlist_items')
                        . ' WHERE ' . $this->db->quoteName('id') . ' = ' . $id
                    )->execute();
                }

                foreach ($this->createdMediaFiles as $id) {
                    $this->db->setQuery(
                        'DELETE FROM ' . $this->db->quoteName('#__bsms_playlist_items')
                        . ' WHERE ' . $this->db->quoteName('mediafile_id') . ' = ' . $id
                    )->execute();
                    $this->db->setQuery(
                        'DELETE FROM ' . $this->db->quoteName('#__bsms_mediafiles')
                        . ' WHERE ' . $this->db->quoteName('id') . ' = ' . $id
                    )->execute();
                }

                foreach ($this->createdServers as $id) {
                    $this->db->setQuery(
                        'DELETE FROM ' . $this->db->quoteName('#__bsms_servers')
                        . ' WHERE ' . $this->db->quoteName('id') . ' = ' . $id
                    )->execute();
                }
            } catch (\Throwable) {
                // Best effort; the assertions have already run
            }

            $this->createdPlaylistRows = [];
            $this->createdMediaFiles   = [];
            $this->createdServers      = [];

            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Nothing to roll back
            }

            Factory::getApplication()->loadIdentity($this->savedIdentity);
            Factory::$language = $this->previousFactoryLanguage;
        }

        if ($this->pluginCacheProperty !== null) {
            $this->pluginCacheProperty->setValue(null, null);
            $this->pluginCacheProperty = null;
        }

        parent::tearDown();
    }

    /**
     * A save that doesn't send playlist_id, as an API PATCH doesn't, leaves the
     * media file in its playlists.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a save without playlist_id leaves the playlists alone')]
    public function testASaveWithoutPlaylistIdLeavesThePlaylistsAlone(): void
    {
        [$serverId, $mediaId] = $this->mediaFileInAPlaylist();

        $this->assertTrue($this->createModel()->save($this->saveData($serverId, $mediaId)));
        $this->assertSame([self::PLAYLIST], $this->playlistsOf($mediaId));
    }

    /**
     * A save sending the form's empty value, with no playlist chosen, takes
     * the media file out of its playlists.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a save sending an empty playlist_id clears the playlists')]
    public function testASaveSendingAnEmptyPlaylistIdClearsThePlaylists(): void
    {
        [$serverId, $mediaId] = $this->mediaFileInAPlaylist();

        $this->assertTrue($this->createModel()->save($this->saveData($serverId, $mediaId) + ['playlist_id' => ['']]));
        $this->assertSame([], $this->playlistsOf($mediaId));
    }

    /**
     * The form's empty value is not taken for a playlist. A media file whose
     * video ID can be read would otherwise be added to playlist 0.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the form\'s empty value is not taken for a playlist')]
    public function testTheFormsEmptyValueIsNotTakenForAPlaylist(): void
    {
        [$serverId, $mediaId] = $this->mediaFileInAPlaylist();
        $data                 = $this->saveData($serverId, $mediaId, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ');

        $this->assertTrue($this->createModel()->save($data + ['playlist_id' => ['', (string) self::PLAYLIST]]));
        $this->assertSame([self::PLAYLIST], $this->playlistsOf($mediaId));
    }

    /**
     * The playlist field renders a hidden empty value under its own name ahead
     * of the select, so the form sends the field even with nothing chosen. This
     * harness can't render core's list layout, so the check is that the hidden
     * value leads whatever the field renders.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the playlist field always sends a value')]
    public function testThePlaylistFieldAlwaysSendsAValue(): void
    {
        FormHelper::addFieldPrefix('CWM\\Component\\Proclaim\\Administrator\\Field');

        $form = Factory::getContainer()->get(FormFactoryInterface::class)
            ->createForm('com_proclaim.playlistsonsavetest', ['control' => 'jform']);
        $form->load(
            '<form><field name="server_id" type="hidden" default="0"/>'
            . '<field name="playlist_id" type="MediaPlaylists" multiple="true" default=""/></form>'
        );

        $this->assertStringStartsWith(
            '<input type="hidden" name="jform[playlist_id][]" value="">',
            (string) $form->getInput('playlist_id'),
            'The field sends nothing when no playlist is chosen.'
        );
    }

    /**
     * A media file on a local server, in one playlist through a manual
     * junction row.
     *
     * @return  int[]  The server ID and the media file ID
     *
     * @since   __DEPLOY_VERSION__
     */
    private function mediaFileInAPlaylist(): array
    {
        $db = $this->db;

        $db->setQuery(
            'INSERT INTO ' . $db->quoteName('#__bsms_servers')
            . ' (' . $db->quoteName('server_name') . ', ' . $db->quoteName('published') . ', '
            . $db->quoteName('type') . ', ' . $db->quoteName('params') . ', ' . $db->quoteName('media') . ')'
            . ' VALUES (' . $db->quote('Playlists on save fixture') . ", 1, 'local', '', '')"
        )->execute();

        $serverId               = (int) $db->insertid();
        $this->createdServers[] = $serverId;

        $db->setQuery(
            'INSERT INTO ' . $db->quoteName('#__bsms_mediafiles')
            . ' (' . $db->quoteName('server_id') . ', ' . $db->quoteName('published') . ', '
            . $db->quoteName('metadata') . ', ' . $db->quoteName('language') . ')'
            . ' VALUES (' . $serverId . ", 1, '', " . $db->quote('*') . ')'
        )->execute();

        $mediaId                   = (int) $db->insertid();
        $this->createdMediaFiles[] = $mediaId;

        $db->setQuery(
            'INSERT INTO ' . $db->quoteName('#__bsms_playlist_items')
            . ' (' . $db->quoteName('playlist_id') . ', ' . $db->quoteName('mediafile_id') . ', '
            . $db->quoteName('remote_video_id') . ', ' . $db->quoteName('source') . ')'
            . ' VALUES (' . self::PLAYLIST . ', ' . $mediaId . ', ' . $db->quote('pos-' . $mediaId) . ", 'manual')"
        )->execute();

        $this->createdPlaylistRows[] = (int) $db->insertid();

        return [$serverId, $mediaId];
    }

    /**
     * The playlists a media file is in.
     *
     * @param   int  $mediaId  The media file ID
     *
     * @return  int[]  Playlist IDs
     *
     * @since   __DEPLOY_VERSION__
     */
    private function playlistsOf(int $mediaId): array
    {
        return array_map('intval', $this->db->setQuery(
            'SELECT ' . $this->db->quoteName('playlist_id') . ' FROM ' . $this->db->quoteName('#__bsms_playlist_items')
            . ' WHERE ' . $this->db->quoteName('mediafile_id') . ' = ' . $mediaId
        )->loadColumn());
    }

    /**
     * The data a save receives for the media file, without playlist_id.
     *
     * @param   int     $serverId  The media file's server
     * @param   int     $mediaId   The media file
     * @param   string  $filename  The media file's filename
     *
     * @return  array  The data to save
     *
     * @since   __DEPLOY_VERSION__
     */
    private function saveData(int $serverId, int $mediaId, string $filename = 'https://example.test/fixture.mp3'): array
    {
        return [
            'id'         => $mediaId,
            'study_id'   => 0,
            'server_id'  => $serverId,
            'podcast_id' => [],
            'published'  => 1,
            'access'     => 1,
            'language'   => '*',
            'params'     => ['filename' => $filename],
        ];
    }

    /**
     * A CwmmediafileModel built through the MVC factory, ignoring the request.
     *
     * @return  CwmmediafileModel  The model under test
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function createModel(): CwmmediafileModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        /** @var CwmmediafileModel $model */
        $model = $factory->createModel('Cwmmediafile', 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(CwmmediafileModel::class, $model);

        return $model;
    }
}
