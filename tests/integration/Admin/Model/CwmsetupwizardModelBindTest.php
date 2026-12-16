<?php

/**
 * The setup wizard's default-creation loops build a bound COUNT before each
 * insert. Both bind the row type inside a foreach — the failure mode a source-
 * text test cannot see. These invoke the two private loops against the real DB
 * so a mis-bound placeholder throws instead of passing silently.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * @since 10.7.1
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Lib\Cwmimportmanifest;
use CWM\Component\Proclaim\Administrator\Model\CwmsetupwizardModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The setup wizard's default-creation loops bind the row type in each
 * existence check, and those checks execute against the real database.
 *
 * @since  10.7.0
 */
class CwmsetupwizardModelBindTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseInterface|null
     * @since  10.7.0
     */
    private ?DatabaseInterface $db = null;

    /**
     * Skip without a test database. Otherwise open a transaction, since both
     * methods insert when nothing exists yet.
     *
     * @return  void
     *
     * @since   10.7.0
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        // Both methods insert when nothing exists yet; roll it all back.
        $this->db->transactionStart(true);
    }

    /**
     * Roll back anything the wizard inserted.
     *
     * @return  void
     *
     * @since   10.7.0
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

        parent::tearDown();
    }

    /**
     * Neither method touches $this, so an unconstructed instance is enough to
     * reach the private loop.
     *
     * @param   string  $method  Private method name.
     * @param   mixed   ...$args Arguments.
     *
     * @return  mixed  Whatever the model method returns
     *
     * @since 10.7.0
     */
    private function invoke(string $method, ...$args): mixed
    {
        $model = (new \ReflectionClass(CwmsetupwizardModel::class))->newInstanceWithoutConstructor();
        $ref   = new \ReflectionMethod(CwmsetupwizardModel::class, $method);

        return $ref->invoke($model, ...$args);
    }

    /**
     * createDefaultServers()'s bound per-type existence check executes.
     *
     * @return  void
     *
     * @since   10.7.0
     */
    #[TestDox("createDefaultServers()'s bound per-type existence check executes")]
    public function testCreateDefaultServersBoundTypeCheckExecutes(): void
    {
        // A broken ':type' bind makes the COUNT query throw; a clean run
        // returns the array of created (or already-present, hence skipped)
        // servers.
        $created = $this->invoke('createDefaultServers', 'local', []);

        $this->assertIsArray($created);
    }

    /**
     * A server an import created, such as the demo content's, doesn't count as
     * the site's own: the wizard still creates a server of that type.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('createDefaultServers() creates the site its own server beside an imported one of the same type')]
    public function testCreateDefaultServersIgnoresAnImportedServer(): void
    {
        $db  = Factory::getContainer()->get(DatabaseInterface::class);
        $row = (object) [
            'server_name' => 'CWM2191 Imported Vimeo ' . bin2hex(random_bytes(4)),
            'type'        => 'vimeo',
            'params'      => '{}',
            'media'       => '{}',
            'published'   => 1,
        ];
        $db->insertObject('#__bsms_servers', $row, 'id');
        Cwmimportmanifest::recordRow('cwm2191-' . bin2hex(random_bytes(4)), '#__bsms_servers', (int) $db->insertid());

        $existing = (int) $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__bsms_servers'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('vimeo'))
        )->loadResult();

        if ($existing > 1) {
            $this->markTestSkipped('This database already has a Vimeo server of its own.');
        }

        $created = $this->invoke('createDefaultServers', 'vimeo', []);

        $this->assertContains('vimeo', array_column($created, 'type'));
    }

    /**
     * registerScheduledTasks()'s bound per-type existence check executes.
     *
     * @return  void
     *
     * @since   10.7.0
     */
    #[TestDox("registerScheduledTasks()'s bound per-type existence check executes")]
    public function testRegisterScheduledTasksBoundTypeCheckExecutes(): void
    {
        $created = $this->invoke('registerScheduledTasks', ['backup']);

        $this->assertIsArray($created);
    }
}
