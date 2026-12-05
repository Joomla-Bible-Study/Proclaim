<?php

/**
 * Part of Proclaim Package
 *
 * @package        Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license        GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmdbHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmguidedtourHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmmigrationHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmproclaimHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmtemplatemigrationHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use CWM\Component\Proclaim\Administrator\Lib\Cwmbackup;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Filesystem\Folder;

/**
 * class Migration model
 *
 * @package  Proclaim.Admin
 * @since    7.1.0
 */
class CwminstallModel extends ListModel
{
    /**
     * The update stream Proclaim releases are announced on.
     *
     * ARS serves several streams; id=1 is the one carrying the 10.x history,
     * and id=2 ends at 9.2.8 because 9.x → 10.x is a migration rather than an
     * in-place update. Written unescaped: this goes into a database column and
     * is fetched verbatim, so an `&amp;` here would arrive as a parameter
     * named `amp;view` and the stream would never render.
     *
     * Kept identical to the `<server>` in build/pkg_proclaim.xml.
     *
     * @since 10.5.10
     */
    private const PACKAGE_UPDATE_STREAM = 'https://www.christianwebministries.org/index.php'
        . '?option=com_ars&view=update&task=stream&format=xml&id=1&dummy=extension.xml';

    /** @var int Total number of Versions
     *
     * @since 7.1
     */
    public int $totalSteps = 0;

    /** @var int Number of Versions already processed
     *
     * @since 7.1
     */
    public int $doneSteps = 0;

    /**
     * @var string
     * @since 7.0
     */
    public string $step = '';

    /** @var ?string Running Now
     *
     * @since 7.1
     */
    public ?string $running = null;

    /** @var array Call stack for the Visioning System.
     *
     * @since 7.1
     */
    public array $callstack = [];
    /** @var array Array of assets to fix
     *
     * @since 7.1
     */
    public array $installQuery = [];

    /** @var string Path to MySQL files
     *
     * @since 7.1
     */
    protected string $filePath = '/components/com_proclaim/sql/updates/mysql/';
    /** @var string Path to PHP Version files
     *
     * @since 7.1
     */
    protected string $phpPath = '/components/com_proclaim/install/updates/';
    /** @var float The time the process started
     *
     * @since 7.1
     */
    private float $startTime;
    /** @var array The pre-versions to process
     *
     * @since 7.1
     */
    private array $versionStack = [];
    /** @var array The pre-versions sub sql array to process
     *
     * @since 7.1
     */
    private array $allupdates = [];
    /** @var string Version of Proclaim
     *
     * @since 7.1
     */
    private string $versionSwitch = '';
    /** @var int ID of Extinction Table
     *
     * @since 7.1
     */
    private int $biblestudyEid = 0;
    /** @var array Array of Finish Task
     *
     * @since 7.1
     */
    private array $finish = [];
    /** @var string Version number to be running
     *
     * @since 7.1
     */
    private string $version = "0.0.0";
    /** @var array PHP file steps for migrations
     *
     * @since 7.1
     */
    private array $subSteps = [];
    /** @var array Array of Sub Query from php files queries Task
     *
     * @since 7.1
     */
    private array $subQuery = [];
    /** @var array list of PHP files to work through
     *
     * @since 7.1
     */
    private array $subFiles = [];
    /** @var array Array of Install Task
     *
     * @since 9.0.14
     */
    private array $start = [];
    /** @var int If was imported
     *
     * @since 7.1
     */
    private int $isimport = 0;

    /**
     * Constructor.
     *
     * @param   array  $config  An optional associative array of configuration settings.
     *
     * @throws  \Exception
     * @since   7.1
     */
    public function __construct($config = [])
    {
        parent::__construct($config);

        $this->name = 'cwminstall';
    }

    /**
     * Start Looking through the Versions
     *
     * @return bool
     *
     * @throws  \Exception
     * @since   7.1
     */
    public function startScanning(): bool
    {
        $this->resetStack();
        $this->resetTimer();
        $this->getSteps();
        $this->postinstallclenup();

        if (empty($this->versionStack)) {
            $this->versionStack = [];
        }

        asort($this->versionStack);

        $this->saveStack();

        if (!$this->haveEnoughTime()) {
            return true;
        }

        return $this->run(false);
    }

    /**
     * Resets the Versions/SQL/After stack saved in the session
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.1
     */
    private function resetStack(): void
    {
        $session = Factory::getApplication()->getSession();
        $session->set('migration_stack', '', 'CWM');
        $this->version       = '0.0.0';
        $this->versionStack  = [];
        $this->versionSwitch = '';
        $this->allupdates    = [];
        $this->finish        = [];
        $this->start         = [];
        $this->subFiles      = [];
        $this->subQuery      = [];
        $this->subSteps      = [];
        $this->isimport      = 0;
        $this->callstack     = [];
        $this->totalSteps    = 0;
        $this->doneSteps     = 0;
        $this->running       = Text::_('JBS_MIG_STARTING');
        $this->installQuery  = [];
    }

    /**
     * Starts or resets the internal timer
     *
     * @return void
     *
     * @since 7.1
     */
    private function resetTimer(): void
    {
        $this->startTime = $this->microtimeFloat();
    }

    /**
     * Returns the current timestamps in decimal seconds
     *
     * @return float
     *
     * @since 7.1
     */
    private function microtimeFloat(): float
    {
        return microtime(true);
    }

    /**
     * Get to migrate versions of DB after import/copy has finished.
     *
     * @return void
     *
     * @throws  \Exception
     * @since   7.1
     */
    private function getSteps(): void
    {
        $app = Factory::getApplication();

        /**
         * First, we check to see if there is a current version of the database installed. This will have a #__bsms_version
         * table, so we check for its existence.
         * Check to be sure a really early version is not installed $versiontype: 1 = current version type 2 = older version type 3 = no version
         */
        $this->callstack['versionttype'] = 1;

        $version = $this->getUpdateVersion();

        $this->versionSwitch = $version;

        $this->callstack['subversiontype_version'] = $version;

        $hasDbChanges = false;

        if ($this->callstack['subversiontype_version'] > 000) {
            $files = str_replace('.sql', '', Folder::files(JPATH_ADMINISTRATOR . $this->filePath, '\.sql$'));

            $php = null;

            if (is_dir(JPATH_ADMINISTRATOR . $this->phpPath)) {
                $php = str_replace('.php', '', Folder::files(JPATH_ADMINISTRATOR . $this->phpPath, '\.php$'));
            }

            if (\is_array($files)) {
                usort($files, 'version_compare');
            }

            // Find Extension ID of Proclaim
            $query = $this->getDatabase()->createQuery();
            $query
                ->select($this->getDatabase()->quoteName('extension_id'))
                ->from($this->getDatabase()->quoteName('#__extensions'))
                ->where($this->getDatabase()->quoteName('name') . ' = ' . $this->getDatabase()->q('com_proclaim'));
            $this->getDatabase()->setQuery($query);
            $eid                 = $this->getDatabase()->loadResult();
            $this->biblestudyEid = $eid;

            foreach ($files as $i => $value) {
                $update = $this->versionSwitch;

                if ($update && $eid) {
                    // Set new Schema Version
                    $this->setSchemaVersion($update, $eid);
                } else {
                    $value = '10.0.0';
                }

                if (version_compare($value, $update) <= 0) {
                    unset($files[$i]);
                } elseif ($files) {
                    $this->totalSteps += \count($files);
                    $this->versionStack = (array)$files;
                } else {
                    $app->enqueueMessage(Text::_('JBS_INS_NO_UPDATE_SQL_FILES'), 'warning');

                    return;
                }
            }

            if (\is_array($php)) {
                usort($php, 'version_compare');

                foreach ($php as $i => $value) {
                    if (version_compare($value, $this->versionSwitch) <= 0) {
                        unset($php[$i]);
                    } elseif ($php) {
                        $this->totalSteps += \count($files);
                        $this->subFiles   = $php;
                    }
                }
            }

            $hasDbChanges = !empty($this->versionStack) || !empty($this->subFiles);
        }

        // Determine install type for UI labels:
        // - install:   fresh install (no existing schema)
        // - migration: major version jump (e.g. 9.x → 10.x) requiring data transformation
        // - upgrade:   same major version, with or without DB changes
        if ($this->callstack['subversiontype_version'] <= 000) {
            $this->callstack['install_type'] = 'install';
        } else {
            $installedMajor                  = (int) $this->callstack['subversiontype_version'];
            $currentMajor                    = (int) CwmproclaimHelper::getVersion();
            $this->callstack['install_type'] = ($installedMajor < $currentMajor) ? 'migration' : 'upgrade';
        }

        // Set finishing steps based on whether DB changes are needed.
        // When no SQL/PHP migrations need to run, skip one-time data migrations
        // that have already been applied — only run essential housekeeping.
        if ($hasDbChanges || $this->callstack['subversiontype_version'] <= 000) {
            $this->finish = [
                'fixassets',
                'fixmenus',
                'fixemptyaccess',
                'fixemptylanguage',
                'migratedeprecatedplayers',
                'updatetemplatedefaults',
                'seedbibletranslations',
                'populatestudyteachers',
                'fixteacheraliases',
                'migrateaccesstolocations',
                'migratelegacyservers',
                'registerguidedtours',
                'rmoldurl',
                'setupdateurl',
                'podcastlinkmissing',
                'finish',
            ];
        } else {
            $this->finish = [
                'fixassets',
                'registerguidedtours',
                'rmoldurl',
                'setupdateurl',
                'finish',
            ];
            Log::add('No DB changes detected — using minimal finish steps', Log::INFO, 'com_proclaim');
        }

        $this->totalSteps += \count($this->finish);

        $this->isimport = Factory::getApplication()->getInput()->getInt('cwmalt', 0);
        ++$this->totalSteps;
    }

    /**
     * Set the schema version for an extension by looking at its latest update
     *
     * @param   string  $version  Version number
     * @param   int     $eid      Extension ID
     *
     * @return  bool
     *
     * @throws  \Exception
     * @since   7.1.0
     */
    private function setSchemaVersion(string $version, int $eid): bool
    {
        $app = Factory::getApplication();

        if ($version && $eid) {
            // Update the database
            $query = $this->getDatabase()->createQuery();
            $query
                ->delete()
                ->from($this->getDatabase()->quoteName('#__schemas'))
                ->where($this->getDatabase()->quoteName('extension_id') . ' = ' . (int) $eid);
            $this->getDatabase()->setQuery($query);

            if ($this->getDatabase()->execute()) {
                $query->clear();
                $query->insert($this->getDatabase()->quoteName('#__schemas'));
                $query->columns([$this->getDatabase()->quoteName('extension_id'), $this->getDatabase()->quoteName('version_id')]);
                $query->values($eid . ', ' . $this->getDatabase()->quote(substr($version, 0, 20)));
                $this->getDatabase()->setQuery($query);

                if (!$this->getDatabase()->execute()) {
                    $app->enqueueMessage('Error inserting ID', 'Error');

                    return false;
                }

                return true;
            }

            $app->enqueueMessage('Could not locate extension id in schemas table');

            return false;
        }

        return false;
    }

    /**
     * Clean up postInstall before migration
     *
     * @return void
     *
     * @since 7.1
     */
    private function postinstallclenup(): void
    {
        // Remove only legacy post-install messages that used hardcoded English strings
        // (from 10.0.0 era). Preserve messages managed by CwmguidedtourHelper which use
        // proper language keys (COM_PROCLAIM_*) and should retain their enabled/hidden state.
        $query = $this->getDatabase()->createQuery();
        $query->delete($this->getDatabase()->quoteName('#__postinstall_messages'))
            ->where($this->getDatabase()->quoteName('language_extension') . ' = ' . $this->getDatabase()->q('com_proclaim'))
            ->where($this->getDatabase()->quoteName('title_key') . ' NOT LIKE ' . $this->getDatabase()->q('COM_PROCLAIM_%'));
        $this->getDatabase()->setQuery($query);
        $this->getDatabase()->execute();
        Log::add('PostInstallCleanup', Log::INFO, 'com_proclaim');
    }

    /**
     * Saves the Versions/SQL/After stack in the session
     *
     * @return void
     *
     * @throws \JsonException
     * @since 7.1
     */
    private function saveStack(): void
    {
        $stack = [
            'aversion'   => $this->version,
            'version'    => $this->versionStack,
            'switch'     => $this->versionSwitch,
            'allupdates' => $this->allupdates,
            'finish'     => $this->finish,
            'start'      => $this->start,
            'subFiles'   => $this->subFiles,
            'subQuery'   => $this->subQuery,
            'subSteps'   => $this->subSteps,
            'isimport'   => $this->isimport,
            'callstack'  => $this->callstack,
            'total'      => $this->totalSteps,
            'done'       => $this->doneSteps,
            'run'        => $this->running,
            'query'      => $this->installQuery,
        ];
        $stack = json_encode($stack, JSON_THROW_ON_ERROR);

        // Compress and encode the stack for session storage
        if (\function_exists('gzdeflate')) {
            $stack = gzdeflate($stack, 9);
        }

        $stack = base64_encode($stack);

        $session = Factory::getApplication()->getSession();
        $session->set('migration_stack', $stack, 'CWM');
    }

    /**
     * Makes sure that no more than 5 seconds have elapsed since the start of the timer
     *
     * @return bool
     *
     * @since 7.1
     */
    private function haveEnoughTime(): bool
    {
        $now     = $this->microtimeFloat();
        $elapsed = abs($now - $this->startTime);

        return $elapsed < 2;
    }

    /**
     *  Run the Migration if there is time.
     *
     * @param   bool  $resetTimer  If the time must be reset
     *
     * @return bool
     *
     * @throws \Exception
     * @since 7.1
     */
    public function run(bool $resetTimer = true): bool
    {
        if ($resetTimer) {
            $this->resetTimer();
        }

        $this->loadStack();
        $result = true;

        while ($result && $this->haveEnoughTime()) {
            $result = $this->realRun();
        }

        $this->saveStack();

        return $result;
    }

    /**
     * Loads the Versions/SQL/After stack from the session
     *
     * @return void
     *
     * @throws \JsonException
     * @since 7.1
     */
    private function loadStack(): void
    {
        $session = Factory::getApplication()->getSession();
        $stack   = $session->get('migration_stack', '', 'CWM');

        if (empty($stack)) {
            $this->version       = '0.0.0';
            $this->versionStack  = [];
            $this->versionSwitch = '';
            $this->allupdates    = [];
            $this->finish        = [];
            $this->start         = [];
            $this->subFiles      = [];
            $this->subQuery      = [];
            $this->subSteps      = [];
            $this->isimport      = 0;
            $this->callstack     = [];
            $this->totalSteps    = 0;
            $this->doneSteps     = 0;
            $this->running       = Text::_('JBS_MIG_STARTING');
            $this->installQuery  = [];

            return;
        }

        // Decode and decompress the stack from session storage
        $stack = base64_decode($stack);

        if (\function_exists('gzinflate')) {
            $stack = gzinflate($stack);
        }

        $stack = json_decode($stack, true, 512, JSON_THROW_ON_ERROR);

        $this->version       = $stack['aversion'];
        $this->versionStack  = $stack['version'];
        $this->versionSwitch = $stack['switch'];
        $this->allupdates    = $stack['allupdates'];
        $this->finish        = $stack['finish'];
        $this->start         = $stack['start'];
        $this->subFiles      = $stack['subFiles'];
        $this->subQuery      = $stack['subQuery'];
        $this->subSteps      = $stack['subSteps'];
        $this->isimport      = $stack['isimport'];
        $this->callstack     = $stack['callstack'];
        $this->totalSteps    = $stack['total'];
        $this->doneSteps     = $stack['done'];
        $this->running       = $stack['run'];
        $this->installQuery  = $stack['query'];
    }

    /**
     * Start the Run through the pre-versions, then SQL files, then after PHP functions.
     *
     * @return bool
     *
     * @throws  \Exception
     * @since   7.1
     */
    private function realRun(): bool
    {
        $app = Factory::getApplication();
        $run = true;

        if (!empty($this->start)) {
            $this->running = 'Backup DB';
            $this->doneSteps++;
            $export = new Cwmbackup();
            $export->exportdb(2);
            Log::add('Backup DB', Log::INFO, 'com_proclaim');
            $this->start = [];
        }

        if ($this->isimport) {
            CwmmigrationHelper::fixImport();
            $this->running  = 'Fixing Imported Params';
            $this->isimport = 0;
            Log::add('Fixing Imported Params', Log::INFO, 'com_proclaim');
            $this->doneSteps++;
        }

        if (!empty($this->versionStack)) {
            krsort($this->versionStack);

            while (!empty($this->versionStack) && $this->haveEnoughTime()) {
                $version       = array_pop($this->versionStack);
                $this->running = $version;
                $this->doneSteps++;
                $run = $this->allUpdate($version);

                if (!$run) {
                    Factory::getApplication()->enqueueMessage(
                        'Error Updating Update version ' . (string)$version,
                        'error'
                    );
                    Log::add('Error Updating Update version ' . (string)$version, Log::ERROR, 'com_proclaim');
                }
            }
        }

        if ((!empty($this->allupdates) || !empty($this->subFiles)) && empty($this->versionStack)) {
            ksort($this->allupdates);

            while ((!empty($this->allupdates) || !empty($this->subFiles)) && $this->haveEnoughTime()) {
                $this->version = key($this->allupdates);

                if (isset($this->allupdates[$this->version]) && @!empty($this->allupdates[$this->version])) {
                    if (str_contains($this->running, $this->version)) {
                        $this->totalSteps += \count((array)$this->allupdates[$this->version]);
                    }

                    // Used for Install array.
                    if (!\is_array($this->allupdates[$this->version])) {
                        $this->allupdates[$this->version] = [$this->allupdates[$this->version]];
                    }

                    $string = array_shift($this->allupdates[$this->version]);

                    $this->running = $this->version . ' String: ' . $string;
                    $run           = $this->runUpdates($string);
                    $this->doneSteps++;
                } elseif (
                    \in_array(
                        $this->version,
                        $this->subFiles,
                        true
                    ) && @empty($this->allupdates[$this->version])
                ) {
                    // Check for the corresponding PHP file and run migration
                    $migrationfile = JPATH_ADMINISTRATOR . '/components/com_proclaim/install/updates/' . $this->version . '.php';

                    require_once $migrationfile;
                    $migrationClass = "Migration" . str_ireplace(".", '', $this->version);
                    $migration      = new $migrationClass();

                    if (!class_exists($migrationClass)) {
                        Log::add('Missing Class' . $migrationClass, Log::WARNING, 'com_proclaim');

                        return true;
                    }

                    if (!empty($this->subSteps) && !empty($this->subFiles)) {
                        while (!empty($this->subFiles) && $this->haveEnoughTime()) {
                            $query = [];
                            $step  = $this->versionSwitch;

                            if (!isset($this->subQuery[$this->version][$step]) && !empty($this->subSteps[$this->version])) {
                                $step = $this->versionSwitch = array_shift($this->subSteps[$this->version]);
                                Log::add('Change step: ' . $step, Log::INFO, 'com_proclaim');
                            } elseif (empty($this->subSteps[$this->version])) {
                                Log::add('Unset Last Step: ' . $step, Log::INFO, 'com_proclaim');

                                $step = $this->versionSwitch = null;
                                unset($this->subSteps[$this->version], $this->subQuery[$this->version], $this->allupdates[$this->version]);

                                if (($key = array_search($this->version, $this->subFiles, true)) !== false) {
                                    unset($this->subFiles[$key]);
                                }
                            }

                            if (isset($this->subQuery[$this->version][$step]) && !empty($this->subQuery[$this->version][$step])) {
                                $query            = array_shift($this->subQuery[$this->version][$step]);
                                $migration->query = $this->subQuery[$this->version];
                            } elseif (isset($this->subQuery[$this->version][$step]) && empty($this->subQuery[$this->version][$step])) {
                                unset($this->subQuery[$this->version][$step]);
                                $this->versionSwitch = null;
                                Log::add(
                                    'UnSet Sub Query if empty: ' . $step . ' ' . $this->version,
                                    Log::INFO,
                                    'com_proclaim'
                                );
                            }

                            if (empty($step) && empty($query)) {
                                unset($this->subFiles[$this->version], $this->subSteps[$this->version]);
                                Log::add('UnSet Version in All updates: ' . $this->version, Log::INFO, 'com_proclaim');
                            } else {
                                $this->running = 'PHP Sub Process: ' . $this->version . ' - ' . $step;
                                $migration->$step(Factory::getContainer()->get(DatabaseInterface::class), $query);

                                // Pull back the Query form PHP file if any.
                                if (isset($migration->query) && !empty($migration->query)) {
                                    $this->subQuery[$this->version] = $migration->query;
                                }

                                $queryString = null;

                                if (!empty($query) && \is_array($query)) {
                                    $queryString = (string)$query['id'];
                                    $queryString = str_replace(
                                        ["\r", "\n"],
                                        ['', ' '],
                                        substr($queryString, 0, 80)
                                    );
                                    $queryString = ' ID:' . $queryString . ' Query count: ' . \count(
                                        $this->subQuery[$this->version][$step]
                                    );
                                }

                                Log::add(
                                    'Doing Step in ' . $migrationClass . ' Step: ' . $step . $queryString,
                                    Log::INFO,
                                    'com_proclaim'
                                );

                                $this->doneSteps++;
                            }
                        }
                    }
                } else {
                    unset($this->allupdates[$this->version]);
                    Log::add('UnSet Version if no steps: ' . $this->version, Log::INFO, 'com_proclaim');
                }

                // A failed step stops the migration here and resets nothing: the
                // steps before it stay applied, and the log names the failure.
                if ($run === false) {
                    $this->resetStack();
                    $app->enqueueMessage(Text::_('JBS_CMN_DATABASE_NOT_MIGRATED'), 'warning');

                    return false;
                }
            }
        }

        if (!empty($this->finish) && empty($this->versionStack) && empty($this->allupdates) && empty($this->subFiles)) {
            while (!empty($this->finish) && $this->haveEnoughTime()) {
                $finish = array_pop($this->finish);
                $this->doneSteps++;
                $this->running = $finish;
                $this->finish($finish);
            }
        }

        /**
         * Asset fixes run as a single batch: one bulk pass handles orphan
         * cleanup, empty-rules pruning, parent reparenting, and nested-set
         * rebuild in ~4 SQL queries, instead of 2–3 queries per record.
         * On sites with thousands of records the legacy per-record loop
         * could take 5–15 minutes; this completes in seconds.
         */
        if (
            !empty($this->installQuery)
            && empty($this->finish)
            && empty($this->versionStack)
            && empty($this->allupdates)
            && empty($this->subFiles)
        ) {
            $this->running = 'Fixing Assets (batch)';
            Cwmassets::fixAllAssets();
            $this->doneSteps += \count($this->installQuery, COUNT_RECURSIVE) - \count($this->installQuery);
            $this->installQuery = [];
        }

        if (
            empty($this->installQuery)
            && empty($this->finish)
            && empty($this->versionStack)
            && empty($this->allupdates)
            && empty($this->subFiles)
        ) {
            /** @var CwmadminModel $admin */
            $admin = Factory::getApplication()->bootComponent('com_proclaim')
                ->getMVCFactory()->createModel('Cwmadmin', 'Administrator');
            $admin->fix();

            // Just finished
            $this->resetStack();
            $this->running = Text::_('JBS_MIGFINISED');

            return false;
        }

        // If we have more Versions or SQL files, continue in the next step
        return true;
    }

    /**
     * Function to update using the version number for SQL files
     *
     * @param   string  $value  The File name.
     *
     * @return  bool  False only when the update file can't be read
     *
     * @throws  \Exception
     * @since   7.1.4
     */
    private function allUpdate(string $value): bool
    {
        $buffer = file_get_contents(JPATH_ADMINISTRATOR . $this->filePath . $value . '.sql');

        // Graceful exit and rollback if read is not successful
        if ($buffer === false) {
            Factory::getApplication()->enqueueMessage(Text::sprintf('JBS_INS_ERROR_SQL_READBUFFER'), 'WARNING');
            Log::add(Text::sprintf('JBS_INS_ERROR_SQL_READBUFFER'), Log::WARNING, 'com_proclaim');

            return false;
        }

        // A file whose statements all moved elsewhere holds only comments. That is
        // nothing to run, not a failed version, and the version is still queued so
        // its PHP steps are built and run.
        $queries = DatabaseDriver::splitSql($buffer);

        $this->totalSteps += \count($queries);

        $this->allupdates = array_merge($this->allupdates, [$value => $queries]);

        // Build PHP steps now.
        $migrationFile = JPATH_ADMINISTRATOR . '/components/com_proclaim/install/updates/' . $value . '.php';

        if (file_exists($migrationFile)) {
            require_once $migrationFile;
            $migrationClass = "Migration" . str_ireplace(".", '', $value);

            if (class_exists($migrationClass)) {
                $migration = new $migrationClass();

                if (isset($migration->postinstallMessages)) {
                    $steps            = $migration->steps;
                    $this->totalSteps += \count($steps);

                    // If Steps build is mandatory.
                    $migration->build($this->getDatabase());

                    if (isset($migration->count)) {
                        $this->totalSteps += (int)$migration->count;
                    }

                    $this->subSteps = array_merge($this->subSteps, [$value => $steps]);
                    $this->subQuery = array_merge($this->subQuery, [$value => $migration->query]);
                } else {
                    $this->subSteps = array_merge($this->subSteps, [$value => ['up']]);
                    ++$this->totalSteps;
                }
            }
        }

        return true;
    }

    /**
     * Run updates SQL
     *
     * @param   string  $string  String of SQL to process.
     *
     * @return bool
     *
     * @throws  \Exception
     * @since   7.1
     */
    private function runUpdates(string $string): bool
    {
        // Process each query in the $queries array (split out of the SQL file).
        $string = trim($string);

        if ($string !== '' && $string[0] !== '#') {
            // setQuery() is inside the try because the MySQLi driver prepares
            // eagerly, so a missing table or column throws there, not in execute().
            try {
                $this->getDatabase()->setQuery($this->getDatabase()->convertUtf8mb4QueryToUtf8($string));
                $this->doneSteps++;
                $this->getDatabase()->execute();
            } catch (\RuntimeException $e) {
                Log::add($e->getMessage(), Log::WARNING, 'com_proclaim');

                return false;
            }

            $queryString = (string)$string;
            $queryString = str_replace(["\r", "\n"], ['', ' '], substr($queryString, 0, 80));
            Log::add(
                Text::sprintf('JLIBINSTALLER_UPDATE_LOG_QUERY', $this->running, $queryString),
                Log::INFO,
                'com_proclaim'
            );
        }

        return true;
    }

    /**
     * Finish the system
     *
     * @param   string  $step  Step to process
     *
     * @return void
     *
     * @throws  \Exception
     * @since   7.1
     */
    private function finish(string $step): void
    {
        $app = Factory::getApplication();

        switch ($step) {
            case 'fixassets':
                // Final step is to fix assets by building what needs to be fixed.
                $string             = Cwmassets::build();
                $this->installQuery = $string->query;
                $this->totalSteps += $string->count;
                break;
            case 'fixmenus':
                $run           = CwmmigrationHelper::fixMenus();
                $this->running = 'Fix Menus';
                break;
            case 'fixemptyaccess':
                $run           = CwmmigrationHelper::fixemptyaccess();
                $this->running = 'Fix Empty Access';
                break;
            case 'fixemptylanguage':
                $run           = CwmmigrationHelper::fixemptylanguage();
                $this->running = 'Fix Empty Language';
                break;
            case 'migratedeprecatedplayers':
                $updated       = CwmmigrationHelper::migrateDeprecatedPlayers();
                $this->running = 'Migrate Deprecated Players (' . $updated . ' records updated)';
                break;
            case 'updatetemplatedefaults':
                $migration     = new CwmtemplatemigrationHelper();
                $updated       = $migration->migrateFromVersion($this->versionSwitch);
                $this->running = 'Update Template Defaults (' . $updated . ' templates updated)';
                Log::add('Updated ' . $updated . ' templates with new default parameters', Log::INFO, 'com_proclaim');
                break;
            case 'seedbibletranslations':
                $seeded        = CwmmigrationHelper::seedBibleTranslations();
                $this->running = 'Seed Bible Translations (' . $seeded . ' inserted)';
                Log::add('Seeded ' . $seeded . ' bible translations', Log::INFO, 'com_proclaim');
                break;
            case 'fixteacheraliases':
                $fixed         = CwmmigrationHelper::fixTeacherAliases();
                $this->running = 'Fix Teacher Aliases (' . $fixed . ' fixed)';
                Log::add('Fixed ' . $fixed . ' teacher alias/duplicate issues', Log::INFO, 'com_proclaim');
                break;
            case 'populatestudyteachers':
                $inserted      = CwmmigrationHelper::populateStudyTeachers();
                $this->running = 'Populate Study Teachers (' . $inserted . ' records)';
                Log::add('Populated ' . $inserted . ' study-teacher junction records', Log::INFO, 'com_proclaim');
                break;
            case 'migrateaccesstolocations':
                $report        = CwmmigrationHelper::migrateAccessToLocations();
                $this->running = 'Migrate Access → Locations (scenario ' . $report['scenario']
                    . ', ' . $report['locations_created'] . ' created'
                    . ', ' . $report['messages_updated'] . ' updated)';
                Log::add('Location migration: scenario=' . $report['scenario']
                    . ' locations=' . $report['locations_created']
                    . ' messages=' . $report['messages_updated'], Log::INFO, 'com_proclaim');
                break;
            case 'migratelegacyservers':
                $report        = CwmmigrationHelper::migrateLegacyServers();
                $this->running = 'Migrate Legacy Servers (' . $report['migrated'] . ' files'
                    . ', ' . $report['servers_created'] . ' servers created'
                    . ', ' . $report['unpublished'] . ' unpublished)';
                Log::add('Legacy server migration: ' . $report['migrated'] . ' files migrated'
                    . ', ' . $report['servers_created'] . ' servers created'
                    . ', ' . $report['unpublished'] . ' legacy servers unpublished'
                    . ', ' . \count($report['errors']) . ' errors', Log::INFO, 'com_proclaim');
                break;
            case 'registerguidedtours':
                $tourHelper    = new CwmguidedtourHelper();
                $tours         = $tourHelper->registerGuidedTours();
                $messages      = $tourHelper->registerPostInstallMessages();
                $this->running = 'Register Guided Tours (' . $tours . ' tours, ' . $messages . ' messages)';
                Log::add('Registered ' . $tours . ' guided tours and ' . $messages . ' post-install messages', Log::INFO, 'com_proclaim');
                break;
            case 'rmoldurl':
                // Removes all other update URLs except the package URL.
                $conditions = CwmmigrationHelper::rmoldurl();
                $query      = $this->getDatabase()->createQuery();
                $query->delete($this->getDatabase()->quoteName('#__update_sites'));
                // The first arm seeds the WHERE that orWhere() extends —
                // extendWhere() rewrites an existing clause and fatals on none.
                // rmoldurl() returns a fixed non-empty list.
                $query->where(array_shift($conditions));

                if ($conditions !== []) {
                    $query->orWhere($conditions, 'OR');
                }
                $this->getDatabase()->setQuery($query);
                $this->getDatabase()->execute();
                $this->running = 'Remove Old Update URL\'s';
                break;
            case 'setupdateurl':
                $this->running = $this->setComponentUpdateSite();
                break;
            case 'podcastlinkmissing':
                // Define the table and column names
                $tableName  = '#__bsms_podcast';
                $columnName = 'podcastlink';

                // Get the list of columns for the specified table
                $tableColumns = $this->getDatabase()->getTableColumns($tableName);

                // Check if the 'podcastlink' column does not exist
                if (!isset($tableColumns[$columnName])) {
                    // Prepare the ALTER TABLE query to add the new column
                    // You can customize the column definition (e.g., VARCHAR(255) NULL) as needed
                    $query = $this->getDatabase()->createQuery()
                        ->setQuery('ALTER TABLE ' . $this->getDatabase()->quoteName($tableName) . ' ADD ' . $this->getDatabase()->quoteName($columnName) . ' VARCHAR(255) NULL');

                    // Set the query and execute it
                    $this->getDatabase()->setQuery($query);

                    try {
                        $this->getDatabase()->execute();
                        log::add('Added podcastlink column to bsms_podcast table', Log::INFO, 'com_proclaim');
                    } catch (\Exception $e) {
                        log::add('Error adding podcastlink column to bsms_podcast table: Could already exist ' . $e->getMessage(), Log::ERROR, 'com_proclaim');
                    }
                }
                // No break
            default:
                $app->enqueueMessage(
                    Text::_('JBS_CMN_OPERATION_SUCCESSFUL') .
                    ' ' . Text::_('JBS_IBM_REVIEW_ADMIN_TEMPLATE')
                );
                break;
        }
    }

    /**
     * Give the component an update site only when nothing else provides one.
     *
     * Updates belong to pkg_proclaim: its manifest declares the stream and
     * Joomla registers it during install, so on a package site a second,
     * component-owned entry only makes the site poll twice and report Proclaim
     * as a component update. The package's postflight retires those entries;
     * this step used to recreate one immediately afterwards, which is why they
     * kept coming back.
     *
     * ⚠️ A site with no package still needs a channel — component-only
     * installs predate the package and are reached solely through their own
     * entry — so one is created there, pointing at the stream that carries
     * current releases.
     *
     * Existing entries are cleared by their binding rather than by name.
     * Matching the name alone missed rows registered under a different one and
     * still deleted their bindings, leaving them orphaned in #__update_sites
     * and invisible to every later pass.
     *
     * @return  string  Progress label for the installer UI
     *
     * @since   10.5.10
     */
    private function setComponentUpdateSite(): string
    {
        $db  = $this->getDatabase();
        $eid = (int) $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('extension_id'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
        )->loadResult();

        if ($eid === 0) {
            return 'Set Update URL (component not registered)';
        }

        foreach ($this->updateSitesFor($eid) as $siteId) {
            // ⚠️ An update site can serve more than one extension. Where it
            // does, only Proclaim's claim on it is released — removing the row
            // would take the other extension's update channel with it.
            $shared = (int) $db->setQuery(
                $db->createQuery()
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__update_sites_extensions'))
                    ->where($db->quoteName('update_site_id') . ' = ' . $siteId)
                    ->where($db->quoteName('extension_id') . ' <> ' . $eid)
            )->loadResult();

            if ($shared > 0) {
                $db->setQuery(
                    $db->createQuery()
                        ->delete($db->quoteName('#__update_sites_extensions'))
                        ->where($db->quoteName('update_site_id') . ' = ' . $siteId)
                        ->where($db->quoteName('extension_id') . ' = ' . $eid)
                )->execute();

                continue;
            }

            // #__updates rows are keyed to the site and would otherwise be
            // orphaned, leaving phantom entries on Extensions > Update.
            foreach (['#__updates', '#__update_sites_extensions', '#__update_sites'] as $table) {
                $db->setQuery(
                    $db->createQuery()
                        ->delete($db->quoteName($table))
                        ->where($db->quoteName('update_site_id') . ' = ' . $siteId)
                )->execute();
            }
        }

        $packageEid = (int) $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('extension_id'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('pkg_proclaim'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('package'))
        )->loadResult();

        if ($packageEid > 0 && $this->updateSitesFor($packageEid) !== []) {
            return 'Set Update URL (package owns updates)';
        }

        $site           = new \stdClass();
        $site->name     = 'CWM Proclaim Package';
        $site->type     = 'extension';
        $site->location = self::PACKAGE_UPDATE_STREAM;
        $site->enabled  = 1;
        $db->insertObject('#__update_sites', $site);

        $binding                 = new \stdClass();
        $binding->update_site_id = (int) $db->insertid();
        $binding->extension_id   = $eid;
        $db->insertObject('#__update_sites_extensions', $binding);

        return 'Set New Update URL';
    }

    /**
     * The update sites registered against an extension.
     *
     * @param   int  $extensionId  Extension to look up
     *
     * @return  int[]  Update site ids
     *
     * @since   10.5.10
     */
    private function updateSitesFor(int $extensionId): array
    {
        $db = $this->getDatabase();

        return array_map('intval', $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('update_site_id'))
                ->from($db->quoteName('#__update_sites_extensions'))
                ->where($db->quoteName('extension_id') . ' = ' . $extensionId)
        )->loadColumn() ?: []);
    }

    /**
     * Returns the current schema version from #__schemas
     *
     * @return string The schema version for Proclaim, or CwmproclaimHelper::getVersion() as fallback
     *
     * @since 10.1.0
     */
    private function getUpdateVersion(): string
    {
        $eid = $this->biblestudyEid;

        if (!$eid) {
            $query = $this->getDatabase()->createQuery()
                ->select($this->getDatabase()->quoteName('extension_id'))
                ->from($this->getDatabase()->quoteName('#__extensions'))
                ->where($this->getDatabase()->quoteName('name') . ' = ' . $this->getDatabase()->q('com_proclaim'));
            $this->getDatabase()->setQuery($query);
            $eid                 = (int) $this->getDatabase()->loadResult();
            $this->biblestudyEid = $eid;
        }

        if ($eid) {
            $query = $this->getDatabase()->createQuery()
                ->select($this->getDatabase()->quoteName('version_id'))
                ->from($this->getDatabase()->quoteName('#__schemas'))
                ->where($this->getDatabase()->quoteName('extension_id') . ' = ' . $eid);
            $this->getDatabase()->setQuery($query);
            $version = $this->getDatabase()->loadResult();

            if ($version) {
                return $version;
            }
        }

        return CwmproclaimHelper::getVersion();
    }

    /**
     * Uninstall of CWM
     *
     * @return bool
     *
     * @throws  \Exception
     * @since   7.1
     */
    public function uninstall(): bool
    {
        // Check if CWM can be found in the database
        $drop_result = '';

        if (CwmdbHelper::tableExists('#__bsms_admin')) {
            $query = $this->getDatabase()->createQuery();
            $query->select('*')
                ->from($this->getDatabase()->quoteName('#__bsms_admin'))
                ->where($this->getDatabase()->quoteName('id') . ' = 1');
            $this->getDatabase()->setQuery($query);
            $adminsettings = $this->getDatabase()->loadObject();
            $drop_tables   = $adminsettings->drop_tables;

            if ($drop_tables > 0) {
                // We must remove the assets manually each time
                $query = $this->getDatabase()->createQuery();
                $query->select($this->getDatabase()->quoteName('id'))
                    ->from($this->getDatabase()->quoteName('#__assets'))
                    ->where($this->getDatabase()->quoteName('name') . ' = ' . $this->getDatabase()->q(BIBLESTUDY_COMPONENT_NAME));
                $this->getDatabase()->setQuery($query);
                $parent_id = $this->getDatabase()->loadResult();
                $query     = $this->getDatabase()->createQuery();

                if ($parent_id !== '0') {
                    $query->delete()
                        ->from($this->getDatabase()->quoteName('#__assets'))
                        ->where($this->getDatabase()->quoteName('parent_id') . ' = ' . $this->getDatabase()->q($parent_id))
                        ->where($this->getDatabase()->quoteName('name') . ' != ' . $this->getDatabase()->q('root.1'));
                    $this->getDatabase()->setQuery($query);
                    $this->getDatabase()->execute();
                }

                $query = $this->getDatabase()->createQuery();
                $query->delete()
                    ->from($this->getDatabase()->quoteName('#__assets'))
                    ->where($this->getDatabase()->quoteName('name') . ' LIKE ' . $this->getDatabase()->q(BIBLESTUDY_COMPONENT_NAME))
                    ->where($this->getDatabase()->quoteName('name') . ' != ' . $this->getDatabase()->q('root.1'));
                $this->getDatabase()->setQuery($query);
                $this->getDatabase()->execute();
                $buffer = file_get_contents(
                    JPATH_ADMINISTRATOR . '/components/com_proclaim/install/sql/uninstall-dbtables.sql'
                );

                // Graceful exit and rollback if read is not successful
                if ($buffer === false) {
                    Factory::getApplication()->enqueueMessage('no uninstall-dbtables.sql', 'error');
                    return false;
                }

                $queries = DatabaseDriver::splitSql($buffer);

                foreach ($queries as $singleQuery) {
                    $singleQuery = trim($singleQuery);

                    if ($singleQuery !== '' && $singleQuery[0] !== '#' && $singleQuery !== '`') {
                        $this->getDatabase()->setQuery($singleQuery);
                        $this->getDatabase()->execute();
                    }
                }
            }
        } else {
            $drop_result = '<h3>' . Text::_('JBS_INS_NO_DATABASE_REMOVED') . '</h3>';
        }

        // Post Install Messages Cleanup for Component
        $query = $this->getDatabase()->createQuery();
        $query->delete($this->getDatabase()->quoteName('#__postinstall_messages'))
            ->where($this->getDatabase()->quoteName('language_extension') . ' = ' . $this->getDatabase()->q('com_proclaim'));
        $this->getDatabase()->setQuery($query);
        $this->getDatabase()->execute();
        Factory::getApplication()->enqueueMessage(
            '<h2>' . Text::_('JBS_INS_UNINSTALLED') . ' ' .
            CwmproclaimHelper::getVersion() . '</h2> <div>' . $drop_result . '</div>'
        );

        // Remove Guided Tours
        $tourHelper = new CwmguidedtourHelper();
        $tourHelper->removeAllTours();

        return true;
    }

    /**
     * Fix Menus
     *
     * @return bool
     *
     * @since 7.1
     */
    public function fixMenus(): bool
    {
        return CwmmigrationHelper::fixMenus();
    }

    /**
     * Fix Empty Access
     *
     * @return bool
     *
     * @since 7.1
     */
    public function fixemptyaccess(): bool
    {
        return CwmmigrationHelper::fixemptyaccess();
    }

    /**
     * Fix Empty Language
     *
     * @return bool
     *
     * @since 7.1
     */
    public function fixemptylanguage(): bool
    {
        return CwmmigrationHelper::fixemptylanguage();
    }
}
