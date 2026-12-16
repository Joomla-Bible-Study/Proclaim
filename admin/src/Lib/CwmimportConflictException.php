<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Lib;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

/**
 * An import refused because the site already has a record, or a file, that
 * one of its entries would duplicate.
 *
 * It extends \RuntimeException, so a caller that catches any refusal still
 * catches this one; a caller that can tell the admin what to rename or delete
 * catches it first and reads the section, field and value.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmimportConflictException extends \RuntimeException
{
    /**
     * @param   string  $message  The importer's own description of the collision.
     * @param   string  $section  `teachers`, `series`, `messages`, `locations` or `files`.
     * @param   string  $field    `title`, `alias` or `dest`: what the existing record shares.
     * @param   string  $value    The name, alias or path that is already taken.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(
        string $message,
        public readonly string $section,
        public readonly string $field,
        public readonly string $value
    ) {
        parent::__construct($message);
    }
}
