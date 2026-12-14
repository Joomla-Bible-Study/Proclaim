<?php

/**
 * Integration test for saving a message with another message's image, as Save as Copy does
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmmessageModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Asset;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Save as Copy submits the original message's image for the new message. The save
 * copies it into the new message's folder and leaves the original's file in place,
 * where it used to delete it.
 *
 * The save writes an #__assets row, which commits the open transaction, so tearDown()
 * deletes the new message and its asset by hand, along with the image folders.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmmessageModel::class)]
class CopyKeepsImageTest extends IntegrationTestCase
{
    /**
     * The database; setUp() opens a transaction on it.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The identity before the test switched to a Super User.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedIdentity = null;

    /**
     * Factory::$language as it was before silenceDateLanguageWarnings() replaced it.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * PluginHelper's static plugin cache, which setUp() primes empty and tearDown() resets.
     *
     * @var    \ReflectionProperty|null
     * @since  __DEPLOY_VERSION__
     */
    private ?\ReflectionProperty $pluginCacheProperty = null;

    /**
     * A token unique to this test, in the title and the original's folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $token = '';

    /**
     * The message the save created, deleted afterwards with its asset.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $savedId = 0;

    /**
     * The image folders the test made or the save created, removed afterwards.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $folders = [];

    /**
     * The folders setUp() created on the way to the image folders, deepest last.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $createdParents = [];

    /**
     * Skip without a test database or a Super User. Otherwise act as that Super User,
     * open a transaction, register the real Proclaim component, keep content plugins
     * from booting, and make sure the image folders exist.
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

        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        $app                 = Factory::getApplication();
        $this->savedIdentity = $app->getIdentity();

        $db        = Factory::getContainer()->get(DatabaseDriver::class);
        $superUser = (int) $db->setQuery(
            'SELECT ' . $db->quoteName('user_id') . ' FROM ' . $db->quoteName('#__user_usergroup_map')
            . ' WHERE ' . $db->quoteName('group_id') . ' = 8',
            0,
            1
        )->loadResult();

        if ($superUser === 0) {
            $this->markTestSkipped('No Super User available to authorise the save');
        }

        $app->loadIdentity(User::getInstance($superUser));

        $this->db = $db;
        $this->db->transactionStart(true);

        // save() boots com_proclaim and fires content events, which this harness
        // can't resolve on its own.
        $container = Factory::getContainer()->createChild();
        /** @var ServiceProviderInterface $provider */
        $provider = require \dirname(__DIR__, 4) . '/admin/services/provider.php';
        $provider->register($container);
        ExtensionHelper::$extensions[ComponentInterface::class]['proclaim'] = $container->get(ComponentInterface::class);

        $this->pluginCacheProperty = new \ReflectionProperty(PluginHelper::class, 'plugins');
        $this->pluginCacheProperty->setValue(null, []);

        $this->token = bin2hex(random_bytes(4));

        foreach (['images', 'images/biblestudy', 'images/biblestudy/studies'] as $parent) {
            if (!is_dir(JPATH_ROOT . '/' . $parent)) {
                mkdir(JPATH_ROOT . '/' . $parent);
                $this->createdParents[] = JPATH_ROOT . '/' . $parent;
            }
        }
    }

    /**
     * Roll back, delete the saved message with its asset row, remove the image folders,
     * restore the identity and language, and reset PluginHelper's plugin cache.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // The connection may have gone; the deletes below still run.
            }

            try {
                if ($this->savedId > 0) {
                    $asset = new Asset($this->db);

                    if ($asset->loadByName('com_proclaim.message.' . $this->savedId)) {
                        $asset->delete();
                    }

                    // A plain DELETE: the table's delete() also removes the message's image folder.
                    $this->db->setQuery(
                        $this->db->createQuery()
                            ->delete($this->db->quoteName('#__bsms_studies'))
                            ->where($this->db->quoteName('id') . ' = :id')
                            ->bind(':id', $this->savedId, ParameterType::INTEGER)
                    )->execute();
                }
            } finally {
                Factory::getApplication()->loadIdentity($this->savedIdentity);
                Factory::$language = $this->previousFactoryLanguage;
            }
        }

        foreach ($this->folders as $folder) {
            foreach (glob(JPATH_ROOT . '/' . $folder . '/*') ?: [] as $file) {
                unlink($file);
            }

            if (is_dir(JPATH_ROOT . '/' . $folder)) {
                rmdir(JPATH_ROOT . '/' . $folder);
            }
        }

        foreach (array_reverse($this->createdParents) as $dir) {
            if (is_dir($dir) && \count(scandir($dir)) === 2) {
                rmdir($dir);
            }
        }

        if ($this->pluginCacheProperty !== null) {
            $this->pluginCacheProperty->setValue(null, null);
            $this->pluginCacheProperty = null;
        }

        parent::tearDown();
    }

    /**
     * Saving a new message with the image of an existing one leaves that image's file in
     * place, and gives the new message a copy in its own folder.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a copy of a message leaves the original\'s image file in place')]
    public function testACopyLeavesTheOriginalsImage(): void
    {
        $original        = 'images/biblestudy/studies/cwm-original-' . $this->token;
        $this->folders[] = $original;
        mkdir(JPATH_ROOT . '/' . $original);
        imagejpeg(imagecreatetruecolor(40, 30), JPATH_ROOT . '/' . $original . '/photo.jpg');

        $model = $this->createModel();

        $this->assertTrue($model->save([
            'id'         => 0,
            'studytitle' => 'Copy keeps image ' . $this->token,
            'alias'      => '',
            'image'      => $original . '/photo.jpg',
            'thumbnailm' => $original . '/thumb_photo.jpg',
        ]), 'The save failed.');

        $this->savedId = (int) $model->getState($model->getName() . '.id');

        $image = (string) $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('image'))
                ->from($this->db->quoteName('#__bsms_studies'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $this->savedId, ParameterType::INTEGER)
        )->loadResult();

        $copyFolder = \dirname($image);

        if (str_starts_with($copyFolder, 'images/biblestudy/studies/') && str_ends_with($copyFolder, '-' . $this->savedId)) {
            $this->folders[] = $copyFolder;
        }

        $this->assertFileExists(JPATH_ROOT . '/' . $original . '/photo.jpg', 'The original message\'s image was deleted.');
        $this->assertStringEndsWith('-' . $this->savedId, $copyFolder, 'The copy is not in the new message\'s folder.');
        $this->assertFileExists(JPATH_ROOT . '/' . $image, 'The new message has no image file.');
    }

    /**
     * Build the message model through the MVC factory, without reading the request.
     *
     * @return  CwmmessageModel  The model under test
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function createModel(): CwmmessageModel
    {
        $container = Factory::getContainer();
        $factory   = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        /** @var CwmmessageModel $model */
        $model = $factory->createModel('Cwmmessage', 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(CwmmessageModel::class, $model);

        return $model;
    }
}
