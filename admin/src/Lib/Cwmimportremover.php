<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Lib;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Removes a tagged import by walking the import-set manifest.
 *
 * Split into a read-only {@see plan()} and a mutating {@see execute()} on
 * purpose. `plan()` decides, for every manifest row, whether it is safe to
 * delete or must be kept, and why — that decision needs no models, no
 * plugins and no database writes, so it is fully testable without the
 * environment `execute()` needs. `execute()` trusts a plan it did not
 * necessarily compute itself, so a caller can show the plan to an admin
 * before acting on it.
 *
 * A row is kept, not deleted, when either is true:
 * - it has been edited since the import created it (`modified_by` is only
 *   ever set by an UPDATE — see the Model `prepareTable()` methods this
 *   mirrors), or
 * - something outside this import still depends on it (a message crediting
 *   a demo teacher, a series holding a demo teacher, a comment on a demo
 *   message, a media file on a demo message or a demo server that this same
 *   import did not itself create, or a playlist on a demo server).
 *
 * Deleting a kept row anyway would destroy content the site owner has since
 * made their own, or — for a study with attached media — content
 * `CwmmessageTable::delete()`'s own cascade would take out along with it.
 *
 * @package  Proclaim.Admin
 * @since    __DEPLOY_VERSION__
 */
class Cwmimportremover
{
    /**
     * Table => the model name that owns it, in child-first delete order.
     *
     * @var array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array TABLE_MODELS = [
        '#__bsms_mediafiles' => 'Cwmmediafile',
        '#__bsms_servers'    => 'Cwmserver',
        '#__bsms_studies'    => 'Cwmmessage',
        '#__bsms_locations'  => 'Cwmlocation',
        '#__bsms_series'     => 'Cwmserie',
        '#__bsms_teachers'   => 'Cwmteacher',
    ];

    /**
     * Models whose `canDelete()` requires the record to already be trashed
     * (`published == -2`) — {@see CwmteacherModel::canDelete()},
     * {@see CwmserieModel::canDelete()}, {@see CwmmediafileModel::canDelete()}.
     * `CwmmessageModel` and `CwmlocationModel` have no override and use
     * core's ACL-only default, so neither needs a trash step —
     * `CwmlocationModel::delete()` guards itself a different way instead
     * (see {@see deleteRow()}'s try/catch and {@see locationHasExternalContent()}).
     *
     * @var string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array REQUIRES_TRASH_FIRST = ['#__bsms_mediafiles', '#__bsms_series', '#__bsms_teachers'];

    /**
     * The columns that can point at an image file, by table, with how a kept
     * file names the record that still uses it.
     *
     * @var array<string, array{label: string, columns: string[]}>
     * @since  __DEPLOY_VERSION__
     */
    private const array IMAGE_REFERENCES = [
        '#__bsms_teachers'  => ['label' => 'teacher', 'columns' => ['image', 'teacher_image', 'teacher_thumbnail']],
        '#__bsms_series'    => ['label' => 'series', 'columns' => ['image', 'series_thumbnail']],
        '#__bsms_studies'   => ['label' => 'message', 'columns' => ['image', 'thumbnailm']],
        '#__bsms_podcast'   => ['label' => 'podcast', 'columns' => ['image', 'podcastimage', 'podcast_image_subscribe']],
        '#__bsms_locations' => ['label' => 'location', 'columns' => ['image']],
    ];

    /**
     * The extensions an image and its copies can carry. A file counts as used
     * when any file of the same name with one of these is.
     *
     * @var string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array IMAGE_SIBLING_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * Why a row was kept when its model would not delete it: permissions, or a
     * reference the plan could not see. {@see releaseKept()} keeps tracking
     * these, so a later run can try again.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string REASON_REFUSED = 'refused by the model';

    /**
     * Why an entry was skipped: the plan named a row or file this import never
     * recorded.
     *
     * @since  __DEPLOY_VERSION__
     */
    public const string REASON_NOT_IMPORTED = 'not part of this import';

    /**
     * Overrides `bootComponent('com_proclaim')->getMVCFactory()` — see the
     * identical parameter on {@see Cwmcontentimporter}.
     *
     * @since  __DEPLOY_VERSION__
     */
    private ?MVCFactoryInterface $factory;

    /**
     * @param   ?MVCFactoryInterface  $factory  Null uses the real component in production.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function __construct(?MVCFactoryInterface $factory = null)
    {
        $this->factory = $factory;
    }

    /**
     * Decide what removing a tag would do, without doing it.
     *
     * @param   string  $tag  The import tag to plan a removal for.
     *
     * @return  list<array{table: ?string, id: ?int, file: ?string, action: string, reason: ?string}>
     *          `action` is `delete` or `keep`. `table`/`id` are set for rows, `file` for files — never both.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function plan(string $tag): array
    {
        if (!Cwmimportmanifest::exists($tag)) {
            throw new \RuntimeException(\sprintf('No import tagged "%s" exists.', $tag));
        }

        $rows = Cwmimportmanifest::rowsForTag($tag);

        $plan = [];

        // Deletable ids collected as each table is decided, so the next
        // table's "still referenced?" check can tell a reference from a row
        // that is itself about to go from one that is being kept — a kept
        // row's references must count, or removal would strand what it
        // depends on.
        //
        // Media files are planned first, and on that basis alone — the same
        // question every other table asks ("was this row itself edited since
        // import?"), nothing else references a media file — so
        // studyHasExternalContent() can tell "this study's own imported media"
        // from "media this import did not create", instead of treating any
        // attached media file as proof the study is used outside this import.
        $deletableMediaFileIds = [];

        foreach ($rows['#__bsms_mediafiles'] ?? [] as $id) {
            $reason = $this->wasModified('#__bsms_mediafiles', $id);
            $plan[] = $this->decision('#__bsms_mediafiles', $id, $reason);

            if ($reason === null) {
                $deletableMediaFileIds[] = $id;
            }
        }

        // A server goes only when nothing that stays uses it. Its media files
        // are decided above; a playlist or platform stats are never imported.
        foreach ($rows['#__bsms_servers'] ?? [] as $id) {
            $reason = $this->wasModified('#__bsms_servers', $id)
                ?? $this->hasExternalReference('#__bsms_mediafiles', 'server_id', $id, 'id', $deletableMediaFileIds, 'used by a media file outside this import')
                ?? $this->hasExternalReference('#__bsms_platform_stats', 'server_id', $id, 'media_id', $deletableMediaFileIds, 'has platform stats outside this import')
                ?? ($this->countWhere('#__bsms_playlists', 'server_id', $id) > 0 ? 'used by a playlist' : null);
            $plan[] = $this->decision('#__bsms_servers', $id, $reason);
        }

        $deletableStudyIds = [];

        foreach ($rows['#__bsms_studies'] ?? [] as $id) {
            $reason = $this->wasModified('#__bsms_studies', $id)
                ?? $this->studyHasExternalContent($id, $deletableMediaFileIds);
            $plan[] = $this->decision('#__bsms_studies', $id, $reason);

            if ($reason === null) {
                $deletableStudyIds[] = $id;
            }
        }

        // Locations are planned after studies for the same reason series and
        // teachers are: a location is referenced BY a study (location_id),
        // never the other way round, so whether a location is still used
        // depends on which studies are actually going away.
        $deletableLocationIds = [];

        foreach ($rows['#__bsms_locations'] ?? [] as $id) {
            $reason = $this->wasModified('#__bsms_locations', $id)
                ?? $this->locationHasExternalContent($id, $deletableStudyIds);
            $plan[] = $this->decision('#__bsms_locations', $id, $reason);

            if ($reason === null) {
                $deletableLocationIds[] = $id;
            }
        }

        $deletableSerieIds = [];

        foreach ($rows['#__bsms_series'] ?? [] as $id) {
            $reason = $this->wasModified('#__bsms_series', $id)
                ?? $this->hasExternalReference('#__bsms_studies', 'series_id', $id, 'id', $deletableStudyIds, 'has a message outside this import');
            $plan[] = $this->decision('#__bsms_series', $id, $reason);

            if ($reason === null) {
                $deletableSerieIds[] = $id;
            }
        }

        $deletableTeacherIds = [];

        foreach ($rows['#__bsms_teachers'] ?? [] as $id) {
            $reason = $this->wasModified('#__bsms_teachers', $id)
                ?? $this->hasExternalReference('#__bsms_study_teachers', 'teacher_id', $id, 'study_id', $deletableStudyIds, 'used by a message outside this import')
                ?? $this->hasExternalReference('#__bsms_series', 'teacher', $id, 'id', $deletableSerieIds, 'used by a series outside this import');
            $plan[] = $this->decision('#__bsms_teachers', $id, $reason);

            if ($reason === null) {
                $deletableTeacherIds[] = $id;
            }
        }

        // A file goes only when nothing that stays uses it: a record this
        // removal keeps, or one outside the import, still shows it.
        $deletableIds = [
            '#__bsms_teachers'  => $deletableTeacherIds,
            '#__bsms_series'    => $deletableSerieIds,
            '#__bsms_studies'   => $deletableStudyIds,
            '#__bsms_locations' => $deletableLocationIds,
        ];

        foreach (Cwmimportmanifest::filesForTag($tag) as $path) {
            $reason = $this->fileStillUsed($path, $deletableIds);
            $plan[] = [
                'table'  => null,
                'id'     => null,
                'file'   => $path,
                'action' => $reason === null ? 'delete' : 'keep',
                'reason' => $reason,
            ];
        }

        return $plan;
    }

    /**
     * Carry out a plan from {@see plan()} (or an equivalent one).
     *
     * @param   string  $tag   The import tag being removed.
     * @param   array   $plan  A plan as returned by {@see plan()}.
     *
     * @return  array{removed: array<string, int>, kept: list<array{table: ?string, id: ?int, file: ?string, reason: ?string}>}  Counts by
     *          table, including the analytics rows removed with the content.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function execute(string $tag, array $plan): array
    {
        $removed = [
            '#__bsms_mediafiles' => 0,
            '#__bsms_servers'    => 0,
            '#__bsms_studies'    => 0,
            '#__bsms_locations'  => 0,
            '#__bsms_series'     => 0,
            '#__bsms_teachers'   => 0,
            'files'              => 0,
        ];
        $kept    = [];
        $gone    = ['#__bsms_studies' => [], '#__bsms_series' => [], '#__bsms_mediafiles' => []];

        // Only what this import recorded is ever deleted, whatever the plan says.
        $recordedRows  = Cwmimportmanifest::rowsForTag($tag);
        $recordedFiles = array_flip(Cwmimportmanifest::filesForTag($tag));

        foreach ($plan as $entry) {
            if ($entry['action'] === 'keep') {
                $kept[] = $entry;

                continue;
            }

            $recorded = $entry['file'] !== null
                ? isset($recordedFiles[$entry['file']])
                : \in_array((int) $entry['id'], $recordedRows[(string) $entry['table']] ?? [], true);

            if (!$recorded) {
                $kept[] = ['table' => $entry['table'], 'id' => $entry['id'], 'file' => $entry['file'], 'reason' => self::REASON_NOT_IMPORTED];

                continue;
            }

            if ($entry['file'] !== null) {
                if ($this->deleteFile($entry['file'])) {
                    Cwmimportmanifest::clearFile($tag, $entry['file']);
                    $removed['files']++;
                    $this->removeEmptyFolder(\dirname($entry['file']));
                }

                continue;
            }

            $table = $entry['table'];
            $id    = $entry['id'];

            // CwmlocationModel::delete() throws \RuntimeException rather than
            // returning false when a location is in use — locationHasExternalContent()
            // in plan() is meant to catch every such case first, but this catch is
            // the backstop: without it, one throw here would abort the whole loop
            // and leave every row after it un-deleted and still in the manifest.
            try {
                $deleted = $this->deleteRow($table, $id);
            } catch (\RuntimeException $e) {
                $kept[] = ['table' => $table, 'id' => $id, 'file' => null, 'reason' => $e->getMessage()];

                continue;
            }

            if ($deleted) {
                Cwmimportmanifest::clearRow($tag, $table, $id);
                $removed[$table]++;

                if (isset($gone[$table])) {
                    $gone[$table][] = $id;
                }
            } else {
                // The model refused (ACL, or a reference this plan could not
                // see) — report it as kept rather than silently leaving a
                // manifest entry for a row that in fact still exists.
                $kept[] = ['table' => $table, 'id' => $id, 'file' => null, 'reason' => self::REASON_REFUSED];
            }
        }

        $removed += $this->removeAnalyticsFor(
            $gone['#__bsms_studies'],
            $gone['#__bsms_series'],
            $gone['#__bsms_mediafiles']
        );

        return ['removed' => $removed, 'kept' => $kept];
    }

    /**
     * Release what a removal kept from the import, so the site treats it as
     * its own: rows and files kept because they were edited, or because
     * something outside the import uses them, leave the manifest. Rows a model
     * refused to delete stay recorded, so a later removal can try again.
     *
     * @param   string  $tag   The import tag.
     * @param   array   $kept  The `kept` list {@see execute()} returned.
     *
     * @return  int  How many entries were released
     *
     * @since   __DEPLOY_VERSION__
     */
    public function releaseKept(string $tag, array $kept): int
    {
        $released = 0;

        foreach ($kept as $entry) {
            if (\in_array($entry['reason'] ?? null, [self::REASON_REFUSED, self::REASON_NOT_IMPORTED], true)) {
                continue;
            }

            if (($entry['file'] ?? null) !== null) {
                Cwmimportmanifest::clearFile($tag, (string) $entry['file']);
            } else {
                Cwmimportmanifest::clearRow($tag, (string) $entry['table'], (int) $entry['id']);
            }

            $released++;
        }

        return $released;
    }

    /**
     * Delete the analytics rows recorded for messages, series and media files
     * that no longer exist, so removing an import leaves none of its page
     * views, plays or downloads behind, raw or rolled up.
     *
     * An id whose row still exists is skipped: analytics for content the site
     * keeps are its history, and an ordinary delete keeps them too.
     *
     * @param   int[]  $studyIds   Removed message ids.
     * @param   int[]  $seriesIds  Removed series ids.
     * @param   int[]  $mediaIds   Removed media file ids.
     *
     * @return  array{'#__bsms_analytics_events': int, '#__bsms_analytics_monthly': int}  Rows deleted from each table.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function removeAnalyticsFor(array $studyIds, array $seriesIds, array $mediaIds): array
    {
        $byColumn = [
            'study_id'  => $this->idsNoLongerIn('#__bsms_studies', $studyIds),
            'series_id' => $this->idsNoLongerIn('#__bsms_series', $seriesIds),
            'media_id'  => $this->idsNoLongerIn('#__bsms_mediafiles', $mediaIds),
        ];
        $deleted  = ['#__bsms_analytics_events' => 0, '#__bsms_analytics_monthly' => 0];

        if ($byColumn['study_id'] === [] && $byColumn['series_id'] === [] && $byColumn['media_id'] === []) {
            return $deleted;
        }

        $db = $this->db();

        foreach (array_keys($deleted) as $table) {
            $query = $db->createQuery()->delete($db->quoteName($table));
            $or    = [];

            foreach ($byColumn as $column => $ids) {
                if ($ids !== []) {
                    $or[] = $db->quoteName($column) . ' IN (' . implode(',', $query->bindArray($ids)) . ')';
                }
            }

            $query->where('(' . implode(' OR ', $or) . ')');
            $db->setQuery($query)->execute();
            $deleted[$table] = $db->getAffectedRows();
        }

        return $deleted;
    }

    /**
     * The given ids that have no row in a table.
     *
     * @param   string  $table  `#__`-prefixed table.
     * @param   int[]   $ids    The ids to check.
     *
     * @return  int[]
     *
     * @since  __DEPLOY_VERSION__
     */
    private function idsNoLongerIn(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        return array_values(array_filter($ids, fn (int $id): bool => !$this->rowExists($table, $id)));
    }

    /**
     * Trash then delete one row, verifying by re-querying rather than
     * trusting the model's return value — {@see CwmteacherModel::delete()}
     * silently drops a refused id from its `$pks` batch instead of
     * returning false, so the return value alone cannot be trusted here.
     *
     * @param   string  $table  `#__`-prefixed table.
     * @param   int     $id     The row's id.
     *
     * @return  bool  True once the row is confirmed gone.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function deleteRow(string $table, int $id): bool
    {
        $model = $this->model(self::TABLE_MODELS[$table]);

        if (\in_array($table, self::REQUIRES_TRASH_FIRST, true)) {
            $published = $this->currentPublishedState($table, $id);

            $pks = [$id];
            $model->publish($pks, -2);

            if (!$this->rowExists($table, $id)) {
                return true;
            }

            $pks = [$id];
            $model->delete($pks);

            if ($this->rowExists($table, $id)) {
                // Refused (ACL, or something this plan could not see) —
                // restore state rather than leaving the row trashed.
                $restore = [$id];
                $model->publish($restore, $published);

                return false;
            }

            return true;
        }

        $pks = [$id];
        $model->delete($pks);

        return !$this->rowExists($table, $id);
    }

    /**
     * @param   string  $relativePath  Site-root-relative path, as recorded in the manifest.
     *
     * @return  bool  True if the file is gone (including if it already was).
     *
     * @since  __DEPLOY_VERSION__
     */
    private function deleteFile(string $relativePath): bool
    {
        // The manifest is DB data, restored from ordinary backups like any
        // other table — re-validate the path is still confined to Proclaim's
        // image roots before touching the filesystem, rather than trusting
        // a row that could in principle have been tampered with directly.
        $resolved = Cwmthumbnail::resolveWithinAllowedPaths($relativePath);

        if ($resolved === false) {
            return false;
        }

        if (!is_file($resolved)) {
            return true;
        }

        return @unlink($resolved);
    }

    /**
     * Remove a folder the removal has emptied, such as a record's image folder.
     * Only a folder below one of Proclaim's image folders goes, never one of
     * those folders itself, and only when nothing is left in it.
     *
     * @param   string  $relativeFolder  Site-root-relative folder.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function removeEmptyFolder(string $relativeFolder): void
    {
        $resolved = Cwmthumbnail::resolveWithinAllowedPaths($relativeFolder);

        // Its parent must be inside them too, so an image folder itself is never removed
        if ($resolved === false || Cwmthumbnail::resolveWithinAllowedPaths(\dirname($relativeFolder)) === false) {
            return;
        }

        if (is_dir($resolved) && \count((array) scandir($resolved)) === 2) {
            @rmdir($resolved);
        }
    }

    /**
     * Why a file from the manifest must stay, or null when nothing that stays
     * uses it. A record uses a file when one of its image columns holds it, or
     * a file of the same name with another image extension, as a WebP copy
     * sits beside the image it was made from.
     *
     * @param   string                $path          Site-root-relative file, as the manifest holds it.
     * @param   array<string, int[]>  $deletableIds  Ids this removal deletes, by table.
     *
     * @return  ?string  The reason to keep it, or null to delete it
     *
     * @since  __DEPLOY_VERSION__
     */
    private function fileStillUsed(string $path, array $deletableIds): ?string
    {
        $stem       = preg_replace('/\.[a-z0-9]+$/i', '', $path);
        $candidates = [$path];

        foreach (self::IMAGE_SIBLING_EXTENSIONS as $extension) {
            $candidates[] = $stem . '.' . $extension;
        }

        $candidates = array_values(array_unique($candidates));
        $db         = $this->db();

        foreach (self::IMAGE_REFERENCES as $table => $reference) {
            $query = $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName($table));
            $or    = [];

            foreach ($reference['columns'] as $column) {
                $or[] = $db->quoteName($column) . ' IN (' . implode(',', $query->bindArray($candidates, ParameterType::STRING)) . ')';
            }

            $query->where('(' . implode(' OR ', $or) . ')');

            foreach ($db->setQuery($query)->loadColumn() as $id) {
                if (!\in_array((int) $id, $deletableIds[$table] ?? [], true)) {
                    return \sprintf('used by %s #%d', $reference['label'], (int) $id);
                }
            }
        }

        return null;
    }

    /**
     * @param   string   $table   `#__`-prefixed table.
     * @param   int      $id      The row's id.
     * @param   ?string  $reason  Null means "safe to delete".
     *
     * @return  array{table: string, id: int, file: null, action: string, reason: ?string}
     *
     * @since  __DEPLOY_VERSION__
     */
    private function decision(string $table, int $id, ?string $reason): array
    {
        return [
            'table'  => $table,
            'id'     => $id,
            'file'   => null,
            'action' => $reason === null ? 'delete' : 'keep',
            'reason' => $reason,
        ];
    }

    /**
     * Has this row been edited since the import created it?
     *
     * `modified_by` is only ever set on an UPDATE (see the `prepareTable()`
     * methods on `CwmteacherModel`, `CwmserieModel` and `CwmmessageModel` —
     * all leave it at its insert default, 0, for a new row). A row this
     * importer created and nobody has touched since still reads 0.
     *
     * @param   string  $table  `#__`-prefixed table.
     * @param   int     $id     The row's id.
     *
     * @return  ?string  A reason to keep the row, or null.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function wasModified(string $table, int $id): ?string
    {
        $db = $this->db();

        $modifiedBy = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('modified_by'))
                ->from($db->quoteName($table))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadResult();

        return ((int) $modifiedBy !== 0) ? 'edited since import' : null;
    }

    /**
     * A study is not a leaf node — comments are never created by this
     * importer, so any comment existing at all means a real visitor depends
     * on this study. This importer can create media files too, though, so a
     * media file only means "keep" when it is *not* one this same import is
     * itself about to delete — otherwise every import that included a media
     * file would permanently pin its own study.
     * `CwmmessageTable::delete()` cascade-deletes attached media files, so
     * missing either check would not just leave a dangling reference, it
     * would destroy the file.
     *
     * @param   int    $studyId                The study's id.
     * @param   int[]  $deletableMediaFileIds  Media file ids this same run has already
     *                                         decided to delete — see {@see plan()}.
     *
     * @return  ?string  A reason to keep the study, or null.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function studyHasExternalContent(int $studyId, array $deletableMediaFileIds): ?string
    {
        if ($this->countWhere('#__bsms_comments', 'study_id', $studyId) > 0) {
            return 'has comments';
        }

        return $this->hasExternalReference(
            '#__bsms_mediafiles',
            'study_id',
            $studyId,
            'id',
            $deletableMediaFileIds,
            'has media files'
        );
    }

    /**
     * Mirrors {@see CwmlocationModel::assertLocationUnused()} — the same six
     * tables it checks before allowing a location to trash or delete, plus
     * the group-mapping check. Kept in step deliberately: `deleteRow()`
     * calling `CwmlocationModel::delete()` on a location this check missed
     * would throw instead of just failing, which is exactly the gap
     * `execute()`'s try/catch exists to catch, not to rely on routinely.
     *
     * Only studies get the "excluding this import's own deletable rows"
     * treatment. A series or server this importer creates never names a
     * location, and it has no `podcast`/`templates`/`templatecode` section,
     * so any reference from one of those is necessarily external, full stop.
     *
     * @param   int    $locationId          The location's id.
     * @param   int[]  $deletableStudyIds   Study ids this same run has already
     *                                      decided to delete — see {@see plan()}.
     *
     * @return  ?string  A reason to keep the location, or null.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function locationHasExternalContent(int $locationId, array $deletableStudyIds): ?string
    {
        $reason = $this->hasExternalReference(
            '#__bsms_studies',
            'location_id',
            $locationId,
            'id',
            $deletableStudyIds,
            'used by a message outside this import'
        );

        if ($reason !== null) {
            return $reason;
        }

        foreach ([
            '#__bsms_series'       => 'used by a series',
            '#__bsms_podcast'      => 'used by a podcast',
            '#__bsms_servers'      => 'used by a server',
            '#__bsms_templates'    => 'used by a template',
            '#__bsms_templatecode' => 'used by template code',
        ] as $table => $tableReason) {
            if ($this->countWhere($table, 'location_id', $locationId) > 0) {
                return $tableReason;
            }
        }

        if ($this->isInGroupMapping($locationId)) {
            return 'referenced in the location group mapping';
        }

        return null;
    }

    /**
     * Mirrors {@see CwmlocationModel::isInGroupMapping()} — not reusable
     * directly (private on that model), and decoded here rather than
     * string-matched against the stored JSON: a LIKE pattern against a JSON
     * blob breaks the moment `json_encode()`'s own escaping doesn't match
     * what was searched for, so this decodes and checks the real key instead.
     *
     * @param   int  $locationId  The location's id.
     *
     * @return  bool
     *
     * @since  __DEPLOY_VERSION__
     */
    private function isInGroupMapping(int $locationId): bool
    {
        $db = $this->db();

        $raw = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
        )->loadResult();

        if ($raw === null) {
            return false;
        }

        try {
            $params = json_decode((string) $raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        $mapping = $params['location_group_mapping'] ?? '{}';

        if (\is_string($mapping)) {
            try {
                $mapping = json_decode($mapping, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return false;
            }
        }

        return \is_array($mapping) && \array_key_exists((string) $locationId, $mapping);
    }

    /**
     * Does anything outside the ids already planned for deletion still
     * reference this id?
     *
     * @param   string  $refTable      Table doing the referencing.
     * @param   string  $refColumn     Its FK column.
     * @param   int     $id            The id being checked.
     * @param   string  $refIdColumn   `$refTable`'s own id column.
     * @param   int[]   $deletableIds  Ids of `$refTable`'s own kind already
     *                                 planned for deletion — excluded, since a
     *                                 reference from a row that is itself
     *                                 going away is not an external use.
     * @param   string  $reason        Returned when a reference is found.
     *
     * @return  ?string
     *
     * @since  __DEPLOY_VERSION__
     */
    private function hasExternalReference(
        string $refTable,
        string $refColumn,
        int $id,
        string $refIdColumn,
        array $deletableIds,
        string $reason
    ): ?string {
        $db = $this->db();

        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName($refTable))
            ->where($db->quoteName($refColumn) . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        if ($deletableIds !== []) {
            $query->whereNotIn($db->quoteName($refIdColumn), $deletableIds);
        }

        $count = (int) $db->setQuery($query)->loadResult();

        return $count > 0 ? $reason : null;
    }

    /**
     * @param   string  $table   `#__`-prefixed table.
     * @param   string  $column  Column to match on.
     * @param   int     $value   Value to match.
     *
     * @return  int
     *
     * @since  __DEPLOY_VERSION__
     */
    private function countWhere(string $table, string $column, int $value): int
    {
        $db = $this->db();

        return (int) $db->setQuery(
            $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName($table))
                ->where($db->quoteName($column) . ' = :val')
                ->bind(':val', $value, ParameterType::INTEGER)
        )->loadResult();
    }

    /**
     * @param   string  $table  `#__`-prefixed table.
     * @param   int     $id     The row's id.
     *
     * @return  bool
     *
     * @since  __DEPLOY_VERSION__
     */
    private function rowExists(string $table, int $id): bool
    {
        return $this->countWhere($table, 'id', $id) > 0;
    }

    /**
     * @param   string  $table  `#__`-prefixed table.
     * @param   int     $id     The row's id.
     *
     * @return  int  Its current `published` value, for restoring on refusal.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function currentPublishedState(string $table, int $id): int
    {
        $db = $this->db();

        return (int) $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('published'))
                ->from($db->quoteName($table))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadResult();
    }

    /**
     * @return  DatabaseInterface
     *
     * @since  __DEPLOY_VERSION__
     */
    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * @param   string  $name  Model name, e.g. `Cwmteacher`.
     *
     * @return  AdminModel
     *
     * @since  __DEPLOY_VERSION__
     */
    private function model(string $name): AdminModel
    {
        $factory = $this->factory ?? Factory::getApplication()->bootComponent('com_proclaim')->getMVCFactory();

        $model = $factory->createModel($name, 'Administrator', ['ignore_request' => true]);

        if (!$model instanceof AdminModel) {
            throw new \RuntimeException(\sprintf(
                'Could not create the "%s" model — the component may not be fully booted.',
                $name
            ));
        }

        return $model;
    }
}
