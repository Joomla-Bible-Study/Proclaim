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
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Helper for managing the many-to-many relationship between studies and topics
 * via the `#__bsms_studytopics` junction table.
 *
 * Unlike CwmstudyteacherHelper's junction table, `#__bsms_studytopics` has a
 * dedicated Table class (CwmstudytopicsTable) that participates in Joomla's
 * asset tree (custom _getAssetName()/_getAssetParentId(), asset row cleanup
 * on store). New rows are written via that Table so asset handling stays
 * correct; only the bulk delete (which never touched assets, even in the
 * original controller code) uses a raw query.
 *
 * @since  10.5.6
 */
class CwmstudytopicHelper
{
    /**
     * Look up an existing topic's ID by its text, case-insensitively.
     *
     * The text is matched against each topic's stored text first, then against
     * the name the topic is shown under. A default topic stores a language key
     * such as JBS_TOP_PRAYER and is shown as "Prayer", and a topic can carry its
     * own name per language. A topic matches whatever its published state.
     *
     * @param   string  $text  Topic text to match.
     *
     * @return  int  The matching topic ID, or 0 if none found.
     *
     * @since  10.5.6
     */
    public static function findTopicIdByText(string $text): int
    {
        $wanted = mb_strtolower(trim($text));

        if ($wanted === '') {
            return 0;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__bsms_topics'))
            ->where('LOWER(' . $db->quoteName('topic_text') . ') = LOWER(:text)')
            ->bind(':text', $text, ParameterType::STRING)
            ->setLimit(1);
        $db->setQuery($query);

        $id = (int) $db->loadResult();

        if ($id > 0) {
            return $id;
        }

        // getTopicItemTranslated() reads the per-language names from topic_params.
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'topic_text']))
            ->select($db->quoteName('params', 'topic_params'))
            ->from($db->quoteName('#__bsms_topics'))
            ->order($db->quoteName('id'));
        $db->setQuery($query);

        foreach ($db->loadObjectList() as $topic) {
            if (mb_strtolower(trim((string) Cwmtranslated::getTopicItemTranslated($topic))) === $wanted) {
                return (int) $topic->id;
            }
        }

        return 0;
    }

    /**
     * Replace a study's topic associations with the given topic IDs.
     *
     * @param   int    $studyId   Study primary key.
     * @param   int[]  $topicIds  Topic IDs to associate (duplicates and non-positive values are skipped).
     *
     * @return  bool  True if every insert succeeded (a delete failure alone does not fail the call).
     *
     * @throws \Exception
     * @since  10.5.6
     */
    public static function saveTopics(int $studyId, array $topicIds): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Delete and reinsert as one unit: a failure partway through the loop
        // would otherwise leave the study with neither its old topics nor the
        // intended set, and the only caller discards the return value, so the
        // message save would still report success.
        //
        // Savepoint-aware: MysqliDriver::transactionStart() calls
        // begin_transaction() unconditionally otherwise, and MySQL implicitly
        // commits any transaction already open when it does.
        $db->transactionStart(true);

        try {
            $query = $db->createQuery()
                ->delete($db->quoteName('#__bsms_studytopics'))
                ->where($db->quoteName('study_id') . ' = ' . $studyId);
            $db->setQuery($query);
            $db->execute();

            $seen = [];

            foreach ($topicIds as $topicId) {
                $topicId = (int) $topicId;

                if ($topicId <= 0 || isset($seen[$topicId])) {
                    continue;
                }

                $seen[$topicId] = true;

                $tagRow = Factory::getApplication()->bootComponent('com_proclaim')
                    ->getMVCFactory()->createTable('Cwmstudytopics', 'Administrator');

                // createTable() returns false when the factory cannot resolve
                // the class. Assigning to that is a fatal error rather than a
                // handled failure, which would abort the whole message save.
                if (!$tagRow instanceof Table) {
                    throw new \RuntimeException('Could not create the Cwmstudytopics table object');
                }

                $tagRow->study_id = $studyId;
                $tagRow->topic_id = $topicId;

                if (!$tagRow->store()) {
                    throw new \RuntimeException(
                        'Could not store topic ' . $topicId . ' for study ' . $studyId
                        . ': ' . $tagRow->getError()
                    );
                }
            }

            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            try {
                $db->transactionRollback(true);
            } catch (\Throwable) {
                // Nothing to roll back.
            }

            Log::add(
                'Failed to save topics for study ' . $studyId . ': ' . $e->getMessage(),
                Log::ERROR,
                'com_proclaim'
            );
            Factory::getApplication()->enqueueMessage(
                Text::_('JBS_CMN_TOPICS_SAVE_FAILED'),
                'error'
            );

            return false;
        }

        return true;
    }

    /**
     * Remove every topic association for a study.
     *
     * Called when a study is deleted. Without it the junction rows outlive the
     * study and are still joined against by topic counts, the topic filter
     * dropdowns and the schema.org output, which report associations to content
     * that no longer exists.
     *
     * @param   int  $studyId  Study primary key.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public static function deleteTopics(int $studyId): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->delete($db->quoteName('#__bsms_studytopics'))
            ->where($db->quoteName('study_id') . ' = ' . $studyId);
        $db->setQuery($query);
        $db->execute();
    }
}
