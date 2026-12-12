<?php

/**
 * Integration tests for the Servers list's Connection column data.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmserversModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * The model reads each listed server's stored params and hands back only the
 * language keys of its filled-in credentials, keyed by server id.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmserversModel::class)]
class CwmserversConnectionBadgesTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private DatabaseDriver $db;

    /**
     * Begin a transaction so seeded servers roll back.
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

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart();
    }

    /**
     * Roll the seeded rows back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
        }

        parent::tearDown();
    }

    /**
     * Only a server with filled-in credentials gets an entry, holding the keys
     * its addon reports.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function onlyServersWithFilledInCredentialsGetBadges(): void
    {
        $youtube = $this->insertServer('youtube', json_encode(['api_key' => 'k', 'oauth_token' => ['access_token' => 't']]));
        $vimeo   = $this->insertServer('vimeo', json_encode(['access_token' => '']));
        $resi    = $this->insertServer('resi', json_encode(['client_id' => 'a']));
        $unknown = $this->insertServer('nosuchaddon', json_encode(['api_key' => 'k']));
        $broken  = $this->insertServer('wistia', 'not json');

        $badges = $this->model()->getConnectionBadges([
            (object) ['id' => $youtube, 'type' => 'YouTube'],
            (object) ['id' => $vimeo, 'type' => 'vimeo'],
            (object) ['id' => $resi, 'type' => 'resi'],
            (object) ['id' => $unknown, 'type' => 'nosuchaddon'],
            (object) ['id' => $broken, 'type' => 'wistia'],
        ]);

        $this->assertSame(
            [$youtube => ['JBS_SVR_CONNECTION_API_KEY', 'JBS_SVR_CONNECTION_OAUTH']],
            $badges,
            'A blank token, half of a credential pair, an unknown type and unreadable params all show nothing'
        );
    }

    /**
     * An empty page asks for nothing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function anEmptyPageGetsNoBadges(): void
    {
        $this->assertSame([], $this->model()->getConnectionBadges([]));
    }

    /**
     * The servers list model.
     *
     * @return  CwmserversModel  A model that ignores the request
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function model(): CwmserversModel
    {
        $container = Factory::getContainer();
        $factory   = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        return $factory->createModel('Cwmservers', 'Administrator', ['ignore_request' => true]);
    }

    /**
     * A published server of the given type with the given raw params.
     *
     * @param   string  $type    The server type.
     * @param   string  $params  The params column, as stored.
     *
     * @return  int  Server ID.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertServer(string $type, string $params): int
    {
        $row = (object) [
            'server_name' => 'Connection Badge Test ' . $type,
            'published'   => 1,
            'access'      => 1,
            'type'        => $type,
            'params'      => $params,
            'media'       => '{}',
        ];

        $this->db->insertObject('#__bsms_servers', $row);

        return (int) $this->db->insertid();
    }
}
