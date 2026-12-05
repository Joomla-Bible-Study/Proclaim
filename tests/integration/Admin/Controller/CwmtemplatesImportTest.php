<?php

/**
 * Integration tests for the template import
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmtemplatesController;
use CWM\Component\Proclaim\Administrator\Table\CwmtemplatecodeTable;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Asset;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Round-trips a template through the export and the import.
 *
 * The export is written by the controller's own writer and run through the
 * import's statement runner, the half of templateImport() that follows the
 * upload. Storing an imported row writes its #__assets row, and the LOCK TABLES
 * there commits the open transaction; storing template code also writes its
 * layout file. tearDown() therefore deletes the rows and the files by hand.
 *
 * @since  10.7.10
 */
#[CoversClass(CwmtemplatesController::class)]
class CwmtemplatesImportTest extends IntegrationTestCase
{
    /**
     * The template code type the fixture uses: the messages list, whose layout
     * directory already exists.
     *
     * @var    int
     * @since  10.7.10
     */
    private const int CODE_TYPE = 1;

    /**
     * The template params that name a template code, one per code type.
     *
     * @var    string[]
     * @since  10.7.10
     */
    private const array CODE_PARAMS = [
        'sermonstemplate',
        'sermontemplate',
        'teacherstemplate',
        'teachertemplate',
        'seriesdisplaystemplate',
        'seriesdisplaytemplate',
        'moduletemplate',
    ];

    /**
     * The database; setUp() opens a transaction on it.
     *
     * @var    DatabaseDriver|null
     * @since  10.7.10
     */
    private ?DatabaseDriver $db = null;

    /**
     * Factory::$language as it was before silenceDateLanguageWarnings() replaced it.
     *
     * @var    mixed
     * @since  10.7.10
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * A name unique to the test: the fixture code's filename and part of each
     * fixture template's title, so tearDown() finds every copy.
     *
     * @var    string
     * @since  10.7.10
     */
    private string $name = '';

    /**
     * Every template as it stood before the test.
     *
     * @var    array<int,array<string,mixed>>
     * @since  10.7.10
     */
    private array $before = [];

    /**
     * Files the test staged for the import; tearDown() deletes any still there.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $staged = [];

    /**
     * Skip without a test database. Otherwise silence date language warnings,
     * register the real Proclaim component for the import's table lookups,
     * record every template, open a transaction, and add a template code the
     * fixture templates can name.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        $container = Factory::getContainer()->createChild();
        /** @var ServiceProviderInterface $provider */
        $provider = require \dirname(__DIR__, 4) . '/admin/services/provider.php';
        $provider->register($container);
        ExtensionHelper::$extensions[ComponentInterface::class]['proclaim'] = $container->get(ComponentInterface::class);

        $this->db     = Factory::getContainer()->get(DatabaseDriver::class);
        $this->name   = 'importtest' . bin2hex(random_bytes(4));
        $this->before = $this->templates();

        $this->db->transactionStart(true);

        $code = (object) [
            'type'         => self::CODE_TYPE,
            'filename'     => $this->name,
            'templatecode' => '<?php // Template import test ?>',
            'published'    => 1,
        ];
        $this->db->insertObject('#__bsms_templatecode', $code);
    }

    /**
     * Roll back, delete what the test made, and put Factory's language back.
     *
     * @return  void
     *
     * @since   10.7.10
     */
    protected function tearDown(): void
    {
        foreach ($this->staged as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // The connection may have gone; the purge below still runs.
            }

            try {
                $this->restoreChangedTemplates();
                $this->purgeCreatedRows();
            } finally {
                Factory::$language = $this->previousFactoryLanguage;
            }
        }

        parent::tearDown();
    }

    /**
     * The import points the new template at the code that came with it: the
     * imported copy, not the code the export named, and not another template.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    #[TestDox('the import attaches its code to the imported template')]
    public function testTheImportAttachesItsCodeToTheImportedTemplate(): void
    {
        $sourceId = $this->insertTemplate(['sermonstemplate' => $this->name]);
        $source   = $this->templates([$sourceId]);
        $copyId   = $this->import($sourceId);
        $copy     = $this->templates([$copyId])[$copyId] ?? [];
        $codes    = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'filename']))
                ->from($this->db->quoteName('#__bsms_templatecode'))
                ->where($this->db->quoteName('filename') . ' LIKE ' . $this->db->quote($this->name . '\_copy%'))
        )->loadAssocList();

        $this->assertGreaterThan($sourceId, $copyId);
        $this->assertSame('Import test ' . $this->name . '_copy' . $copyId, $copy['title'] ?? null);
        $this->assertCount(1, $codes);
        $this->assertSame($this->name . '_copy' . $codes[0]['id'], $codes[0]['filename']);
        $this->assertSame($codes[0]['filename'], (new Registry($copy['params'] ?? ''))->get('sermonstemplate'));
        $this->assertFileExists((string) CwmtemplatecodeTable::layoutPathForRecord(self::CODE_TYPE, $codes[0]['filename']));
        $this->assertSame($source, $this->templates([$sourceId]), 'The import changed the template it was exported from.');
        $this->assertSame($this->before, $this->templates(array_keys($this->before)), 'The import changed a template that was already there.');
    }

    /**
     * An export that carries no template code leaves the imported template's
     * code settings empty, whatever code the site already has.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    #[TestDox('an export without code attaches none')]
    public function testAnExportWithoutCodeAttachesNone(): void
    {
        $copyId = $this->import($this->insertTemplate([]));
        $params = new Registry($this->templates([$copyId])[$copyId]['params'] ?? '');

        $this->assertGreaterThan(0, $copyId);

        foreach (self::CODE_PARAMS as $key) {
            $this->assertEmpty($params->get($key), $key . ' names code the export did not carry.');
        }
    }

    /**
     * An export carries no access level, so the imported template gets the
     * site's default one, as a new template does, instead of none at all.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    #[TestDox('the imported template gets the default access level')]
    public function testTheImportedTemplateGetsTheDefaultAccessLevel(): void
    {
        $copyId   = $this->import($this->insertTemplate([]));
        $expected = (int) Factory::getApplication()->get('access', 1) ?: 1;

        $this->assertGreaterThan(0, $expected);
        $this->assertSame($expected, (int) ($this->templates([$copyId])[$copyId]['access'] ?? 0));
    }

    /**
     * A staged file with no statements gets a message and the redirect back to
     * Templates, imports nothing, and is deleted.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a file with no statements is reported, imports nothing, and is deleted')]
    public function testAFileWithNoStatementsIsReportedAndDeleted(): void
    {
        $controller = $this->controller();
        $staged     = $this->stage("-- An export with nothing in it\n/* still nothing */\n");

        $this->assertSame(0, $this->importStaged($controller, $staged));
        $this->assertFileDoesNotExist($staged);
        $this->assertSame(
            ['index.php?option=com_proclaim&view=cwmtemplates', Text::_('JBS_TPL_IMPORT_EMPTY'), 'warning'],
            $this->redirectOf($controller)
        );
        $this->assertSame($this->before, $this->templates(), 'A file with no statements created or changed a template.');
    }

    /**
     * A staged export is imported, reported as imported, and deleted.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a staged export is imported, reported, and deleted')]
    public function testAStagedExportIsImportedAndDeleted(): void
    {
        $sourceId   = $this->insertTemplate([]);
        $controller = $this->controller();
        $staged     = $this->stage($this->export($sourceId));
        $copyId     = $this->importStaged($controller, $staged);

        $this->assertGreaterThan($sourceId, $copyId);
        $this->assertArrayHasKey($copyId, $this->templates([$copyId]));
        $this->assertFileDoesNotExist($staged);
        $this->assertSame(
            ['index.php?option=com_proclaim&view=cwmtemplates', Text::_('JBS_TPL_IMPORT_SUCCESS'), 'message'],
            $this->redirectOf($controller)
        );
    }

    /**
     * The staged file is deleted when the import fails part-way, here on an
     * insert into a column that does not exist.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the staged file is deleted when the import fails')]
    public function testTheStagedFileIsDeletedWhenTheImportFails(): void
    {
        $staged = $this->stage("INSERT INTO `#__bsms_templatecode` (`no_such_column`) VALUES (1);\n");

        try {
            $this->importStaged($this->controller(), $staged);
            $this->fail('An insert into a column that does not exist did not fail.');
        } catch (\RuntimeException) {
            // Expected: the database refuses the insert.
        }

        $this->assertFileDoesNotExist($staged);
    }

    /**
     * Export a template with the controller's writer, and run the export
     * through the import's statement runner.
     *
     * @param   int  $sourceId  The template to export.
     *
     * @return  int  The imported template's ID, or 0 when the import made none.
     *
     * @since   10.7.10
     * @throws  \ReflectionException
     */
    private function import(int $sourceId): int
    {
        $controller = $this->controller();

        return (int) (new \ReflectionMethod($controller, 'importTemplateQueries'))->invoke($controller, DatabaseDriver::splitSql($this->export($sourceId)));
    }

    /**
     * A template's export, written by the controller's own writer.
     *
     * @param   int  $sourceId  The template to export.
     *
     * @return  string  The export's SQL.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function export(int $sourceId): string
    {
        $controller = $this->controller();
        $source     = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'type', 'params', 'title']))
                ->from($this->db->quoteName('#__bsms_templates'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $sourceId, ParameterType::INTEGER)
        )->loadObject();

        return (string) (new \ReflectionMethod($controller, 'getExportSetting'))->invoke($controller, $source);
    }

    /**
     * A templates controller, made without the request its constructor needs.
     *
     * @return  CwmtemplatesController  A controller with no request.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function controller(): CwmtemplatesController
    {
        return (new \ReflectionClass(CwmtemplatesController::class))->newInstanceWithoutConstructor();
    }

    /**
     * Write SQL to a new file, as the import stages an upload.
     *
     * @param   string  $sql  The file's content.
     *
     * @return  string  The file's path.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function stage(string $sql): string
    {
        $file = sys_get_temp_dir() . '/proclaim-import-test-' . bin2hex(random_bytes(6)) . '.sql';

        file_put_contents($file, $sql);
        $this->staged[] = $file;

        return $file;
    }

    /**
     * Run the import on a staged file.
     *
     * @param   CwmtemplatesController  $controller  The controller to run it on.
     * @param   string                  $staged      The staged file.
     *
     * @return  int  The imported template's ID, or 0 when the file held none.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function importStaged(CwmtemplatesController $controller, string $staged): int
    {
        return (int) (new \ReflectionMethod($controller, 'importStagedFile'))->invoke($controller, $staged);
    }

    /**
     * The redirect a controller has set.
     *
     * @param   CwmtemplatesController  $controller  The controller.
     *
     * @return  array{0: mixed, 1: mixed, 2: mixed}  The URL, the message and the message type.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function redirectOf(CwmtemplatesController $controller): array
    {
        $values = [];

        foreach (['redirect', 'message', 'messageType'] as $name) {
            $values[] = (new \ReflectionProperty($controller, $name))->getValue($controller);
        }

        return $values;
    }

    /**
     * Insert a published template to export.
     *
     * @param   array<string,string>  $params  The template's params.
     *
     * @return  int  The template's ID.
     *
     * @since   10.7.10
     */
    private function insertTemplate(array $params): int
    {
        $row = (object) [
            'type'      => 'tmplList',
            'title'     => 'Import test ' . $this->name,
            'params'    => json_encode($params),
            'published' => 1,
            'access'    => 1,
        ];

        $this->db->insertObject('#__bsms_templates', $row);

        return (int) $this->db->insertid();
    }

    /**
     * Templates by ID: their title, params, access level and published state.
     *
     * @param   int[]|null  $ids  The templates to read, or null for all of them.
     *
     * @return  array<int,array<string,mixed>>  The rows, keyed by ID.
     *
     * @since   10.7.10
     */
    private function templates(?array $ids = null): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'title', 'params', 'access', 'published']))
            ->from($this->db->quoteName('#__bsms_templates'))
            ->order($this->db->quoteName('id'));

        if ($ids !== null) {
            $query->whereIn($this->db->quoteName('id'), $ids === [] ? [0] : $ids);
        }

        return $this->db->setQuery($query)->loadAssocList('id');
    }

    /**
     * Put back any template that was already there and has changed. The import
     * once wrote into the site's first template, and a regression like that
     * commits, so the test that catches it must not leave the damage behind.
     *
     * @return  void
     *
     * @since   10.7.10
     */
    private function restoreChangedTemplates(): void
    {
        foreach ($this->templates(array_keys($this->before)) as $id => $row) {
            $was = $this->before[$id] ?? null;

            if ($was === null || $was === $row) {
                continue;
            }

            $this->db->setQuery(
                $this->db->createQuery()
                    ->update($this->db->quoteName('#__bsms_templates'))
                    ->set($this->db->quoteName('title') . ' = :title')
                    ->set($this->db->quoteName('params') . ' = :params')
                    ->set($this->db->quoteName('access') . ' = :access')
                    ->set($this->db->quoteName('published') . ' = :published')
                    ->where($this->db->quoteName('id') . ' = :id')
                    ->bind(':title', $was['title'])
                    ->bind(':params', $was['params'])
                    ->bind(':access', $was['access'])
                    ->bind(':published', $was['published'])
                    ->bind(':id', $was['id'])
            )->execute();
        }
    }

    /**
     * Delete every template, template code, layout file and asset row this
     * test made. Each is found by the test's unique name.
     *
     * @return  void
     *
     * @since   10.7.10
     */
    private function purgeCreatedRows(): void
    {
        $db    = $this->db;
        $codes = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['id', 'type', 'filename']))
                ->from($db->quoteName('#__bsms_templatecode'))
                ->where('(' . $db->quoteName('filename') . ' = ' . $db->quote($this->name)
                    . ' OR ' . $db->quoteName('filename') . ' LIKE ' . $db->quote($this->name . '\_copy%') . ')')
        )->loadAssocList();

        foreach ($codes as $code) {
            $path = CwmtemplatecodeTable::layoutPathForRecord((int) $code['type'], $code['filename']);

            if ($path !== null && is_file($path)) {
                unlink($path);
            }

            $this->deleteAsset('com_proclaim.templatecode.' . (int) $code['id']);
        }

        if ($codes !== []) {
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__bsms_templatecode'))
                    ->whereIn($db->quoteName('id'), array_map('intval', array_column($codes, 'id')))
            )->execute();
        }

        $templateIds = array_map('intval', $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__bsms_templates'))
                ->where($db->quoteName('title') . ' LIKE ' . $db->quote('Import test ' . $this->name . '%'))
        )->loadColumn() ?: []);

        foreach ($templateIds as $id) {
            $this->deleteAsset('com_proclaim.template.' . $id);
        }

        if ($templateIds !== []) {
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__bsms_templates'))
                    ->whereIn($db->quoteName('id'), $templateIds)
            )->execute();
        }
    }

    /**
     * Delete an asset row through the nested-set API, which closes its gap in
     * the tree, if the row exists.
     *
     * @param   string  $name  The asset's name.
     *
     * @return  void
     *
     * @since   10.7.10
     */
    private function deleteAsset(string $name): void
    {
        $asset = new Asset($this->db);

        if ($asset->loadByName($name)) {
            $asset->delete();
        }
    }
}
