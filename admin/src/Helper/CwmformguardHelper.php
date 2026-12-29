<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\User\User;

/**
 * Locks the form fields a user's permissions do not cover.
 *
 * A field that is only disabled still posts whatever a client sends, so each
 * restricted field is also given the `unset` filter, which drops it from the
 * submitted data: an existing record keeps its stored value and a new record
 * takes the column default. Published state follows `core.edit.state`, the
 * access level follows `core.edit`, and the owner follows `core.admin`.
 *
 * @since  __DEPLOY_VERSION__
 */
abstract class CwmformguardHelper
{
    /**
     * Names the published-state field goes by across the component's forms.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const array STATE_FIELDS = ['published', 'state'];

    /**
     * Lock the published-state field unless the user may change state.
     *
     * @param   Form      $form     The form being built.
     * @param   string    $section  The ACL section of the record, such as `server`.
     * @param   int|null  $id       The record id; null reads it from the request.
     * @param   ?User     $user     The user; null for the current user.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function restrictState(Form $form, string $section, ?int $id = null, ?User $user = null): void
    {
        $user  ??= Factory::getApplication()->getIdentity();
        $asset   = self::assetFor($section, $id);

        if ($user->authorise('core.edit.state', $asset)) {
            return;
        }

        self::lock($form, self::STATE_FIELDS);
    }

    /**
     * Save a new record unpublished when the user may not change state.
     *
     * Locking the field drops a submitted value, which would leave the column
     * default, and that is published on most tables. Called from a model's
     * prepareTable(), after the data is bound. An existing record keeps its
     * stored state, and so does anything saved with no signed-in user, such as
     * a console job.
     *
     * @param   object  $table  The table about to be stored.
     * @param   ?User   $user   The user; null for the current user.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function holdNewRecord(object $table, ?User $user = null): void
    {
        if (!empty($table->id) || !property_exists($table, 'published')) {
            return;
        }

        if ($user === null) {
            $app  = Factory::getApplication();
            $user = method_exists($app, 'getIdentity') ? $app->getIdentity() : null;
        }

        if ($user === null || $user->guest || $user->authorise('core.edit.state', 'com_proclaim')) {
            return;
        }

        $table->published = 0;
    }

    /**
     * Lock the access level and owner fields unless the user's permissions cover them.
     *
     * The access level needs `core.edit` on the record, or on the component for
     * a new record. The owner needs `core.admin` on the component.
     *
     * @param   Form      $form     The form being built.
     * @param   string    $section  The ACL section of the record, such as `server`.
     * @param   int|null  $id       The record id; null reads it from the request.
     * @param   ?User     $user     The user; null for the current user.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function restrictOwnership(Form $form, string $section, ?int $id = null, ?User $user = null): void
    {
        $user ??= Factory::getApplication()->getIdentity();

        if (!$user->authorise('core.edit', self::assetFor($section, $id))) {
            self::lock($form, ['access']);
        }

        if (!$user->authorise('core.admin', 'com_proclaim')) {
            self::lock($form, ['created_by']);
        }
    }

    /**
     * The asset a permission is checked on: the record's own, else the component's.
     *
     * @param   string    $section  The ACL section of the record.
     * @param   int|null  $id       The record id; null reads it from the request.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function assetFor(string $section, ?int $id): string
    {
        $id ??= self::requestId();

        return $id > 0 ? 'com_proclaim.' . $section . '.' . $id : 'com_proclaim';
    }

    /**
     * The id of the record being edited, as the request names it.
     *
     * The front end uses `a_id` to avoid clashing with other ids. A request
     * that names neither, such as a new record or an API create, gives 0.
     *
     * @return  int
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function requestId(): int
    {
        $input = Factory::getApplication()->getInput();

        return (int) ($input->getInt('a_id') ?: $input->getInt('id'));
    }

    /**
     * Disable the named fields, and drop them from submitted data.
     *
     * @param   Form      $form    The form being built.
     * @param   string[]  $fields  Field names; those the form lacks are skipped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function lock(Form $form, array $fields): void
    {
        foreach ($fields as $name) {
            if (!$form->getField($name)) {
                continue;
            }

            $form->setFieldAttribute($name, 'disabled', 'true');
            $form->setFieldAttribute($name, 'filter', 'unset');
        }
    }
}
