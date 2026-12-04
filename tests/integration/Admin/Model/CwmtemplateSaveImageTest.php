<?php

/**
 * Integration test for the series page image on a template save
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmtemplateModel;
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
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A template save keeps the series page image in params, where the form puts
 * it, and stores it as a plain URL.
 *
 * The save stores the template, and its #__assets write commits the open
 * transaction, so tearDown() deletes the template by hand.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmtemplateModel::class)]
class CwmtemplateSaveImageTest extends IntegrationTestCase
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
     * PluginHelper's static plugin cache, which setUp() primes empty and
     * tearDown() resets.
     *
     * @var    \ReflectionProperty|null
     * @since  __DEPLOY_VERSION__
     */
    private ?\ReflectionProperty $pluginCacheProperty = null;

    /**
     * The templates the test saved, deleted afterwards.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $createdTemplates = [];

    /**
     * Skip without a test database or a Super User. Otherwise silence date
     * language warnings, act as that Super User, open a transaction, register
     * the real Proclaim component, and keep content plugins from booting.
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
    }

    /**
     * Roll back, delete the saved templates with their asset rows, restore the
     * identity and language, and reset PluginHelper's plugin cache.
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
                foreach ($this->createdTemplates as $id) {
                    $asset = new Asset($this->db);

                    if ($asset->loadByName('com_proclaim.template.' . $id)) {
                        $asset->delete();
                    }

                    $this->db->setQuery(
                        $this->db->createQuery()
                            ->delete($this->db->quoteName('#__bsms_templates'))
                            ->where($this->db->quoteName('id') . ' = :id')
                            ->bind(':id', $id, ParameterType::INTEGER)
                    )->execute();
                }
            } finally {
                $this->createdTemplates = [];

                Factory::getApplication()->loadIdentity($this->savedIdentity);
                Factory::$language = $this->previousFactoryLanguage;
            }
        }

        if ($this->pluginCacheProperty !== null) {
            $this->pluginCacheProperty->setValue(null, null);
            $this->pluginCacheProperty = null;
        }

        parent::tearDown();
    }

    /**
     * The media field's value carries the image's size after a #joomlaImage
     * marker. The save stores the plain URL in params, and adds no key of its
     * own at the top level, which used to raise a warning.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a save stores the series page image as a plain URL')]
    public function testASaveStoresTheSeriesPageImageAsAPlainUrl(): void
    {
        $model = $this->createModel();

        $this->assertTrue($model->save([
            'id'        => 0,
            'type'      => 'tmplList',
            'title'     => 'Series image save test',
            'published' => 1,
            'access'    => 1,
            'params'    => [
                'show_page_image_series' => 'images/proclaim/series.jpg#joomlaImage://local-images/proclaim/series.jpg?width=640&height=480',
            ],
        ]));

        $id                       = (int) $model->getState($model->getName() . '.id');
        $this->createdTemplates[] = $id;
        $params                   = new Registry((string) $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('params'))
                ->from($this->db->quoteName('#__bsms_templates'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadResult());

        $this->assertGreaterThan(0, $id);
        $this->assertSame('images/proclaim/series.jpg', $params->get('show_page_image_series'));
    }

    /**
     * Build the template model through the MVC factory, without reading the request.
     *
     * @return  CwmtemplateModel  The model under test
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function createModel(): CwmtemplateModel
    {
        $container = Factory::getContainer();
        $factory   = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        /** @var CwmtemplateModel $model */
        $model = $factory->createModel('Cwmtemplate', 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(CwmtemplateModel::class, $model);

        return $model;
    }
}
