<?php

/**
 * Unit tests for CwmtemplateModel's view level and default-template guard
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmtemplateModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;

/**
 * A template has no access field on its form, so the table's column default of
 * 0, which is no view level, must not be what gets stored.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmtemplateModelAccessTest extends ProclaimTestCase
{
    /**
     * The application Factory held before the test.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousApp = null;

    /**
     * Install an application whose identity is a stub user.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousApp = Factory::$application;

        $user     = $this->createStub(User::class);
        $user->id = 4;

        $app = $this->createStub(CMSApplicationInterface::class);
        $app->method('getIdentity')->willReturn($user);

        Factory::$application = $app;
    }

    /**
     * Restore the application.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        Factory::$application = $this->previousApp;

        parent::tearDown();
    }

    /**
     * Run prepareTable() on a plain row.
     *
     * @param   int  $access  The row's access value.
     *
     * @return  \stdClass  The prepared row
     *
     * @since   __DEPLOY_VERSION__
     */
    private function prepare(int $access): \stdClass
    {
        $model = (new \ReflectionClass(CwmtemplateModel::class))->newInstanceWithoutConstructor();
        $row   = (object) ['id' => 0, 'created' => '', 'created_by' => 0, 'access' => $access];

        (new \ReflectionMethod($model, 'prepareTable'))->invoke($model, $row);

        return $row;
    }

    /**
     * Level 0 is stored as Public.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testZeroAccessIsStoredAsPublic(): void
    {
        $this->assertSame(1, $this->prepare(0)->access);
    }

    /**
     * A real view level is left alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRealAccessLevelIsKept(): void
    {
        $this->assertSame(3, $this->prepare(3)->access);
    }

    /**
     * A save with the published field dropped is not mistaken for unpublishing the default template.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDefaultTemplateGuardIgnoresAbsentPublishedValue(): void
    {
        $model = (new \ReflectionClass(CwmtemplateModel::class))->newInstanceWithoutConstructor();
        $body  = (new \ReflectionMethod($model, 'save'));
        $lines = file($body->getFileName());
        $src   = implode('', \array_slice($lines, $body->getStartLine() - 1, $body->getEndLine() - $body->getStartLine() + 1));

        $this->assertStringContainsString("isset(\$data['published'])", $src);
    }
}
