<?php

/**
 * Integration tests for keeping a server's saved secrets across an untouched save.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmserverModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The edit form never prints a stored secret, so an untouched save submits
 * blanks for the add-on's secret params. Blanks keep what is stored; a typed
 * value replaces it.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmserverSecretsKeptTest extends IntegrationTestCase
{
    /**
     * The database.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The fixture server's ID.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $serverId = 0;

    /**
     * Skip without a test database. Otherwise open a transaction and insert a
     * YouTube server holding saved secrets.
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

        // The model reads the add-on XML from the installed component folder,
        // which the test harness does not have; seed its per-type cache.
        $this->resetStaticCache(
            CwmserverModel::class,
            'configCache',
            ['youtube' => simplexml_load_file(\dirname(__DIR__, 4) . '/admin/src/Addons/Servers/Youtube/youtube.xml')]
        );

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        $server = (object) [
            'server_name' => 'secrets fixture',
            'published'   => 1,
            'type'        => 'youtube',
            'params'      => json_encode(['api_key' => 'KEY-1', 'client_secret' => 'SECRET-1', 'channel_id' => 'UC1']),
            'media'       => '{}',
        ];
        $this->db->insertObject('#__bsms_servers', $server, 'id');
        $this->serverId = (int) $this->db->insertid();
    }

    /**
     * Roll back the fixture and empty the config cache.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->db->transactionRollback(true);
            $this->resetStaticCache(CwmserverModel::class, 'configCache', []);
        }

        parent::tearDown();
    }

    /**
     * Run the model's secret carry-forward on submitted data.
     *
     * @param   array  $data  The submitted form data.
     *
     * @return  array  The data after the carry-forward.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function carry(array $data): array
    {
        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase(Factory::getContainer()->get(DatabaseInterface::class));

        $model = $factory->createModel('Cwmserver', 'Administrator', ['ignore_request' => true]);

        return (new \ReflectionMethod(CwmserverModel::class, 'keepStoredSecrets'))->invoke($model, $data);
    }

    /**
     * Blank secrets are restored; non-secret params are left as submitted.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an untouched save keeps the saved secrets')]
    public function testUntouchedSaveKeepsSavedSecrets(): void
    {
        $out = $this->carry([
            'id'     => $this->serverId,
            'type'   => 'youtube',
            'params' => ['api_key' => '', 'client_secret' => '', 'channel_id' => ''],
        ]);

        $this->assertSame('KEY-1', $out['params']['api_key']);
        $this->assertSame('SECRET-1', $out['params']['client_secret']);
        $this->assertSame('', $out['params']['channel_id']);
    }

    /**
     * A typed value replaces the stored one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a typed secret replaces the saved one')]
    public function testTypedSecretReplacesSavedOne(): void
    {
        $out = $this->carry([
            'id'     => $this->serverId,
            'type'   => 'youtube',
            'params' => ['api_key' => 'KEY-2', 'client_secret' => ''],
        ]);

        $this->assertSame('KEY-2', $out['params']['api_key']);
        $this->assertSame('SECRET-1', $out['params']['client_secret']);
    }

    /**
     * A ticked Clear empties the stored secret; the marker is not kept.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a ticked Clear empties the saved secret')]
    public function testTickedClearEmptiesSecret(): void
    {
        $out = $this->carry([
            'id'     => $this->serverId,
            'type'   => 'youtube',
            'params' => ['api_key' => '', 'api_key_clear' => '1', 'client_secret' => ''],
        ]);

        $this->assertSame('', $out['params']['api_key']);
        $this->assertSame('SECRET-1', $out['params']['client_secret']);
        $this->assertArrayNotHasKey('api_key_clear', $out['params']);
    }

    /**
     * A typed value wins over a ticked Clear.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a typed secret wins over a ticked Clear')]
    public function testTypedSecretWinsOverClear(): void
    {
        $out = $this->carry([
            'id'     => $this->serverId,
            'type'   => 'youtube',
            'params' => ['api_key' => 'KEY-2', 'api_key_clear' => '1'],
        ]);

        $this->assertSame('KEY-2', $out['params']['api_key']);
        $this->assertArrayNotHasKey('api_key_clear', $out['params']);
    }

    /**
     * A Clear marker never survives, for a new server either.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a Clear marker never lands in the saved params')]
    public function testClearMarkerIsAlwaysStripped(): void
    {
        $out = $this->carry([
            'id'     => 0,
            'type'   => 'youtube',
            'params' => ['api_key' => '', 'api_key_clear' => '1', 'client_secret_clear' => '1'],
        ]);

        $this->assertSame(['api_key' => ''], $out['params']);
    }

    /**
     * Changing the server type does not carry the old type's values over.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a different server type keeps nothing from the stored one')]
    public function testDifferentTypeKeepsNothing(): void
    {
        $out = $this->carry([
            'id'     => $this->serverId,
            'type'   => 'vimeo',
            'params' => ['api_key' => ''],
        ]);

        $this->assertSame('', $out['params']['api_key']);
    }

    /**
     * A new server has nothing stored to keep.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a new server is left as submitted')]
    public function testNewServerIsLeftAsSubmitted(): void
    {
        $data = ['id' => 0, 'type' => 'youtube', 'params' => ['api_key' => '']];

        $this->assertSame($data, $this->carry($data));
    }
}
