<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Controller\Trait\CwmActionlogListTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmcountHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmbackup;
use CWM\Component\Proclaim\Administrator\Table\CwmtemplatecodeTable;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Filesystem\File;
use Joomla\Registry\Registry;

/**
 * Controller for Templates
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmtemplatesController extends AdminController
{
    use CwmActionlogListTrait;

    /**
     * @var string
     * @since 10.3.3
     */
    protected string $actionlogType = 'template';

    /**
     * @var string
     * @since 10.3.3
     */
    protected string $actionlogTable = '#__bsms_templates';

    /**
     * @var string
     * @since 10.3.3
     */
    protected string $actionlogTitleColumn = 'title';

    /**
     * Whether the current user may write or read template code, by the section
     * permission that gates the template-code editor.
     *
     * Template code is PHP Proclaim writes into the site and the front end runs.
     * The direct editor requires `core.edit` on `com_proclaim.templatecode`
     * (equivalent to Super User, per the template-code permission decision).
     * Import and export must honour the same gate rather than the weaker
     * `core.manage` that reaching this component requires. On refusal the caller
     * is sent back to the list with the standard not-authorised message.
     *
     * @param   string  $action  `core.create` for import, `core.edit` for export.
     *
     * @return  bool
     *
     * @since   10.7.2
     */
    private function userCanWriteTemplateCode(string $action): bool
    {
        // $this->app is the controller's injected application, matching how
        // core's own controllers (e.g. com_templates) authorise a task.
        if ($this->app->getIdentity()->authorise($action, 'com_proclaim.templatecode')) {
            return true;
        }

        $this->setRedirect(
            'index.php?option=com_proclaim&view=cwmtemplates',
            Text::_('JERROR_ALERTNOAUTHOR'),
            'error'
        );

        return false;
    }

    /**
     * Import a template from an uploaded export.
     *
     * The upload is staged under a generated name in the configured temp
     * directory, so the name the browser sent never reaches the filesystem,
     * and the staged file is deleted however the import ends.
     *
     * @return  CwmtemplatesController|int  The controller once the upload is staged, otherwise 0
     *
     * @throws  \Exception
     * @since   8.0
     */
    public function templateImport(): CwmtemplatesController|int
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', Text::_('JINVALID_TOKEN'), 'error');

            return 0;
        }

        // Importing writes template code -- PHP the front end executes -- so it
        // must require the same section permission as editing it directly, not
        // merely backend access to the component. Without this, a user who
        // cannot create template code in the editor could still do so by import.
        if (!CwmtemplatecodeTable::userMayWriteCode($this->app->getIdentity())) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', Text::_('JBS_TPC_SUPER_USER_ONLY'), 'error');

            return 0;
        }

        set_time_limit(300);

        $userfile = $this->input->files->get('template_import');
        $problem  = self::uploadProblem($userfile, (bool) \ini_get('file_uploads'));

        if ($problem !== null) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', Text::_($problem), 'warning');

            return 0;
        }

        $staged = self::importTempPath();

        if (!move_uploaded_file((string) $userfile['tmp_name'], $staged)) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', Text::_('JBS_CMN_WARN_INSTALL_UPLOAD_ERROR'), 'warning');

            return 0;
        }

        $this->importStagedFile($staged);

        return $this;
    }

    /**
     * The language key for the first thing wrong with an upload, or null when
     * it can be imported.
     *
     * @param   mixed  $file            The upload, as the request's files input returns it
     * @param   bool   $uploadsEnabled  Whether PHP accepts file uploads
     *
     * @return  string|null  A language key, or null for a usable upload
     *
     * @since   10.7.11
     */
    public static function uploadProblem(mixed $file, bool $uploadsEnabled): ?string
    {
        if (!$uploadsEnabled) {
            return 'JBS_CMN_UPLOADS_NOT_ENABLED';
        }

        if (!\is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return 'JBS_CMN_NO_FILE_SELECTED';
        }

        if ((int) ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || (int) ($file['size'] ?? 0) < 1 || (string) ($file['tmp_name'] ?? '') === '') {
            return 'JBS_CMN_WARN_INSTALL_UPLOAD_ERROR';
        }

        return null;
    }

    /**
     * Import the template export staged at a path, set the message and the
     * redirect back to Templates, and delete the staged file however it ends.
     *
     * @param   string  $staged  The staged export
     *
     * @return  int  The imported template's ID, or 0 when the file held none
     *
     * @throws  \Exception
     * @since   10.7.11
     */
    private function importStagedFile(string $staged): int
    {
        try {
            $queries = DatabaseDriver::splitSql((string) file_get_contents($staged));

            if ($queries === []) {
                $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', Text::_('JBS_TPL_IMPORT_EMPTY'), 'warning');

                return 0;
            }

            try {
                $templateId = $this->importTemplateQueries($queries);
            } catch (\InvalidArgumentException $e) {
                $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', $e->getMessage(), 'error');

                return 0;
            }

            $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', Text::_('JBS_TPL_IMPORT_SUCCESS'));

            return $templateId;
        } finally {
            if (is_file($staged)) {
                File::delete($staged);
            }
        }
    }

    /**
     * Run the statements of an exported template: insert each template code and
     * the template, rename the copies, and point the template at the code that
     * came with it.
     *
     * @param   string[]  $queries  The export's statements, split.
     *
     * @return  int  The imported template's ID, or 0 when the export held no template.
     *
     * @throws  \Exception
     * @since   10.7.10
     */
    private function importTemplateQueries(array $queries): int
    {
        $sermonstemplate        = null;
        $sermontemplate         = null;
        $teacherstemplate       = null;
        $teachertemplate        = null;
        $seriesdisplaystemplate = null;
        $seriesdisplaytemplate  = null;
        $moduletemplate         = null;
        $codes                  = [];
        $templateId             = 0;

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Every statement is checked before the first one runs, so a refused
        // file changes nothing.
        $inserts = self::parseImportStatements($queries);

        foreach ($inserts as $insert) {
            // Check for duplicate names and change
            if ($insert['table'] === '#__bsms_templatecode') {
                // Start to insert new Record
                $row = (object) $insert['row'];
                $db->insertObject($insert['table'], $row);

                // Get new  record insert to change name
                $query = $db->createQuery();
                $query->select($db->quoteName(['filename', 'id', 'type']))
                    ->from($db->quoteName('#__bsms_templatecode'))
                    ->order($db->quoteName('id') . ' DESC');
                $db->setQuery($query, 0, 1);
                $data     = $db->loadObject();
                $filename = $data->filename . '_copy' . $data->id;
                $query    = $db->createQuery();
                $query->update($db->quoteName('#__bsms_templatecode'))
                    ->set($db->quoteName('filename') . ' = ' . $db->q($filename))
                    ->where($db->quoteName('id') . ' = ' . (int)$data->id);
                $this->performDB($query);

                $codes[] = (object) ['type' => $data->type, 'filename' => $filename];

                // Store new Recorded so it can be seen.
                $table = Factory::getApplication()->bootComponent('com_proclaim')
                    ->getMVCFactory()->createTable('Cwmtemplatecode', 'Administrator');

                try {
                    $table->load($data->id);
                    $table->store();
                } catch (\Exception $e) {
                    echo 'Caught exception: ', $e->getMessage(), "\n";
                }
            } else {
                // Start to insert new Record
                $row = (object) $insert['row'];
                $db->insertObject($insert['table'], $row);

                // Get new  record insert to change name
                $query = $db->createQuery();
                $query->select($db->quoteName(['id', 'title', 'params', 'access']))
                    ->from($db->quoteName('#__bsms_templates'))
                    ->order($db->quoteName('id') . ' DESC');
                $db->setQuery($query, 0, 1);
                $data  = $db->loadObject();
                $query = $db->createQuery();
                $query->update($db->quoteName('#__bsms_templates'))
                    ->set($db->quoteName('title') . ' = ' . $db->q($data->title . '_copy' . $data->id))
                    ->where($db->quoteName('id') . ' = ' . (int)$data->id);

                // An export carries no access level, so the copy gets the
                // one a new template gets.
                if ((int) $data->access === 0) {
                    $query->set($db->quoteName('access') . ' = ' . ((int) Factory::getApplication()->get('access', 1) ?: 1));
                }

                $this->performDB($query);

                $templateId = (int) $data->id;
            }
        }

        foreach ($codes as $tpcode) {
            // Preload variables for templates
            $type = $tpcode->type;

            switch ($type) {
                case 1:
                    // Sermonlist
                    $sermonstemplate = $tpcode->filename;
                    break;
                case 2:
                    // Sermon
                    $sermontemplate = $tpcode->filename;
                    break;
                case 3:
                    // Teachers
                    $teacherstemplate = $tpcode->filename;
                    break;
                case 4:
                    // Teacher
                    $teachertemplate = $tpcode->filename;
                    break;
                case 5:
                    // Serieslist
                    $seriesdisplaystemplate = $tpcode->filename;
                    break;
                case 6:
                    // Series
                    $seriesdisplaytemplate = $tpcode->filename;
                    break;
                case 7:
                    // Module
                    $moduletemplate = $tpcode->filename;
                    break;
            }
        }

        // Without a template in the export, there is nothing to attach the code to.
        if ($templateId === 0) {
            return 0;
        }

        // Load Table Data.
        $table = Factory::getApplication()->bootComponent('com_proclaim')
            ->getMVCFactory()->createTable('Cwmtemplate', 'Administrator');

        try {
            $table->load($templateId);
        } catch (\Exception $e) {
            echo 'Caught exception: ', $e->getMessage(), "\n";
        }

        // Need to adjust the params and write back
        $registry = new Registry();
        $registry->loadString($table->params);
        $params = $registry;
        $params->set('sermonstemplate', $sermonstemplate);
        $params->set('sermontemplate', $sermontemplate);
        $params->set('teacherstemplate', $teacherstemplate);
        $params->set('teachertemplate', $teachertemplate);
        $params->set('seriesdisplaystemplate', $seriesdisplaystemplate);
        $params->set('seriesdisplaytemplate', $seriesdisplaytemplate);
        $params->set('moduletemplate', $moduletemplate);

        // Now write the params back into the $table array and store.
        $table->params = (string)$params->toString();

        $table->store();

        return $templateId;
    }

    /**
     * Parse an export's statements into the rows the import inserts.
     *
     * Only a single-row `INSERT INTO` the template or template code table,
     * written with `SET col = value` or `(cols) VALUES (values)`, is accepted,
     * and every value must be a quoted string, a number or NULL. Anything else
     * (another table, a function, a sub-select, a stacked statement) refuses the
     * whole file.
     *
     * @param   string[]  $statements  The export's statements, split.
     *
     * @return  array<int, array{table: string, row: array<string, mixed>}>
     *
     * @throws  \InvalidArgumentException  When a statement is not an accepted insert
     * @since   __DEPLOY_VERSION__
     */
    public static function parseImportStatements(array $statements): array
    {
        $inserts = [];

        foreach ($statements as $statement) {
            $statement = trim($statement);

            if ($statement === '' || $statement[0] === '#') {
                continue;
            }

            $insert = self::parseImportInsert($statement);

            if ($insert === null) {
                throw new \InvalidArgumentException(Text::_('JBS_TPL_IMPORT_INVALID'));
            }

            $inserts[] = $insert;
        }

        return $inserts;
    }

    /**
     * Parse one export statement.
     *
     * @param   string  $statement  A trimmed statement
     *
     * @return  array{table: string, row: array<string, mixed>}|null  Null when it is not an accepted insert
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function parseImportInsert(string $statement): ?array
    {
        $ident  = '(?:`[A-Za-z_][A-Za-z0-9_]*`|[A-Za-z_][A-Za-z0-9_]*)';
        $value  = '(?:\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|-?[0-9]+(?:\.[0-9]+)?|NULL)';
        $table  = '(?<table>`?#__bsms_templatecode`?|`?#__bsms_templates`?)(?![A-Za-z0-9_`])';
        $assign = $ident . '\s*=\s*' . $value;
        $setted = 'SET\s+' . $assign . '(?:\s*,\s*' . $assign . ')*';
        $listed = '\(\s*' . $ident . '(?:\s*,\s*' . $ident . ')*\s*\)\s*VALUES\s*\(\s*' . $value . '(?:\s*,\s*' . $value . ')*\s*\)';
        $whole  = '/\AINSERT\s+INTO\s+' . $table . '\s*(?:' . $setted . '|' . $listed . ')\s*;?\z/is';

        $matched = preg_match($whole, $statement, $head);

        if ($matched !== 1) {
            return null;
        }

        $body = substr($statement, (int) strpos($statement, $head['table']) + \strlen($head['table']));

        if (preg_match('/\A\s*SET\s/i', $body) === 1) {
            preg_match_all('/(' . $ident . ')\s*=\s*(' . $value . ')/s', $body, $pairs);
            $columns = $pairs[1];
            $values  = $pairs[2];
        } else {
            [$columnList, $valueList] = preg_split('/\)\s*VALUES\s*\(/i', $body, 2) + [1 => ''];
            preg_match_all('/' . $ident . '/', $columnList, $found);
            $columns = $found[0];
            preg_match_all('/' . $value . '/s', $valueList, $found);
            $values = $found[0];
        }

        if ($columns === [] || \count($columns) !== \count($values)) {
            return null;
        }

        $row = [];

        foreach ($columns as $index => $column) {
            $name = trim($column, '`');

            // The new row takes the next id and builds its own asset.
            if ($name === 'id' || $name === 'asset_id') {
                continue;
            }

            $row[$name] = self::importValue($values[$index]);
        }

        $tableName = str_replace('`', '', $head['table']);

        return ['table' => $tableName, 'row' => $row];
    }

    /**
     * The PHP value of one literal in an export statement.
     *
     * @param   string  $literal  A quoted string, a number or NULL, as matched by the parser
     *
     * @return  string|int|float|null
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function importValue(string $literal): string|int|float|null
    {
        if (strtoupper($literal) === 'NULL') {
            return null;
        }

        if ($literal[0] !== '\'') {
            return str_contains($literal, '.') ? (float) $literal : (int) $literal;
        }

        $escapes = ['0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1a"];

        return (string) preg_replace_callback(
            '/\\\\(.)|\'\'/s',
            static fn (array $m): string => !isset($m[1]) ? '\'' : ($escapes[$m[1]] ?? (($m[1] === '%' || $m[1] === '_') ? $m[0] : $m[1])),
            substr($literal, 1, -1)
        );
    }

    /**
     * Perform DB Query
     *
     * @param string $query Query
     *
     * @return void
     *
     * @since 8.0
     */
    private function performDB(string $query): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery($query);
        $db->execute();
    }

    /**
     * The filename offered to the browser for an exported template.
     *
     * ⚠️ Separate from the path on disk. This value reaches a
     * `Content-Disposition` header, where the rules are not the filesystem's:
     * a bare `"` ends the quoted filename and lets further parameters be
     * appended. `File::makeSafe()` leaves only `A-Za-z0-9._-` and spaces, so
     * no quote, separator, control character or percent survives it.
     *
     * @param   int          $id     The template's id, for a title that sanitises away
     * @param   string|null  $title  The template's title, as entered
     *
     * @return  string
     *
     * @since   10.7.1
     */
    public static function exportDownloadName(int $id, ?string $title): string
    {
        $safe = File::makeSafe((string) $title);

        return ($safe === '' ? 'template-' . $id : $safe) . '.sql';
    }

    /**
     * Where an export is staged on disk before it is streamed.
     *
     * ⚠️ Takes no arguments, and that is the point. The path used to be
     * `/tmp/<template title>.sql`, and a title is free text -- `File::write()`
     * creates the intermediate directory, so the separators in
     * `x/../../evil` resolved and the file landed outside `/tmp`. A builder
     * with nothing to pass it cannot be handed a title by a later caller.
     *
     * The name is also random rather than merely fixed, so a file left behind
     * by a failed stream is not sitting at a name its requester chose: Joomla's
     * default temp directory is reachable under many server configurations and
     * ships with an `index.html` rather than a deny rule.
     *
     * ⚠️ Staged under the **configured** `tmp_path`, as CwmbackupController
     * already does for its own SQL exports -- not a hard-coded `JPATH_ROOT/tmp`.
     * An administrator who has moved the temp directory outside the web root
     * has done the thing that makes a leftover unreachable, and hard-coding
     * would have ignored it.
     *
     * @return  string
     *
     * @throws  \Random\RandomException
     *
     * @since   10.7.1
     */
    public static function exportTempPath(): string
    {
        return self::stagingPath('proclaim-template-export-');
    }

    /**
     * Where an uploaded template export is staged before it is imported.
     *
     * Like {@see exportTempPath()}, it takes no arguments: the name the browser
     * sent with the upload never reaches the filesystem, and a random name in
     * the configured temp directory leaves nothing at a name a requester chose.
     *
     * @return  string  The staging path
     *
     * @throws  \Random\RandomException
     *
     * @since   10.7.11
     */
    public static function importTempPath(): string
    {
        return self::stagingPath('proclaim-template-import-');
    }

    /**
     * A random `.sql` path in the configured temp directory, falling back to
     * the site's own `tmp` when none is configured.
     *
     * @param   string  $prefix  The start of the file name
     *
     * @return  string  The staging path
     *
     * @throws  \Random\RandomException
     *
     * @since   10.7.11
     */
    private static function stagingPath(string $prefix): string
    {
        $tmp = (string) Factory::getApplication()->get('tmp_path');

        if ($tmp === '') {
            $tmp = JPATH_ROOT . '/tmp';
        }

        return rtrim($tmp, '/\\') . '/' . $prefix . bin2hex(random_bytes(8)) . '.sql';
    }

    /**
     * Export the Template
     *
     * @return CwmtemplatesController|false
     *
     * @throws \Exception
     * @since 8.0
     */
    public function templateExport(): bool|CwmtemplatesController
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            throw new \Exception(Text::_('JINVALID_TOKEN'));
        }

        // Exporting discloses template code, so it needs the section's edit
        // permission -- backend access to the component is not enough.
        if (!$this->userCanWriteTemplateCode('core.edit')) {
            return false;
        }

        $input          = $this->input;
        $data           = $input->get('template_export');
        $exporttemplate = $data;

        if (!$exporttemplate) {
            $message = Text::_('JBS_TPL_NO_FILE_SELECTED');

            return $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', $message);
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select($db->quoteName(['t.id', 't.type', 't.params', 't.title']));
        $query->from($db->quoteName('#__bsms_templates', 't'));
        $query->where($db->quoteName('t.id') . ' = ' . (int) $exporttemplate);
        $db->setQuery($query);
        $result = $db->loadObject();

        // A deleted or non-existent id yields no row, which the export cannot describe.
        if (!$result) {
            $message = Text::_('JBS_TPL_NO_FILE_SELECTED');

            return $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', $message);
        }

        $objects[]    = $this->getExportSetting($result);
        $filecontents = implode(' ', $objects);

        // The name offered to the browser and the name written to disk are two
        // different problems, and are no longer the same string.
        $downloadName = self::exportDownloadName((int) $result->id, $result->title);
        $filepath     = self::exportTempPath();

        if (!File::write($filepath, $filecontents)) {
            return false;
        }

        try {
            $xport = new Cwmbackup();
            $xport->outputFile($filepath, $downloadName, 'text/x-sql');
        } finally {
            // ⚠️ In a finally. outputFile() throws when the file cannot be read
            // or its type cannot be resolved, and an export left in /tmp is
            // content the site did not mean to keep.
            if (is_file($filepath)) {
                File::delete($filepath);
            }
        }

        $message = Text::_('JBS_TPL_EXPORT_SUCCESS');

        return $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', $message);
    }


    /**
     * Get Exported Template Settings
     *
     * @param object $result ?
     *
     * @return string
     *
     * @since 8.0
     */
    private function getExportSetting($result): string
    {
        // Export must be in this order: template files, then the template.
        $registry = new Registry();
        $registry->loadString($result->params);
        $params  = $registry;
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $objects = '';

        // Get the individual template files
        $sermons = $params->get('sermonstemplate');

        if ($sermons) {
            $objects .= "\n--\n-- Sermons\n--";
            $objects .= $this->getTemplate($sermons);
        }

        $sermon = $params->get('sermontemplate');

        if ($sermon) {
            $objects .= "\n--\n-- Sermon\n--";
            $objects .= $this->getTemplate($sermon);
        }

        $teachers = $params->get('teacherstemplate');

        if ($teachers) {
            $objects .= "\n--\n-- Teachers\n--";
            $objects .= $this->getTemplate($teachers);
        }

        $teacher = $params->get('teachertemplate');

        if ($teacher) {
            $objects .= "\n--\n-- Teacher\n--";
            $objects .= $this->getTemplate($teacher);
        }

        $seriesdisplays = $params->get('seriesdisplaystemplate');

        if ($seriesdisplays) {
            $objects .= "\n--\n-- Seriesdisplays\n--";
            $objects .= $this->getTemplate($seriesdisplays);
        }

        $seriesdisplay = $params->get('seriesdisplaytemplate');

        if ($seriesdisplay) {
            $objects .= "\n--\n-- SeriesDisplay\n--";
            $objects .= $this->getTemplate($seriesdisplay);
        }

        $objects .= "\n\n--\n-- Template Table\n--\n";

        // Create the main template insert
        $objects .= "\nINSERT INTO #__bsms_templates SET `type` = " . $db->q($result->type) . ",";
        $objects .= "\n`params` = " . $db->q($result->params) . ",";
        $objects .= "\n`title` = " . $db->q($result->title) . ";";

        $objects .= "\n-- --------------------------------------------------------\n\n";

        return $objects;
    }

    /**
     * Get Template Settings
     *
     * @param array $template ?
     *
     * @return bool|string
     *
     * @since 8.0
     */
    public function getTemplate($template): bool|string
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select($db->quoteName(['tc.id', 'tc.templatecode', 'tc.type', 'tc.filename']));
        $query->from($db->quoteName('#__bsms_templatecode', 'tc'));
        $query->where($db->quoteName('tc.filename') . ' = ' . $db->q($template));
        $db->setQuery($query);

        if (!$object = $db->loadObject()) {
            return false;
        }

        $templatereturn = '
                        INSERT INTO `#__bsms_templatecode` SET `type` = ' . $db->q($object->type) . ',
                        `templatecode` = ' . $db->q($object->templatecode) . ',
                        `filename` = ' . $db->q($template) . ',
                        `published` = ' . $db->q('1') . ';
                        ';

        return $templatereturn;
    }

    /**
     * Proxy for getModel.
     *
     * @param   string  $name    The model name. Optional.
     * @param   string  $prefix  The class prefix. Optional.
     * @param   array   $config  The array of possible config values. Optional.
     *
     * @return  BaseDatabaseModel
     *
     * @since   1.6
     */
    public function getModel($name = 'Cwmtemplate', $prefix = 'Administrator', $config = ['ignore_request' => true]): BaseDatabaseModel
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Method to get the JSON-encoded counts for Templates
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function getQuickIconTemplates(): void
    {
        CwmcountHelper::sendQuickIconResponse('#__bsms_templates', 'COM_PROCLAIM_N_QUICKICON_TEMPLATES');
    }
}
