<?php

/**
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Console;

use CWM\Component\Proclaim\Administrator\Console\ImportCommand;
use CWM\Component\Proclaim\Administrator\Lib\Cwmcontentimporter;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Integration coverage for `proclaim:import` (#2188).
 *
 * The importer dependency is always a mock here — exercising the real
 * Cwmcontentimporter is CwmcontentimporterTest's job, and doing it again
 * from this class would need the same bootComponent()/content-plugin
 * environment that class already documents this harness cannot provide.
 * What this class actually needs to prove is the command's own logic:
 * argument/JSON handling, --user resolution against a real #__users table,
 * and turning an importer result (or exception) into the right exit code
 * and message — none of which needs a real Cwmcontentimporter.
 *
 * doExecute()'s identity/language loading is guarded on
 * `$app instanceof ConsoleApplication`, which this harness's bare
 * Joomla\Console\Application never satisfies (see CwmcontentimporterTest's
 * own docblock for why) — so that branch is simply never exercised here,
 * by design, rather than skipped.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(ImportCommand::class)]
class ImportCommandTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver|null
     *
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Skip without a test database. Otherwise open a transaction for the test's rows.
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
     * Roll back the test's rows, then reset the user-group caches, which the
     * rollback doesn't reach, so no later test sees a group that is gone.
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

        // The rollback undoes the row, not what testResolvesADefaultUserWhenNoneIsGiven's
        // own group-cache workaround already put in memory: without this,
        // UserGroupsHelper's singleton keeps pointing at a group id the
        // database no longer has, for every test that runs after this one
        // in the same process.
        self::resetGroupCaches();

        parent::tearDown();
    }

    /**
     * Discard UserGroupsHelper's singleton, which has no public reset, and call
     * Access::clearStatics().
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function resetGroupCaches(): void
    {
        $property = new \ReflectionProperty(\Joomla\CMS\Helper\UserGroupsHelper::class, 'instance');
        $property->setValue(null, null);
        Access::clearStatics();
    }

    /**
     * Insert a user account straight into the users table.
     *
     * @param   string  $username  The username, also used as the name and the email's local part.
     * @param   bool    $blocked   Whether the account is blocked.
     *
     * @return  int  The new user's id.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function createUser(string $username, bool $blocked = false): int
    {
        $row = (object) [
            'name'         => $username,
            'username'     => $username,
            'email'        => $username . '@example.invalid',
            'password'     => '',
            'block'        => $blocked ? 1 : 0,
            'registerDate' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'params'       => '{}',
        ];
        $this->db->insertObject('#__users', $row, 'id');

        return (int) $row->id;
    }

    /**
     * The path of the demo-import sample fixture's payload.
     *
     * @return  string  The payload file's path.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function fixturePayloadPath(): string
    {
        return \dirname(__DIR__, 3) . '/fixtures/demo-import-sample/payload.json';
    }

    /**
     * AbstractCommand::getApplication() throws if none was ever set — the
     * console-commands reference's own example command never calls it, but
     * this one does (to guard the CMS-only identity/language loading), so
     * the harness's own bare console application has to be wired in by hand.
     *
     * @param   Cwmcontentimporter  $importer  The importer the command runs.
     *
     * @return  ImportCommand  The command, wired to the harness's console application.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function newCommand(Cwmcontentimporter $importer): ImportCommand
    {
        $command = new ImportCommand($importer, $this->db);
        $command->setApplication(Factory::getApplication());

        return $command;
    }

    /**
     * A payload path that doesn't exist makes the command return INVALID and
     * print "Cannot read payload".
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testFailsCleanlyWhenPayloadPathIsUnreadable(): void
    {
        $command = $this->newCommand($this->createStub(Cwmcontentimporter::class));
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => '/does/not/exist.json', 'tag' => 'irrelevant']),
            $output
        );

        $this->assertSame(Command::INVALID, $exit);
        $this->assertStringContainsString('Cannot read payload', $output->fetch());
    }

    /**
     * A payload file that isn't valid JSON makes the command return INVALID and
     * print "not valid JSON".
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testFailsCleanlyOnInvalidJson(): void
    {
        $badFile = tempnam(sys_get_temp_dir(), 'proclaim-import-command-test-');
        file_put_contents($badFile, '{not valid json');

        try {
            $command = $this->newCommand($this->createStub(Cwmcontentimporter::class));
            $output  = new BufferedOutput();

            $exit = $command->execute(new ArrayInput(['payload' => $badFile, 'tag' => 't']), $output);

            $this->assertSame(Command::INVALID, $exit);
            $this->assertStringContainsString('not valid JSON', $output->fetch());
        } finally {
            @unlink($badFile);
        }
    }

    /**
     * A --user that names no existing user makes the command return INVALID and
     * print "No active user matches".
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testFailsCleanlyWhenNamedUserDoesNotExist(): void
    {
        $command = $this->newCommand($this->createStub(Cwmcontentimporter::class));
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => $this->fixturePayloadPath(), 'tag' => 't', '--user' => 'no-such-user-3948']),
            $output
        );

        $this->assertSame(Command::INVALID, $exit);
        $this->assertStringContainsString('No active user matches', $output->fetch());
    }

    /**
     * A --user that names a blocked account makes the command return INVALID.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \Exception
     */
    public function testFailsCleanlyWhenNamedUserIsBlocked(): void
    {
        $username = 'cwm2188blocked' . bin2hex(random_bytes(3));
        $this->createUser($username, blocked: true);

        $command = $this->newCommand($this->createStub(Cwmcontentimporter::class));
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => $this->fixturePayloadPath(), 'tag' => 't', '--user' => $username]),
            $output
        );

        $this->assertSame(Command::INVALID, $exit);
    }

    /**
     * A username passed as --user resolves to that user. The command prints the
     * user's id, calls the importer once with the tag, the payload as an array
     * and the payload's folder, and returns SUCCESS.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \Exception
     */
    public function testResolvesAnExplicitUserByUsernameAndCallsTheImporter(): void
    {
        $username = 'cwm2188user' . bin2hex(random_bytes(3));
        $userId   = $this->createUser($username);

        $importer = $this->createMock(Cwmcontentimporter::class);
        $importer->expects($this->once())
            ->method('import')
            ->with('my-tag', $this->isArray(), \dirname($this->fixturePayloadPath()))
            ->willReturn(['servers' => 0, 'teachers' => 1, 'series' => 0, 'locations' => 0, 'messages' => 0, 'mediafiles' => 0, 'files' => 0]);

        $command = $this->newCommand($importer);
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => $this->fixturePayloadPath(), 'tag' => 'my-tag', '--user' => $username]),
            $output
        );

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('user #' . $userId, $output->fetch());
    }

    /**
     * A user id passed as --user resolves to that user: the command prints that
     * id and returns SUCCESS.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \Exception
     */
    public function testResolvesAnExplicitUserById(): void
    {
        $userId = $this->createUser('cwm2188userid' . bin2hex(random_bytes(3)));

        $importer = $this->createStub(Cwmcontentimporter::class);
        $importer->method('import')->willReturn(['servers' => 0, 'teachers' => 0, 'series' => 0, 'locations' => 0, 'messages' => 0, 'mediafiles' => 0, 'files' => 0]);

        $command = $this->newCommand($importer);
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => $this->fixturePayloadPath(), 'tag' => 't', '--user' => (string) $userId]),
            $output
        );

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('user #' . $userId, $output->fetch());
    }

    /**
     * When the importer throws, the command returns FAILURE and prints the
     * exception's message.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \Exception
     */
    public function testPrintsTheErrorAndReturnsFailureWhenTheImporterThrows(): void
    {
        $userId = $this->createUser('cwm2188fail' . bin2hex(random_bytes(3)));

        $importer = $this->createStub(Cwmcontentimporter::class);
        $importer->method('import')->willThrowException(new \RuntimeException('boom'));

        $command = $this->newCommand($importer);
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => $this->fixturePayloadPath(), 'tag' => 't', '--user' => (string) $userId]),
            $output
        );

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('boom', $output->fetch());
    }

    /**
     * When the import succeeds, the command returns SUCCESS and prints each count
     * in the importer's summary.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \Exception
     */
    public function testPrintsTheSummaryOnSuccess(): void
    {
        $userId = $this->createUser('cwm2188summary' . bin2hex(random_bytes(3)));

        $importer = $this->createStub(Cwmcontentimporter::class);
        $importer->method('import')->willReturn(['servers' => 7, 'teachers' => 2, 'series' => 1, 'locations' => 6, 'messages' => 3, 'mediafiles' => 5, 'files' => 4]);

        $command = $this->newCommand($importer);
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => $this->fixturePayloadPath(), 'tag' => 't', '--user' => (string) $userId]),
            $output
        );

        $this->assertSame(Command::SUCCESS, $exit);
        $text = $output->fetch();
        $this->assertStringContainsString('7 server(s)', $text);
        $this->assertStringContainsString('2 teacher(s)', $text);
        $this->assertStringContainsString('1 series,', $text);
        $this->assertStringContainsString('6 location(s)', $text);
        $this->assertStringContainsString('3 message(s)', $text);
        $this->assertStringContainsString('5 media file(s)', $text);
        $this->assertStringContainsString('4 file(s)', $text);
    }

    /**
     * With no --user, resolution must find *some* active user carrying
     * core.admin — not asserted by id, since a shared dev database may
     * already have real Super Users with lower ids than the one created
     * here, and resolveDefaultSuperUser() deliberately picks the lowest id.
     * The point of this test is that the query runs and finds a candidate
     * at all, not which one.
     *
     * Cannot rely on the environment already having one: a disposable
     * database need not have one (caught live — this test originally assumed
     * ambient state and failed only in CI), so a group carrying core.admin
     * and a user in it are created here, self-contained.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \Exception
     */
    public function testResolvesADefaultUserWhenNoneIsGiven(): void
    {
        $this->ensureASuperAdminGroupExists();

        $importer = $this->createStub(Cwmcontentimporter::class);
        $importer->method('import')->willReturn(['servers' => 0, 'teachers' => 0, 'series' => 0, 'locations' => 0, 'messages' => 0, 'mediafiles' => 0, 'files' => 0]);

        $command = $this->newCommand($importer);
        $output  = new BufferedOutput();

        $exit = $command->execute(
            new ArrayInput(['payload' => $this->fixturePayloadPath(), 'tag' => 't']),
            $output
        );

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertMatchesRegularExpression('/user #\d+/', $output->fetch());
    }

    /**
     * Grants core.admin, on the root asset, to a freshly created group, then
     * puts a freshly created active user in it — everything inside this
     * test's own rolled-back transaction, so it never touches real ACL
     * state. It needs nothing in the database beyond the root asset.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function ensureASuperAdminGroupExists(): void
    {
        // Neither the root asset nor the root usergroup is safe to assume
        // id=1 for — this test originally did, and it broke CI's disposable
        // database even after the ambient-state fix, because parent_id = 0
        // is the only thing the nested set actually guarantees.
        $rootAssetId = (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__assets'))
                ->where($this->db->quoteName('parent_id') . ' = 0')
        )->loadResult();

        $rootGroupId = (int) ($this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__usergroups'))
                ->where($this->db->quoteName('parent_id') . ' = 0')
        )->loadResult() ?? 0);

        $group = (object) ['title' => 'cwm2188-test-supergroup', 'parent_id' => $rootGroupId, 'lft' => 0, 'rgt' => 0];
        $this->db->insertObject('#__usergroups', $group, 'id');
        $groupId = (int) $group->id;

        $rules = json_decode(
            (string) $this->db->setQuery(
                $this->db->createQuery()
                    ->select($this->db->quoteName('rules'))
                    ->from($this->db->quoteName('#__assets'))
                    ->where($this->db->quoteName('id') . ' = :id')
                    ->bind(':id', $rootAssetId, ParameterType::INTEGER)
            )->loadResult(),
            true
        ) ?: [];
        // Joomla's Rules parser expects 1/0/-1, matching every other value
        // already in this JSON — a PHP `true` encodes as the JSON literal
        // `true`, which Rules::mergeStatement() doesn't recognise as allow.
        $rules['core.admin'][(string) $groupId] = 1;
        $json                                   = json_encode($rules);

        $this->db->setQuery(
            $this->db->createQuery()
                ->update($this->db->quoteName('#__assets'))
                ->set($this->db->quoteName('rules') . ' = :rules')
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':rules', $json, ParameterType::STRING)
                ->bind(':id', $rootAssetId, ParameterType::INTEGER)
        )->execute();

        $userId = $this->createUser('cwm2188super' . bin2hex(random_bytes(3)));
        $map    = (object) ['user_id' => $userId, 'group_id' => $groupId];
        $this->db->insertObject('#__user_usergroup_map', $map);

        // Access::clearStatics() does not reach this: checkGroup() resolves
        // a group's path through UserGroupsHelper's OWN singleton, whose
        // total() caches the #__usergroups row count forever on first call
        // and never rechecks it. Once anything earlier in this same PHPUnit
        // process has touched user groups at all — extremely likely across
        // a suite this size — that singleton is already holding a stale
        // count, so its self-correcting "does the count still match"
        // refresh in getAll() never fires for a group inserted afterward.
        // UserGroupsHelper has no public reset, so force a fresh instance.
        self::resetGroupCaches();

        // Fail here, loudly, with the exact numbers, rather than downstream
        // in the command where "no active user matches" gives no way to
        // tell a setup bug in this helper from a real regression in
        // resolveDefaultSuperUser() itself.
        self::assertGreaterThan(0, $rootAssetId, 'Could not find a root asset (parent_id = 0).');
        self::assertTrue(
            Access::checkGroup($groupId, 'core.admin'),
            \sprintf(
                'Setup failed: group #%d does not carry core.admin on asset #%d after writing %s',
                $groupId,
                $rootAssetId,
                $json
            )
        );
    }
}
