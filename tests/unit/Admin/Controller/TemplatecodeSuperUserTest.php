<?php

/**
 * Unit tests for who may write template code
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmtemplatecodeController;
use CWM\Component\Proclaim\Administrator\Model\CwmtemplatecodeModel;
use CWM\Component\Proclaim\Administrator\Table\CwmtemplatecodeTable;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\User\User;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Template code is PHP the front end runs, so a user who holds the component's
 * create and edit actions, as an editor role does, still may not add, change,
 * delete, publish or store it. Only `core.admin` on the component may.
 *
 * @since  __DEPLOY_VERSION__
 */
class TemplatecodeSuperUserTest extends ProclaimTestCase
{
    /**
     * The application the test replaced.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedApplication = null;

    /**
     * The language the test replaced.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedLanguage = null;

    /**
     * Messages the stand-in application was asked to queue.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $messages = [];

    /**
     * Remember the application and language so tearDown() can put them back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->savedApplication = Factory::$application;
        $this->savedLanguage    = Factory::$language;
        $this->messages         = [];
    }

    /**
     * Put the application and language back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        Factory::$application = $this->savedApplication;
        Factory::$language    = $this->savedLanguage;

        parent::tearDown();
    }

    /**
     * A user who holds the editor actions on the component but not `core.admin`,
     * or who holds `core.admin` as well.
     *
     * @param   bool  $admin  Whether the user holds `core.admin`
     *
     * @return  User  A stand-in user with the chosen `core.admin` answer
     *
     * @since   __DEPLOY_VERSION__
     */
    private function user(bool $admin): User
    {
        $user = $this->createStub(User::class);
        $user->method('authorise')->willReturnCallback(
            static fn (string $action, ?string $asset = null): bool => $action !== 'core.admin' || $admin
        );

        return $user;
    }

    /**
     * Run a web request as a user.
     *
     * @param   User  $user  The user the request is made as
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function asWebUser(User $user): void
    {
        $app = $this->createStub(CMSWebApplicationInterface::class);
        $app->method('getIdentity')->willReturn($user);
        $language = Language::getInstance('en-GB', false);
        $app->method('getLanguage')->willReturn($language);
        $app->method('enqueueMessage')->willReturnCallback(
            function (string $message): void {
                $this->messages[] = $message;
            }
        );

        Factory::$language    = $language;
        Factory::$application = $app;
    }

    /**
     * An editor may not add template code; a Super User may.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('adding template code needs core.admin, not the section create action')]
    public function testAddingNeedsCoreAdmin(): void
    {
        $controller = (new \ReflectionClass(CwmtemplatecodeController::class))->newInstanceWithoutConstructor();

        $this->asWebUser($this->user(false));
        $this->assertFalse($this->invokeProtectedMethod($controller, 'allowAdd'));

        $this->asWebUser($this->user(true));
        $this->assertTrue($this->invokeProtectedMethod($controller, 'allowAdd'));
    }

    /**
     * An editor may not edit template code.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('editing template code needs core.admin')]
    public function testEditingNeedsCoreAdmin(): void
    {
        $controller = (new \ReflectionClass(CwmtemplatecodeController::class))->newInstanceWithoutConstructor();

        $this->asWebUser($this->user(false));
        $this->assertFalse($this->invokeProtectedMethod($controller, 'allowEdit', [['id' => 0]]));
    }

    /**
     * An editor may neither delete nor publish template code.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('deleting and publishing template code need core.admin')]
    public function testDeletingAndPublishingNeedCoreAdmin(): void
    {
        $model = (new \ReflectionClass(CwmtemplatecodeModel::class))->newInstanceWithoutConstructor();

        $this->asWebUser($this->user(false));

        $this->assertFalse($this->invokeProtectedMethod($model, 'canDelete', [(object) ['id' => 1]]));
        $this->assertFalse($this->invokeProtectedMethod($model, 'canEditState', [(object) ['id' => 1]]));
    }

    /**
     * The table refuses to write for a web user who is not a Super User, whatever
     * path reached it, and says why.
     *
     * The filename is deliberately one that cannot be written, so a table that
     * did not refuse would stop at the filename check and write nothing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the table store refuses a web user who is not a Super User')]
    public function testTheTableRefusesANonAdminWebContext(): void
    {
        $table           = (new \ReflectionClass(CwmtemplatecodeTable::class))->newInstanceWithoutConstructor();
        $table->type     = 1;
        $table->filename = '../not-a-layout';

        $this->asWebUser($this->user(false));

        $this->assertFalse($table->store());
        $this->assertContains('JBS_TPC_SUPER_USER_ONLY', $this->messages);
    }

    /**
     * The console has no web user and stays trusted, so the installer and
     * scheduled tasks that run there can keep writing layouts.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the console context may write template code')]
    public function testTheConsoleIsTrusted(): void
    {
        Factory::$application = $this->createStub(CMSApplicationInterface::class);

        $this->assertTrue(CwmtemplatecodeTable::contextMayWriteCode());
    }

    /**
     * A null user is never allowed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('no user is no permission')]
    public function testNoUserIsRefused(): void
    {
        $this->assertFalse(CwmtemplatecodeTable::userMayWriteCode(null));
        $this->assertTrue(CwmtemplatecodeTable::userMayWriteCode($this->user(true)));
        $this->assertFalse(CwmtemplatecodeTable::userMayWriteCode($this->user(false)));
    }
}
