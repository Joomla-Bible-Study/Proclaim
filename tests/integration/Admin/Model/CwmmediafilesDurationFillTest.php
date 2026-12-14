<?php

/**
 * Integration tests for filling YouTube media files' missing durations.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Helper\CwmdurationHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmmediafilesModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * Only YouTube media files without a duration get one, only the three
 * duration keys change, and what couldn't be filled is reported by reason.
 *
 * Each test seeds rows inside a transaction it rolls back. YouTube is never
 * called: a model double answers for it. The shared test database already
 * holds YouTube files of its own, so counts are compared with a run made
 * before the test's rows were added, and the double answers only for the
 * test's servers, so nothing else is written.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmmediafilesModel::class)]
#[CoversClass(CwmdurationHelper::class)]
class CwmmediafilesDurationFillTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private DatabaseDriver $db;

    /**
     * The application identity setUp() replaced.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedIdentity = null;

    /**
     * Begin the transaction and keep the identity the tests replace.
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

        $this->db            = Factory::getContainer()->get(DatabaseDriver::class);
        $this->savedIdentity = Factory::getApplication()->getIdentity();
        $this->db->transactionStart();
    }

    /**
     * Roll the seeded rows back and restore the identity.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
            Factory::getApplication()->loadIdentity($this->savedIdentity);
        }

        parent::tearDown();
    }

    /**
     * Files without a duration are filled, every file showing the same video
     * included, and files with a duration, trashed files and files on another
     * kind of server are left alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function onlyYoutubeFilesWithoutADurationAreFilled(): void
    {
        $youtube  = $this->server('youtube');
        $local    = $this->server('local');
        $model    = $this->model($this->user(8), [$youtube => ['durations' => ['AAAAAAAAAAA' => 3723], 'asked' => ['AAAAAAAAAAA']]]);
        $before   = $model->fillMissingYoutubeDurations(PHP_INT_MAX);
        $first    = $this->media($youtube, 'https://www.youtube.com/watch?v=AAAAAAAAAAA');
        $second   = $this->media($youtube, 'https://youtu.be/AAAAAAAAAAA');
        $timed    = $this->media($youtube, 'https://youtu.be/AAAAAAAAAAA', ['media_minutes' => '10']);
        $trashed  = $this->media($youtube, 'https://youtu.be/AAAAAAAAAAA', [], -2);
        $other    = $this->media($local, 'https://youtu.be/AAAAAAAAAAA');
        $notVideo = $this->media($youtube, 'https://www.youtube.com/somechannel');

        $result = $model->fillMissingYoutubeDurations(PHP_INT_MAX);

        $this->assertSame(0, $before['filled'], 'The double answers for no other server, so nothing else is written');
        $this->assertSame(2, $result['filled']);
        $this->assertSame(3, $result['missing'] - $before['missing'], 'The two video files and the one naming no video');
        $this->assertSame(1, $result['noVideoId'] - $before['noVideoId']);
        $this->assertSame(['01', '02', '03'], $this->duration($first));
        $this->assertSame(['01', '02', '03'], $this->duration($second));
        $this->assertSame(['', '10', ''], $this->duration($timed));
        $this->assertSame(['', '', ''], $this->duration($trashed));
        $this->assertSame(['', '', ''], $this->duration($other));
        $this->assertSame(['', '', ''], $this->duration($notVideo));
        $this->assertSame('1', (new Registry($this->params($first)))->get('player'), 'Other params stay as they were');
        $this->assertTrue($model->cachesCleaned);
    }

    /**
     * A server with no API key, a video YouTube gave no duration for and a
     * video the quota left unasked are each reported, and none is filled. A
     * video id of digits only is reported like any other.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function whatCannotBeFilledIsReportedByReason(): void
    {
        $keyless     = $this->server('youtube');
        $youtube     = $this->server('youtube');
        $model       = $this->model($this->user(8), [
            $keyless => ['noKey' => true],
            $youtube => ['asked' => ['CCCCCCCCCCC', '12345678901'], 'quotaStopped' => true],
        ]);
        $before      = $model->fillMissingYoutubeDurations(PHP_INT_MAX);
        $noKey       = $this->media($keyless, 'https://youtu.be/BBBBBBBBBBB');
        $unavailable = $this->media($youtube, 'https://youtu.be/CCCCCCCCCCC');
        $digits      = $this->media($youtube, 'https://youtu.be/12345678901');
        $unasked     = $this->media($youtube, 'https://youtu.be/DDDDDDDDDDD');

        $result = $model->fillMissingYoutubeDurations(PHP_INT_MAX);

        $this->assertSame(0, $result['filled']);
        $this->assertSame(1, $result['noKey'] - $before['noKey']);
        $this->assertSame(2, $result['unavailable'] - $before['unavailable'], 'The digits-only video was asked about too');
        $this->assertSame(1, $result['remaining'] - $before['remaining'], 'The video the quota left unasked waits for another run');
        $this->assertTrue($result['quotaStopped']);
        $this->assertFalse($result['failed']);

        foreach ([$noKey, $unavailable, $digits, $unasked] as $media) {
            $this->assertSame(['', '', ''], $this->duration($media));
        }

        $this->assertFalse($model->cachesCleaned, 'Nothing was written, so no cache needs cleaning');
    }

    /**
     * A failed request to YouTube is reported, and its files wait for another
     * run.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aFailedRequestIsReported(): void
    {
        $youtube = $this->server('youtube');
        $model   = $this->model($this->user(8), [$youtube => ['failed' => 1]]);
        $before  = $model->fillMissingYoutubeDurations(PHP_INT_MAX);
        $media   = $this->media($youtube, 'https://youtu.be/HHHHHHHHHHH');

        $result = $model->fillMissingYoutubeDurations(PHP_INT_MAX);

        $this->assertFalse($before['failed'], 'No request is made for a server without files');
        $this->assertTrue($result['failed']);
        $this->assertSame(0, $result['filled']);
        $this->assertSame(1, $result['remaining'] - $before['remaining']);
        $this->assertSame(['', '', ''], $this->duration($media));
    }

    /**
     * A run looks at no more files than its limit, newest first, and counts
     * the rest as left for another run.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aRunStopsAtItsLimit(): void
    {
        $youtube = $this->server('youtube');
        $oldest  = $this->media($youtube, 'https://youtu.be/EEEEEEEEEEE');
        $middle  = $this->media($youtube, 'https://youtu.be/EEEEEEEEEEE');
        $newest  = $this->media($youtube, 'https://youtu.be/EEEEEEEEEEE');
        $model   = $this->model($this->user(8), [$youtube => ['durations' => ['EEEEEEEEEEE' => 90], 'asked' => ['EEEEEEEEEEE']]]);

        $result = $model->fillMissingYoutubeDurations(2);

        $this->assertSame(2, $result['filled']);
        $this->assertSame(['00', '01', '30'], $this->duration($newest));
        $this->assertSame(['00', '01', '30'], $this->duration($middle));
        $this->assertSame(['', '', ''], $this->duration($oldest), 'The oldest file waits for the next run');
        $this->assertGreaterThanOrEqual(1, $result['remaining'], 'At least the oldest file is left');
    }

    /**
     * A user who can't edit media files fills nothing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aUserWhoCantEditFillsNothing(): void
    {
        $youtube = $this->server('youtube');
        $media   = $this->media($youtube, 'https://youtu.be/FFFFFFFFFFF');
        $model   = $this->model($this->user(2), [$youtube => ['durations' => ['FFFFFFFFFFF' => 90], 'asked' => ['FFFFFFFFFFF']]]);

        $result = $model->fillMissingYoutubeDurations();

        $this->assertSame(0, $result['missing']);
        $this->assertSame(0, $result['filled']);
        $this->assertSame(['', '', ''], $this->duration($media));
    }

    /**
     * Filling writes the three duration keys only, keeps a duration set since
     * the caller looked, and writes nothing for a zero duration.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function fillingWritesOnlyTheDurationKeys(): void
    {
        $youtube = $this->server('youtube');
        $empty   = $this->media($youtube, 'https://youtu.be/GGGGGGGGGGG');
        $timed   = $this->media($youtube, 'https://youtu.be/GGGGGGGGGGG', ['media_seconds' => '07']);
        $before  = (new Registry($this->params($empty)))->toArray();

        $this->assertSame([], CwmdurationHelper::fill($this->db, [$empty], 0), 'A zero duration writes nothing');
        $this->assertSame([$empty], CwmdurationHelper::fill($this->db, [$empty, $timed, $empty], 125));

        $after = (new Registry($this->params($empty)))->toArray();

        $this->assertSame(['00', '02', '05'], $this->duration($empty));
        $this->assertSame(['', '', '07'], $this->duration($timed));
        $this->assertSame(
            array_diff_key($before, array_flip(['media_hours', 'media_minutes', 'media_seconds'])),
            array_diff_key($after, array_flip(['media_hours', 'media_minutes', 'media_seconds'])),
            'Every other param stays as it was'
        );
    }

    /**
     * The model under test, as the given user. YouTube's answers come from
     * the given map, and cache cleaning is recorded instead of done.
     *
     * @param   User   $user     The user to fill as.
     * @param   array  $answers  Per server id, the parts of fetchDurations()'s answer to give.
     *
     * @return  CwmmediafilesModel  The model, with a cachesCleaned flag
     *
     * @since   __DEPLOY_VERSION__
     */
    private function model(User $user, array $answers): CwmmediafilesModel
    {
        $model = new class (['ignore_request' => true], $answers) extends CwmmediafilesModel {
            /**
             * Whether the model asked to clean the caches.
             *
             * @var    bool
             * @since  __DEPLOY_VERSION__
             */
            public bool $cachesCleaned = false;

            /**
             * Keep YouTube's answers.
             *
             * @param   array  $config   The model configuration.
             * @param   array  $answers  Per server id, the parts of fetchDurations()'s answer to give.
             *
             * @since   __DEPLOY_VERSION__
             * @throws  \Exception
             */
            public function __construct(array $config, private readonly array $answers)
            {
                parent::__construct($config);
            }

            /**
             * Answer for YouTube from the map.
             *
             * @param   int       $serverId  The YouTube server.
             * @param   string[]  $videoIds  The video ids.
             *
             * @return  array  An answer shaped like fetchDurations()'s
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function fetchYoutubeDurations(int $serverId, array $videoIds): array
            {
                return ($this->answers[$serverId] ?? []) + ['durations' => [], 'asked' => [], 'noKey' => false, 'quotaStopped' => false, 'failed' => 0];
            }

            /**
             * Record the request instead of cleaning the site's caches.
             *
             * @return  void
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function cleanDurationCaches(): void
            {
                $this->cachesCleaned = true;
            }
        };

        $model->setDatabase($this->db);
        $model->setCurrentUser($user);

        return $model;
    }

    /**
     * A temporary user in the given group, made the application's identity.
     *
     * @param   int  $group  The user group: 8 for Super Users, 2 for Registered.
     *
     * @return  User  The loaded user
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function user(int $group): User
    {
        $email = 'duration-' . bin2hex(random_bytes(4)) . '@example.invalid';
        $row   = (object) [
            'name'         => 'Duration Test',
            'username'     => $email,
            'email'        => $email,
            'password'     => '',
            'block'        => 0,
            'sendEmail'    => 0,
            'registerDate' => '2026-01-01 00:00:00',
            'params'       => '',
        ];

        $this->db->insertObject('#__users', $row);

        $id  = (int) $this->db->insertid();
        $map = (object) ['user_id' => $id, 'group_id' => $group];

        $this->db->insertObject('#__user_usergroup_map', $map);

        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id);
        Factory::getApplication()->loadIdentity($user);

        return $user;
    }

    /**
     * A published server of the given type.
     *
     * @param   string  $type  The server type, such as youtube or local.
     *
     * @return  int  The server id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function server(string $type): int
    {
        $row = (object) [
            'server_name' => 'Duration Test ' . $type,
            'type'        => $type,
            'params'      => '{}',
            'media'       => '{}',
            'published'   => 1,
        ];

        $this->db->insertObject('#__bsms_servers', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A media file on a server.
     *
     * @param   int     $serverId   The server.
     * @param   string  $filename   The media's filename or URL.
     * @param   array   $duration   Duration parts to store, such as ['media_minutes' => '10'].
     * @param   int     $published  The state.
     *
     * @return  int  The media file id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function media(int $serverId, string $filename, array $duration = [], int $published = 1): int
    {
        $params = new Registry(['filename' => $filename, 'player' => '1'] + $duration);
        $row    = (object) [
            'server_id' => $serverId,
            'params'    => $params->toString(),
            'metadata'  => '{}',
            'published' => $published,
            'access'    => 1,
        ];

        $this->db->insertObject('#__bsms_mediafiles', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A media file's stored params.
     *
     * @param   int  $mediaId  The media file.
     *
     * @return  string  Its params JSON
     *
     * @since   __DEPLOY_VERSION__
     */
    private function params(int $mediaId): string
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('params'))
            ->from($this->db->quoteName('#__bsms_mediafiles'))
            ->where($this->db->quoteName('id') . ' = ' . $mediaId);

        return (string) $this->db->setQuery($query)->loadResult();
    }

    /**
     * A media file's stored duration parts.
     *
     * @param   int  $mediaId  The media file.
     *
     * @return  string[]  Its hours, minutes and seconds as stored, blank when unset
     *
     * @since   __DEPLOY_VERSION__
     */
    private function duration(int $mediaId): array
    {
        $params = new Registry($this->params($mediaId));

        return [
            (string) $params->get('media_hours', ''),
            (string) $params->get('media_minutes', ''),
            (string) $params->get('media_seconds', ''),
        ];
    }
}
