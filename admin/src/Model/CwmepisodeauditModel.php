<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmactionlogHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmDebug;
use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeFileCache;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * Episode number audit and renumbering model.
 *
 * @package  Proclaim.Admin
 * @since    10.5.6
 */
class CwmepisodeauditModel extends BaseDatabaseModel
{
    /**
     * Every series with more than one message sharing the same episode number.
     *
     * @return  array
     *
     * @since   10.5.6
     */
    public function getDuplicates(): array
    {
        return CwmepisodenumberHelper::findAllDuplicates($this->getDatabase());
    }

    /**
     * The titles of the given series, skipping ids that aren't a series.
     *
     * @param   array  $seriesIds  Series ids, as the request gave them.
     *
     * @return  array<int, string>  Title by series id, in title order
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getSeriesTitles(array $seriesIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $seriesIds), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'series_text']))
            ->from($db->quoteName('#__bsms_series'))
            ->whereIn($db->quoteName('id'), $ids)
            ->order($db->quoteName('series_text') . ' ASC');

        return array_map('strval', $db->setQuery($query)->loadAssocList('id', 'series_text') ?: []);
    }

    /**
     * The messages of one series, with what a renumber needs to plan and to
     * check.
     *
     * @param   int  $seriesId  The series.
     *
     * @return  array<int, array<string, mixed>>  Each message by id, trashed ones included
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getSeriesMessages(int $seriesId): array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName([
                'id', 'studytitle', 'studydate', 'ordering', 'published',
                'studynumber', 'checked_out', 'created_by',
            ]))
            ->from($db->quoteName('#__bsms_studies'))
            ->where($db->quoteName('series_id') . ' = :seriesId')
            ->bind(':seriesId', $seriesId, ParameterType::INTEGER);

        return $db->setQuery($query)->loadAssocList('id') ?: [];
    }

    /**
     * What renumbering the given series would do.
     *
     * A series that holds messages the user can't see is shown without its
     * messages, so the preview never lists titles the user can't open.
     *
     * @param   array  $seriesIds  The series to renumber.
     * @param   array  $options    Options from CwmepisodenumberHelper::renumberOptions().
     *
     * @return  array<int, array{title: string, messages: array, plan: array, fingerprint: string, changes: int, blockers: string[]}>  Per series, by id
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException  When a plan cannot be fingerprinted
     */
    public function getRenumberPreview(array $seriesIds, array $options): array
    {
        $preview = [];

        foreach ($this->getSeriesTitles($seriesIds) as $seriesId => $title) {
            $messages = $this->getSeriesMessages($seriesId);
            $plan     = CwmepisodenumberHelper::planRenumber($messages, $options);
            $blockers = $this->getRenumberBlockers($seriesId, $messages, $plan);
            $hidden   = isset($blockers['access']);

            $preview[$seriesId] = [
                'title'       => $title,
                'messages'    => $hidden ? [] : $messages,
                'plan'        => $hidden ? [] : $plan,
                'fingerprint' => CwmepisodenumberHelper::planFingerprint($plan),
                'changes'     => $hidden ? 0 : \count(self::changingSteps($plan)),
                'blockers'    => array_values($blockers),
            ];
        }

        return $preview;
    }

    /**
     * Why the current user can't renumber a series, if anything stops them.
     *
     * - A series that holds messages the user can't see, by location or by
     *   access level, is refused whole, so nobody renumbers messages they
     *   can't open.
     * - A message whose number would change refuses the series when the user
     *   can't edit it, or when it is checked out: the open form would save its
     *   old number back.
     *
     * @param   int    $seriesId  The series.
     * @param   array  $messages  The series' messages, by id.
     * @param   array  $plan      The series' plan from CwmepisodenumberHelper::planRenumber().
     *
     * @return  array<string, string>  Translated reasons by kind (access, edit, checkedout); empty when nothing stops the user
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getRenumberBlockers(int $seriesId, array $messages, array $plan): array
    {
        $user = $this->getCurrentUser();

        if ($this->countAccessibleMessages($seriesId, (int) $user->id) < \count($messages)) {
            return ['access' => Text::_('JBS_EPA_RENUMBER_BLOCKED_ACCESS')];
        }

        $uneditable = [];
        $checkedOut = [];

        foreach (self::changingSteps($plan) as $step) {
            $message = $messages[$step['id']] ?? null;

            if ($message === null) {
                continue;
            }

            if (!$this->canEditMessage($user, $message)) {
                $uneditable[] = (string) $message['studytitle'];
            }

            if ((int) $message['checked_out'] !== 0) {
                $checkedOut[] = (string) $message['studytitle'];
            }
        }

        $blockers = [];

        if ($uneditable !== []) {
            $blockers['edit'] = Text::sprintf('JBS_EPA_RENUMBER_BLOCKED_EDIT', implode(', ', $uneditable));
        }

        if ($checkedOut !== []) {
            $blockers['checkedout'] = Text::sprintf('JBS_EPA_RENUMBER_BLOCKED_CHECKED_OUT', implode(', ', $checkedOut));
        }

        return $blockers;
    }

    /**
     * Renumber the given series as their preview showed.
     *
     * Each series is planned again, and written only when its plan still
     * matches the fingerprint the preview showed and nothing stops the user.
     * Each one is written in a transaction of its own, so a series that fails
     * leaves the others done.
     *
     * @param   array               $seriesIds     The series to renumber.
     * @param   array               $options       Options from CwmepisodenumberHelper::renumberOptions().
     * @param   array<int, string>  $fingerprints  The previewed plan's fingerprint, by series id.
     *
     * @return  array{renumbered: array<int, int>, unchanged: string[], refused: string[]}  Messages changed by series id, titles of series already numbered this way, and why each refused series was left alone
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException  When a plan cannot be fingerprinted
     */
    public function renumber(array $seriesIds, array $options, array $fingerprints): array
    {
        $result = ['renumbered' => [], 'unchanged' => [], 'refused' => []];

        foreach ($this->getSeriesTitles($seriesIds) as $seriesId => $title) {
            $messages  = $this->getSeriesMessages($seriesId);
            $plan      = CwmepisodenumberHelper::planRenumber($messages, $options);
            $previewed = (string) ($fingerprints[$seriesId] ?? '');

            if (!hash_equals(CwmepisodenumberHelper::planFingerprint($plan), $previewed)) {
                $result['refused'][] = Text::sprintf('JBS_EPA_RENUMBER_CHANGED', $title);

                continue;
            }

            $blockers = $this->getRenumberBlockers($seriesId, $messages, $plan);

            if ($blockers !== []) {
                $result['refused'][] = Text::sprintf('JBS_EPA_RENUMBER_REFUSED', $title, implode(' ', $blockers));

                continue;
            }

            $steps = self::changingSteps($plan);

            if ($steps === []) {
                $result['unchanged'][] = $title;

                continue;
            }

            try {
                $this->applySteps($seriesId, $steps);
            } catch (\RuntimeException $e) {
                CwmDebug::error('Renumbering series ' . $seriesId . ' failed and was rolled back', $e, 'renumber');
                $result['refused'][] = Text::sprintf('JBS_EPA_RENUMBER_FAILED', $title);

                continue;
            }

            CwmactionlogHelper::log('COM_PROCLAIM_ACTION_LOG_SERIES_RENUMBERED', $title, 'serie', $seriesId, ['count' => \count($steps)]);
            $result['renumbered'][$seriesId] = \count($steps);
        }

        if ($result['renumbered'] !== []) {
            $this->cleanCache();
        }

        return $result;
    }

    /**
     * Write one series' changed numbers, in a transaction of its own.
     *
     * Every changing message's number is cleared first, then the new ones are
     * set: until all of them have let go of their old numbers, a new number
     * could collide with one another message still holds, and the series'
     * unique key would refuse it. Only studynumber and modified change.
     *
     * A transaction already open, such as a test's, gets a savepoint instead,
     * so this never commits a caller's transaction.
     *
     * @param   int    $seriesId  The series.
     * @param   array  $steps     The plan's steps whose number changes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \RuntimeException  When a write fails; the series is rolled back first
     */
    protected function applySteps(int $seriesId, array $steps): void
    {
        $db       = $this->getDatabase();
        $ids      = array_map('intval', array_column($steps, 'id'));
        $modified = Factory::getDate()->toSql();

        $db->transactionStart(true);

        try {
            $clear = $db->createQuery()
                ->update($db->quoteName('#__bsms_studies'))
                ->set($db->quoteName('studynumber') . ' = ' . $db->quote(''))
                ->set($db->quoteName('modified') . ' = :modified')
                ->where($db->quoteName('series_id') . ' = :seriesId')
                ->whereIn($db->quoteName('id'), $ids)
                ->bind(':modified', $modified)
                ->bind(':seriesId', $seriesId, ParameterType::INTEGER);
            $db->setQuery($clear)->execute();

            foreach ($steps as $step) {
                if ($step['new'] !== '') {
                    $this->writeNumber($seriesId, (int) $step['id'], $step['new']);
                }
            }

            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            $db->transactionRollback(true);

            throw $e;
        }
    }

    /**
     * Set one message's episode number.
     *
     * @param   int     $seriesId   The series the message must still belong to.
     * @param   int     $messageId  The message.
     * @param   string  $number     Its new episode number.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \RuntimeException  When the database refuses the write
     */
    protected function writeNumber(int $seriesId, int $messageId, string $number): void
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->update($db->quoteName('#__bsms_studies'))
            ->set($db->quoteName('studynumber') . ' = :studynumber')
            ->where($db->quoteName('id') . ' = :id')
            ->where($db->quoteName('series_id') . ' = :seriesId')
            ->bind(':studynumber', $number)
            ->bind(':id', $messageId, ParameterType::INTEGER)
            ->bind(':seriesId', $seriesId, ParameterType::INTEGER);
        $db->setQuery($query)->execute();
    }

    /**
     * Clear the caches a message save clears, since a renumber changes what
     * the site and the modules show.
     *
     * @param   string  $group  Unused; every Proclaim group is cleared.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function cleanCache($group = null): void
    {
        parent::cleanCache('com_proclaim');
        parent::cleanCache('mod_proclaim');
        parent::cleanCache('mod_proclaim_youtube');
        parent::cleanCache('mod_proclaim_podcast');

        if (class_exists(CwmyoutubeFileCache::class)) {
            CwmyoutubeFileCache::clearVideoCache();
        }
    }

    /**
     * How many of a series' messages the user can see, by location and by
     * access level.
     *
     * @param   int  $seriesId  The series.
     * @param   int  $userId    The user.
     *
     * @return  int  The visible message count
     *
     * @since   __DEPLOY_VERSION__
     */
    private function countAccessibleMessages(int $seriesId, int $userId): int
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__bsms_studies', 'study'))
            ->where($db->quoteName('study.series_id') . ' = :seriesId')
            ->bind(':seriesId', $seriesId, ParameterType::INTEGER);

        CwmlocationHelper::applySecurityFilter($query, 'study', $userId);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * Whether the user may edit a message, as the message controller decides:
     * edit, or edit own on a message they created.
     *
     * @param   User   $user     The user.
     * @param   array  $message  The message, with id and created_by.
     *
     * @return  bool  True when the user may edit it
     *
     * @since   __DEPLOY_VERSION__
     */
    private function canEditMessage(User $user, array $message): bool
    {
        $asset = 'com_proclaim.message.' . (int) $message['id'];

        if ($user->authorise('core.edit', $asset)) {
            return true;
        }

        return (int) $user->id > 0
            && (int) $message['created_by'] === (int) $user->id
            && $user->authorise('core.edit.own', $asset);
    }

    /**
     * The steps of a plan that change a message's number.
     *
     * @param   array  $plan  A plan from CwmepisodenumberHelper::planRenumber().
     *
     * @return  array  The changing steps, in plan order
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function changingSteps(array $plan): array
    {
        return array_values(array_filter($plan, static fn (array $step): bool => $step['old'] !== $step['new']));
    }
}
