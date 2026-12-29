<?php

/**
 * Integration tests for the request filter state of the site list models.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Site\Model;

use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Registry\Registry;

/**
 * Request filter values must not replace the access and archive state that a
 * site list model derives from the menu item and the visitor's view levels.
 *
 * @since  __DEPLOY_VERSION__
 */
class SiteListFilterStateTest extends IntegrationTestCase
{
    /**
     * The application before the test, restored afterwards.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $realApplication = null;

    /**
     * Skip without a live database and remember the application.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Live database/container not available for model integration test.');
        }

        $this->realApplication = Factory::$application;

        // The series list reads a constant from the content component, which the
        // harness does not autoload.
        $contentSrc = \dirname((new \ReflectionClass(Factory::class))->getFileName(), 3)
            . '/administrator/components/com_content/src/';

        spl_autoload_register(
            static function (string $class) use ($contentSrc): void {
                $prefix = 'Joomla\\Component\\Content\\Administrator\\';

                if (str_starts_with($class, $prefix) && is_file($contentSrc . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php')) {
                    require $contentSrc . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
                }
            }
        );
    }

    /**
     * Put the application back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        Factory::$application = $this->realApplication;

        parent::tearDown();
    }

    /**
     * Swap in a site-like application whose request carries the given filter array.
     *
     * @param   array  $filter  The filter[...] values of the request
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function requestFilter(array $filter): void
    {
        $real  = $this->realApplication;
        $input = new \Joomla\Input\Input(['filter' => $filter]);

        Factory::$application = new class ($real, $input) {
            /**
             * Wrap the real application and the request input.
             *
             * @param   object  $real   The application the harness started with
             * @param   object  $input  The request input
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(private object $real, private object $input)
            {
            }

            /**
             * The request input.
             *
             * @return  object  The input
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getInput(): object
            {
                return $this->input;
            }

            /**
             * Menu and component parameters; the menu item sets nothing.
             *
             * @return  Registry  Empty parameters
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getParams(): Registry
            {
                return new Registry();
            }

            /**
             * A request value; the filter array comes straight from the request.
             *
             * @param   string  $key      State key, unused
             * @param   string  $request  Request variable name
             * @param   mixed   $default  Value when the request has none
             * @param   string  $type     Filter type, unused
             *
             * @return  mixed  The request value or the default
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getUserStateFromRequest($key, $request, $default = null, $type = 'none'): mixed
            {
                return $this->input->get($request, $default, $type === 'array' ? 'array' : 'raw');
            }

            /**
             * A guest visitor.
             *
             * @return  \Joomla\CMS\User\User  A user with no id
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getIdentity(): \Joomla\CMS\User\User
            {
                return new \Joomla\CMS\User\User();
            }

            /**
             * Keep nothing: the request is the only source of state.
             *
             * @param   string  $key    State key
             * @param   mixed   $value  Value
             *
             * @return  mixed  The value
             *
             * @since   __DEPLOY_VERSION__
             */
            public function setUserState($key, $value = null): mixed
            {
                return $value;
            }

            /**
             * Nothing is remembered between requests.
             *
             * @param   string  $key      State key
             * @param   mixed   $default  Value when nothing is kept
             *
             * @return  mixed  The default
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getUserState($key, $default = null): mixed
            {
                return $default;
            }

            /**
             * Pass everything else to the real application.
             *
             * @param   string  $name       Method name
             * @param   array   $arguments  Arguments
             *
             * @return  mixed  The real application's result
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __call(string $name, array $arguments): mixed
            {
                return $this->real->$name(...$arguments);
            }
        };
    }

    /**
     * Build a site model that reads the request.
     *
     * @param   string  $name  The model name, such as Cwmsermons
     *
     * @return  \Joomla\CMS\MVC\Model\ListModel  The model
     *
     * @since   __DEPLOY_VERSION__
     */
    private function createModel(string $name): \Joomla\CMS\MVC\Model\ListModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        return $factory->createModel($name, 'Site');
    }

    /**
     * Security-gating keys the request may carry in the filter array.
     *
     * @return  array<string, array{0: string}>  Model names
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function modelProvider(): array
    {
        return [
            'series list'  => ['Cwmseriesdisplays'],
            'sermon list'  => ['Cwmsermons'],
            'landing page' => ['Cwmlandingpage'],
        ];
    }

    /**
     * A filter array in the request cannot set the access, view-level, archive or published state.
     *
     * @param   string  $name  The model name
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modelProvider')]
    public function testRequestFilterCannotSetGatingState(string $name): void
    {
        $this->requestFilter(['access' => '0', 'viewlevels' => [2], 'show_archived' => '9', 'published' => '0']);

        $model = $this->createModel($name);
        set_error_handler(
            static fn (int $errno, string $errstr, string $errfile): bool => str_contains($errfile, 'joomla/language/src/Language.php')
        );

        try {
            $state = $model->getState();
        } finally {
            restore_error_handler();
        }

        $this->assertNotSame([2], $state->get('filter.viewlevels'), 'view levels must not come from the request');
        $this->assertNotSame('9', $state->get('filter.show_archived'), 'archive scope must not come from the request');
        $this->assertNotSame('0', $state->get('filter.published'), 'published state must not come from the request');

        if ($name !== 'Cwmlandingpage') {
            $this->assertNotSame('0', $state->get('filter.access'), 'access filter must not come from the request');
        }
    }

    /**
     * Teacher, book and year request filters still reach the sermon list state.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testOrdinaryRequestFiltersStillApply(): void
    {
        $this->requestFilter(['teacher' => '7', 'book' => '3', 'year' => '2025']);

        $model = $this->createModel('Cwmsermons');
        set_error_handler(
            static fn (int $errno, string $errstr, string $errfile): bool => str_contains($errfile, 'joomla/language/src/Language.php')
        );

        try {
            $state = $model->getState();
        } finally {
            restore_error_handler();
        }

        $this->assertSame('7', (string) $state->get('filter.teacher'));
        $this->assertSame('3', (string) $state->get('filter.book'));
        $this->assertSame('2025', (string) $state->get('filter.year'));
    }
}
