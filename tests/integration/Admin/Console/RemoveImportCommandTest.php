<?php

/**
 * Integration tests for the proclaim:import:remove console command.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Console;

use CWM\Component\Proclaim\Administrator\Console\RemoveImportCommand;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportmanifest;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportremover;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The command lists import sets, refuses an unknown tag, changes nothing on a
 * dry run, and on a real run releases what was kept so the site owns it.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(RemoveImportCommand::class)]
class RemoveImportCommandTest extends IntegrationTestCase
{
    /**
     * The database, with a transaction open for each test.
     *
     * @var    ?DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Skip without a test database; otherwise open a transaction.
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
     * Roll the transaction back.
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
     * A tag no other run uses.
     *
     * @return  string  The tag.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function tag(): string
    {
        return 'cwm2620-' . bin2hex(random_bytes(4));
    }

    /**
     * Insert a teacher with a unique name and record it under a tag.
     *
     * @param   string  $tag       The import tag.
     * @param   bool    $modified  Whether to mark it edited since import.
     *
     * @return  int  The teacher's id.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function seedTeacher(string $tag, bool $modified = false): int
    {
        $name = 'CWM2620 Teacher ' . bin2hex(random_bytes(4));
        $row  = (object) [
            'teachername' => $name,
            'alias'       => strtolower(str_replace(' ', '-', $name)),
            'language'    => '*',
            'address'     => '',
            'modified_by' => $modified ? 99 : 0,
        ];
        $this->db->insertObject('#__bsms_teachers', $row, 'id');
        Cwmimportmanifest::recordRow($tag, '#__bsms_teachers', (int) $row->id);

        return (int) $row->id;
    }

    /**
     * Insert an active user to run the command as.
     *
     * @return  int  The user's id.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function createUser(): int
    {
        $username = 'cwm2620user' . bin2hex(random_bytes(3));
        $row      = (object) [
            'name'         => $username,
            'username'     => $username,
            'email'        => $username . '@example.invalid',
            'password'     => '',
            'block'        => 0,
            'registerDate' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'params'       => '{}',
        ];
        $this->db->insertObject('#__users', $row, 'id');

        return (int) $row->id;
    }

    /**
     * The command, wired to the harness's console application.
     *
     * @param   Cwmimportremover  $remover  The remover it runs.
     *
     * @return  RemoveImportCommand  The command.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function newCommand(Cwmimportremover $remover): RemoveImportCommand
    {
        $command = new RemoveImportCommand($remover, $this->db);
        $command->setApplication(Factory::getApplication());

        return $command;
    }

    /**
     * With no tag, the command lists the recorded import sets.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testListsTheImportSets(): void
    {
        $tag = $this->tag();
        $this->seedTeacher($tag);

        $output = new BufferedOutput();
        $exit   = $this->newCommand(new Cwmimportremover())->execute(new ArrayInput([]), $output);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString($tag . '  (1 recorded', $output->fetch());
    }

    /**
     * A tag nothing is recorded under is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testRefusesAnUnknownTag(): void
    {
        $output = new BufferedOutput();
        $exit   = $this->newCommand(new Cwmimportremover())->execute(new ArrayInput(['tag' => $this->tag()]), $output);

        $this->assertSame(Command::INVALID, $exit);
        $this->assertStringContainsString('No import tagged', $output->fetch());
    }

    /**
     * A dry run prints the plan and leaves the row and its record in place.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testADryRunChangesNothing(): void
    {
        $tag       = $this->tag();
        $teacherId = $this->seedTeacher($tag);

        $output = new BufferedOutput();
        $exit   = $this->newCommand(new Cwmimportremover())->execute(new ArrayInput(['tag' => $tag, '--dry-run' => true]), $output);
        $text   = $output->fetch();

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('delete  #__bsms_teachers', $text);
        $this->assertStringContainsString('Dry run: nothing was changed.', $text);
        $this->assertTrue(Cwmimportmanifest::exists($tag));
        $this->assertSame(
            1,
            (int) $this->db->setQuery('SELECT COUNT(*) FROM #__bsms_teachers WHERE id = ' . $teacherId)->loadResult()
        );
    }

    /**
     * After a real run, a row kept because it was edited is released from the
     * import, so the set is gone and the site owns the row.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testAKeptRowIsReleasedToTheSite(): void
    {
        $tag       = $this->tag();
        $teacherId = $this->seedTeacher($tag, true);

        $output = new BufferedOutput();
        $exit   = $this->newCommand(new Cwmimportremover())->execute(
            new ArrayInput(['tag' => $tag, '--user' => (string) $this->createUser()]),
            $output
        );
        $text = $output->fetch();

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('keep    ', $text);
        $this->assertStringContainsString('1 kept item(s) are now the site\'s own', $text);
        $this->assertFalse(Cwmimportmanifest::exists($tag));
        $this->assertSame(
            1,
            (int) $this->db->setQuery('SELECT COUNT(*) FROM #__bsms_teachers WHERE id = ' . $teacherId)->loadResult()
        );
    }
}
