<?php

/**
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Helper\CwmserverMigrationHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmcontentimporter;
use CWM\Component\Proclaim\Administrator\Lib\CwmimportConflictException;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportmanifest;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use Joomla\DI\ServiceProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration coverage for the additive, tracked importer (#2145, #2172, #2173).
 *
 * Runs inside a savepoint-based transaction (per the project's own lesson:
 * Table::store() commits a bare transactionStart(), so every write here would
 * otherwise leak into the dev database). File writes are NOT covered by that
 * rollback — importFiles() copies real bytes to disk — so tests that exercise
 * it capture the manifest's file paths before rollback and unlink them (and
 * the directories they created) in tearDown regardless of how the test ends.
 *
 * `bootComponent('com_proclaim')` falls back to a `LegacyComponent` in this
 * harness — JPATH_ROOT is this repository's own root (phpunit.xml), not a
 * real Joomla site, so the manifest-driven provider.php lookup finds nothing.
 * That stub cannot resolve namespaced models (see CwmactionlogFailOpenTest
 * for the same mechanism against a different helper). Wiring the real
 * provider by hand, the way core's ExtensionManagerTrait::loadExtension()
 * does, gives Cwmcontentimporter a working MVCFactory without that fallback.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(Cwmcontentimporter::class)]
#[CoversClass(Cwmimportmanifest::class)]
class CwmcontentimporterTest extends IntegrationTestCase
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
     * An MVC factory from the component's own service provider, which the importer
     * creates its models through.
     *
     * @var    MVCFactoryInterface|null
     *
     * @since  __DEPLOY_VERSION__
     */
    private ?MVCFactoryInterface $factory = null;

    /**
     * The application's user before setUp() replaced it, for tearDown() to restore.
     *
     * @var    mixed
     *
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedIdentity = null;

    /**
     * The import tags whose recorded files tearDown() deletes from disk.
     *
     * @var    string[]
     *
     * @since  __DEPLOY_VERSION__
     */
    private array $filesToClean = [];

    /**
     * Factory::$language before setUp() gave the language a tag.
     *
     * @var    mixed
     *
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousLanguage = null;

    /**
     * Whether setUp() gave the language a tag, for tearDown() to undo.
     *
     * @var    bool
     *
     * @since  __DEPLOY_VERSION__
     */
    private bool $languageForced = false;

    /**
     * Skip without a test database. Otherwise open a transaction, make a test user the
     * current one for the saves' created_by, build an MVC factory from the component's
     * own service provider, and give the language a tag: a topic the site lacks is looked
     * for under each topic's shown name, which reads it.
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

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        $this->previousLanguage = $this->silenceDateLanguageWarnings();
        $this->languageForced   = true;

        // prepareTable() (called from AdminModel::save()) reads getIdentity()
        // for created_by; the harness has no logged-in user by default.
        $app                 = Factory::getApplication();
        $this->savedIdentity = $app->getIdentity();

        $user           = new User();
        $user->id       = 42;
        $user->username = 'cwm2173';
        $app->loadIdentity($user);

        $container = Factory::getContainer()->createChild();

        /** @var ServiceProviderInterface $provider */
        $provider = require self::root() . '/admin/services/provider.php';
        $provider->register($container);

        $this->factory = $container->get(MVCFactoryInterface::class);
    }

    /**
     * Delete the files the manifest records under each tag in filesToClean, and any folders
     * under images/ that the deletions leave empty, then roll back the transaction and, when
     * setUp() saved a user or gave the language a tag, restore them.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            // Capture what was written to disk before the rollback erases the
            // manifest rows that record it.
            foreach ($this->filesToClean as $tag) {
                foreach (Cwmimportmanifest::filesForTag($tag) as $relative) {
                    $absolute = JPATH_ROOT . '/' . ltrim($relative, '/');

                    if (is_file($absolute)) {
                        @unlink($absolute);
                    }

                    // rmdir() only succeeds on an empty directory, so this
                    // removes exactly what importFiles() created via
                    // mkdir(..., true) and nothing pre-existing.
                    $dir = \dirname($absolute);

                    while (str_starts_with($dir, JPATH_ROOT . '/images/') && @rmdir($dir)) {
                        $dir = \dirname($dir);
                    }
                }
            }

            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection lost; nothing to roll back.
            }
        }

        if ($this->savedIdentity !== null) {
            Factory::getApplication()->loadIdentity($this->savedIdentity);
        }

        if ($this->languageForced) {
            Factory::$language = $this->previousLanguage;
        }

        parent::tearDown();
    }

    /**
     * The demo import sample: its decoded payload.json and the folder it sits in.
     *
     * @return  array{payload: array, dir: string}  The payload and the folder's path.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     */
    private function fixture(): array
    {
        $dir     = self::root() . '/tests/fixtures/demo-import-sample';
        $payload = json_decode((string) file_get_contents($dir . '/payload.json'), true, 512, \JSON_THROW_ON_ERROR);

        return ['payload' => $payload, 'dir' => $dir];
    }

    /**
     * The repository's root folder.
     *
     * @return  string  The root's absolute path.
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }

    /**
     * The fixture references a topic by text (`cwm2173-demo-topic-tag`) that
     * validate() must resolve to an existing id — insert it here rather than
     * depending on the seeded install data being present or unmodified.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function seedFixtureTopic(): void
    {
        $topic = (object) ['topic_text' => 'cwm2173-demo-topic-tag', 'published' => 1, 'language' => '*'];
        $this->db->insertObject('#__bsms_topics', $topic, 'id');
    }

    /**
     * AdminModel::save() dispatches onContentBeforeSave/onContentAfterSave,
     * which calls PluginHelper::importPlugin('content') — that resolves
     * every content plugin the connected site's #__extensions row lists as
     * enabled, by class. This bare PHPUnit harness's JPATH_ROOT is this
     * repository's own root (phpunit.xml), which has no plugins/content/*
     * files at all, so any plugin enabled on the real dev site this harness
     * happens to point at (contact, emailcloak, ...) fails to resolve.
     *
     * That is a gap in what this harness can exercise, not a defect in the
     * code under test — CwmteacherModel::save() et al. are pre-existing,
     * production code paths already exercised by real admin saves every
     * day. Skip rather than fail, and verify the full round trip on a real
     * site (the project's "live-test before done" rule) until the harness
     * itself is extended to cover full model saves.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function skipUnlessContentPluginsResolve(): void
    {
        try {
            PluginHelper::importPlugin('content');
        } catch (\Throwable) {
            $this->markTestSkipped(
                'This harness cannot resolve the dev site\'s enabled content plugins '
                . '(no plugins/content/* files under JPATH_ROOT) — verify on a real site instead.'
            );
        }
    }

    /**
     * Importing the demo sample creates one teacher, series and message, copies one image to
     * disk and records each in the manifest. The series and message point at the new teacher
     * and series ids, and the message gets at least one scripture reference, exactly one topic
     * and non-null params.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testImportsTeacherSeriesMessageAndFile(): void
    {
        $this->skipUnlessContentPluginsResolve();
        $this->seedFixtureTopic();

        $tag                  = 'cwm2173-test-' . bin2hex(random_bytes(4));
        $this->filesToClean[] = $tag;

        $fixture = $this->fixture();

        $summary = (new Cwmcontentimporter($this->factory))->import($tag, $fixture['payload'], $fixture['dir']);

        $this->assertSame(
            ['servers' => 0, 'teachers' => 1, 'series' => 1, 'locations' => 0, 'messages' => 1, 'mediafiles' => 0, 'files' => 1],
            $summary
        );

        $rows = Cwmimportmanifest::rowsForTag($tag);

        $this->assertCount(1, $rows['#__bsms_teachers'] ?? []);
        $this->assertCount(1, $rows['#__bsms_series'] ?? []);
        $this->assertCount(1, $rows['#__bsms_studies'] ?? []);

        $teacherId = $rows['#__bsms_teachers'][0];
        $serieId   = $rows['#__bsms_series'][0];
        $studyId   = $rows['#__bsms_studies'][0];

        // The series carries the remapped (not the fixture's own) teacher id.
        $serieTeacher = $this->scalar('#__bsms_series', 'teacher', 'id', $serieId);
        $this->assertSame($teacherId, (int) $serieTeacher);

        // The message carries the remapped series id.
        $studySeries = $this->scalar('#__bsms_studies', 'series_id', 'id', $studyId);
        $this->assertSame($serieId, (int) $studySeries);

        // The teacher junction was written with the remapped teacher id.
        $junctionTeacher = $this->scalar('#__bsms_study_teachers', 'teacher_id', 'study_id', $studyId);
        $this->assertSame($teacherId, (int) $junctionTeacher);

        // The scripture reference landed.
        $scriptureCount = $this->countRows('#__bsms_study_scriptures', 'study_id', $studyId);
        $this->assertGreaterThan(0, $scriptureCount);

        // The topic was matched, not re-created.
        $topicCount = $this->countRows('#__bsms_studytopics', 'study_id', $studyId);
        $this->assertSame(1, $topicCount);

        // Regression: CwmsermonModel::getItem() does
        // `(new Registry())->loadString($data->params)` unconditionally on the
        // site side, and Registry::loadString() requires a string — a NULL
        // params column (Table::bind() leaves it there when omitted) 500'd an
        // imported study's own detail page. Caught only by rendering that page
        // live; this assertion is the cheapest thing that would have caught it.
        $this->assertNotNull($this->scalar('#__bsms_studies', 'params', 'id', $studyId));

        $files = Cwmimportmanifest::filesForTag($tag);
        $this->assertSame(['images/biblestudy/teachers/cwm2173-demo-teacher.png'], $files);
        $this->assertFileExists(JPATH_ROOT . '/images/biblestudy/teachers/cwm2173-demo-teacher.png');
    }

    /**
     * A second import under the same tag throws a RuntimeException whose message contains
     * "already exists".
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRefusesASecondImportUnderTheSameTag(): void
    {
        $this->skipUnlessContentPluginsResolve();
        $this->seedFixtureTopic();

        $tag                  = 'cwm2173-test-' . bin2hex(random_bytes(4));
        $this->filesToClean[] = $tag;

        $fixture  = $this->fixture();
        $importer = new Cwmcontentimporter($this->factory);

        $importer->import($tag, $fixture['payload'], $fixture['dir']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/already exists/');

        $importer->import($tag, $fixture['payload'], $fixture['dir']);
    }

    /**
     * A payload with a section the importer doesn't recognize, here template code, is refused,
     * and nothing is recorded under its tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAnUnrecognisedSectionBeforeCreatingAnything(): void
    {
        $tag = 'cwm2173-test-' . bin2hex(random_bytes(4));

        $payload                      = $this->fixture()['payload'];
        $payload['bsms_templatecode'] = [['id' => 1, 'code' => '<?php echo "pwned"; ?>']];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/Unrecognised import section/', $e->getMessage());
        }

        // Validation runs before anything is created — a rejected import
        // must not leave the teacher it would otherwise have created behind.
        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A file destination that climbs out of the allowed image paths with ../ is refused,
     * nothing is recorded under the tag, and no file appears where it pointed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAFileDestinationOutsideTheAllowedImagePathsBeforeCreatingAnything(): void
    {
        $tag     = 'cwm2173-test-' . bin2hex(random_bytes(4));
        $fixture = $this->fixture();

        $payload          = $fixture['payload'];
        $payload['files'] = [
            ['source' => 'teacher-1.png', 'dest' => 'images/biblestudy/teachers/../../../administrator/evil.png'],
        ];
        unset($payload['messages'], $payload['series']);

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $fixture['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/outside the allowed image paths/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
        $this->assertFileDoesNotExist(JPATH_ROOT . '/administrator/evil.png');
    }

    /**
     * A file destination with a disallowed extension, .php, is refused, nothing is recorded
     * under the tag, and the file isn't written.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsADisallowedFileExtensionBeforeCreatingAnything(): void
    {
        $tag     = 'cwm2173-test-' . bin2hex(random_bytes(4));
        $fixture = $this->fixture();

        $payload          = $fixture['payload'];
        $payload['files'] = [
            ['source' => 'teacher-1.png', 'dest' => 'images/biblestudy/teachers/evil.php'],
        ];
        unset($payload['messages'], $payload['series']);

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $fixture['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/disallowed extension/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
        $this->assertFileDoesNotExist(JPATH_ROOT . '/images/biblestudy/teachers/evil.php');
    }

    /**
     * A file source that climbs out of the import package with ../ is refused as not found in
     * the package, and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAFileSourceOutsideTheImportPackageBeforeCreatingAnything(): void
    {
        $tag     = 'cwm2173-test-' . bin2hex(random_bytes(4));
        $fixture = $this->fixture();

        $payload          = $fixture['payload'];
        $payload['files'] = [
            ['source' => '../../../etc/passwd', 'dest' => 'images/biblestudy/teachers/evil.png'],
        ];
        unset($payload['messages'], $payload['series']);

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $fixture['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/was not found in the import package/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A message naming a topic the site doesn't have is refused, and nothing is recorded under
     * the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAnUnknownTopicBeforeCreatingAnything(): void
    {
        // Deliberately not seeding the fixture topic this time.
        $tag = 'cwm2173-test-' . bin2hex(random_bytes(4));

        $payload = $this->fixture()['payload'];
        unset($payload['files']);

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/does not exist on this site/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A teacher with the same name as one already on the site, though a different alias, is
     * refused, and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsANameCollisionBeforeCreatingAnything(): void
    {
        $this->seedFixtureTopic();

        $existing = (object) [
            'teachername' => 'CWM2173 Demo Teacher',
            'alias'       => 'cwm2173-collision',
            'language'    => '*',
            'address'     => '',
        ];
        $this->db->insertObject('#__bsms_teachers', $existing, 'id');

        $tag = 'cwm2173-test-' . bin2hex(random_bytes(4));

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $this->fixture()['payload'], $this->fixture()['dir']);
            $this->fail('Expected a CwmimportConflictException.');
        } catch (CwmimportConflictException $e) {
            $this->assertMatchesRegularExpression('/already exists on this site/', $e->getMessage());
            $this->assertSame(['teachers', 'title', 'CWM2173 Demo Teacher'], [$e->section, $e->field, $e->value]);
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A teacher whose alias is already taken on the site, though its name is
     * new, is refused as a conflict on the alias, and nothing is recorded.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAnAliasCollisionAsAConflict(): void
    {
        $this->seedFixtureTopic();

        $existing = (object) [
            'teachername' => 'CWM2613 Someone Else',
            'alias'       => 'cwm2173-demo-teacher',
            'language'    => '*',
            'address'     => '',
        ];
        $this->db->insertObject('#__bsms_teachers', $existing, 'id');

        $tag = 'cwm2613-test-' . bin2hex(random_bytes(4));

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $this->fixture()['payload'], $this->fixture()['dir']);
            $this->fail('Expected a CwmimportConflictException.');
        } catch (CwmimportConflictException $e) {
            $this->assertSame(['teachers', 'alias', 'cwm2173-demo-teacher'], [$e->section, $e->field, $e->value]);
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A file the import would place where a file already exists is refused as
     * a conflict on its destination, and the existing file is left as it was.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAnExistingFileDestinationAsAConflict(): void
    {
        $this->seedFixtureTopic();

        $dest = 'images/biblestudy/teachers/cwm2173-demo-teacher.png';
        $path = JPATH_ROOT . '/' . $dest;
        $made = !is_dir(\dirname($path)) && mkdir(\dirname($path), 0755, true);

        file_put_contents($path, 'not the import');

        $tag = 'cwm2613-test-' . bin2hex(random_bytes(4));

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $this->fixture()['payload'], $this->fixture()['dir']);
            $this->fail('Expected a CwmimportConflictException.');
        } catch (CwmimportConflictException $e) {
            $this->assertSame(['files', 'dest', $dest], [$e->section, $e->field, $e->value]);
            $this->assertSame('not the import', file_get_contents($path));
        } finally {
            @unlink($path);

            if ($made) {
                @rmdir(\dirname($path));
            }
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A malformed import tag, with capitals, spaces and a "!", throws an
     * InvalidArgumentException.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRejectsAnInvalidTag(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Cwmcontentimporter($this->factory))->import('Not A Valid Tag!', [], sys_get_temp_dir());
    }

    /**
     * A teacher alias with capitals, spaces and a "!" is refused for not matching the alias
     * pattern, and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     * @throws  \Random\RandomException
     */
    public function testRejectsAnInvalidAliasBeforeCreatingAnything(): void
    {
        $payload = $this->fixture()['payload'];
        unset($payload['series'], $payload['messages'], $payload['files']);
        $payload['teachers'][0]['alias'] = 'Not A Valid Alias!';

        $tag = 'cwm2173-test-' . bin2hex(random_bytes(4));

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/must match/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Two file entries with the same destination are refused, nothing is recorded under the
     * tag, and the file isn't written.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     * @throws  \Random\RandomException
     */
    public function testRejectsTwoFilesClaimingTheSameDestination(): void
    {
        $fixture = $this->fixture();
        $payload = $fixture['payload'];
        unset($payload['messages'], $payload['series']);
        $payload['files'] = [
            ['source' => 'teacher-1.png', 'dest' => 'images/biblestudy/teachers/cwm2173-dupe.png'],
            ['source' => 'teacher-1.png', 'dest' => 'images/biblestudy/teachers/cwm2173-dupe.png'],
        ];

        $tag = 'cwm2173-test-' . bin2hex(random_bytes(4));

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $fixture['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/claimed by more than one entry/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
        $this->assertFileDoesNotExist(JPATH_ROOT . '/images/biblestudy/teachers/cwm2173-dupe.png');
    }

    /**
     * A destination extension that differs from the source's, .png copied to .gif, is refused
     * even though .gif is itself allowed, and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     * @throws  \Random\RandomException
     */
    public function testRejectsAMismatchedFileExtension(): void
    {
        $fixture = $this->fixture();
        $payload = $fixture['payload'];
        unset($payload['messages'], $payload['series']);
        // teacher-1.png is a real PNG; claiming it as a .gif destination must
        // be refused even though .gif is itself an allowed extension.
        $payload['files'] = [
            ['source' => 'teacher-1.png', 'dest' => 'images/biblestudy/teachers/cwm2173-mismatch.gif'],
        ];

        $tag = 'cwm2173-test-' . bin2hex(random_bytes(4));

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $fixture['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/does not match source extension/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * The regression test for the manifest gap live-testing found: a row
     * created by Table::store() but never recorded because AdminModel::save()
     * subsequently reported failure (or threw) — exactly what happens when a
     * content plugin fails after the row itself is already written. Needs no
     * plugin dispatch and no full app boot: a stub model's save() does the
     * insert directly and throws, standing in for that shape of failure.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testAnOrphanedRowIsStillRecordedInTheManifestWhenSaveFails(): void
    {
        $tag = 'cwm2173-test-' . bin2hex(random_bytes(4));

        $model = $this->createStub(AdminModel::class);
        $model->method('save')->willReturnCallback(function () {
            $teacher = (object) [
                'teachername' => 'CWM2173 Orphan Teacher',
                'alias'       => 'cwm2173-orphan-teacher',
                'language'    => '*',
                'address'     => '',
            ];
            $this->db->insertObject('#__bsms_teachers', $teacher, 'id');

            throw new \RuntimeException('simulated after-save plugin failure');
        });

        $factory = $this->createStub(MVCFactoryInterface::class);
        $factory->method('createModel')->willReturn($model);

        $payload = [
            'teachers' => [[
                'id'          => 1,
                'teachername' => 'CWM2173 Orphan Teacher',
                'alias'       => 'cwm2173-orphan-teacher',
            ]],
        ];

        try {
            (new Cwmcontentimporter($factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected the simulated save failure to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated after-save plugin failure', $e->getMessage());
        }

        $alias     = 'cwm2173-orphan-teacher';
        $teacherId = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__bsms_teachers'))
                ->where($this->db->quoteName('alias') . ' = :alias')
                ->bind(':alias', $alias, ParameterType::STRING)
        )->loadResult();

        $this->assertNotNull($teacherId, 'The stub save() must have inserted the row.');

        $rows = Cwmimportmanifest::rowsForTag($tag);

        $this->assertContains(
            (int) $teacherId,
            $rows['#__bsms_teachers'] ?? [],
            'The row Table::store() wrote must still be recorded even though save() reported failure.'
        );
    }

    /**
     * A servers section holding one server: source id 1, a unique name, and
     * the given type.
     *
     * @param   string  $type  The server's type.
     *
     * @return  array  A list holding that one `servers[]` entry.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function fixtureServers(string $type = 'direct'): array
    {
        return [['id' => 1, 'server_name' => 'CWM2191 Test Server ' . bin2hex(random_bytes(4)), 'type' => $type]];
    }

    /**
     * A messages section holding one message: source id 1, a unique title and alias, and an
     * explicit study date.
     *
     * @return  array  A list holding that one `messages[]` entry.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function fixtureMessageOnly(): array
    {
        $suffix = bin2hex(random_bytes(4));

        return [[
            'id'         => 1,
            'studytitle' => 'CWM2187 Media Fixture Message ' . $suffix,
            'alias'      => 'cwm2187-media-fixture-' . $suffix,
            // Explicit, so importMessage() never falls back to Factory::getDate() —
            // that touches the language system, which this bare harness cannot
            // fully resolve (see the class docblock).
            'studydate' => '2026-01-01 00:00:00',
        ]];
    }

    /**
     * A server entry becomes a server of its type with no params, published,
     * recorded in the manifest, and left out of the servers a legacy
     * migration or the setup wizard would reuse.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testImportsAServerWithNoParams(): void
    {
        $this->skipUnlessContentPluginsResolve();

        $tag    = 'cwm2191-test-' . bin2hex(random_bytes(4));
        $server = $this->fixtureServers('direct')[0];

        $summary = (new Cwmcontentimporter($this->factory))->import($tag, ['servers' => [$server]], $this->fixture()['dir']);

        $this->assertSame(1, $summary['servers']);

        $ids = Cwmimportmanifest::rowsForTag($tag)['#__bsms_servers'] ?? [];
        $this->assertCount(1, $ids);

        $row = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['server_name', 'type', 'published', 'params', 'modified_by']))
                ->from($this->db->quoteName('#__bsms_servers'))
                ->where($this->db->quoteName('id') . ' = ' . (int) $ids[0])
        )->loadAssoc();

        $this->assertSame($server['server_name'], $row['server_name']);
        $this->assertSame('direct', trim($row['type']));
        $this->assertSame(1, (int) $row['published']);
        $this->assertSame([], json_decode((string) $row['params'] ?: '{}', true));
        $this->assertSame(0, (int) $row['modified_by']);

        $reusable = CwmserverMigrationHelper::getExistingServersByType()['direct'] ?? [];
        $this->assertNotContains((int) $ids[0], array_column($reusable, 'id'));
    }

    /**
     * A media file whose study_id matches no message in the payload is refused, and nothing is
     * recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileWithAnUnknownStudyId(): void
    {
        $tag     = 'cwm2187-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 999,
                'server_id' => 1,
                'params'    => ['filename' => 'test.mp3', 'size' => 5000, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/does not match any messages\[].id/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A media file whose server_id matches no server in the payload is refused,
     * and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileWhoseServerIdMatchesNoServer(): void
    {
        $tag     = 'cwm2191-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 1,
                'server_id' => 5,
                'params'    => ['filename' => 'test.mp3', 'size' => 5000, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/server_id 5 does not match any servers\[]\.id/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A media file that names a server the way earlier payloads did, by the
     * name of one already on the site, is refused: an import brings its own.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileNamingASiteServer(): void
    {
        $tag     = 'cwm2191-test-' . bin2hex(random_bytes(4));
        $payload = [
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'    => 1,
                'server_name' => 'Legacy YouTube',
                'params'      => ['filename' => 'test.mp3', 'size' => 5000, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/mediafiles\[0]\.server_id must be an integer/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Server entries an import refuses, with the message that names why.
     *
     * @return  array<string, array{array<string, mixed>, string}>  The entry, a pattern for the message
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function badServers(): array
    {
        return [
            'a legacy server'    => [['type' => 'legacy'], '/servers\[0]\.type must be one of: youtube, direct/'],
            'a local server'     => [['type' => 'local'], '/servers\[0]\.type must be one of: youtube, direct/'],
            'no type'            => [['type' => null], '/servers\[0]\.type must be one of/'],
            'params given'       => [['params' => ['api_key' => 'x']], '/servers\[0] has unrecognised key\(s\): params/'],
            'no id'              => [['id' => 0], '/servers\[0] is missing a positive integer id/'],
            'markup in the name' => [['server_name' => 'Demo <b>YouTube</b>'], '/servers\[0]\.server_name must be non-empty plain text/'],
            'a script-like name' => [['server_name' => 'Demo onload=x'], '/servers\[0]\.server_name must be non-empty plain text/'],
            'an empty name'      => [['server_name' => ''], '/servers\[0]\.server_name must be non-empty plain text/'],
            'a name too long'    => [['server_name' => str_repeat('a', 251)], '/servers\[0]\.server_name must be non-empty plain text/'],
        ];
    }

    /**
     * A server entry that isn't a YouTube or Direct server with a plain-text
     * name and nothing else is refused, and nothing is recorded under the tag.
     *
     * @param   array<string, mixed>  $change   What differs from a valid entry
     * @param   string                $pattern  A pattern the refusal's message matches
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    #[DataProvider('badServers')]
    public function testRejectsABadServer(array $change, string $pattern): void
    {
        $tag     = 'cwm2191-test-' . bin2hex(random_bytes(4));
        $payload = ['servers' => [array_merge($this->fixtureServers()[0], $change)]];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Two servers in one payload with the same name are refused, and nothing is
     * recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsTwoServersWithTheSameName(): void
    {
        $tag    = 'cwm2191-test-' . bin2hex(random_bytes(4));
        $server = $this->fixtureServers()[0];

        try {
            (new Cwmcontentimporter($this->factory))->import(
                $tag,
                ['servers' => [$server, ['id' => 2] + $server]],
                $this->fixture()['dir']
            );
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/servers\[1] reuses server_name/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A server named like one already on the site is refused as a conflict,
     * and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAServerNamedLikeOneOnTheSite(): void
    {
        $server = $this->fixtureServers()[0];
        $row    = (object) [
            'server_name' => $server['server_name'],
            'type'        => 'direct',
            'params'      => '{}',
            'media'       => '{}',
            'published'   => 1,
            'access'      => 1,
        ];
        $this->db->insertObject('#__bsms_servers', $row, 'id');

        $tag = 'cwm2191-test-' . bin2hex(random_bytes(4));

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, ['servers' => [$server]], $this->fixture()['dir']);
            $this->fail('Expected a CwmimportConflictException.');
        } catch (CwmimportConflictException $e) {
            $this->assertSame(['servers', 'title', $server['server_name']], [$e->section, $e->field, $e->value]);
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Media file params with a key the importer doesn't recognize, docMan_id, are refused, and
     * nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileParamsWithAnUnrecognisedKey(): void
    {
        $tag     = 'cwm2187-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 1,
                'server_id' => 1,
                'params'    => [
                    'filename'      => 'test.mp3',
                    'size'          => 5000,
                    'mime_type'     => 'audio/mpeg',
                    'media_minutes' => 5,
                    'docMan_id'     => '999',
                ],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/unrecognised key\(s\): docMan_id/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A media file naming a podcast id the site doesn't have is refused, and nothing is recorded
     * under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileReferencingAnUnknownPodcast(): void
    {
        $tag     = 'cwm2187-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'   => 1,
                'server_id'  => 1,
                'podcast_id' => [999999],
                'params'     => ['filename' => 'test.mp3', 'size' => 5000, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/references podcast #999999, which does not exist/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Media file params that include create_live_broadcast are refused, and nothing is recorded
     * under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileParamsWithACreateLiveBroadcastKey(): void
    {
        $tag     = 'cwm2187-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 1,
                'server_id' => 1,
                'params'    => [
                    'filename'              => 'test.mp3',
                    'size'                  => 5000,
                    'mime_type'             => 'audio/mpeg',
                    'media_minutes'         => 5,
                    'create_live_broadcast' => 1,
                ],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/must not include "create_live_broadcast"/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Media file params with a live_ key, here live_privacy, are refused, and nothing is
     * recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileParamsWithALivePrefixedKey(): void
    {
        $tag     = 'cwm2187-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 1,
                'server_id' => 1,
                'params'    => [
                    'filename'      => 'test.mp3',
                    'size'          => 5000,
                    'mime_type'     => 'audio/mpeg',
                    'media_minutes' => 5,
                    'live_privacy'  => 'unlisted',
                ],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/must not include "live_privacy"/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Credit params an import refuses, with the message that names why.
     *
     * @return  array<string, array{array<string, mixed>, string}>  The credit params, a pattern for the message
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function badCredits(): array
    {
        return [
            'markup in the text'      => [['credit' => 'Band <b>live</b>'], '/params\.credit must be non-empty plain text/'],
            'surrounding spaces'      => [['credit' => ' Band '], '/params\.credit must be non-empty plain text/'],
            'empty text'              => [['credit' => ''], '/params\.credit must be non-empty plain text/'],
            'text too long'           => [['credit' => str_repeat('a', 256)], '/params\.credit must be non-empty plain text/'],
            'text not a string'       => [['credit' => ['Band']], '/params\.credit must be non-empty plain text/'],
            'a link without the text' => [['credit_url' => 'https://example.org'], '/params\.credit_url needs a credit/'],
            'an http link'            => [['credit' => 'Band', 'credit_url' => 'http://example.org'], '/params\.credit_url must be an https URL/'],
            'a javascript link'       => [['credit' => 'Band', 'credit_url' => 'javascript:alert(1)'], '/params\.credit_url must be an https URL/'],
        ];
    }

    /**
     * A media file's credit that isn't plain text, or a credit link that isn't https,
     * is refused, and nothing is recorded under the tag.
     *
     * @param   array<string, mixed>  $credit   The credit params
     * @param   string                $pattern  A pattern the refusal's message matches
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    #[DataProvider('badCredits')]
    public function testRejectsABadMediaCredit(array $credit, string $pattern): void
    {
        $tag     = 'cwm-credit-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 1,
                'server_id' => 1,
                'params'    => ['filename' => 'test.mp3', 'size' => 5000, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5] + $credit,
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A plain-text credit with an https link passes. The first media file carries
     * one, and the import goes on to refuse the second file for its unknown
     * podcast, which is checked only after the first file's params pass.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testAcceptsAPlainTextCreditWithAnHttpsLink(): void
    {
        $tag     = 'cwm-credit-test-' . bin2hex(random_bytes(4));
        $media   = ['filename' => 'test.mp3', 'size' => 5000, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5];
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [
                [
                    'study_id'  => 1,
                    'server_id' => 1,
                    'params'    => $media + [
                        'credit'     => 'Video courtesy of Jesus Film Project®',
                        'credit_url' => 'https://www.jesusfilm.org',
                    ],
                ],
                [
                    'study_id'   => 1,
                    'server_id'  => 1,
                    'podcast_id' => [999999],
                    'params'     => $media,
                ],
            ],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/mediafiles\[1\].*podcast #999999/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Images an import refuses: anything but the dest of one of its own files.
     *
     * @return  array<string, array{string, mixed}>  The section given the image, the image
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function badImages(): array
    {
        return [
            'a teacher image no file places' => ['teachers', 'images/biblestudy/teachers/somewhere-else.png'],
            'a series image no file places'  => ['series', 'images/biblestudy/series/somewhere-else.png'],
            'a message image no file places' => ['messages', 'images/biblestudy/studies/somewhere-else.png'],
            'a file source, not its dest'    => ['teachers', 'teacher-1.png'],
            'an image that is not a string'  => ['teachers', ['images/biblestudy/teachers/cwm2173-demo-teacher.png']],
        ];
    }

    /**
     * A teacher, series or message image that isn't the dest of one of the
     * payload's files is refused before anything is created or copied.
     *
     * @param   string  $section  The section whose first entry gets the image.
     * @param   mixed   $image    The image.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    #[DataProvider('badImages')]
    public function testRejectsAnImageThePayloadDoesNotPlace(string $section, mixed $image): void
    {
        $this->seedFixtureTopic();

        $tag     = 'cwm-image-test-' . bin2hex(random_bytes(4));
        $fixture = $this->fixture();
        $payload = $fixture['payload'];

        $payload[$section][0]['image'] = $image;

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $fixture['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/^' . $section . '\[0\]\.image must be the dest of one of this payload\'s files\[\]\./',
                $e->getMessage()
            );
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
        $this->assertFileDoesNotExist(JPATH_ROOT . '/' . $payload['files'][0]['dest']);
    }

    /**
     * Media file params with a size under 1000, which would leave the save to detect metadata
     * remotely, are refused, and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMediaFileParamsThatWouldTriggerRemoteMetadataDetection(): void
    {
        $tag     = 'cwm2187-test-' . bin2hex(random_bytes(4));
        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 1,
                'server_id' => 1,
                // size is well under the 1000 floor CWMAddon::needsDetection()
                // requires to consider it "already known".
                'params' => ['filename' => 'test.mp3', 'size' => 10, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5],
            ]],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/params\.size must be an integer of at least 1000/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * The mediafiles equivalent of
     * testAnOrphanedRowIsStillRecordedInTheManifestWhenSaveFails() —
     * `#__bsms_mediafiles` has no `alias` column, so recovery here is
     * exercised via Cwmcontentimporter::recordOrphanedMediaFiles()'s
     * study_id lookup instead. Two different stub models are needed (one per
     * `createModel()` call) because, unlike the teacher-only fixture above,
     * a real study source-id => target-id mapping is required for
     * `mediafiles[].study_id` to resolve at all.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testAnOrphanedMediaFileRowIsStillRecordedInTheManifestWhenSaveFails(): void
    {
        $tag = 'cwm2187-test-' . bin2hex(random_bytes(4));

        $messageModel = $this->createStub(AdminModel::class);
        $messageModel->method('save')->willReturn(true);
        $messageModel->method('getName')->willReturn('cwmmessage');
        $messageModel->method('getState')->willReturn(9001);

        $mediaModel = $this->createStub(AdminModel::class);
        $mediaModel->method('save')->willReturnCallback(function () {
            $mediafile = (object) [
                'study_id' => 9001,
                'metadata' => '{}',
                'language' => '*',
            ];
            $this->db->insertObject('#__bsms_mediafiles', $mediafile, 'id');

            throw new \RuntimeException('simulated after-save plugin failure');
        });

        $factory = $this->createStub(MVCFactoryInterface::class);
        $factory->method('createModel')->willReturnCallback(
            fn (string $name) => $name === 'Cwmmediafile' ? $mediaModel : $messageModel
        );

        $payload = [
            'servers'    => $this->fixtureServers(),
            'messages'   => $this->fixtureMessageOnly(),
            'mediafiles' => [[
                'study_id'  => 1,
                'server_id' => 1,
                'params'    => ['filename' => 'test.mp3', 'size' => 5000, 'mime_type' => 'audio/mpeg', 'media_minutes' => 5],
            ]],
        ];

        try {
            (new Cwmcontentimporter($factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected the simulated save failure to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated after-save plugin failure', $e->getMessage());
        }

        $mediaId = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__bsms_mediafiles'))
                ->where($this->db->quoteName('study_id') . ' = 9001')
        )->loadResult();

        $this->assertNotNull($mediaId, 'The stub save() must have inserted the row.');

        $rows = Cwmimportmanifest::rowsForTag($tag);

        $this->assertContains(
            (int) $mediaId,
            $rows['#__bsms_mediafiles'] ?? [],
            'The row Table::store() wrote must still be recorded even though save() reported failure.'
        );
    }

    /**
     * A location without location_text is refused, and nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsALocationMissingLocationText(): void
    {
        $tag     = 'cwm2196-test-' . bin2hex(random_bytes(4));
        $payload = ['locations' => [['id' => 1]]];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/is missing location_text/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * Two locations in one payload with the same location_text are refused, and nothing is
     * recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsALocationThatReusesLocationTextWithinThePayload(): void
    {
        $tag     = 'cwm2196-test-' . bin2hex(random_bytes(4));
        $payload = [
            'locations' => [
                ['id' => 1, 'location_text' => 'Duplicate Campus'],
                ['id' => 2, 'location_text' => 'Duplicate Campus'],
            ],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/reuses location_text/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A location whose location_text matches a location already on the site is refused, and
     * nothing is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsALocationThatCollidesWithAnExistingSiteLocation(): void
    {
        $locationText = 'cwm2196-existing-' . bin2hex(random_bytes(4));
        $existing     = (object) [
            'location_text' => $locationText,
            'language'      => '*',
            'sortname1'     => '',
            'sortname2'     => '',
            'sortname3'     => '',
            'params'        => '',
            'metakey'       => '',
            'metadesc'      => '',
            'metadata'      => '',
            'xreference'    => '',
        ];
        $this->db->insertObject('#__bsms_locations', $existing, 'id');

        $tag     = 'cwm2196-test-' . bin2hex(random_bytes(4));
        $payload = ['locations' => [['id' => 1, 'location_text' => $locationText]]];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a CwmimportConflictException.');
        } catch (CwmimportConflictException $e) {
            $this->assertMatchesRegularExpression('/already exists on this site/', $e->getMessage());
            $this->assertSame(['locations', 'title', $locationText], [$e->section, $e->field, $e->value]);
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * A message whose location_id matches no location in the payload is refused, and nothing
     * is recorded under the tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testRejectsAMessageLocationIdThatDoesNotMatchAnyLocation(): void
    {
        $tag             = 'cwm2196-test-' . bin2hex(random_bytes(4));
        [$messageOnly]   = $this->fixtureMessageOnly();
        $payload         = [
            'messages' => [array_merge($messageOnly, ['location_id' => 999])],
        ];

        try {
            (new Cwmcontentimporter($this->factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/location_id 999 does not match any locations\[].id/', $e->getMessage());
        }

        $this->assertFalse(Cwmimportmanifest::exists($tag));
    }

    /**
     * The mirror of testAnOrphanedRowIsStillRecordedInTheManifestWhenSaveFails()
     * for the one other entity with no `alias` column — `location_text` is the
     * lookup key here instead, per Cwmcontentimporter::importLocation().
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     * @throws  \JsonException
     */
    public function testAnOrphanedLocationRowIsStillRecordedInTheManifestWhenSaveFails(): void
    {
        $tag = 'cwm2196-test-' . bin2hex(random_bytes(4));

        $model = $this->createStub(AdminModel::class);
        $model->method('save')->willReturnCallback(function () {
            $location = (object) [
                'location_text' => 'CWM2196 Orphan Location',
                'language'      => '*',
                'sortname1'     => '',
                'sortname2'     => '',
                'sortname3'     => '',
                'params'        => '',
                'metakey'       => '',
                'metadesc'      => '',
                'metadata'      => '',
                'xreference'    => '',
            ];
            $this->db->insertObject('#__bsms_locations', $location, 'id');

            throw new \RuntimeException('simulated after-save plugin failure');
        });

        $factory = $this->createStub(MVCFactoryInterface::class);
        $factory->method('createModel')->willReturn($model);

        $payload = [
            'locations' => [[
                'id'            => 1,
                'location_text' => 'CWM2196 Orphan Location',
            ]],
        ];

        try {
            (new Cwmcontentimporter($factory))->import($tag, $payload, $this->fixture()['dir']);
            $this->fail('Expected the simulated save failure to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated after-save plugin failure', $e->getMessage());
        }

        $locationText = 'CWM2196 Orphan Location';
        $locationId   = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__bsms_locations'))
                ->where($this->db->quoteName('location_text') . ' = :text')
                ->bind(':text', $locationText, ParameterType::STRING)
        )->loadResult();

        $this->assertNotNull($locationId, 'The stub save() must have inserted the row.');

        $rows = Cwmimportmanifest::rowsForTag($tag);

        $this->assertContains(
            (int) $locationId,
            $rows['#__bsms_locations'] ?? [],
            'The row Table::store() wrote must still be recorded even though save() reported failure.'
        );
    }

    /**
     * Read one column from the first row where another column equals the given integer.
     *
     * @param   string  $table       `#__`-prefixed table name.
     * @param   string  $column      Column to select.
     * @param   string  $whereCol    Column to match on.
     * @param   int     $whereValue  Value to match.
     *
     * @return  mixed  The column's value, or null when no row matches.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function scalar(string $table, string $column, string $whereCol, int $whereValue): mixed
    {
        return $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName($column))
                ->from($this->db->quoteName($table))
                ->where($this->db->quoteName($whereCol) . ' = :val')
                ->bind(':val', $whereValue, ParameterType::INTEGER)
        )->loadResult();
    }

    /**
     * Count the rows where a column equals the given integer.
     *
     * @param   string  $table       `#__`-prefixed table name.
     * @param   string  $whereCol    Column to match on.
     * @param   int     $whereValue  Value to match.
     *
     * @return  int  The number of matching rows.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function countRows(string $table, string $whereCol, int $whereValue): int
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName($table))
                ->where($this->db->quoteName($whereCol) . ' = :val')
                ->bind(':val', $whereValue, ParameterType::INTEGER)
        )->loadResult();
    }
}
