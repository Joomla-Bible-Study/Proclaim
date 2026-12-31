<?php

/**
 * Unit tests for CwmformguardHelper
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmformguardHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\User\User;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The form guard drops the fields a user's permissions do not cover from the
 * submitted data, so a hand-built request cannot set them.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmformguardHelperTest extends ProclaimTestCase
{
    /**
     * Build a form with the guarded fields and one ordinary field.
     *
     * @param   string  $stateField  Name of the published-state field.
     *
     * @return  Form  The form
     *
     * @since   __DEPLOY_VERSION__
     */
    private function makeForm(string $stateField = 'published'): Form
    {
        $form = new Form('guard_' . uniqid());
        $form->load(
            '<form><fieldset name="main">'
            . '<field name="title" type="text" />'
            . '<field name="' . $stateField . '" type="text" />'
            . '<field name="access" type="text" />'
            . '<field name="created_by" type="text" />'
            . '</fieldset></form>'
        );

        return $form;
    }

    /**
     * A user who holds exactly the listed permissions, on any asset.
     *
     * @param   string[]  $granted  Permissions the user holds.
     *
     * @return  User  The user
     *
     * @since   __DEPLOY_VERSION__
     */
    private function userWith(array $granted): User
    {
        $user = $this->createStub(User::class);
        $user->method('authorise')->willReturnCallback(
            static fn (string $action): bool => \in_array($action, $granted, true)
        );

        return $user;
    }

    /**
     * Submitted data once the form's filters have run.
     *
     * @param   Form  $form  The guarded form.
     *
     * @return  array  The data
     *
     * @since   __DEPLOY_VERSION__
     */
    private function submit(Form $form): array
    {
        return $form->filter(['title' => 'T', 'published' => 1, 'state' => 1, 'access' => 5, 'created_by' => 99]);
    }

    /**
     * Without edit.state the published value is dropped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPublishedIsDroppedWithoutEditState(): void
    {
        $form = $this->makeForm();
        CwmformguardHelper::restrictState($form, 'server', 7, $this->userWith(['core.edit']));

        $data = $this->submit($form);

        $this->assertNull($data['published'] ?? null);
        $this->assertSame('T', $data['title']);
    }

    /**
     * A form that names the field `state` is covered as well.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testStateNamedFieldIsDroppedWithoutEditState(): void
    {
        $form = $this->makeForm('state');
        CwmformguardHelper::restrictState($form, 'server', 7, $this->userWith([]));

        $this->assertNull($this->submit($form)['state'] ?? null);
    }

    /**
     * With edit.state the published value is kept.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPublishedIsKeptWithEditState(): void
    {
        $form = $this->makeForm();
        CwmformguardHelper::restrictState($form, 'server', 7, $this->userWith(['core.edit.state']));

        $this->assertNotNull($this->submit($form)['published'] ?? null);
    }

    /**
     * Without core.edit the access level is dropped; without core.admin the owner is.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAccessAndOwnerAreDroppedWithoutPermission(): void
    {
        $form = $this->makeForm();
        CwmformguardHelper::restrictOwnership($form, 'server', 7, $this->userWith(['core.edit.state']));

        $data = $this->submit($form);

        $this->assertNull($data['access'] ?? null);
        $this->assertNull($data['created_by'] ?? null);
        $this->assertNotNull($data['published'] ?? null);
    }

    /**
     * A request that names no record, as a new form or an API create does, checks the component.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRequestWithoutAnIdUsesTheComponent(): void
    {
        $user                 = $this->userWith(['core.edit']);
        $previous             = Factory::$application;
        Factory::$application = new class ($user) {
            /**
             * Hold the signed-in user.
             *
             * @param   User  $user  The user the form filters run as.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(private User $user)
            {
            }

            /**
             * The signed-in user.
             *
             * @return  User  The user
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getIdentity(): User
            {
                return $this->user;
            }

            /**
             * An input with no id in it.
             *
             * @return  Input  The empty input
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getInput(): Input
            {
                return new Input([]);
            }
        };

        try {
            $form = $this->makeForm();
            CwmformguardHelper::restrictOwnership($form, 'message', null, $user);
            CwmformguardHelper::restrictState($form, 'message', null, $user);

            $data = $this->submit($form);

            $this->assertSame(5, (int) ($data['access'] ?? 0));
            $this->assertNull($data['published'] ?? null);
        } finally {
            Factory::$application = $previous;
        }
    }

    /**
     * An editor keeps the access level; only core.admin keeps the owner.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testEditorKeepsAccessButNotOwner(): void
    {
        $form = $this->makeForm();
        CwmformguardHelper::restrictOwnership($form, 'server', 7, $this->userWith(['core.edit']));

        $data = $this->submit($form);

        $this->assertSame(5, (int) $data['access']);
        $this->assertNull($data['created_by'] ?? null);
    }

    /**
     * An administrator keeps every field.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAdministratorKeepsEverything(): void
    {
        $form = $this->makeForm();
        $user = $this->userWith(['core.edit', 'core.edit.state', 'core.admin']);

        CwmformguardHelper::restrictState($form, 'server', 7, $user);
        CwmformguardHelper::restrictOwnership($form, 'server', 7, $user);

        $data = $this->submit($form);

        $this->assertSame(99, (int) $data['created_by']);
        $this->assertSame(5, (int) $data['access']);
        $this->assertNotNull($data['published'] ?? null);
    }

    /**
     * A form without the guarded fields is left alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testMissingFieldsAreSkipped(): void
    {
        $form = new Form('guard_plain');
        $form->load('<form><fieldset name="main"><field name="title" type="text" /></fieldset></form>');

        CwmformguardHelper::restrictState($form, 'server', 7, $this->userWith([]));
        CwmformguardHelper::restrictOwnership($form, 'server', 7, $this->userWith([]));

        $this->assertSame('T', $form->filter(['title' => 'T'])['title']);
    }

    /**
     * A signed-in user with the listed permissions.
     *
     * @param   string[]  $granted  Permissions the user holds.
     *
     * @return  User  A user that is not a guest
     *
     * @since   __DEPLOY_VERSION__
     */
    private function memberWith(array $granted): User
    {
        $user        = $this->userWith($granted);
        $user->guest = 0;

        return $user;
    }

    /**
     * A new record from a user who may not change state is unpublished.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testNewRecordWithoutEditStateIsUnpublished(): void
    {
        $row = (object) ['id' => 0, 'published' => 1];

        CwmformguardHelper::holdNewRecord($row, $this->memberWith(['core.create']));

        $this->assertSame(0, $row->published);
    }

    /**
     * A user with edit.state saves a new record as published.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testNewRecordWithEditStateStaysPublished(): void
    {
        $row = (object) ['id' => 0, 'published' => 1];

        CwmformguardHelper::holdNewRecord($row, $this->memberWith(['core.edit.state']));

        $this->assertSame(1, $row->published);
    }

    /**
     * An existing record keeps its stored state.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testExistingRecordKeepsItsState(): void
    {
        $row = (object) ['id' => 9, 'published' => 1];

        CwmformguardHelper::holdNewRecord($row, $this->memberWith([]));

        $this->assertSame(1, $row->published);
    }

    /**
     * Every model's prepareTable() applies the hold.
     *
     * @param   string  $class  The model class.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('modelProvider')]
    public function testModelHoldsNewRecords(string $class): void
    {
        $method = new \ReflectionMethod($class, 'prepareTable');
        $lines  = file($method->getFileName());
        $body   = implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString('CwmformguardHelper::holdNewRecord($table)', $body);
    }

    /**
     * Every model whose form carries an access level or owner.
     *
     * @return  array<string, array{0: string}>  The model class name, keyed by entity
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function modelProvider(): array
    {
        $names = [
            'Comment', 'Location', 'Mediafile', 'Message', 'Messagetype', 'Playlist',
            'Podcast', 'Serie', 'Server', 'Teacher', 'Template', 'Templatecode', 'Topic',
        ];
        $cases = [];

        foreach ($names as $name) {
            $cases[$name] = ['CWM\\Component\\Proclaim\\Administrator\\Model\\Cwm' . strtolower($name) . 'Model'];
        }

        return $cases;
    }

    /**
     * The model's getForm() applies the ownership guard before returning the form.
     *
     * @param   string  $class  The model class.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('modelProvider')]
    public function testModelFormIsGuarded(string $class): void
    {
        $method = new \ReflectionMethod($class, 'getForm');
        $lines  = file($method->getFileName());
        $body   = implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString('CwmformguardHelper::restrictOwnership(', $body);
    }
}
