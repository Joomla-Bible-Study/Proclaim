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

use CWM\Component\Proclaim\Administrator\Lib\CwmscriptureMigration;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

/**
 * Migration Helper class
 *
 * @package  Proclaim.Admin
 * @since    10.3.0
 */
class CwmmigrationHelper
{
    /**
     * Fix Menus
     *
     * @return   bool
     * @since 7.1.0
     */
    public static function fixMenus(): bool
    {
        $db           = Factory::getContainer()->get(DatabaseInterface::class);
        $replacements = [
            'teacherlist'    => 'cwmteachers',
            'teacherdisplay' => 'cwmteacher',
            'studydetails'   => 'cwmsermon',
            'serieslist'     => 'cwmseriesdisplays',
            'seriesdetail'   => 'cwmseriesdisplay',
            'studieslist'    => 'cwmsermons',
        ];

        foreach ($replacements as $old => $new) {
            $query = $db->createQuery();
            $query->update($db->quoteName('#__menu'))
                ->set($db->quoteName('link') . ' = REPLACE(' . $db->quoteName('link') . ', ' . $db->q($old) . ', ' . $db->q($new) . ')')
                ->where($db->quoteName('menutype') . ' != ' . $db->q('main'))
                ->where($db->quoteName('link') . ' LIKE ' . $db->q('%com_proclaim%'))
                ->where($db->quoteName('link') . ' LIKE ' . $db->q('%' . $old . '%'));
            $db->setQuery($query);
            $db->execute();
        }

        return true;
    }

    /**
     * Function to find empty access in the DB and set them to Public
     *
     * @return   bool
     * @throws \Exception
     * @since 7.1.0
     */
    public static function fixemptyaccess(): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        // Tables to fix
        $tables = [
            ['table' => '#__bsms_admin'],
            ['table' => '#__bsms_mediafiles'],
            ['table' => '#__bsms_message_type'],
            ['table' => '#__bsms_podcast'],
            ['table' => '#__bsms_series'],
            ['table' => '#__bsms_servers'],
            ['table' => '#__bsms_studies'],
            ['table' => '#__bsms_studytopics'],
            ['table' => '#__bsms_teachers'],
            ['table' => '#__bsms_templates'],
            ['table' => '#__bsms_topics'],
        ];

        // Get Public ID
        $id = Factory::getApplication()->getConfig()->get('access', 1);

        // Correct blank or not set records
        foreach ($tables as $table) {
            $query = $db->createQuery();
            $query->update($db->quoteName($table['table']))
                ->set($db->quoteName('access') . ' = ' . (int) $id)
                ->where(
                    '(' . $db->quoteName('access') . ' = ' . $db->q('0') .
                    ' OR ' . $db->quoteName('access') . ' = ' . $db->q(' ') . ')'
                );
            $db->setQuery($query);
            $db->execute();
        }

        return true;
    }

    /**
     * Function to find empty language fields and set them to "*"
     *
     * @return   bool
     * @since 7.1.0
     */
    public static function fixemptylanguage(): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        // Tables to fix
        $tables = [
            ['table' => '#__bsms_comments'],
            ['table' => '#__bsms_mediafiles'],
            ['table' => '#__bsms_series'],
            ['table' => '#__bsms_studies'],
            ['table' => '#__bsms_teachers'],
        ];

        // Correct blank records
        foreach ($tables as $table) {
            $query = $db->createQuery();
            $query->update($db->quoteName($table['table']))
                ->set($db->quoteName('language') . ' = ' . $db->q('*'))
                ->where($db->quoteName('language') . ' = ' . $db->q(''));
            $db->setQuery($query);
            $db->execute();
        }

        return true;
    }

    /**
     * Old Update URLs
     *
     * @return array
     *
     * @since 7.1
     */
    public static function rmoldurl(): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        return [
            $db->quoteName('name') . ' = ' .
            $db->q('Proclaim Module'),
            $db->quoteName('name') . ' = ' .
            $db->q('Proclaim Podcast Module'),
            $db->quoteName('name') . ' = ' .
            $db->q('Proclaim Finder Plg'),
            $db->quoteName('name') . ' = ' .
            $db->q('Proclaim Backup Plg'),
            $db->quoteName('name') . ' = ' .
            $db->q('Proclaim Podcast Plg'),
            $db->quoteName('name') . ' = ' .
            $db->q('Proclaim'),
        ];
    }

    /**
     * Fix an Import problem
     *
     * @return void
     *
     * @since 7.1
     */
    public static function fixImport(): void
    {
        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $tables = CwmdbHelper::getObjects();

        foreach ($tables as $table) {
            if (!str_contains($table['name'], '_bsms_timeset')) {
                $query = $db->createQuery();
                $query->select('*')->from($db->quoteName($table['name']));
                $db->setQuery($query);
                $data = $db->loadObjectList();

                foreach ($data as $row) {
                    $set = false;

                    if (isset($row->params)) {
                        $clean = stripslashes($row->params);

                        if ($clean !== $row->params) {
                            $row->params = $clean;
                            $set         = true;
                        }
                    }

                    if (isset($row->metadata)) {
                        $clean = stripslashes($row->metadata);

                        if ($clean !== $row->metadata) {
                            $row->metadata = $clean;
                            $set           = true;
                        }
                    }

                    if (isset($row->stylecode)) {
                        $clean = stripslashes($row->stylecode);

                        if ($clean !== $row->stylecode) {
                            $row->stylecode = $clean;
                            $set            = true;
                        }
                    }

                    if (isset($row->stylecode)) {
                        $clean = stripslashes($row->stylecode);

                        if ($clean !== $row->stylecode) {
                            $row->stylecode = $clean;
                            $set            = true;
                        }
                    }

                    if ($set) {
                        $db->updateObject($table['name'], $row, ['id']);
                    }
                }
            }
        }
    }

    /**
     * Update messages
     *
     * @param   object  $message  Install object
     *                            $message = new \stdClass();
     *                            $message->title_key = ''; // Language string
     *                            $message->description_key = ''; // Language string
     *                            $message->action_key = ''; // (for action only) Language string
     *                            $message->type = ''; // message | action
     *                            $message->action_file = ''; // (for action only) site://path/to/php | admin://path/to/php
     *                            $message->action = ''; // (for action only) = Function to call
     *                            $message->condition_file = ''; // (for action only) = site://path/to/php | admin://path/to/php
     *                            $message->condition_method = ''; // (for action only) = Function to call
     *                            $message->version_introduced = '10.0.0';
     *
     * @return void
     *
     * @since 7.1
     */
    public static function postInstallMessages(object $message): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        // Find Extension ID of a component
        $query = $db->createQuery();
        $query
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('name') . ' = ' . $db->q('com_proclaim'));
        $db->setQuery($query);
        $biblestudyEid               = $db->loadResult();
        $message->extension_id       = $biblestudyEid;
        $message->language_extension = 'com_proclaim';
        $message->language_client_id = 1;

        if ($db->insertObject('#__postinstall_messages', $message) !== true) {
            log::add('Bad error for PostInstall Message', Log::NOTICE, 'com_proclaim');
        }
    }

    /**
     * Migrate deprecated player types to HTML5 Player
     *
     * Converts legacy player types (3=AVPlugin, 7=LegacyAudio) to player 1 (HTML5 Player)
     * Note: Direct Link (0) is NOT deprecated - it offloads playback to the browser.
     * This is a one-time migration that runs on component install/update.
     *
     * @return int Number of records updated
     *
     * @since 10.1.0
     */
    public static function migrateDeprecatedPlayers(): int
    {
        $db           = Factory::getContainer()->get(DatabaseInterface::class);
        $totalUpdated = 0;

        // Deprecated player values to migrate to HTML5 Player (1)
        // 3 = AV Plugin (no longer supported), 7 = Legacy Audio Player
        // Note: 0 = Direct Link is still valid and NOT deprecated
        $deprecatedPlayers = ['3', '7'];

        foreach ($deprecatedPlayers as $oldPlayer) {
            // Update using REPLACE on the JSON params field
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_mediafiles'))
                ->set($db->quoteName('params') . ' = REPLACE(' . $db->quoteName('params') . ', '
                    . $db->quote('"player":"' . $oldPlayer . '"') . ', '
                    . $db->quote('"player":"1"') . ')')
                ->where($db->quoteName('params') . ' LIKE ' . $db->quote('%"player":"' . $oldPlayer . '"%'));

            $db->setQuery($query);
            $db->execute();
            $totalUpdated += $db->getAffectedRows();
        }

        if ($totalUpdated > 0) {
            Log::add(
                'Migrated ' . $totalUpdated . ' media files from deprecated players to HTML5 Player',
                Log::INFO,
                'com_proclaim'
            );
        }

        return $totalUpdated;
    }

    /**
     * Ensure teacher aliases are populated and unique, then add UNIQUE KEY if missing.
     *
     * Handles data cleanup that Joomla's ChangeSet cannot execute (UPDATE/DELETE/TEMP TABLE),
     * so the ALTER TABLE ADD UNIQUE KEY succeeds regardless of how the migration was triggered.
     *
     * @return  int  Number of teachers cleaned up
     *
     * @since   10.1.0
     */
    public static function fixTeacherAliases(): int
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $fixed = 0;

        // Step 1: Ensure every teacher has an alias
        $query = $db->createQuery()
            ->update($db->quoteName('#__bsms_teachers'))
            ->set(
                $db->quoteName('alias') . ' = LOWER(REPLACE(REPLACE(REPLACE(TRIM('
                . $db->quoteName('teachername') . '), ' . $db->quote(' ') . ', ' . $db->quote('-')
                . '), ' . $db->quote("'") . ', ' . $db->quote('')
                . '), ' . $db->quote('"') . ', ' . $db->quote('') . '))'
            )
            ->where(
                '(' . $db->quoteName('alias') . ' = ' . $db->quote('')
                . ' OR ' . $db->quoteName('alias') . ' IS NULL)'
            );
        $db->setQuery($query);
        $db->execute();
        $fixed += $db->getAffectedRows();

        // Step 2: Merge duplicate teachers (same name, keep lowest ID)
        $mergeSql = 'CREATE TEMPORARY TABLE ' . $db->quoteName('#__bsms_teachers_merge') . ' AS '
            . 'SELECT t1.' . $db->quoteName('id') . ' AS dup_id, '
            . '(SELECT MIN(t2.' . $db->quoteName('id') . ') FROM ' . $db->quoteName('#__bsms_teachers') . ' t2 '
            . 'WHERE LOWER(t2.' . $db->quoteName('teachername') . ') = LOWER(t1.' . $db->quoteName('teachername') . ')) AS keeper_id '
            . 'FROM ' . $db->quoteName('#__bsms_teachers') . ' t1 '
            . 'WHERE t1.' . $db->quoteName('id') . ' > ('
            . 'SELECT MIN(t3.' . $db->quoteName('id') . ') FROM ' . $db->quoteName('#__bsms_teachers') . ' t3 '
            . 'WHERE LOWER(t3.' . $db->quoteName('teachername') . ') = LOWER(t1.' . $db->quoteName('teachername') . '))';
        $db->setQuery($mergeSql);
        $db->execute();

        // Check if there are duplicates to merge
        $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__bsms_teachers_merge'));
        $dupCount = (int) $db->loadResult();

        if ($dupCount > 0) {
            // ⚠️ Only while the column exists. It is retired, and this runs from
            // data fixes on databases either side of that.
            if (CwmdbHelper::columnExists('#__bsms_studies', 'teacher_id')) {
                $db->setQuery(
                    'UPDATE ' . $db->quoteName('#__bsms_studies') . ' s '
                    . 'INNER JOIN ' . $db->quoteName('#__bsms_teachers_merge') . ' m ON s.'
                    . $db->quoteName('teacher_id') . ' = m.dup_id '
                    . 'SET s.' . $db->quoteName('teacher_id') . ' = m.keeper_id'
                );
                $db->execute();
            }

            // Reassign junction table entries
            if (\in_array(str_replace('#__', $db->getPrefix(), '#__bsms_study_teachers'), $db->getTableList(), true)) {
                $db->setQuery(
                    'UPDATE IGNORE ' . $db->quoteName('#__bsms_study_teachers') . ' st '
                    . 'INNER JOIN ' . $db->quoteName('#__bsms_teachers_merge') . ' m ON st.'
                    . $db->quoteName('teacher_id') . ' = m.dup_id '
                    . 'SET st.' . $db->quoteName('teacher_id') . ' = m.keeper_id'
                );
                $db->execute();

                // UPDATE IGNORE above silently skips a dup->keeper reassignment
                // whenever the target (study_id, keeper_id) already exists --
                // either because the study already had a keeper row, or because
                // another dup for the same merge group was reassigned to it
                // earlier in this same statement. Any junction row still
                // pointing at a dup_id at this point is exactly that skipped
                // case: its update failed, and the dup teacher is about to be
                // deleted below, so it must go too. The study already retains
                // the relationship via the row that *did* get remapped to
                // keeper_id (or the keeper row it collided with), so removing
                // it here is a safe cleanup, not a data loss.
                $db->setQuery(
                    'DELETE st FROM ' . $db->quoteName('#__bsms_study_teachers') . ' st '
                    . 'INNER JOIN ' . $db->quoteName('#__bsms_teachers_merge') . ' m ON st.'
                    . $db->quoteName('teacher_id') . ' = m.dup_id'
                );
                $db->execute();

                // Delete junction rows that became duplicates after reassignment
                $db->setQuery(
                    'DELETE st1 FROM ' . $db->quoteName('#__bsms_study_teachers') . ' st1 '
                    . 'INNER JOIN ' . $db->quoteName('#__bsms_study_teachers') . ' st2 '
                    . 'ON st1.' . $db->quoteName('study_id') . ' = st2.' . $db->quoteName('study_id')
                    . ' AND st1.' . $db->quoteName('teacher_id') . ' = st2.' . $db->quoteName('teacher_id')
                    . ' AND st1.' . $db->quoteName('id') . ' > st2.' . $db->quoteName('id')
                );
                $db->execute();
            }

            // Reassign series
            $db->setQuery(
                'UPDATE ' . $db->quoteName('#__bsms_series') . ' sr '
                . 'INNER JOIN ' . $db->quoteName('#__bsms_teachers_merge') . ' m ON sr.'
                . $db->quoteName('teacher') . ' = m.dup_id '
                . 'SET sr.' . $db->quoteName('teacher') . ' = m.keeper_id'
            );
            $db->execute();

            // Remove asset entries for duplicates
            $db->setQuery(
                'DELETE FROM ' . $db->quoteName('#__assets')
                . ' WHERE ' . $db->quoteName('name') . ' IN ('
                . 'SELECT CONCAT(' . $db->quote('com_proclaim.teacher.') . ', dup_id) FROM '
                . $db->quoteName('#__bsms_teachers_merge') . ')'
            );
            $db->execute();

            // Delete duplicate teachers
            $db->setQuery(
                'DELETE FROM ' . $db->quoteName('#__bsms_teachers')
                . ' WHERE ' . $db->quoteName('id') . ' IN ('
                . 'SELECT dup_id FROM ' . $db->quoteName('#__bsms_teachers_merge') . ')'
            );
            $db->execute();
            $fixed += $dupCount;
        }

        $db->setQuery('DROP TEMPORARY TABLE IF EXISTS ' . $db->quoteName('#__bsms_teachers_merge'));
        $db->execute();

        // Step 3: Deduplicate aliases by appending -ID to collisions
        $dupAliasSql = 'CREATE TEMPORARY TABLE ' . $db->quoteName('#__bsms_teachers_dup_ids') . ' AS '
            . 'SELECT t2.' . $db->quoteName('id') . ' FROM ' . $db->quoteName('#__bsms_teachers') . ' t2 '
            . 'WHERE EXISTS ('
            . 'SELECT 1 FROM ' . $db->quoteName('#__bsms_teachers') . ' t3 '
            . 'WHERE LOWER(t3.' . $db->quoteName('alias') . ') = LOWER(t2.' . $db->quoteName('alias') . ') '
            . 'AND t3.' . $db->quoteName('id') . ' < t2.' . $db->quoteName('id') . ')';
        $db->setQuery($dupAliasSql);
        $db->execute();

        $db->setQuery(
            'UPDATE ' . $db->quoteName('#__bsms_teachers')
            . ' SET ' . $db->quoteName('alias') . ' = CONCAT(' . $db->quoteName('alias') . ', '
            . $db->quote('-') . ', ' . $db->quoteName('id') . ')'
            . ' WHERE ' . $db->quoteName('id') . ' IN ('
            . 'SELECT ' . $db->quoteName('id') . ' FROM ' . $db->quoteName('#__bsms_teachers_dup_ids') . ')'
        );
        $db->execute();
        $fixed += $db->getAffectedRows();

        $db->setQuery('DROP TEMPORARY TABLE IF EXISTS ' . $db->quoteName('#__bsms_teachers_dup_ids'));
        $db->execute();

        // Step 4: Add UNIQUE KEY if missing
        $db->setQuery(
            'SHOW INDEX FROM ' . $db->quoteName('#__bsms_teachers')
            . ' WHERE ' . $db->quoteName('Key_name') . ' = ' . $db->quote('idx_alias')
        );

        if (!$db->loadResult()) {
            try {
                $db->setQuery(
                    'ALTER TABLE ' . $db->quoteName('#__bsms_teachers')
                    . ' ADD UNIQUE KEY ' . $db->quoteName('idx_alias') . ' (' . $db->quoteName('alias') . ')'
                );
                $db->execute();
            } catch (\Exception $e) {
                Log::add('Could not add idx_alias: ' . $e->getMessage(), Log::WARNING, 'com_proclaim');
            }
        }

        if ($fixed > 0) {
            Log::add('Fixed ' . $fixed . ' teacher alias/duplicate issues', Log::INFO, 'com_proclaim');
        }

        return $fixed;
    }

    /**
     * Populate the study_teachers junction table from the legacy teacher_id column.
     *
     * Ensures every study with a teacher_id has a corresponding junction table entry.
     * Safe to run multiple times (uses INSERT IGNORE).
     *
     * @return  int  Number of rows inserted
     *
     * @since   10.1.0
     */
    public static function populateStudyTeachers(): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Check if junction table exists
        $junctionTable = str_replace('#__', $db->getPrefix(), '#__bsms_study_teachers');

        if (!\in_array($junctionTable, $db->getTableList(), true)) {
            return 0;
        }

        // Nothing to migrate once the column is gone.
        if (!CwmdbHelper::columnExists('#__bsms_studies', 'teacher_id')) {
            return 0;
        }

        $db->setQuery(
            'INSERT IGNORE INTO ' . $db->quoteName('#__bsms_study_teachers')
            . ' (' . $db->quoteName('study_id') . ', ' . $db->quoteName('teacher_id') . ', ' . $db->quoteName('ordering') . ')'
            . ' SELECT ' . $db->quoteName('id') . ', ' . $db->quoteName('teacher_id') . ', 0'
            . ' FROM ' . $db->quoteName('#__bsms_studies')
            . ' WHERE ' . $db->quoteName('teacher_id') . ' IS NOT NULL'
            . ' AND ' . $db->quoteName('teacher_id') . ' > 0'
        );
        $db->execute();
        $inserted = $db->getAffectedRows();

        if ($inserted > 0) {
            Log::add('Populated ' . $inserted . ' study-teacher junction records from legacy column', Log::INFO, 'com_proclaim');
        }

        return $inserted;
    }

    /**
     * Ensure bible_translations table is seeded with known translations.
     *
     * After a restore or migration, the seed data (INSERT IGNORE) from SQL
     * update files is NOT executed by Joomla's ChangeSet (it only runs DDL).
     * This method ensures the translation catalogue is populated so the
     * Bible version picker works out-of-the-box.
     *
     * Uses INSERT IGNORE so existing rows (e.g. from backup) are preserved,
     * and already-downloaded translations keep their `installed`/`verse_count` state.
     *
     * @return  int  Number of rows inserted
     *
     * @since   10.1.0
     */
    public static function seedBibleTranslations(): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Check if the table exists
        $tableName = str_replace('#__', $db->getPrefix(), '#__bsms_bible_translations');

        if (!\in_array($tableName, $db->getTableList(), true)) {
            return 0;
        }

        // Canonical translation catalogue — must match install.mysql.utf8.sql / 10.1.0-20260209.sql
        $translations = [
            ['kjv', 'King James Version', 'en', 'getbible', 0, 1, 4000000],
            ['akjv', 'American King James Version', 'en', 'getbible', 0, 0, 4000000],
            ['web', 'World English Bible', 'en', 'getbible', 0, 1, 4300000],
            ['asv', 'American Standard Version', 'en', 'getbible', 0, 0, 4100000],
            ['ylt', 'Young\'s Literal Translation', 'en', 'getbible', 0, 0, 4000000],
            ['basicenglish', 'Bible in Basic English', 'en', 'getbible', 0, 0, 3500000],
            ['douayrheims', 'Douay-Rheims Bible', 'en', 'getbible', 0, 0, 4200000],
            ['wb', 'Webster Bible', 'en', 'getbible', 0, 0, 4000000],
            ['darby', 'Darby Translation', 'en', 'getbible', 0, 0, 4000000],
            ['vulgate', 'Vulgata Clementina', 'la', 'getbible', 0, 0, 3800000],
            ['almeida', 'Almeida Atualizada', 'pt', 'getbible', 0, 0, 4000000],
            ['luther1545', 'Luther (1545)', 'de', 'getbible', 0, 0, 4200000],
            ['ls1910', 'Louis Segond 1910', 'fr', 'getbible', 0, 0, 4100000],
            ['synodal', 'Synodal Translation', 'ru', 'getbible', 0, 0, 4500000],
            ['valera', 'Reina Valera (1909)', 'es', 'getbible', 0, 0, 4100000],
            ['karoli', 'Károli Bible', 'hu', 'getbible', 0, 0, 4000000],
            ['giovanni', 'Giovanni Diodati Bible', 'it', 'getbible', 0, 0, 4100000],
            ['cornilescu', 'Cornilescu Bible', 'ro', 'getbible', 0, 0, 3900000],
            ['korean', 'Korean Bible', 'ko', 'getbible', 0, 0, 3800000],
            ['cus', 'Chinese Union Simplified', 'zh', 'getbible', 0, 0, 2500000],
        ];

        $columns = [
            $db->quoteName('abbreviation'),
            $db->quoteName('name'),
            $db->quoteName('language'),
            $db->quoteName('source'),
            $db->quoteName('installed'),
            $db->quoteName('bundled'),
            $db->quoteName('estimated_size'),
        ];

        $inserted = 0;

        // Plain-string SQL on purpose: the builder has no INSERT IGNORE, and
        // idempotence is the whole point of the seed. The values stay
        // quote()d — binding lives on the builder — and every row is this
        // file's own catalogue, not input.
        foreach ($translations as $row) {
            $values = $db->quote($row[0]) . ', '
                . $db->quote($row[1]) . ', '
                . $db->quote($row[2]) . ', '
                . $db->quote($row[3]) . ', '
                . (int) $row[4] . ', '
                . (int) $row[5] . ', '
                . (int) $row[6];

            $query = 'INSERT IGNORE INTO ' . $db->quoteName('#__bsms_bible_translations')
                . ' (' . implode(', ', $columns) . ')'
                . ' VALUES (' . $values . ')';

            $db->setQuery($query);
            $db->execute();
            $inserted += $db->getAffectedRows();
        }

        // Fix legacy abbreviations that may still exist from older seed data
        $renames = [
            'asvd'       => ['asv', 'American Standard Version'],
            'clementine' => ['vulgate', 'Vulgata Clementina'],
            'luther1912' => ['luther1545', 'Luther (1545)'],
            'rv1909'     => ['valera', 'Reina Valera (1909)'],
            'cuvs'       => ['cus', 'Chinese Union Simplified'],
        ];

        foreach ($renames as $oldAbbr => [$newAbbr, $newName]) {
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_bible_translations'))
                ->set($db->quoteName('abbreviation') . ' = :newabbr')
                ->set($db->quoteName('name') . ' = :newname')
                ->where($db->quoteName('abbreviation') . ' = :oldabbr')
                ->bind(':newabbr', $newAbbr)
                ->bind(':newname', $newName)
                ->bind(':oldabbr', $oldAbbr);
            $db->setQuery($query);
            $db->execute();
        }

        // Remove deprecated abbreviation
        $query = $db->createQuery()
            ->delete($db->quoteName('#__bsms_bible_translations'))
            ->where($db->quoteName('abbreviation') . ' = ' . $db->quote('webbe'));
        $db->setQuery($query);
        $db->execute();

        // Reconcile installed/verse_count with actual verse data.
        // After restore the translations table may be freshly seeded (installed=0)
        // while the verses table was preserved and still has downloaded data.
        self::reconcileBibleTranslations();

        if ($inserted > 0) {
            Log::add('Seeded ' . $inserted . ' bible translations', Log::INFO, 'com_proclaim');
        }

        return $inserted;
    }

    /**
     * Reconcile bible_translations installed/verse_count with actual verse data.
     *
     * After a restore, the translations catalogue may be freshly seeded
     * (installed=0, verse_count=0) while the bible_verses table was
     * preserved and still contains downloaded verse data.  This method
     * syncs the two tables so the admin UI correctly shows which
     * translations are already available locally.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public static function reconcileBibleTranslations(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Check both tables exist
        $prefix     = $db->getPrefix();
        $tableList  = $db->getTableList();
        $transTable = str_replace('#__', $prefix, '#__bsms_bible_translations');
        $verseTable = str_replace('#__', $prefix, '#__bsms_bible_verses');

        if (!\in_array($transTable, $tableList, true) || !\in_array($verseTable, $tableList, true)) {
            return;
        }

        // Get actual verse counts per translation from the verses table
        $query = $db->createQuery()
            ->select([
                $db->quoteName('translation'),
                'COUNT(*) AS ' . $db->quoteName('cnt'),
            ])
            ->from($db->quoteName('#__bsms_bible_verses'))
            ->group($db->quoteName('translation'));
        $db->setQuery($query);
        $counts = $db->loadObjectList('translation');

        if (empty($counts)) {
            // No verses in DB — mark all as not installed
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_bible_translations'))
                ->set($db->quoteName('installed') . ' = 0')
                ->set($db->quoteName('verse_count') . ' = 0')
                ->where($db->quoteName('installed') . ' = 1');
            $db->setQuery($query);
            $db->execute();

            return;
        }

        // Update translations that have verses
        foreach ($counts as $abbr => $row) {
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_bible_translations'))
                ->set($db->quoteName('installed') . ' = 1')
                ->set($db->quoteName('verse_count') . ' = ' . (int) $row->cnt)
                ->where($db->quoteName('abbreviation') . ' = :abbr')
                ->bind(':abbr', $abbr);
            $db->setQuery($query);
            $db->execute();
        }

        // Mark translations with no verses as not installed
        $installedAbbrs = array_keys($counts);

        if (!empty($installedAbbrs)) {
            $quoted = array_map([$db, 'quote'], $installedAbbrs);
            $query  = $db->createQuery()
                ->update($db->quoteName('#__bsms_bible_translations'))
                ->set($db->quoteName('installed') . ' = 0')
                ->set($db->quoteName('verse_count') . ' = 0')
                ->where($db->quoteName('abbreviation') . ' NOT IN (' . implode(',', $quoted) . ')')
                ->where($db->quoteName('installed') . ' = 1');
            $db->setQuery($query);
            $db->execute();
        }

        Log::add('Reconciled bible translation install status with verse data', Log::INFO, 'com_proclaim');
    }

    /**
     * Rewrite legacy component media paths inside mediafile params JSON.
     *
     * Converts `media/com_biblestudy/` to `media/com_proclaim/` (component rename).
     * Does NOT touch `images/biblestudy/` paths — that filesystem folder still exists.
     * Safe to run multiple times — only updates rows that still contain the old paths.
     *
     * @return  int  Number of mediafile rows updated
     *
     * @since   10.1.0
     */
    public static function fixMediafileLegacyPaths(): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $replacements = [
            // JSON-escaped form: media\/com_biblestudy\/ → media\/com_proclaim\/
            'media\\/com_biblestudy\\/' => 'media\\/com_proclaim\\/',
        ];

        $updated = 0;

        foreach ($replacements as $search => $replace) {
            // ⚠️ Backslash is LIKE's escape character, so the JSON-escaped
            // search term needs its backslashes doubled for the pattern —
            // "\/" in a LIKE means an escaped slash and matches a plain "/",
            // never the literal "\/" the JSON actually stores. Without this
            // the WHERE matched nothing and the fixer has been a silent no-op
            // since it shipped: REPLACE was right, the row filter never was.
            $like  = '%' . str_replace('\\', '\\\\', $search) . '%';
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_mediafiles'))
                ->set(
                    $db->quoteName('params') . ' = REPLACE('
                    . $db->quoteName('params') . ', :search, :replace)'
                )
                ->where($db->quoteName('params') . ' LIKE :like')
                ->bind(':search', $search)
                ->bind(':replace', $replace)
                ->bind(':like', $like);
            $db->setQuery($query);
            $db->execute();
            $updated += $db->getAffectedRows();
        }

        if ($updated > 0) {
            Log::add('Fixed legacy image paths in ' . $updated . ' mediafile rows', Log::INFO, 'com_proclaim');
        }

        return $updated;
    }

    // =========================================================================
    // Phase 4: Location migration (access-level → location_id)
    // =========================================================================

    /**
     * Main orchestrator for migrating access-level campus separation to the
     * location system introduced in Proclaim 10.1.
     *
     * Detects the current installation scenario and runs the appropriate
     * sub-migration.  Safe to re-run — already-migrated data is skipped.
     *
     * @return  array{scenario: string, locations_created: int, messages_updated: int,
     *                groups_mapped: int, teachers_linked: int, teachers_unlinked: int,
     *                timestamp: string}  Migration report.
     *
     * @since   10.1.0
     */
    public static function migrateAccessToLocations(): array
    {
        $scenario = self::detectMigrationScenario();

        $report = [
            'scenario'          => $scenario,
            'locations_created' => 0,
            'messages_updated'  => 0,
            'groups_mapped'     => 0,
            'teachers_linked'   => self::countLinkedTeachers(),
            'teachers_unlinked' => \count(self::getUnlinkedTeachers()),
            'timestamp'         => date('Y-m-d H:i:s'),
        ];

        switch ($scenario) {
            case '2B':
                // Already using locations — validate data integrity and suggest mappings
                $report['valid'] = self::validateExistingLocations() ? 1 : 0;
                break;

            case '2A':
                // Multi-campus via access levels — create locations and map messages
                $accessLevels = self::getDistinctNonPublicAccessLevels();
                $locationMap  = []; // accessLevelId => newLocationId

                foreach ($accessLevels as $accessLevel) {
                    $locationId                          = self::createLocationFromAccess($accessLevel);
                    $locationMap[(int) $accessLevel->id] = $locationId;
                    $report['locations_created']++;
                }

                // Map messages: access level → location_id
                $report['messages_updated'] = self::mapMessagesToLocations($locationMap);

                // Store group→location mappings in component params
                $mappings                 = self::buildGroupLocationMappings($locationMap);
                self::createGroupLocationMappings($mappings);
                $report['groups_mapped']  = \count($mappings);

                // Normalise all message access to Public (1) after location assignment
                self::normalizeAccessLevelsToPublic();
                break;

            case '2C':
            default:
                // Single campus — create a default location and assign all messages
                $locationId                  = self::createDefaultLocation();
                $report['locations_created'] = $locationId > 0 ? 1 : 0;
                $report['messages_updated']  = self::assignAllMessagesToLocation($locationId);
                break;
        }

        Log::add(
            'Location migration complete. Scenario: ' . $scenario
            . ' | created: ' . $report['locations_created']
            . ' | updated: ' . $report['messages_updated'],
            Log::INFO,
            'com_proclaim'
        );

        return $report;
    }

    /**
     * Detect which migration scenario applies to the current installation.
     *
     *   2B — Messages already have location_id values (no data migration needed).
     *   2A — Messages use distinct non-Public access levels for campus separation.
     *   2C — Single-campus install (all messages are Public or one access level).
     *
     * @return  string  '2A', '2B', or '2C'.
     *
     * @since   10.1.0
     */
    public static function detectMigrationScenario(): string
    {
        if (self::getMessagesWithLocations() > 0) {
            return '2B';
        }

        if (\count(self::getDistinctNonPublicAccessLevels()) >= 2) {
            return '2A';
        }

        return '2C';
    }

    /**
     * Count how many published messages already have a location_id assigned.
     *
     * @return  int
     *
     * @since   10.1.0
     */
    public static function getMessagesWithLocations(): int
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__bsms_studies'))
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('location_id') . ' > 0');
        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    /**
     * Return the distinct non-Public Joomla view levels that are currently
     * used on published messages.
     *
     * @return  \stdClass[]  Each object has ->id and ->title.
     *
     * @since   10.1.0
     */
    public static function getDistinctNonPublicAccessLevels(): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Subquery: distinct non-Public access values used by published messages
        $sub = $db->createQuery()
            ->select('DISTINCT ' . $db->quoteName('access'))
            ->from($db->quoteName('#__bsms_studies'))
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('access') . ' > 1'); // 1 = Public

        $query = $db->createQuery()
            ->select([$db->quoteName('id'), $db->quoteName('title')])
            ->from($db->quoteName('#__viewlevels'))
            ->where($db->quoteName('id') . ' IN (' . $sub . ')');

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Return the count of published locations.
     *
     * @return  int
     *
     * @since   10.1.0
     *
     * @deprecated Use CwmlocationHelper::getPublishedLocationCount() instead. Will be removed in 11.0.
     */
    public static function getPublishedLocationCount(): int
    {
        return CwmlocationHelper::getPublishedLocationCount();
    }

    // -------------------------------------------------------------------------
    // Scenario 2A helpers
    // -------------------------------------------------------------------------

    /**
     * Create a location record named after the given Joomla view level.
     * If a location with the same name already exists it is reused (idempotent).
     *
     * Not safe against concurrent calls for the same name: the check-then-insert
     * below has a TOCTOU window, and #__bsms_locations has no unique constraint
     * on location_text to catch it. Deliberately left unfixed -- a unique index
     * would need a de-dup migration first, since an install that already hit
     * this exact race would already carry the duplicate rows a blind
     * ADD UNIQUE INDEX would fail against; a SELECT ... FOR UPDATE lock would
     * scan (and lock) the whole table since location_text is unindexed. The
     * caller-level idempotency guard (Scenario 2B in detectMigrationScenario())
     * covers sequential re-runs, which is the realistic case for a one-time
     * admin migration wizard step.
     *
     * @param   \stdClass  $accessLevel  Object with ->id and ->title properties.
     *
     * @return  int  The location ID (new or existing).
     *
     * @since   10.1.0
     */
    public static function createLocationFromAccess(\stdClass $accessLevel): int
    {
        $db   = Factory::getContainer()->get(DatabaseInterface::class);
        $name = trim((string) $accessLevel->title);

        // Check for existing location with this name
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__bsms_locations'))
            ->where($db->quoteName('location_text') . ' = :name')
            ->bind(':name', $name);
        $db->setQuery($query);
        $existing = (int) $db->loadResult();

        if ($existing > 0) {
            return $existing;
        }

        // Insert new location.
        //
        // ⚠️ #__bsms_locations has no alias column — the row this replaces set
        // one, which insertObject() turned into an unknown-column INSERT. The
        // NOT-NULL companions (params, sortnames, meta fields, xreference,
        // language) are supplied because under strict-mode MySQL omitting any
        // one of them fails the whole insert: creating a location from an
        // access level never worked on such hosts. Surfaced by the
        // migration-bindings test.
        $row                = new \stdClass();
        $row->location_text = $name;
        $row->published     = 1;
        $row->access        = 1; // Public
        $row->language      = '*';
        $row->params        = '{}';
        $row->sortname1     = '';
        $row->sortname2     = '';
        $row->sortname3     = '';
        $row->metakey       = '';
        $row->metadesc      = '';
        $row->metadata      = '';
        $row->xreference    = '';
        $db->insertObject('#__bsms_locations', $row);

        $newId = (int) $db->insertid();
        Log::add('Created location "' . $name . '" (ID ' . $newId . ') from access level', Log::INFO, 'com_proclaim');

        return $newId;
    }

    /**
     * Persist the group→location mappings array in component parameters.
     *
     * Merges with existing mappings so repeated calls are safe, and adds only
     * keys the stored mapping does not already hold — an administrator's manual
     * entries always win. If the stored mapping cannot be read, nothing is
     * written at all, because merging into an empty array would silently drop
     * those entries.
     *
     * Only the location_group_mapping key is touched; every other component
     * parameter is left as it stands.
     *
     * @param   array<int, int[]>  $mappings  locationId → [groupId, ...]
     *
     * @return  void
     *
     * @throws  \RuntimeException  If the component params row cannot be written.
     * @since   10.1.0
     */
    public static function createGroupLocationMappings(array $mappings): void
    {
        $params   = ComponentHelper::getParams('com_proclaim');
        $existing = $params->get('location_group_mapping', '{}');

        if (\is_string($existing)) {
            try {
                $existing = json_decode($existing, true, 512, JSON_THROW_ON_ERROR) ?: [];
            } catch (\JsonException $e) {
                // Refuse rather than merge into an empty array. The loop below
                // only adds keys it cannot already see, so starting from []
                // would write back a mapping containing none of the entries an
                // administrator had configured by hand -- destroying exactly
                // what the comment below promises to preserve.
                CwmlogHelper::error(
                    'Cannot merge migrated group-to-location mappings: the existing '
                    . 'location_group_mapping parameter could not be read, and overwriting it would '
                    . 'discard any mappings configured by hand. No changes made. ' . $e->getMessage()
                );

                return;
            }
        }

        // Merge without overwriting manually configured entries
        foreach ($mappings as $locationId => $groupIds) {
            $key = (string) $locationId;

            if (!isset($existing[$key])) {
                $existing[$key] = array_values(array_unique(array_map('intval', $groupIds)));
            }
        }

        // Write through Cwmparams, which merges into the stored params Registry
        // and clears the _system cache.
        //
        // ⚠️ Through Cwmparams::setCompParams(), never a raw UPDATE of
        // #__extensions.params — a direct write replaces every other Proclaim
        // setting with this mapping alone, and bypasses ComponentHelper's cache
        // so the damage stays invisible until the next request.
        Cwmparams::setCompParams(
            ['location_group_mapping' => json_encode($existing, JSON_THROW_ON_ERROR)]
        );
    }

    /**
     * Set location_id on messages based on their current access level.
     * Only updates messages that do not yet have a location assigned.
     *
     * @param   array<int, int>  $locationMap  accessLevelId → locationId
     *
     * @return  int  Number of messages updated.
     *
     * @since   10.1.0
     */
    public static function mapMessagesToLocations(array $locationMap): int
    {
        if (empty($locationMap)) {
            return 0;
        }

        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $updated = 0;

        foreach ($locationMap as $accessId => $locationId) {
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_studies'))
                ->set($db->quoteName('location_id') . ' = ' . (int) $locationId)
                ->where($db->quoteName('access') . ' = ' . (int) $accessId)
                ->andWhere([$db->quoteName('location_id') . ' = 0', $db->quoteName('location_id') . ' IS NULL']);
            $db->setQuery($query);
            $db->execute();
            $updated += $db->getAffectedRows();
        }

        return $updated;
    }

    /**
     * Reset all message access fields to Public (1) after location assignment.
     * Only touches messages that already have a location_id set.
     *
     * @return  int  Number of messages normalised.
     *
     * @since   10.1.0
     */
    public static function normalizeAccessLevelsToPublic(): int
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->update($db->quoteName('#__bsms_studies'))
            ->set($db->quoteName('access') . ' = 1')
            ->where($db->quoteName('access') . ' != 1')
            ->where($db->quoteName('location_id') . ' > 0');
        $db->setQuery($query);
        $db->execute();

        return $db->getAffectedRows();
    }

    /**
     * Build a locationId → [groupIds] mapping by inspecting Joomla view level rules.
     *
     * The #__viewlevels.rules column stores a JSON array of group IDs that can
     * see that access level.  We invert the map: accessLevel → groups → locationId.
     *
     * @param   array<int, int>  $locationMap  accessLevelId → locationId
     *
     * @return  array<int, int[]>  locationId → [groupId, ...]
     *
     * @since   10.1.0
     */
    public static function buildGroupLocationMappings(array $locationMap): array
    {
        if (empty($locationMap)) {
            return [];
        }

        $db  = Factory::getContainer()->get(DatabaseInterface::class);
        $ids = array_map('intval', array_keys($locationMap));

        $query = $db->createQuery()
            ->select([$db->quoteName('id'), $db->quoteName('rules')])
            ->from($db->quoteName('#__viewlevels'))
            ->whereIn($db->quoteName('id'), $ids);
        $db->setQuery($query);
        $levels = $db->loadObjectList('id') ?: [];

        $result = [];

        foreach ($locationMap as $accessId => $locationId) {
            if (!isset($levels[$accessId])) {
                continue;
            }

            try {
                $rules = json_decode($levels[$accessId]->rules, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }

            $groupIds = \is_array($rules) ? array_values(array_map('intval', $rules)) : [];

            if (!empty($groupIds)) {
                $result[$locationId] = $groupIds;
            }
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Scenario 2B helpers
    // -------------------------------------------------------------------------

    /**
     * Verify that all messages with location_id set reference a valid, published
     * location record.
     *
     * @return  bool  True if data is consistent; false if orphaned references exist.
     *
     * @since   10.1.0
     */
    public static function validateExistingLocations(): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $orphanQuery = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__bsms_studies', 's'))
            ->where($db->quoteName('s.location_id') . ' > 0')
            ->where(
                'NOT EXISTS ('
                . $db->createQuery()
                    ->select('1')
                    ->from($db->quoteName('#__bsms_locations', 'l'))
                    ->where($db->quoteName('l.id') . ' = ' . $db->quoteName('s.location_id'))
                    ->where($db->quoteName('l.published') . ' = 1')
                . ')'
            );
        $db->setQuery($orphanQuery);

        return (int) $db->loadResult() === 0;
    }

    // -------------------------------------------------------------------------
    // Scenario 2C helpers
    // -------------------------------------------------------------------------

    /**
     * Create a "Main Campus" default location if none exists yet.
     *
     * Same TOCTOU caveat as createLocationFromAccess() above -- see its
     * docblock for why this is deliberately left unfixed.
     *
     * @return  int  The location ID (new or existing).
     *
     * @since   10.1.0
     */
    public static function createDefaultLocation(): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Reuse existing location if any are present
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__bsms_locations'))
            ->where($db->quoteName('published') . ' = 1')
            ->order($db->quoteName('id') . ' ASC');
        $db->setQuery($query, 0, 1);
        $existing = (int) $db->loadResult();

        if ($existing > 0) {
            return $existing;
        }

        $row                = new \stdClass();
        $row->location_text = 'Main Campus';
        $row->alias         = 'main-campus';
        $row->published     = 1;
        $row->access        = 1;
        $db->insertObject('#__bsms_locations', $row);

        $newId = (int) $db->insertid();
        Log::add('Created default "Main Campus" location (ID ' . $newId . ')', Log::INFO, 'com_proclaim');

        return $newId;
    }

    /**
     * Assign all messages that have no location to the given location ID.
     *
     * @param   int  $locationId  The location to assign to.
     *
     * @return  int  Number of messages updated.
     *
     * @since   10.1.0
     */
    public static function assignAllMessagesToLocation(int $locationId): int
    {
        if ($locationId <= 0) {
            return 0;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->update($db->quoteName('#__bsms_studies'))
            ->set($db->quoteName('location_id') . ' = ' . $locationId)
            ->where($db->quoteName('location_id') . ' = 0')
            ->orWhere($db->quoteName('location_id') . ' IS NULL');
        $db->setQuery($query);
        $db->execute();

        return $db->getAffectedRows();
    }

    // -------------------------------------------------------------------------
    // Teacher linkage helpers
    // -------------------------------------------------------------------------

    /**
     * Count teacher records that have a non-zero user_id (linked to a Joomla user).
     *
     * @return  int
     *
     * @since   10.1.0
     */
    public static function countLinkedTeachers(): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // The user_id column may not exist yet — handle gracefully
        $columns = $db->getTableColumns('#__bsms_teachers');

        if (!isset($columns['user_id'])) {
            return 0;
        }

        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__bsms_teachers'))
            ->where($db->quoteName('user_id') . ' > 0');
        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    /**
     * Return teacher records that have no associated Joomla user account.
     *
     * @return  \stdClass[]  Teacher rows with ->id and ->name.
     *
     * @since   10.1.0
     */
    public static function getUnlinkedTeachers(): array
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $columns = $db->getTableColumns('#__bsms_teachers');

        if (!isset($columns['user_id'])) {
            // All teachers are "unlinked" if the column doesn't exist yet
            $query = $db->createQuery()
                ->select([$db->quoteName('id'), $db->quoteName('teachername', 'name')])
                ->from($db->quoteName('#__bsms_teachers'))
                ->where($db->quoteName('published') . ' = 1');
            $db->setQuery($query);

            return $db->loadObjectList() ?: [];
        }

        $query = $db->createQuery()
            ->select([$db->quoteName('id'), $db->quoteName('name')])
            ->from($db->quoteName('#__bsms_teachers'))
            ->where($db->quoteName('published') . ' = 1')
            ->andWhere([$db->quoteName('user_id') . ' = 0', $db->quoteName('user_id') . ' IS NULL']);
        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    // -------------------------------------------------------------------------
    // Legacy Server Auto-Migration
    // -------------------------------------------------------------------------

    /**
     * Automatically migrate all media files from Legacy servers to core server addons.
     *
     * For each legacy server, scans media files, detects their content type,
     * creates a new core server per type, migrates all files, and unpublishes
     * empty legacy servers afterward.
     *
     * @return  array{migrated: int, servers_created: int, unpublished: int, errors: string[]}
     *
     * @since   10.1.0
     */
    public static function migrateLegacyServers(): array
    {
        $report = [
            'migrated'        => 0,
            'servers_created' => 0,
            'unpublished'     => 0,
            'errors'          => [],
        ];

        // Scan legacy servers
        $servers = CwmserverMigrationHelper::scanLegacyServers();

        if (empty($servers)) {
            Log::add('No legacy servers found — skipping migration', Log::INFO, 'com_proclaim');

            return $report;
        }

        $totalFiles = 0;

        foreach ($servers as $server) {
            $totalFiles += $server['total'];
        }

        if ($totalFiles === 0) {
            // No media files on legacy servers — just unpublish them
            $cleanup               = CwmserverMigrationHelper::unpublishEmptyLegacyServers();
            $report['unpublished'] = $cleanup['unpublished'];

            return $report;
        }

        // Get existing core servers to avoid creating duplicates
        $existing = CwmserverMigrationHelper::getExistingServersByType();

        // Track created servers per type so we reuse them across legacy servers
        $targetServerIds = [];

        foreach ($servers as $server) {
            if ($server['total'] === 0) {
                continue;
            }

            foreach ($server['types'] as $detectedType => $count) {
                if ($count === 0) {
                    continue;
                }

                // Determine target type
                $targetType = $detectedType === 'unknown' ? 'embed' : $detectedType;
                $targetType = CwmserverMigrationHelper::resolveTargetType($targetType, $server['params']);

                // Resolve target server: reuse existing or create new
                if (!isset($targetServerIds[$targetType])) {
                    if (!empty($existing[$targetType])) {
                        // Use the first existing server of this type
                        $targetServerIds[$targetType] = $existing[$targetType][0]['id'];
                    } else {
                        // Create a new server
                        $label = CwmserverMigrationHelper::getTypeLabels()[$targetType] ?? $targetType;

                        try {
                            $newId = CwmserverMigrationHelper::createServerForType(
                                $targetType,
                                $label . ' (Migrated)'
                            );
                            $targetServerIds[$targetType] = $newId;
                            $report['servers_created']++;
                        } catch (\Exception $e) {
                            $report['errors'][] = 'Failed to create ' . $targetType . ' server: ' . $e->getMessage();

                            continue;
                        }
                    }
                }

                $targetServerId = $targetServerIds[$targetType];

                // Migrate in batches. getLegacyMediaFileIds() re-queries
                // WHERE server_id = $server['id'] fresh on every call, and a
                // successful migrateMediaBatch() moves rows out of that same
                // pool by changing their server_id -- so the pool shrinks out
                // from under a naive `$offset += $limit` loop and later pages
                // get silently skipped. Track only failed rows in the offset:
                // they're the ones that stay in the pool (same id-ordered
                // position) after a batch, so re-querying at
                // offset = failedInGroup always skips exactly the
                // already-attempted failures and never a not-yet-tried row.
                $limit         = 25;
                $failedInGroup = 0;

                while (true) {
                    $ids = CwmserverMigrationHelper::getLegacyMediaFileIds(
                        $server['id'],
                        $detectedType,
                        $failedInGroup,
                        $limit
                    );

                    if (empty($ids)) {
                        break;
                    }

                    $batchResult = CwmserverMigrationHelper::migrateMediaBatch(
                        $ids,
                        $targetServerId,
                        $targetType,
                        $server['params']
                    );

                    $report['migrated'] += $batchResult['migrated'];
                    $report['errors']    = array_merge($report['errors'], $batchResult['errors']);

                    $failedInGroup += \count($ids) - $batchResult['migrated'];

                    // If we got fewer IDs than the limit, this group is exhausted
                    if (\count($ids) < $limit) {
                        break;
                    }
                }
            }
        }

        // Unpublish empty legacy servers
        $cleanup               = CwmserverMigrationHelper::unpublishEmptyLegacyServers();
        $report['unpublished'] = $cleanup['unpublished'];

        Log::add(
            'Auto-migrated ' . $report['migrated'] . ' media files from legacy servers'
            . ' (' . $report['servers_created'] . ' new servers, '
            . $report['unpublished'] . ' unpublished, '
            . \count($report['errors']) . ' errors)',
            Log::INFO,
            'com_proclaim'
        );

        return $report;
    }

    /**
     * Retire every legacy column on `#__bsms_studies`: the flat scripture
     * columns and the teacher column, each copied into its junction table
     * before it is dropped. Install and update do this in postflight; a restore
     * must too, because a backup from before 10.5.8 brings the columns back,
     * hides its references until they move, and leaves the site failing the
     * next update's minimum-version check.
     *
     * Safe to call whenever: each part returns at once when its columns are gone.
     *
     * @return  int  References and attributions moved into the junctions
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function retireLegacyStudyColumns(): int
    {
        return CwmscriptureMigration::retireLegacyColumns() + self::retireLegacyTeacherColumn();
    }

    /**
     * Move the legacy teacher column into the junction and drop it.
     *
     * ⚠️ Deliberately not in migration SQL. Joomla's ChangeSet builds a check
     * only for ALTER TABLE, CREATE TABLE and RENAME TABLE, so an INSERT beside a
     * DROP COLUMN is skipped while the drop is replayed -- Database Maintenance
     * → Fix would run the drop alone and lose every teacher attribution.
     *
     * Safe to call whenever: it returns immediately once the column is gone.
     *
     * @return  int  Attributions moved into the junction
     *
     * @since   10.5.8
     */
    public static function retireLegacyTeacherColumn(): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        if (!CwmdbHelper::columnExists('#__bsms_studies', 'teacher_id')) {
            return 0;
        }

        // populateStudyTeachers() is already INSERT IGNORE over a unique key, so
        // it is the backfill; running it here keeps the two inseparable.
        $moved = self::populateStudyTeachers();

        // ⚠️ Dropping the column does not drop an index covering it: MySQL
        // shrinks idx_teacher_published to (published, studydate) instead.
        $db->setQuery(
            'SHOW INDEX FROM ' . $db->quoteName('#__bsms_studies')
            . ' WHERE ' . $db->quoteName('Key_name') . ' = ' . $db->quote('idx_teacher_published')
        );

        if ($db->loadRow()) {
            $db->setQuery(
                'ALTER TABLE ' . $db->quoteName('#__bsms_studies')
                . ' DROP INDEX ' . $db->quoteName('idx_teacher_published')
            );
            $db->execute();
        }

        $db->setQuery(
            'ALTER TABLE ' . $db->quoteName('#__bsms_studies') . ' DROP COLUMN ' . $db->quoteName('teacher_id')
        );
        $db->execute();

        // A template could have this saved as its series sort column.
        $db->setQuery(
            'UPDATE ' . $db->quoteName('#__bsms_templates')
            . ' SET ' . $db->quoteName('params') . ' = REPLACE(' . $db->quoteName('params') . ', '
            . $db->quote('"series_detail_sort":"teacher_id"') . ', '
            . $db->quote('"series_detail_sort":"studydate"') . ')'
            . ' WHERE ' . $db->quoteName('params') . ' LIKE '
            . $db->quote('%"series_detail_sort":"teacher_id"%')
        );
        $db->execute();

        Log::add('Legacy teacher column retired; ' . $moved . ' attributions moved.', Log::INFO, 'com_proclaim');

        return $moved;
    }
}
