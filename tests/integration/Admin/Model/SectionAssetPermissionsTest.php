<?php

/**
 * Integration tests for delete and publish checks against section and record assets.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use CWM\Component\Proclaim\Administrator\Model\Trait\CampusScopedModelTrait;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Asset;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;

/**
 * A rule denied on a section or record asset stops the list-toolbar actions
 * even for a user the component allows.
 *
 * Each test seeds records and a Manager inside a transaction it rolls back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversTrait(CampusScopedModelTrait::class)]
class SectionAssetPermissionsTest extends IntegrationTestCase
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
     * The plugin list setUp() emptied, so a state change loads no plugins.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedPlugins = null;

    /**
     * A view level the acting Manager holds.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $level = 0;

    /**
     * Begin the transaction and act as a Manager who holds one view level.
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

        $language = Factory::getApplication()->getLanguage();
        $metadata = new \ReflectionProperty($language, 'metadata');
        $current  = $metadata->getValue($language);

        if (!\is_array($current) || ($current['tag'] ?? null) === null) {
            $metadata->setValue($language, array_merge(\is_array($current) ? $current : [], ['tag' => 'en-GB']));
        }

        Factory::$language = $language;

        $this->db            = Factory::getContainer()->get(DatabaseDriver::class);
        $this->savedIdentity = Factory::getApplication()->getIdentity();
        $this->db->transactionStart();

        $plugins            = new \ReflectionProperty(PluginHelper::class, 'plugins');
        $this->savedPlugins = $plugins->getValue();
        $plugins->setValue(null, []);

        Cwmassets::clearSectionCache();

        $this->level = $this->insert('#__viewlevels', [
            'title'    => 'Section Test ' . bin2hex(random_bytes(3)),
            'ordering' => 99,
            'rules'    => '[6]',
        ]);

        Access::clearStatics();
        $this->actAsManager();
    }

    /**
     * Roll the seeded rows back, delete the rows a commit kept, and restore the identity.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            try {
                $this->db->transactionRollback();
            } finally {
                $this->purgeTrackedRows();
            }

            Factory::getApplication()->loadIdentity($this->savedIdentity);
            Access::clearStatics();
            Cwmassets::clearSectionCache();
            (new \ReflectionProperty(PluginHelper::class, 'plugins'))->setValue(null, $this->savedPlugins);
        }

        parent::tearDown();
    }

    /**
     * A deny of core.delete on the section stops a trashed record's delete
     * for a Manager the component allows, and an open section lets it through.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aSectionDenyStopsDelete(): void
    {
        foreach ($this->kinds() as $kind => $spec) {
            if (!$spec['delete']) {
                continue;
            }

            $open = $this->record($kind, -2);
            $pks  = [$open];

            $this->assertTrue($this->model($spec['model'])->delete($pks), "$kind: open section deletes");
            $this->assertFalse($this->exists($kind, $open), "$kind: record is gone");

            $this->denyOnAsset(Cwmassets::sectionId($kind), 'core.delete');

            $held = $this->record($kind, -2);
            $pks  = [$held];

            $this->assertFalse($this->model($spec['model'])->delete($pks), "$kind: denied section refuses");
            $this->assertTrue($this->exists($kind, $held), "$kind: record survives");
        }
    }

    /**
     * A deny of core.edit.state on the section stops publish, trash and archive.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aSectionDenyStopsPublishStateChanges(): void
    {
        foreach ($this->kinds() as $kind => $spec) {
            $id = $this->record($kind, 1);

            foreach ([0, 2, -2] as $state) {
                $pks = [$id];

                $this->assertTrue($this->model($spec['model'])->publish($pks, $state), "$kind $state: open section");

                $pks = [$id];

                $this->model($spec['model'])->publish($pks, 1);
            }

            $this->denyOnAsset(Cwmassets::sectionId($kind), 'core.edit.state');

            foreach ([0, 2, -2] as $state) {
                $pks = [$id];

                $this->assertFalse($this->model($spec['model'])->publish($pks, $state), "$kind $state: denied");
                $this->assertSame(1, $this->state($kind, $id), "$kind $state: record is unchanged");
            }
        }
    }

    /**
     * A deny on the record's own asset stops it even where the section is open.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aRecordAssetDenyStopsDeleteAndPublish(): void
    {
        $model   = $this->model('Cwmmessage');
        $id      = $this->record('message', 1);
        $assetId = $this->assetFor('message', $id, 'core.edit.state');
        $pks     = [$id];

        $this->assertFalse($model->publish($pks, 0), 'record deny on edit.state');
        $this->assertSame(1, $this->state('message', $id));

        $trashed = $this->record('message', -2);

        $this->assetFor('message', $trashed, 'core.delete');

        $pks = [$trashed];

        $this->assertFalse($this->model('Cwmmessage')->delete($pks), 'record deny on delete');
        $this->assertTrue($this->exists('message', $trashed));
        $this->assertGreaterThan(0, $assetId);
    }

    /**
     * A message whose media file the user may not delete is refused whole,
     * and its media file and thumbnail data are left in place.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aMessageIsRefusedWhenAMediaFileCannotBeDeleted(): void
    {
        $message = $this->record('message', -2);
        $media   = $this->insert('#__bsms_mediafiles', [
            'study_id'   => $message,
            'metadata'   => '{}',
            'published'  => 1,
            'access'     => $this->level,
            'createdate' => '2026-01-01 00:00:00',
        ]);

        $this->assetFor('mediafile', $media, 'core.delete');

        $pks = [$message];

        $this->assertFalse($this->model('Cwmmessage')->delete($pks), 'message delete is refused');
        $this->assertTrue($this->exists('message', $message), 'message survives');
        $this->assertSame(1, $this->rows('#__bsms_mediafiles', $media), 'media file survives');
    }

    /**
     * A message whose media files the user may delete is deleted with them.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aMessageWithDeletableMediaFilesIsDeleted(): void
    {
        $message = $this->record('message', -2);
        $media   = $this->insert('#__bsms_mediafiles', [
            'study_id'   => $message,
            'metadata'   => '{}',
            'published'  => 1,
            'access'     => $this->level,
            'createdate' => '2026-01-01 00:00:00',
        ]);

        $pks = [$message];

        $this->assertTrue($this->model('Cwmmessage')->delete($pks), 'message delete is allowed');
        $this->assertFalse($this->exists('message', $message), 'message is gone');
        $this->assertSame(0, $this->rows('#__bsms_mediafiles', $media), 'media file is gone');
    }

    /**
     * The entities under test: the model, the table and whether delete applies.
     *
     * @return  array<string, array{model: string, table: string, delete: bool}>  The entities, by section name
     *
     * @since   __DEPLOY_VERSION__
     */
    private function kinds(): array
    {
        return [
            'message'   => ['model' => 'Cwmmessage', 'table' => '#__bsms_studies', 'delete' => true],
            'topic'     => ['model' => 'Cwmtopic', 'table' => '#__bsms_topics', 'delete' => true],
            'mediafile' => ['model' => 'Cwmmediafile', 'table' => '#__bsms_mediafiles', 'delete' => false],
        ];
    }

    /**
     * Deny an action to the Manager group on an asset.
     *
     * @param   int     $assetId  The asset
     * @param   string  $action   The action, such as core.delete
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function denyOnAsset(int $assetId, string $action): void
    {
        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__assets'))
            ->set($this->db->quoteName('rules') . ' = ' . $this->db->quote('{"' . $action . '":{"6":0}}'))
            ->where($this->db->quoteName('id') . ' = ' . $assetId);

        $this->db->setQuery($query)->execute();
        Access::clearStatics();
    }

    /**
     * Give a record its own asset, under its section, denying an action to Managers.
     *
     * @param   string  $kind    The section name
     * @param   int     $id      The record id
     * @param   string  $action  The action to deny
     *
     * @return  int  The asset id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function assetFor(string $kind, int $id, string $action): int
    {
        $asset        = new Asset($this->db);
        $asset->name  = 'com_proclaim.' . $kind . '.' . $id;
        $asset->title = $asset->name;
        $asset->rules = '{"' . $action . '":{"6":0}}';
        $asset->setLocation(Cwmassets::sectionId($kind), 'last-child');
        $asset->store();

        $this->trackRow('#__assets', (int) $asset->id);

        $table = $this->kinds()[$kind]['table'];
        $query = $this->db->createQuery()
            ->update($this->db->quoteName($table))
            ->set($this->db->quoteName('asset_id') . ' = ' . (int) $asset->id)
            ->where($this->db->quoteName('id') . ' = ' . $id);

        $this->db->setQuery($query)->execute();
        Access::clearStatics();

        return (int) $asset->id;
    }

    /**
     * A model for the entity, built after the identity is set.
     *
     * @param   string  $name  The model name, such as Cwmmessage
     *
     * @return  AdminModel  The named admin model
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function model(string $name): AdminModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        $model = $factory->createModel($name, 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(AdminModel::class, $model);

        return $model;
    }

    /**
     * Make a temporary Manager the application's identity.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function actAsManager(): void
    {
        $email = 'section-' . bin2hex(random_bytes(4)) . '@example.invalid';

        $id = $this->insert('#__users', [
            'name'         => 'Section Test',
            'username'     => $email,
            'email'        => $email,
            'password'     => '',
            'block'        => 0,
            'sendEmail'    => 0,
            'registerDate' => '2026-01-01 00:00:00',
            'params'       => '',
        ]);

        $this->insert('#__user_usergroup_map', ['user_id' => $id, 'group_id' => 6]);
        Access::clearStatics();

        Factory::getApplication()->loadIdentity(
            Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id)
        );
    }

    /**
     * Insert a row.
     *
     * @param   string  $table  The table
     * @param   array   $row    The columns and values
     *
     * @return  int  The new row's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insert(string $table, array $row): int
    {
        $object = (object) $row;

        $this->db->insertObject($table, $object);

        $id = (int) $this->db->insertid();

        $this->trackRow($table, $id);

        return $id;
    }

    /**
     * Seed a record of a kind at the Manager's view level.
     *
     * @param   string  $kind       The section name
     * @param   int     $published  The state
     *
     * @return  int  The id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function record(string $kind, int $published): int
    {
        return match ($kind) {
            'message' => $this->insert('#__bsms_studies', [
                'studytitle' => 'Section Test',
                'alias'      => $this->uniqueAlias('section-message'),
                'studydate'  => '2026-01-01 00:00:00',
                'published'  => $published,
                'access'     => $this->level,
            ]),
            'topic' => $this->insert('#__bsms_topics', [
                'topic_text' => 'Section Test',
                'published'  => $published,
                'access'     => $this->level,
            ]),
            default => $this->insert('#__bsms_mediafiles', [
                'metadata'   => '{}',
                'published'  => $published,
                'access'     => $this->level,
                'createdate' => '2026-01-01 00:00:00',
            ]),
        };
    }

    /**
     * A record's publish state.
     *
     * @param   string  $kind  The section name
     * @param   int     $id    The id
     *
     * @return  int  The record's published state
     *
     * @since   __DEPLOY_VERSION__
     */
    private function state(string $kind, int $id): int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('published'))
            ->from($this->db->quoteName($this->kinds()[$kind]['table']))
            ->where($this->db->quoteName('id') . ' = ' . $id);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /**
     * Whether a record still exists.
     *
     * @param   string  $kind  The section name
     * @param   int     $id    The id
     *
     * @return  bool  Whether the row still exists
     *
     * @since   __DEPLOY_VERSION__
     */
    private function exists(string $kind, int $id): bool
    {
        return $this->rows($this->kinds()[$kind]['table'], $id) > 0;
    }

    /**
     * How many rows of a table have an id.
     *
     * @param   string  $table  The table
     * @param   int     $id     The id
     *
     * @return  int  The row count
     *
     * @since   __DEPLOY_VERSION__
     */
    private function rows(string $table, int $id): int
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName($table))
            ->where($this->db->quoteName('id') . ' = ' . $id);

        return (int) $this->db->setQuery($query)->loadResult();
    }
}
