<?php

/**
 * Integration tests for who may open a teacher page.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Site\Model;

use CWM\Component\Proclaim\Site\Model\CwmteacherModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A teacher page loads for a visitor only when the teacher is published and
 * inside the visitor's view levels; editors also see unpublished teachers.
 *
 * Runs against the real database inside a transaction that is rolled back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmteacherModel::class)]
class CwmteacherModelAccessTest extends IntegrationTestCase
{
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

        parent::tearDown();
    }

    /**
     * Insert a teacher.
     *
     * @param   int  $published  Published state.
     * @param   int  $access     View level.
     *
     * @return  int  The teacher's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function makeTeacher(int $published, int $access): int
    {
        $row = (object) [
            'teachername' => 'access fixture teacher',
            'alias'       => $this->uniqueAlias('teacher-access'),
            'published'   => $published,
            'access'      => $access,
            'address'     => '',
            'language'    => '*',
        ];
        $this->db->insertObject('#__bsms_teachers', $row, 'id');

        return (int) $this->db->insertid();
    }

    /**
     * Load a teacher as a visitor with the given levels and permissions.
     *
     * @param   int       $id        Teacher id.
     * @param   int[]     $levels    The visitor's view levels.
     * @param   string[]  $granted   Permissions the visitor holds.
     *
     * @return  mixed  What the model returns
     *
     * @since   __DEPLOY_VERSION__
     */
    private function load(int $id, array $levels, array $granted = []): mixed
    {
        $user = $this->createStub(User::class);
        $user->method('getAuthorisedViewLevels')->willReturn($levels);
        $user->method('authorise')->willReturnCallback(
            static fn (string $action): bool => \in_array($action, $granted, true)
        );

        $app = $this->createStub(CMSApplicationInterface::class);
        $app->method('getIdentity')->willReturn($user);
        $app->method('getInput')->willReturn(new Input(['id' => $id]));

        return $this->withApplication($app, static function () use ($id) {
            $model = new class () extends CwmteacherModel {
                /**
                 * Leave the state empty; the request is not under test.
                 *
                 * @return  void
                 *
                 * @since   __DEPLOY_VERSION__
                 */
                protected function populateState(): void
                {
                }
            };

            return $model->getItem($id);
        });
    }

    /**
     * An ordinary published public teacher loads for a guest.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('A published, public teacher loads for a guest')]
    public function testPublicTeacherLoads(): void
    {
        $this->assertNotEmpty($this->load($this->makeTeacher(1, 1), [1]));
    }

    /**
     * An unpublished teacher does not load for a guest.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('An unpublished teacher does not load for a guest')]
    public function testUnpublishedTeacherIsRefused(): void
    {
        $this->assertEmpty($this->load($this->makeTeacher(0, 1), [1]));
    }

    /**
     * A teacher in a level the guest lacks does not load.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('A teacher in a view level the visitor lacks does not load')]
    public function testRestrictedTeacherIsRefused(): void
    {
        $id = $this->makeTeacher(1, 2);

        $this->assertEmpty($this->load($id, [1]));
        $this->assertNotEmpty($this->load($id, [1, 2]));
    }

    /**
     * An editor sees an unpublished teacher.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('An editor can open an unpublished teacher')]
    public function testEditorSeesUnpublishedTeacher(): void
    {
        $this->assertNotEmpty($this->load($this->makeTeacher(0, 1), [1], ['core.edit']));
    }
}
