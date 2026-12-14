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

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Episode numbering (#__bsms_studies.studynumber) within a series.
 *
 * @package  Proclaim.Admin
 * @since    10.5.6
 */
class CwmepisodenumberHelper
{
    /**
     * Compute the next episode number within a series: one past the highest
     * episode any of its messages covers.
     *
     * A combined number counts by its highest part, so after "5+6" comes 7.
     * Numbers that aren't episodes (see episodes()) are ignored rather than
     * breaking the computation.
     *
     * @param   DatabaseInterface  $db         Database driver
     * @param   int                $seriesId   The series to number within
     * @param   int|null           $excludeId  A message id to exclude (the record being saved)
     *
     * @return  int
     *
     * @since   10.5.6
     */
    public static function nextNumber(DatabaseInterface $db, int $seriesId, ?int $excludeId = null): int
    {
        $query = $db->createQuery()
            ->select($db->quoteName('studynumber'))
            ->from($db->quoteName('#__bsms_studies'))
            ->where($db->quoteName('series_id') . ' = ' . $seriesId)
            ->where($db->quoteName('studynumber') . ' REGEXP ' . $db->quote('^[0-9 +]+$'));

        if ($excludeId !== null) {
            $query->where($db->quoteName('id') . ' != ' . $excludeId);
        }

        $highest = 0;

        foreach ($db->setQuery($query)->loadColumn() ?: [] as $number) {
            $episodes = self::episodes((string) $number);

            if ($episodes !== []) {
                $highest = max($highest, ...$episodes);
            }
        }

        return $highest + 1;
    }

    /**
     * The episodes a stored number covers: "5" covers 5, and a combined
     * number such as "5+6" covers each part.
     *
     * A number that isn't digits, or digits joined by "+", covers no episode.
     *
     * @param   string  $number  A stored episode number.
     *
     * @return  int[]  The episodes, in the order written, without repeats
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function episodes(string $number): array
    {
        if (preg_match('/^\s*\d+(?:\s*\+\s*\d+)*\s*$/', $number) !== 1) {
            return [];
        }

        return array_values(array_unique(array_map('intval', preg_split('/\s*\+\s*/', trim($number)))));
    }

    /**
     * Find another message in the same series whose episode number is the
     * same as the given one or overlaps it.
     *
     * Numbers overlap when they cover a common episode, so "5" conflicts with
     * "5+6", and "4+5" with "5+6". A number that covers no episode conflicts
     * only with the same number as written.
     *
     * @param   DatabaseInterface  $db          Database driver
     * @param   int                $seriesId    The series to check within
     * @param   string             $studynumber The episode number to check
     * @param   int|null           $excludeId   A message id to exclude (the record being saved)
     *
     * @return  \stdClass|null  The conflicting row ({id, studytitle, studynumber}), or null if none
     *
     * @since   10.5.6
     */
    public static function findDuplicate(DatabaseInterface $db, int $seriesId, string $studynumber, ?int $excludeId = null): ?\stdClass
    {
        $episodes = self::episodes($studynumber);
        $query    = $db->createQuery()
            ->select($db->quoteName(['id', 'studytitle', 'studynumber']))
            ->from($db->quoteName('#__bsms_studies'))
            ->where($db->quoteName('series_id') . ' = ' . $seriesId)
            ->order($db->quoteName('id'));

        if ($excludeId !== null) {
            $query->where($db->quoteName('id') . ' != ' . $excludeId);
        }

        if ($episodes === []) {
            $query->where($db->quoteName('studynumber') . ' = :studynumber')
                ->bind(':studynumber', $studynumber, ParameterType::STRING);

            return $db->setQuery($query)->loadObject() ?: null;
        }

        $query->where($db->quoteName('studynumber') . " != ''");

        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
            if (array_intersect($episodes, self::episodes((string) $row->studynumber)) !== []) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Whether two episode numbers cover exactly the same episodes, as "5+6"
     * and "6 + 5" do. Numbers that cover none are compared as written,
     * ignoring case and surrounding spaces.
     *
     * @param   string  $a  One number.
     * @param   string  $b  The other.
     *
     * @return  bool  True when they're the same number
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function sameNumber(string $a, string $b): bool
    {
        $first  = self::episodes($a);
        $second = self::episodes($b);

        if ($first === [] || $second === []) {
            return $first === $second && strcasecmp(trim($a), trim($b)) === 0;
        }

        sort($first);
        sort($second);

        return $first === $second;
    }

    /**
     * The episode number a Save as Copy should store.
     *
     * A copy that keeps the original's series and number would only collide
     * with the original, so the number is cleared and the save gives the copy
     * the next one in its series. A number or series the user changed is
     * kept, for the table's check() to refuse if another message holds it.
     *
     * @param   string  $number            The submitted episode number
     * @param   int     $seriesId          The submitted series
     * @param   string  $originalNumber    The original's episode number
     * @param   int     $originalSeriesId  The original's series
     *
     * @return  string
     *
     * @since   10.7.4
     */
    public static function forCopy(string $number, int $seriesId, string $originalNumber, int $originalSeriesId): string
    {
        if ($seriesId > 0 && $seriesId === $originalSeriesId && trim($number) === trim($originalNumber)) {
            return '';
        }

        return $number;
    }

    /**
     * Find every group of messages in a series whose episode numbers are the
     * same or overlap, for the admin audit report.
     *
     * Numbers overlap when they cover a common episode, so "5" and "5+6" do,
     * and so do "4+5" and "5+6". Messages linked through any shared episode
     * form one group. A number that covers no episode is compared as written,
     * ignoring case and surrounding spaces.
     *
     * @param   DatabaseInterface  $db  Database driver
     *
     * @return  array  Rows: {series_id, series_text, studynumber (the members' numbers, comma-separated), message_ids, titles, messages: [{id, title, number}]}
     *
     * @since   10.5.6
     */
    public static function findAllDuplicates(DatabaseInterface $db): array
    {
        $query = $db->createQuery()
            ->select($db->quoteName(['st.id', 'st.series_id', 's.series_text', 'st.studynumber', 'st.studytitle']))
            ->from($db->quoteName('#__bsms_studies', 'st'))
            ->join('INNER', $db->quoteName('#__bsms_series', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('st.series_id'))
            ->where($db->quoteName('st.series_id') . ' > 0')
            ->where($db->quoteName('st.studynumber') . " != ''")
            ->where($db->quoteName('st.studynumber') . ' IS NOT NULL')
            ->order([$db->quoteName('s.series_text'), $db->quoteName('st.series_id'), $db->quoteName('st.id')]);

        $bySeries = [];

        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $message) {
            $bySeries[(int) $message->series_id][] = $message;
        }

        $rows = [];

        foreach ($bySeries as $seriesId => $messages) {
            foreach (self::overlapGroups($messages) as $group) {
                $rows[] = (object) [
                    'series_id'   => $seriesId,
                    'series_text' => (string) $group[0]->series_text,
                    'studynumber' => implode(', ', array_unique(array_map(static fn ($m): string => trim((string) $m->studynumber), $group))),
                    'message_ids' => implode(',', array_map(static fn ($m): int => (int) $m->id, $group)),
                    'titles'      => implode(' | ', array_map(static fn ($m): string => (string) $m->studytitle, $group)),
                    'messages'    => array_map(
                        static fn ($m): object => (object) ['id' => (int) $m->id, 'title' => (string) $m->studytitle, 'number' => trim((string) $m->studynumber)],
                        $group
                    ),
                ];
            }
        }

        return $rows;
    }

    /**
     * Split one series' messages into the groups of two or more whose numbers
     * share an episode, directly or through another member.
     *
     * Groups come in order of their first message, and members in id order.
     *
     * @param   object[]  $messages  The series' numbered messages, in id order.
     *
     * @return  array<int, object[]>  The groups
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function overlapGroups(array $messages): array
    {
        // What each message covers: its episodes, or its number as written.
        $keys  = [];
        $byKey = [];

        foreach ($messages as $i => $message) {
            $number   = (string) $message->studynumber;
            $episodes = self::episodes($number);
            $keys[$i] = $episodes !== []
                ? array_map(static fn (int $e): string => 'episode:' . $e, $episodes)
                : ['written:' . mb_strtolower(trim($number))];

            foreach ($keys[$i] as $key) {
                $byKey[$key][] = $i;
            }
        }

        $seen   = [];
        $groups = [];

        foreach (array_keys($messages) as $start) {
            if (isset($seen[$start])) {
                continue;
            }

            $seen[$start] = true;
            $members      = [];
            $queue        = [$start];

            while ($queue !== []) {
                $i         = array_pop($queue);
                $members[] = $i;

                foreach ($keys[$i] as $key) {
                    foreach ($byKey[$key] as $j) {
                        if (!isset($seen[$j])) {
                            $seen[$j] = true;
                            $queue[]  = $j;
                        }
                    }
                }
            }

            if (\count($members) > 1) {
                sort($members);
                $groups[] = array_map(static fn (int $i): object => $messages[$i], $members);
            }
        }

        return $groups;
    }

    /**
     * The message states a renumber can include: published, unpublished and
     * archived. Trashed messages are never numbered.
     *
     * @since __DEPLOY_VERSION__
     */
    public const array RENUMBER_STATES = [1, 0, 2];

    /**
     * The renumber options a request asked for, made safe.
     *
     * Preview and apply both pass their request through here, so the same
     * request always means the same renumber.
     *
     * @param   string  $order   'date' or 'ordering'; anything else means 'date'.
     * @param   int     $start   The first number; anything below 1 means 1.
     * @param   array   $states  The states to include. Unknown ones are dropped,
     *                           and none at all means every state in RENUMBER_STATES,
     *                           rather than clearing every number in the series.
     *
     * @return  array{order: string, start: int, states: int[]}  The options to plan with
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function renumberOptions(string $order, int $start, array $states): array
    {
        $states = array_values(array_intersect(self::RENUMBER_STATES, array_map('intval', $states)));

        return [
            'order'  => $order === 'ordering' ? 'ordering' : 'date',
            'start'  => max(1, $start),
            'states' => $states === [] ? self::RENUMBER_STATES : $states,
        ];
    }

    /**
     * The keys a REST API renumber request may carry.
     *
     * @since __DEPLOY_VERSION__
     */
    public const array RENUMBER_REQUEST_KEYS = ['preview', 'fingerprint', 'order', 'start', 'states'];

    /**
     * A REST API renumber request, checked and turned into options.
     *
     * The body must be a JSON object, even an empty one. An empty or malformed
     * body is refused rather than read as "apply the defaults", because a
     * renumber can't be undone. Values are checked strictly, not made safe as
     * renumberOptions() does for the admin screen's form, so a client's mistake
     * is reported instead of renumbering some other way.
     *
     * - preview:      true plans without writing; default false.
     * - fingerprint:  a preview's fingerprint; optional. A preview ignores it.
     * - order:        "date" (default) or "ordering".
     * - start:        the first number, a whole number of 1 or more; default 1.
     * - states:       a non-empty list drawn from RENUMBER_STATES; default all of them.
     *
     * @param   string  $raw  The request body.
     *
     * @return  array{preview: bool, fingerprint: ?string, options: array{order: string, start: int, states: int[]}}  What the request asked for
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \InvalidArgumentException  When the body or a value in it isn't valid, saying which
     */
    public static function parseRenumberRequest(string $raw): array
    {
        $objectOnly = 'The request body must be a JSON object, such as {"preview": true}, or {} to renumber with the defaults.';

        try {
            $body = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException($objectOnly);
        }

        if (!$body instanceof \stdClass) {
            throw new \InvalidArgumentException($objectOnly);
        }

        $body    = get_object_vars($body);
        $unknown = array_values(array_diff(array_keys($body), self::RENUMBER_REQUEST_KEYS));

        if ($unknown !== []) {
            throw new \InvalidArgumentException(\sprintf(
                '%s %s. A renumber request takes %s.',
                \count($unknown) === 1 ? 'Unknown key' : 'Unknown keys',
                implode(', ', $unknown),
                implode(', ', self::RENUMBER_REQUEST_KEYS)
            ));
        }

        $preview = $body['preview'] ?? false;

        if (!\is_bool($preview)) {
            throw new \InvalidArgumentException('preview must be true or false.');
        }

        $fingerprint = $body['fingerprint'] ?? null;

        if ($fingerprint !== null && (!\is_string($fingerprint) || preg_match('/^[0-9a-f]{64}$/', $fingerprint) !== 1)) {
            throw new \InvalidArgumentException('fingerprint must be the 64-character fingerprint a preview returned.');
        }

        $order = $body['order'] ?? 'date';

        if (!\in_array($order, ['date', 'ordering'], true)) {
            throw new \InvalidArgumentException('order must be "date" or "ordering".');
        }

        $start = $body['start'] ?? 1;

        if (!\is_int($start) || $start < 1) {
            throw new \InvalidArgumentException('start must be a whole number of 1 or more.');
        }

        $states = $body['states'] ?? self::RENUMBER_STATES;
        $valid  = static fn (mixed $state): bool => \in_array($state, self::RENUMBER_STATES, true);

        if (!\is_array($states) || $states === [] || !array_is_list($states) || \count(array_filter($states, $valid)) !== \count($states)) {
            throw new \InvalidArgumentException(\sprintf(
                'states must be a non-empty list drawn from %s: 1 published, 0 unpublished, 2 archived.',
                implode(', ', self::RENUMBER_STATES)
            ));
        }

        return [
            'preview'     => $preview,
            'fingerprint' => $fingerprint,
            'options'     => self::renumberOptions($order, $start, $states),
        ];
    }

    /**
     * Plan a renumber of one series, without touching the database.
     *
     * The messages whose state is in the options' states are numbered from
     * the start number in the chosen order: by message date and time, undated
     * last, or by the manual ordering, with ties broken by id. A combined
     * number such as "2+3" stays a range and takes as many numbers as it has
     * parts, so in third place it becomes "3+4" and the next message gets 5.
     * Every other message is left out and has its number cleared: a series'
     * numbers must stay unique, so a left-out message can't keep a number the
     * new sequence hands out.
     *
     * Preview and apply both build their plan here, so they can't disagree.
     *
     * @param   array  $rows     The series' messages, each with id, studynumber, studydate, ordering and published.
     * @param   array  $options  order, start and states, as renumberOptions() describes them.
     *
     * @return  array<int, array{id: int, old: string, new: string, included: bool}>  The included messages in their new order, then the left-out ones by id
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function planRenumber(array $rows, array $options): array
    {
        $options = self::renumberOptions(
            (string) ($options['order'] ?? 'date'),
            (int) ($options['start'] ?? 1),
            (array) ($options['states'] ?? [])
        );

        $included = [];
        $leftOut  = [];

        foreach ($rows as $row) {
            $row = (array) $row;

            if (\in_array((int) $row['published'], $options['states'], true)) {
                $included[] = $row;
            } else {
                $leftOut[] = $row;
            }
        }

        if ($options['order'] === 'ordering') {
            usort(
                $included,
                static fn (array $a, array $b): int => [(int) $a['ordering'], (int) $a['id']] <=> [(int) $b['ordering'], (int) $b['id']]
            );
        } else {
            usort($included, static function (array $a, array $b): int {
                $dateA = self::sortableDate($a['studydate'] ?? null);
                $dateB = self::sortableDate($b['studydate'] ?? null);

                return [$dateA === null, $dateA, (int) $a['id']] <=> [$dateB === null, $dateB, (int) $b['id']];
            });
        }

        usort($leftOut, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

        $plan = [];
        $next = $options['start'];

        foreach ($included as $row) {
            $old  = (string) ($row['studynumber'] ?? '');
            $size = self::rangeSize($old);

            $plan[] = ['id' => (int) $row['id'], 'old' => $old, 'new' => implode('+', range($next, $next + $size - 1)), 'included' => true];
            $next += $size;
        }

        foreach ($leftOut as $row) {
            $plan[] = ['id' => (int) $row['id'], 'old' => (string) ($row['studynumber'] ?? ''), 'new' => '', 'included' => false];
        }

        return $plan;
    }

    /**
     * How many episodes a number covers: one per part of a combined number
     * such as "2+3", and one for anything else.
     *
     * @param   string  $number  A stored episode number.
     *
     * @return  int  At least 1
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function rangeSize(string $number): int
    {
        return preg_match('/^\s*\d+(?:\s*\+\s*\d+)+\s*$/', $number) ? substr_count($number, '+') + 1 : 1;
    }

    /**
     * A fingerprint of a renumber plan.
     *
     * The preview posts it with the apply request. If anything that shapes
     * the plan changed in between, such as a new message, a date or a number,
     * the plan's fingerprint no longer matches and the apply refuses.
     *
     * @param   array  $plan  A plan from planRenumber().
     *
     * @return  string  A SHA-256 hex digest of each step's id, old and new number
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException  When the plan cannot be encoded
     */
    public static function planFingerprint(array $plan): string
    {
        $steps = array_map(static fn (array $step): array => [$step['id'], $step['old'], $step['new']], $plan);

        return hash('sha256', json_encode($steps, JSON_THROW_ON_ERROR));
    }

    /**
     * A message date in a form that sorts, or null when there is none.
     *
     * @param   ?string  $date  A stored studydate.
     *
     * @return  ?string  The date, or null for an empty or zero date
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function sortableDate(?string $date): ?string
    {
        $date = trim((string) $date);

        return $date === '' || str_starts_with($date, '0000-00-00') ? null : $date;
    }
}
