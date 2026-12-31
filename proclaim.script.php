<?php

/**
 * Proclaim Script install
 *
 * @package        Proclaim
 * @subpackage     com_proclaim
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license        GNU General Public License version 2 or later; see LICENSE.txt
 * @link           https://www.christianwebministries.org
 * */

use CWM\Component\Proclaim\Administrator\Helper\Cwmalias;
use CWM\Component\Proclaim\Administrator\Helper\CwmdbHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmguidedtourHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlogHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmmigrationHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use CWM\Component\Proclaim\Administrator\Lib\Cwmbackup;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportmanifest;
use CWM\Component\Proclaim\Administrator\Lib\CwmscriptureMigration;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Event\Cache\AfterPurgeEvent;
use Joomla\CMS\Event\Model\AfterCleanCacheEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Adapter\ComponentAdapter;
use Joomla\CMS\Installer\Adapter\FileAdapter;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScript;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Proclaim Install Script
 *
 * @package Proclaim.Admin
 * @since   7.0.0
 */
class com_proclaimInstallerScript extends InstallerScript
{
    /**
     * @var array $extensions test
     *
     * @since 9.0.18
     */
    protected static array $extensions = [
        'dom',
        'gd',
        'json',
        'pcre',
        'SimpleXML',
    ];

    /**
     * The list of extra modules and plugins to install
     *
     * @var    array $Installation_Queue Array of Items to install
     * @author CWM Team
     * @since  9.0.18
     */
    private static array $installActionQueue = [
        // Libraries and the CWM Scripture plugins are now installed by pkg_proclaim (Joomla package).
        // Only plugins/modules still bundled inside com_proclaim.zip are listed here.

        // -- modules => { (folder) => { (module) => { (position), (published) } }* }*
        'modules' => [
            'admin' => [
                'proclaimicon' => ['icon', 1],
            ],
            'site' => [
                'proclaim'         => ['', 0],
                'proclaim_podcast' => ['', 0],
                'proclaim_youtube' => ['', 0],
            ],
        ],
        // -- plugins => { (folder) => { (element) => (published) }* }*
        'plugins' => [
            'finder'    => ['proclaim' => 1],
            'schemaorg' => ['proclaim' => 1],
            'system'    => ['proclaim' => 1],
            'task'      => [
                'proclaim' => 1,
            ],
            // Registers the REST API routes. Installed enabled; every route
            // requires an API token, and from Joomla 5.4.11 and 6.2.1 the
            // Access Web Services permission on Proclaim as well.
            'webservices' => ['proclaim' => 1],
        ],
    ];

    /**
     * @var   string Path to MySQL files
     * @since 1.5
     */
    public string $filePath = '/components/com_proclaim/install/sql/updates/mysql';

    /**
     * @var   DatabaseInterface|null
     *
     * @since 7.2.0
     */
    protected DatabaseInterface|null $dbo;

    /**
     * Log category for the install record.
     *
     * @since  10.5.9
     */
    private const string INSTALL_LOG = 'com_proclaim.install';

    /**
     * The version this update is coming from, read before Joomla overwrites it.
     *
     * Empty on a fresh install, and on any update where the row cannot be read —
     * both of which mean "assume the oldest case and run everything", because a
     * migration skipped in error loses data while one run in error costs time.
     *
     * @var    string
     * @since  10.5.9
     */
    /**
     * The oldest release this one can update a site from.
     *
     * 10.5.8 is the first release whose update ran
     * CwmscriptureMigration::retireLegacyColumns(), which moves the flat
     * scripture columns on `#__bsms_studies` into the junction table and drops
     * them. This floor is a support boundary, not a data-loss guard: postflight
     * still runs that routine on every install and update, and a restore runs
     * it too, so an older site would keep its references either way. What the
     * floor buys is a bounded set of upgrade paths, each one tested: an update
     * is supported only from a site that has already been through the move.
     *
     * ⚠️ Joomla's updater offers only the newest release, so a refused site
     * cannot reach 10.x through it once 11.0 is on the stream; the refusal
     * message points the administrator to the downloads page instead.
     *
     * @var    string
     * @since  11.0.0-beta1
     */
    private const string MINIMUM_UPGRADE_SOURCE = '10.5.8';

    private string $fromVersion = '';

    /**
     * What each migration step did, for the report echoed at the end.
     *
     * Each entry: name, state (ran|skipped|failed), a short note, seconds.
     *
     * @var    array<int, array{name: string, state: string, note: string, secs: float}>
     * @since  10.5.9
     */
    private array $stepLog = [];

    /**
     * How long each unconditional piece of postflight took.
     *
     * Separate from the migration log because the two answer different
     * questions: that one is "did this site need the migration", this one is
     * "where did the time go". Measured on a production update, the migrations
     * came to 0.002s of a 6.89s postflight, so everything here is what an
     * update actually costs.
     *
     * Each entry: name, seconds, and the failure message if it did not finish.
     *
     * @var    array<int, array{name: string, secs: float, error: string}>
     * @since  10.5.10
     */
    private array $taskLog = [];

    /**
     * The messages and series the unique alias task renamed, held for the
     * email that goes out once every other task has run.
     *
     * @var    array<string, list<object>>
     * @since  10.7.4
     */
    private array $aliasRenames = [];

    /**
     * When preflight ran, as a float second.
     *
     * ⚠️ The gap between this and the start of postflight is the only view
     * anyone gets of what Joomla itself spent — unpacking the archive, copying
     * the files, replaying the schema. Measured on j6-dev the whole database
     * side of postflight is under a tenth of a second, while a real update took
     * about a minute, so that gap is where the answer lives.
     *
     * @var    float
     * @since  10.5.9
     */
    private float $startedAt = 0.0;

    /**
     * Minimum PHP version required to install the extension
     *
     * @var    string
     * @since  3.6
     */
    protected $minimumPhp = '8.4.0';

    /**
     * Minimum Joomla! Version required to install the extension
     *
     * ⚠️ Must match `build/script.install.php`. Two different numbers means
     * the package refuses at one boundary and the component at another, and a
     * site lands half-installed. Guarded by `JoomlaFloorTest`.
     *
     * 5.4 is the only supported 5.x: it is the last minor of the series, and
     * everything below it stopped receiving fixes. It is also the version CI
     * builds against, so it is a floor something actually runs at rather than
     * a claim nothing exercises.
     *
     * @var    string
     * @since  3.6
     */
    protected $minimumJoomla = '5.4.0';

    /**
     * @var   string The component's name
     * @since 1.5
     */
    protected $extension = 'com_proclaim';

    /**
     * @var   object
     * @since 1.5
     */
    protected object $status;

    /**
     * Allow downgrades of your extension
     *
     * Use at your own risk, as if there is a change in functionality, people may wish to downgrade.
     *
     * @var    bool
     * @since  3.6
     */
    protected $allowDowngrades = true;

    /**
     * A list of files to be deleted since version 10.0.1
     *
     * @var    array
     * @since  3.6
     */
    protected $deleteFiles = [
        // Media CSS files removed
        '/media/com_proclaim/css/icons.css',
        '/media/com_proclaim/css/icons.min.css',
        '/media/com_proclaim/css/bsmImport.css',
        '/media/com_proclaim/css/bsmImport.min.css',
        '/media/com_proclaim/css/general.min.min.css',
        '/media/com_proclaim/css/biblestudy.css.map',
        // Media CSS files removed in 10.1.0
        '/media/com_proclaim/css/bsms.fancybox.css',
        '/media/com_proclaim/css/bsms.fancybox.min.css',
        '/media/com_proclaim/css/biblestudy-debug.css',
        // Media JS files removed
        '/media/com_proclaim/js/bsmImport.js',
        '/media/com_proclaim/js/bsmImport.min.js',
        '/media/com_proclaim/js/noconflict.js',
        '/media/com_proclaim/js/noconflict.min.js',
        '/media/com_proclaim/js/videoswitch.js',
        '/media/com_proclaim/js/videoswitch.min.js',
        '/media/com_proclaim/js/jquery.mousewheel.pack.js',
        '/media/com_proclaim/js/jquery.mousewheel.pack.min.js',
        '/media/com_proclaim/js/cwmadmin-mediafiles-default-fileconvert-footer.js',
        '/media/com_proclaim/js/cwmadmin-mediafiles-default-fileconvert-footer.min.js',
        '/media/com_proclaim/js/assat.js',
        '/media/com_proclaim/js/assat.min.js',
        '/media/com_proclaim/js/assat.min.min.js',
        '/media/com_proclaim/js/biblestudy-ui.js',
        '/media/com_proclaim/js/biblestudy-ui.min.js',
        '/media/com_proclaim/js/biblestudy.min.js',
        '/media/com_proclaim/js/grunt-config.json',
        '/media/com_proclaim/js/modernizr-config.json',
        '/media/com_proclaim/js/modernizr.old.js',
        '/media/com_proclaim/js/modernizr.old.min.js',
        '/media/com_proclaim/js/modernizr.old.min.min.js',
        // Media JS files removed in 10.1.0
        '/media/com_proclaim/js/popper.min.js',
        '/media/com_proclaim/js/modernizr.min.js',
        // Fancybox old files (jQuery version)
        '/media/com_proclaim/fancybox/jquery.fancybox.min.css',
        '/media/com_proclaim/fancybox/jquery.fancybox.min.js',
        // Fancybox files removed in 10.1.0 (ESM replaced with UMD)
        '/media/com_proclaim/fancybox/fancybox.esm.js',
        '/media/com_proclaim/fancybox/fancybox.esm.min.js',
        // Legacy site files
        '/components/com_proclaim/controller.php',
        '/components/com_proclaim/proclaim.php',
        '/components/com_proclaim/proclaim.xml',
        '/components/com_proclaim/proclaimbak.php',
        '/components/com_proclaim/src/Model/CwmpodcastdisplayModel.php',
        '/components/com_proclaim/router.php',
        // German language files for the finder plugin
        '/plugins/finder/proclaim/language/de-DE/de-DE.plg_finder_biblestudy.ini',
        '/plugins/finder/proclaim/language/de-DE/de-DE.plg_finder_biblestudy.sys.ini',
        // Module files removed in 10.1.0
        '/modules/mod_proclaim_youtube/helper.php',
        // Dead helper classes removed in 10.1.0
        '/administrator/components/com_proclaim/src/Helper/Cwmsearchfilters.php',
        // Dead site server picker removed in 10.1.0
        '/components/com_proclaim/src/Model/CwmserverslistModel.php',
        '/components/com_proclaim/forms/filter_serverslist.xml',
        // Dead site form XMLs (no frontend models use them) removed in 10.1.0
        '/components/com_proclaim/forms/mediafile.xml',
        '/components/com_proclaim/forms/message.xml',
        // Bible provider files moved to lib_cwmscripture in 10.3.0
        '/components/com_proclaim/src/Bible/BibleProviderInterface.php',
        '/components/com_proclaim/src/Bible/AbstractBibleProvider.php',
        '/components/com_proclaim/src/Bible/BiblePassageResult.php',
        '/components/com_proclaim/src/Bible/BibleProviderFactory.php',
        '/components/com_proclaim/src/Bible/Provider/ApiBibleProvider.php',
        '/components/com_proclaim/src/Bible/Provider/GetBibleProvider.php',
        '/components/com_proclaim/src/Bible/Provider/LocalProvider.php',
        '/administrator/components/com_proclaim/src/Bible/BibleImporter.php',
        '/administrator/components/com_proclaim/src/Helper/ScriptureReference.php',
        // Scripture JS/CSS moved to lib_cwmscripture in 10.3.0
        // (cwm-fetch and scripture-autocomplete stay in com_proclaim)
        '/media/com_proclaim/js/bible-translations.js',
        '/media/com_proclaim/js/bible-translations.min.js',
        '/media/com_proclaim/js/bible-translations.min.js.gz',
        '/media/com_proclaim/js/bible-translations.min.js.map',
        '/media/com_proclaim/js/scripture-switcher.js',
        '/media/com_proclaim/js/scripture-switcher.min.js',
        '/media/com_proclaim/js/scripture-switcher.min.js.gz',
        '/media/com_proclaim/js/scripture-switcher.min.js.map',
        '/media/com_proclaim/js/scripture-tooltip.js',
        '/media/com_proclaim/js/scripture-tooltip.min.js',
        '/media/com_proclaim/js/scripture-tooltip.min.js.gz',
        '/media/com_proclaim/js/scripture-tooltip.min.js.map',
        '/media/com_proclaim/css/scripture-text.css',
        '/media/com_proclaim/css/scripture-text.min.css',
        '/media/com_proclaim/css/scripture-text.min.css.map',
        '/media/com_proclaim/css/scripture-switcher.css',
        '/media/com_proclaim/css/scripture-switcher.min.css',
        '/media/com_proclaim/css/scripture-switcher.min.css.map',
        '/media/com_proclaim/css/scripture-tooltip.css',
        '/media/com_proclaim/css/scripture-tooltip.min.css',
        '/media/com_proclaim/css/scripture-tooltip.min.css.map',

        // mod_proclaimicon shipped each translation twice: once as
        // <extension>.ini, which Joomla tries first, and once as
        // <tag>.<extension>.ini, which therefore never loaded. The stale
        // copies are removed from the package; these clear the ones
        // already on disk.
        '/administrator/modules/mod_proclaimicon/language/cs-CZ/cs-CZ.mod_proclaimicon.ini',
        '/administrator/modules/mod_proclaimicon/language/cs-CZ/cs-CZ.mod_proclaimicon.sys.ini',
        '/administrator/modules/mod_proclaimicon/language/de-DE/de-DE.mod_proclaimicon.ini',
        '/administrator/modules/mod_proclaimicon/language/de-DE/de-DE.mod_proclaimicon.sys.ini',
        '/administrator/modules/mod_proclaimicon/language/es-ES/es-ES.mod_proclaimicon.ini',
        '/administrator/modules/mod_proclaimicon/language/es-ES/es-ES.mod_proclaimicon.sys.ini',
        '/administrator/modules/mod_proclaimicon/language/hu-HU/hu-HU.mod_proclaimicon.ini',
        '/administrator/modules/mod_proclaimicon/language/hu-HU/hu-HU.mod_proclaimicon.sys.ini',
        '/administrator/modules/mod_proclaimicon/language/nl-NL/nl-NL.mod_proclaimicon.ini',
        '/administrator/modules/mod_proclaimicon/language/nl-NL/nl-NL.mod_proclaimicon.sys.ini',
        '/administrator/modules/mod_proclaimicon/language/no-NO/no-NO.mod_proclaimicon.ini',
        '/administrator/modules/mod_proclaimicon/language/no-NO/no-NO.mod_proclaimicon.sys.ini',

        // The series "custom" layouts, the last of expert mode (retired for every
        // other view in 9.0.0). They call render helpers that no longer exist.
        '/components/com_proclaim/tmpl/cwmseriesdisplays/default_custom.php',
        '/components/com_proclaim/tmpl/cwmseriesdisplay/default_custom.php',

        // copyLanguageFiles() put these under no-NO, which no Joomla language pack
        // uses; Norwegian is now nb-NO. Other extensions may keep files there too.
        '/administrator/language/no-NO/no-NO.com_proclaim.ini',
        '/administrator/language/no-NO/no-NO.com_proclaim.sys.ini',
        '/administrator/language/no-NO/no-NO.guidedtours.com_proclaim_getting_started.ini',
        '/administrator/language/no-NO/no-NO.guidedtours.com_proclaim_whats_new_10_1.ini',

        // The 9.x template post-install check, which nothing registers any more.
        '/administrator/components/com_proclaim/postinstall/template.php',

        // Admin upload browser and directory listing, dropped in 10.1.0 (the old directory listing walked the whole site tree)
        '/administrator/components/com_proclaim/src/Controller/CwmuploadController.php',
        '/administrator/components/com_proclaim/src/Model/CwmdirModel.php',

        // Admin form fields, helpers and templates that no longer exist
        '/administrator/components/com_proclaim/src/Addons/Servers/Legacy/Field/PluploadField.php',
        '/administrator/components/com_proclaim/src/Field/ListOptionsField.php',
        '/administrator/components/com_proclaim/src/Field/Modal/LocationField.php',
        '/administrator/components/com_proclaim/src/Field/SeriesLinkOptionsField.php',
        '/administrator/components/com_proclaim/src/Field/SeriesOptionsField.php',
        '/administrator/components/com_proclaim/src/Field/ServerField.php',
        '/administrator/components/com_proclaim/src/Field/StudyImageField.php',
        '/administrator/components/com_proclaim/src/Field/TeacherLinkOptionsField.php',
        '/administrator/components/com_proclaim/src/Field/UploadField.php',
        '/administrator/components/com_proclaim/src/Helper/Cwmtags.php',
        '/administrator/components/com_proclaim/src/Helper/tagDefinitions.helper.php',
        '/administrator/components/com_proclaim/tmpl/cwmassets/fix.php',
        '/administrator/components/com_proclaim/tmpl/cwmlocations/modal.php',
        '/administrator/components/com_proclaim/tmpl/cwmmessagetypes/modal.php',

        // YouTube vendor leftovers
        '/administrator/components/com_proclaim/src/Addons/Servers/Youtube/vendor/google/apiclient-services/src/Drive.php',
        '/administrator/components/com_proclaim/src/Addons/Servers/Youtube/vendor/google/auth/.repo-metadata.json',
        '/administrator/components/com_proclaim/src/Addons/Servers/Youtube/vendor/guzzlehttp/guzzle/package-lock.json',

        // Site model and module helper that no longer exist
        '/components/com_proclaim/src/Model/CwmpodcastlistModel.php',
        '/modules/mod_proclaim_youtube/src/Helper/YoutubeHelper.php',

        // Media assets no longer built (ES5 bundles, modal scripts, token input, print and map files)
        '/media/com_proclaim/css/biblegateway-print.css',
        '/media/com_proclaim/css/biblegateway-print.min.css',
        '/media/com_proclaim/css/biblestudy-debug.min.css',
        '/media/com_proclaim/css/cwmcore.css.map',
        '/media/com_proclaim/css/general.css.map',
        '/media/com_proclaim/css/token-input-facebook.css',
        '/media/com_proclaim/css/token-input-facebook.min.css',
        '/media/com_proclaim/css/token-input-jbs.css',
        '/media/com_proclaim/css/token-input-jbs.min.css',
        '/media/com_proclaim/js/cwmadmin-locations-default-batch-footer-es5.js',
        '/media/com_proclaim/js/cwmadmin-locations-default-batch-footer-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-locations-modal.es5.js',
        '/media/com_proclaim/js/cwmadmin-locations-modal.es5.min.js',
        '/media/com_proclaim/js/cwmadmin-locations-modal.js',
        '/media/com_proclaim/js/cwmadmin-locations-modal.min.js',
        '/media/com_proclaim/js/cwmadmin-mediafiles-default-batch-footer-es5.js',
        '/media/com_proclaim/js/cwmadmin-mediafiles-default-batch-footer-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-messages-default-batch-footer-es5.js',
        '/media/com_proclaim/js/cwmadmin-messages-default-batch-footer-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-messages-modal-es5.js',
        '/media/com_proclaim/js/cwmadmin-messages-modal-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-series-batch-es5.js',
        '/media/com_proclaim/js/cwmadmin-series-batch-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-series-modal-es5.js',
        '/media/com_proclaim/js/cwmadmin-series-modal-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-servers-modal-es5.js',
        '/media/com_proclaim/js/cwmadmin-servers-modal-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-teachers-batch-es5.js',
        '/media/com_proclaim/js/cwmadmin-teachers-batch-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-teachers-modal.es5.js',
        '/media/com_proclaim/js/cwmadmin-teachers-modal.es5.min.js',
        '/media/com_proclaim/js/cwmadmin-types-modal-es5.js',
        '/media/com_proclaim/js/cwmadmin-types-modal-es5.min.js',
        '/media/com_proclaim/js/cwmadmin-types-modal.js',
        '/media/com_proclaim/js/cwmadmin-types-modal.min.js',
        '/media/com_proclaim/js/modernizr.js',

        // Translations of the old com_biblestudy name
        '/administrator/components/com_proclaim/language/es-ES/es-ES.com_biblestudy.ini',
        '/administrator/components/com_proclaim/language/es-ES/es-ES.com_biblestudy.sys.ini',
        '/administrator/components/com_proclaim/language/hu-HU/hu-HU.com_biblestudy.ini',
        '/administrator/components/com_proclaim/language/hu-HU/hu-HU.com_biblestudy.sys.ini',
        '/administrator/components/com_proclaim/language/nl-NL/nl-NL.com_biblestudy.ini',
    ];

    /**
     * A list of folders to be deleted since version 10.0.1
     *
     * @var    array
     * @since  3.6
     */
    protected $deleteFolders = [
        // Media folders
        '/media/com_proclaim/player',
        '/media/com_proclaim/less',
        // ⚠️ /media/com_proclaim/backup is NOT listed. proclaim.xml ships it,
        // it holds the .htaccess and web.config that deny web access to the
        // directory, and on a live site it holds the backup archives
        // themselves. It sat here unnoticed only because nothing ever ran
        // this list.
        '/media/com_proclaim/js/plugins',
        '/media/com_proclaim/js/views',
        '/media/com_proclaim/js/mediafile',
        // Media folders removed in 10.1.0
        '/media/com_proclaim/carousel',
        '/media/com_proclaim/panzoom',
        // Legacy site folders
        '/components/com_proclaim/views',
        '/components/com_proclaim/models',
        '/components/com_proclaim/helpers',
        '/components/com_proclaim/lib',
        '/components/com_proclaim/old info',
        '/components/com_proclaim/sef_ext',
        // Old CWM prefixed View folders (renamed to Cwm prefix)
        '/components/com_proclaim/src/View/CWMCommentList',
        '/components/com_proclaim/src/View/CWMLandingPage',
        '/components/com_proclaim/src/View/CWMLatest',
        '/components/com_proclaim/src/View/CWMMediaFileForm',
        '/components/com_proclaim/src/View/CWMMediaFileList',
        '/components/com_proclaim/src/View/CWMMessageForm',
        '/components/com_proclaim/src/View/CWMMessageList',
        '/components/com_proclaim/src/View/Cwmpodcastdisplay',
        '/components/com_proclaim/src/View/CWMPodcastList',
        '/components/com_proclaim/src/View/CWMPopUp',
        '/components/com_proclaim/src/View/CWMSeriesDisplay',
        '/components/com_proclaim/src/View/CWMSeriesDisplays',
        '/components/com_proclaim/src/View/CWMSermon',
        '/components/com_proclaim/src/View/CWMSermons',
        '/components/com_proclaim/src/View/CWMServersList',
        '/components/com_proclaim/src/View/Cwmserverslist',
        '/components/com_proclaim/tmpl/cwmserverslist',
        '/components/com_proclaim/src/View/CWMSqueezeBox',
        '/components/com_proclaim/src/View/CWMTeacher',
        '/components/com_proclaim/src/View/CWMTeachers',
        '/components/com_proclaim/src/View/CWMTerms',
        '/components/com_proclaim/src/View/CWMcommentform',
        '/components/com_proclaim/src/View/Teacher',
        // Old CWM prefixed tmpl folders
        '/components/com_proclaim/tmpl/CWMCommentForm',
        '/components/com_proclaim/tmpl/CWMCommentList',
        '/components/com_proclaim/tmpl/CWMMediaFileForm',
        '/components/com_proclaim/tmpl/CWMMediaFileList',
        '/components/com_proclaim/tmpl/Cwmpodcastdisplay',
        '/components/com_proclaim/tmpl/CWMMessageForm',
        '/components/com_proclaim/tmpl/CWMMessageList',
        '/components/com_proclaim/tmpl/Teacher',
        // Removed plugins
        '/plugins/search/biblestudysearch',
        '/plugins/system/proclaimbackup',
        '/plugins/system/proclaimpodcast',
        // Bible provider folders moved to lib_cwmscripture in 10.3.0
        '/components/com_proclaim/src/Bible/Provider',
        '/components/com_proclaim/src/Bible',
        '/administrator/components/com_proclaim/src/Bible',
        // Norwegian sat under no-NO, which no Joomla language pack uses; it ships as nb-NO.
        '/administrator/components/com_proclaim/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Article/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Dailymotion/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Direct/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Docman/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Embed/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Facebook/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Googledrive/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Legacy/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Local/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Resi/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Rumble/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Soundcloud/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Vimeo/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Virtuemart/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Wistia/language/no-NO',
        '/administrator/components/com_proclaim/src/Addons/Servers/Youtube/language/no-NO',
        '/administrator/modules/mod_proclaimicon/language/no-NO',
        '/modules/mod_proclaim/language/no-NO',
        '/modules/mod_proclaim_podcast/language/no-NO',
        '/modules/mod_proclaim_youtube/language/no-NO',
        '/plugins/finder/proclaim/language/no-NO',
        '/plugins/system/proclaim/language/no-NO',
        '/plugins/task/proclaim/language/no-NO',

        // Admin views, templates, API classes and help pages that no longer exist
        '/administrator/components/com_proclaim/help',
        '/administrator/components/com_proclaim/helpers/html',
        '/administrator/components/com_proclaim/layouts/landing',
        '/administrator/components/com_proclaim/src/Api',
        '/administrator/components/com_proclaim/src/View/Cwmdir',
        '/administrator/components/com_proclaim/src/View/Cwmupload',
        '/administrator/components/com_proclaim/tmpl/cwmdir',
        '/administrator/components/com_proclaim/tmpl/cwmupload',

        // YouTube vendor packages unused since 10.3.3
        '/administrator/components/com_proclaim/src/Addons/Servers/Youtube/vendor/google/apiclient-services/src/Drive',
        '/administrator/components/com_proclaim/src/Addons/Servers/Youtube/vendor/paragonie',
        '/administrator/components/com_proclaim/src/Addons/Servers/Youtube/vendor/phpseclib',

        // Site views, templates and layouts that no longer exist
        '/components/com_proclaim/layouts/field',
        '/components/com_proclaim/layouts/fields',
        '/components/com_proclaim/src/View/Cwmpodcastlist',
        '/components/com_proclaim/src/View/Cwmsqueezebox',
        '/components/com_proclaim/tmpl/cwmpodcastdisplay',
        '/components/com_proclaim/tmpl/cwmpodcastlist',
        '/components/com_proclaim/tmpl/cwmsqueezebox',

        // Media folders now shipped under vendor/
        '/media/com_proclaim/fancybox',

        // Norwegian translation folders (nb-NO replaced no-NO)
        '/plugins/schemaorg/proclaim/language/no-NO',
        '/plugins/webservices/proclaim/language/no-NO',
    ];

    /**
     * A list of folders to be renamed since version 10.0.1
     * Format: ['old_path' => 'new_path']
     *
     * @var    array
     * @since  10.0.2
     */
    protected array $renameFolders = [
        // Site View folders - CWM prefix renamed to Cwm
        '/components/com_proclaim/src/View/CWMCommentList'    => '/components/com_proclaim/src/View/Cwmcommentlist',
        '/components/com_proclaim/src/View/CWMLandingPage'    => '/components/com_proclaim/src/View/Cwmlandingpage',
        '/components/com_proclaim/src/View/CWMLatest'         => '/components/com_proclaim/src/View/Cwmlatest',
        '/components/com_proclaim/src/View/CWMMediaFileForm'  => '/components/com_proclaim/src/View/Cwmmediafileform',
        '/components/com_proclaim/src/View/CWMMediaFileList'  => '/components/com_proclaim/src/View/Cwmmediafilelist',
        '/components/com_proclaim/src/View/CWMMessageForm'    => '/components/com_proclaim/src/View/Cwmmessageform',
        '/components/com_proclaim/src/View/CWMMessageList'    => '/components/com_proclaim/src/View/Cwmmessagelist',
        '/components/com_proclaim/src/View/CWMPodcastList'    => '/components/com_proclaim/src/View/Cwmpodcastlist',
        '/components/com_proclaim/src/View/CWMPopUp'          => '/components/com_proclaim/src/View/Cwmpopup',
        '/components/com_proclaim/src/View/CWMSeriesDisplay'  => '/components/com_proclaim/src/View/Cwmseriesdisplay',
        '/components/com_proclaim/src/View/CWMSeriesDisplays' => '/components/com_proclaim/src/View/Cwmseriesdisplays',
        '/components/com_proclaim/src/View/CWMSermon'         => '/components/com_proclaim/src/View/Cwmsermon',
        '/components/com_proclaim/src/View/CWMSermons'        => '/components/com_proclaim/src/View/Cwmsermons',
        // CWMServersList removed — dead legacy modal picker (no frontend usage)
        '/components/com_proclaim/src/View/CWMSqueezeBox'  => '/components/com_proclaim/src/View/Cwmsqueezebox',
        '/components/com_proclaim/src/View/CWMTeacher'     => '/components/com_proclaim/src/View/Cwmteacher',
        '/components/com_proclaim/src/View/CWMTeachers'    => '/components/com_proclaim/src/View/Cwmteachers',
        '/components/com_proclaim/src/View/CWMTerms'       => '/components/com_proclaim/src/View/Cwmterms',
        '/components/com_proclaim/src/View/CWMcommentform' => '/components/com_proclaim/src/View/Cwmcommentform',
        '/components/com_proclaim/src/View/Teacher'        => '/components/com_proclaim/src/View/Cwmteacher',
        // ⚠️ The site tmpl folders are deliberately not renamed here.
        //
        // They used to be, onto capitalised names — Cwmcommentform, Cwmteacher
        // — which the package stopped shipping when the folders went lower case
        // in 2022 (50b3cd85e). Renames run before deletions, and the delete
        // list names the *old* folder, so on a case-sensitive host each rename
        // moved a legacy folder to a name nothing reads and nothing removes,
        // leaving it there for good. Every one of them is already in
        // $deleteFolders, so letting the deletion have them is both simpler and
        // correct: none of these layouts exists in the package any more.
    ];

    /**
     * The version currently recorded for com_proclaim.
     *
     * Reads `#__extensions.manifest_cache` rather than `#__schemas`, which lags
     * behind the release version — see CwmproclaimHelper::getVersion().
     *
     * @return  string  Semver, or '' when it cannot be determined
     *
     * @since   10.5.9
     */
    private function readInstalledVersion(): string
    {
        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('manifest_cache'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);

            $cache = (string) $db->loadResult();

            if ($cache === '') {
                return '';
            }

            $decoded = json_decode($cache, true, 512, JSON_THROW_ON_ERROR);

            return (string) ($decoded['version'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Report what the migrations did, on the page the administrator lands on.
     *
     * ⚠️ Delivered with enqueueMessage(), not echo. Joomla does capture printed
     * output into the extension message, but postflight ends by setting a
     * redirect to Proclaim's own view, and a queued message survives that where
     * printed output is not guaranteed to.
     *
     * ⚠️ The markup is constrained by Joomla's own sanitiser. `Joomla.sanitizeHtml`
     * renders queued messages client-side against an allowlist that has no
     * `table`, `tr` or `td`, and no `style` attribute anywhere — a table with
     * inline styles arrives as stripped text. Hence a list, and classes only.
     *
     * Says nothing when there is nothing worth saying: a fresh install, or an
     * update where every step was skipped and none of them took any time.
     *
     * @return  void
     *
     * @since   10.5.9
     */
    private function reportMigrations(): void
    {
        if ($this->stepLog === []) {
            return;
        }

        $ran     = array_filter($this->stepLog, static fn ($s) => $s['state'] === 'ran');
        $failed  = array_filter($this->stepLog, static fn ($s) => $s['state'] === 'failed');
        $skipped = \count($this->stepLog) - \count($ran) - \count($failed);
        $total   = array_sum(array_column($this->stepLog, 'secs'));

        if ($ran === [] && $failed === [] && $total < 0.05) {
            return;
        }

        $esc  = static fn (string $t) => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $from = $this->fromVersion !== '' ? $this->fromVersion : 'an unrecorded version';

        $items = '';

        foreach ($this->stepLog as $entry) {
            $mark = match ($entry['state']) {
                'ran'    => '&#10003;',
                'failed' => '&#10007;',
                default  => '&#8722;',
            };

            $items .= '<li>' . $mark . ' <strong>' . $esc($entry['name']) . '</strong>'
                . ($entry['note'] !== '' ? ' <small>' . $esc($entry['note']) . '</small>' : '')
                . ($entry['state'] === 'skipped'
                    ? ''
                    : ' <small>' . number_format($entry['secs'], 2) . 's</small>')
                . '</li>';
        }

        $summary = \sprintf(
            '%d ran, %d skipped%s in %ss, upgrading from %s.',
            \count($ran),
            $skipped,
            $failed === [] ? '' : ', ' . \count($failed) . ' failed,',
            number_format($total, 1),
            $esc($from)
        );

        try {
            Factory::getApplication()->enqueueMessage(
                '<strong>Proclaim migrations</strong><br>' . $summary
                . '<ul class="list-unstyled mb-0">' . $items . '</ul>',
                $failed === [] ? 'info' : 'warning'
            );
        } catch (\Throwable) {
            // A report is not worth failing an otherwise successful update over.
        }
    }

    /**
     * Register a logger for the install log.
     *
     * ⚠️ Self-contained on purpose. This runs in preflight, where the component's
     * own classes are not reliably autoloadable — that is why preflight has to
     * register the scripture namespace by hand a few lines further down. Calling
     * CwmlogHelper here would be a bet on load order.
     *
     * ⚠️ Joomla discards entries for a category no logger is registered for, and
     * nothing registers one during an install. The existing
     * `Log::add(..., 'com_proclaim')` calls in this file have been writing to
     * nowhere.
     *
     * @return  void
     *
     * @since   10.5.9
     */
    private function openInstallLog(): void
    {
        try {
            Log::addLogger(
                ['text_file' => 'com_proclaim.install.php'],
                Log::ALL,
                [self::INSTALL_LOG]
            );
        } catch (\Throwable) {
            // Diagnostics must never be the reason an install fails.
        }
    }

    /**
     * Write one line to the install log.
     *
     * Always on. This is the record an administrator retrieves *after* an update
     * they have already sat through — the on-screen report cannot be scrolled
     * back to, and cannot say anything about the time before postflight ran.
     *
     * @param   string  $line  What happened
     *
     * @return  void
     *
     * @since   10.5.9
     */
    private function logInstall(string $line): void
    {
        try {
            Log::add($line, Log::INFO, self::INSTALL_LOG);
        } catch (\Throwable) {
            // As above.
        }
    }

    /**
     * Run a legacy migration, or record why it was skipped.
     *
     * Wraps the version gate and the timing in one place so the report can say
     * what happened rather than leaving a spinner and silence.
     *
     * A step that throws is recorded and the update carries on. None of these is
     * load-bearing enough to abandon an otherwise successful update over, and a
     * failure that is reported is far better than one that aborts the install.
     *
     * @param   string    $name   Step name, as it appears in the report
     * @param   string    $since  Release the migration shipped in
     * @param   callable  $work   The migration; may return a short note
     *
     * @return  void
     *
     * @since   10.5.9
     */
    private function step(string $name, string $since, callable $work): void
    {
        if (!$this->upgradingFromBefore($since)) {
            $this->stepLog[] = [
                'name'  => $name,
                'state' => 'skipped',
                'note'  => 'not needed past ' . $since,
                'secs'  => 0.0,
            ];

            $this->logInstall(\sprintf('  skip  %-26s not needed past %s', $name, $since));

            return;
        }

        $started = microtime(true);

        try {
            $note = $work();

            $secs = microtime(true) - $started;

            $this->stepLog[] = [
                'name'  => $name,
                'state' => 'ran',
                'note'  => \is_string($note) ? $note : '',
                'secs'  => $secs,
            ];

            $this->logInstall(\sprintf('  ran   %-26s %6.3fs', $name, $secs));
        } catch (\Throwable $e) {
            $this->stepLog[] = [
                'name'  => $name,
                'state' => 'failed',
                'note'  => $e->getMessage(),
                'secs'  => microtime(true) - $started,
            ];

            $this->logInstall(\sprintf('  FAIL  %-26s %s', $name, $e->getMessage()));
        }
    }

    /**
     * Time a piece of postflight, and record where the time went.
     *
     * Covers postflight's unconditional work — installing the sub-extensions,
     * copying language files, clearing caches — which is where an update's time
     * actually goes, the migrations themselves having turned out to be free.
     *
     * ⚠️ A throw is recorded and the update carries on. Joomla treats a
     * RuntimeException out of postflight as grounds to abort and roll the
     * install back — after the files have been copied and the schema replayed
     * — so letting one escape destroys a working update to punish
     * housekeeping. None of the work wrapped here was ever written as a gate
     * on a good install, and most of it already caught for itself; this
     * applies that uniformly.
     *
     * ⚠️ Non-fatal must not mean unnoticed. Every failure is enqueued for the
     * administrator, written to the log, and asserted against by
     * build/verify-install-log.php in the release gate.
     *
     * The timing is taken in a finally, so work that throws is still measured.
     *
     * @param   string    $name  Task name, as it appears in the log
     * @param   callable  $work  The work to time
     *
     * @return  void
     *
     * @since   10.5.10
     */
    private function task(string $name, callable $work): void
    {
        $started = microtime(true);
        $error   = '';

        try {
            $work();
        } catch (\Throwable $e) {
            $error = $e->getMessage() !== '' ? $e->getMessage() : $e::class;

            Factory::getApplication()->enqueueMessage(
                \sprintf(
                    'Proclaim: the "%s" step of this update did not complete (%s). '
                    . 'The update itself is installed; the com_proclaim.install log has the detail.',
                    $name,
                    $error
                ),
                'warning'
            );
        } finally {
            $secs = microtime(true) - $started;

            $this->taskLog[] = ['name' => $name, 'secs' => $secs, 'error' => $error];

            // ⚠️ Failures keep the "task" prefix rather than step()'s "FAIL".
            // build/verify-install-log.php reads that one as a failed migration,
            // and a failure reported against the wrong thing is worse than the
            // line it replaces. The gate matches this shape instead.
            $this->logInstall(
                $error === ''
                    ? \sprintf('  task  %-26s %6.3fs', $name, $secs)
                    : \sprintf('  task  %-26s %6.3fs FAILED: %s', $name, $secs, $error)
            );
        }
    }

    /**
     * Whether a migration first shipped in `$version` still has work to do here.
     *
     * ⚠️ Nothing records that a migration already ran on the update that
     * introduced it. Without this gate every migration written since 10.0
     * replays on every update, each walking whole tables to find nothing to do
     * — minutes of it on a site with real content.
     *
     * ⚠️ An unknown source version returns true. Skipping a migration that was
     * needed loses data; running one that was not costs time.
     *
     * @param   string  $version  The release the migration shipped in
     *
     * @return  bool  True when the site is older than that release
     *
     * @since   10.5.9
     */
    private function upgradingFromBefore(string $version): bool
    {
        if ($this->fromVersion === '') {
            return true;
        }

        return version_compare($this->fromVersion, $version, '<');
    }

    /**
     * Refuse an upgrade from a release this one cannot safely migrate.
     *
     * 11.0 supports updates only from 10.5.8, the first release whose update
     * moved the flat scripture columns on `#__bsms_studies` into the junction
     * table and dropped them (see {@see MINIMUM_UPGRADE_SOURCE}). A site older
     * than this installs the latest 10.x first and then updates to 11.0, an
     * ordinary two-step upgrade.
     *
     * Two checks, because they fail differently:
     *
     * - the version, which is what an administrator can act on and what the
     *   message names;
     * - the columns themselves, which is the actual precondition. This catches
     *   a site whose manifest_cache is unreadable or wrong, where the version
     *   says nothing. `upgradingFromBefore()` treats an unknown version as
     *   "old", which is right for deciding to run a migration and wrong for
     *   deciding to refuse an install -- so this asks the database instead of
     *   guessing.
     *
     * @return  bool  False to abort the update.
     *
     * @since  11.0.0-beta1
     */
    private function upgradeSourceIsSupported(): bool
    {
        // The precondition itself, asked first because it is the authoritative
        // one: if the columns are gone the data was moved, whatever the version
        // says. Asked of the database driver, not a component helper: preflight
        // runs against the installed release's classes, and 10.5.8's CwmdbHelper
        // has no columnExists().
        if (!$this->studiesStillHaveScriptureColumns()) {
            return true;
        }

        $from = $this->fromVersion !== '' ? $this->fromVersion : 'an unrecorded version';

        $this->abortUnsupportedSource(\sprintf(
            'This release of Proclaim cannot update a site running %s: #__bsms_studies still '
            . 'carries the legacy scripture columns, so the references they hold have not been '
            . 'moved into #__bsms_study_scriptures yet. It requires %s or newer. Install the '
            . 'latest Proclaim 10.x first -- download it from '
            . 'https://www.christianwebministries.org/downloads/proclaim.html -- then update to '
            . 'this release. Nothing was changed.',
            $from,
            self::MINIMUM_UPGRADE_SOURCE
        ));

        return false;
    }

    /**
     * Whether `#__bsms_studies` still has the legacy `booknumber` column, read
     * through Joomla's database driver only, so it works whatever release of
     * Proclaim is installed when preflight runs.
     *
     * @return  bool  True when the column is there; false when it is gone or the table is.
     *
     * @since  11.0.0-beta1
     */
    private function studiesStillHaveScriptureColumns(): bool
    {
        try {
            $columns = Factory::getContainer()->get(DatabaseInterface::class)->getTableColumns('#__bsms_studies');
        } catch (\Throwable) {
            return false;
        }

        return \array_key_exists('booknumber', $columns);
    }

    /**
     * Report a refused upgrade to the administrator and to the install log.
     *
     * Both, deliberately. preflight() returning false leaves Joomla to say only
     * that the install failed, and a headless update has no screen to say it on.
     *
     * @param   string  $message  What is wrong and what to do about it.
     *
     * @return  void
     *
     * @since  11.0.0-beta1
     */
    private function abortUnsupportedSource(string $message): void
    {
        $this->logInstall('preflight: REFUSED — ' . $message);

        try {
            Factory::getApplication()->enqueueMessage($message, 'error');
        } catch (\Throwable $e) {
            // No application, e.g. a CLI update. The log line above is the record.
        }
    }

    /**
     * Function called before the extension installation/update/removal procedure commences
     *
     * @param   string            $type    The type of change (install, update, or discover_install, not uninstall)
     * @param   ComponentAdapter  $parent  The class calling this method
     *
     * @return  bool  True on success
     *
     * @throws Exception
     * @since  1.5
     */
    public function preflight($type, $parent): bool
    {
        $this->startedAt = microtime(true);
        $this->openInstallLog();

        // Read before Joomla rewrites manifest_cache with the incoming version.
        // postflight() cannot ask this question — by then the row says the new
        // version and every migration looks unnecessary.
        if ($type === 'update') {
            $this->fromVersion = $this->readInstalledVersion();

            if (!$this->upgradeSourceIsSupported()) {
                return false;
            }
        }

        $this->logInstall(\sprintf(
            'preflight: %s, from %s, PHP %s, Joomla %s',
            $type,
            $this->fromVersion !== '' ? $this->fromVersion : 'n/a',
            PHP_VERSION,
            JVERSION
        ));

        // com_proclaim depends on lib_cwmscripture. The standalone
        // component zip does not bundle the library, and even when
        // installed via pkg_proclaim the library lands one step before
        // us in the same HTTP request — so the runtime autoloader
        // (initialised at request start, with autoload_psr4.php cached)
        // does not yet know about CWM\Library\Scripture\*. Register the
        // namespace manually if the files are on disk so the rest of
        // our preflight (and the install routines that follow) can
        // resolve the classes.
        if ($type !== 'uninstall') {
            // The library manifest declares <libraryname>cwmscripture</libraryname>,
            // so Joomla installs it to libraries/cwmscripture — not libraries/
            // lib_cwmscripture. Check the real install path first, keeping the old
            // name as a fallback for any environment that still uses it.
            foreach (['/cwmscripture/src', '/lib_cwmscripture/src'] as $libSuffix) {
                $libBase = JPATH_LIBRARIES . $libSuffix;

                if (is_dir($libBase) && !class_exists('CWM\\Library\\Scripture\\Helper\\ScriptureHelper', false)) {
                    \JLoader::registerNamespace('CWM\\Library\\Scripture', $libBase);

                    break;
                }
            }

            if (!class_exists('CWM\\Library\\Scripture\\Helper\\ScriptureHelper')) {
                $msg = 'Proclaim 10.3+ requires lib_cwmscripture to be installed first. '
                    . 'Install pkg_proclaim (the bundled package) instead, or install '
                    . 'lib_cwmscripture before retrying this update.';

                try {
                    Factory::getApplication()->enqueueMessage($msg, 'error');
                } catch (\Throwable) {
                    // Application may not be available during certain install
                    // contexts; fall through with the return-false below so
                    // Joomla still aborts cleanly.
                }

                return false;
            }
        }

        $this->setDboFromAdapter($parent);

        if ($type === 'update') {
            $this->ensureSchemaReady();
        }

        return parent::preflight($type, $parent);
    }

    /**
     * Ensure database schema matches the currently installed version.
     *
     * Reads the OLD install.mysql.utf8.sql (still on disk from the
     * installed version) and parses the expected columns per table.
     * Compares against the live database and drops any columns that
     * exist in the DB but NOT in the install SQL — these are leftovers
     * from a failed partial upgrade that would cause "Duplicate column"
     * errors when Joomla re-runs the migration SQL files.
     *
     * This restores the DB to the clean state of the installed version
     * so Joomla's migration path can run without errors.
     *
     * @return  void
     *
     * @since   10.2.1
     */
    private function ensureSchemaReady(): void
    {
        // Read the CURRENTLY INSTALLED install SQL (old version, not the new package)
        $installSqlPath = JPATH_ADMINISTRATOR . '/components/com_proclaim/sql/install.mysql.utf8.sql';

        if (!file_exists($installSqlPath)) {
            return;
        }

        $sql = @file_get_contents($installSqlPath);

        if ($sql === false || $sql === '') {
            return;
        }

        // Parse the install SQL to get expected columns per table
        $expectedSchema = $this->parseInstallSql($sql);

        if (empty($expectedSchema)) {
            return;
        }

        $db = $this->dbo;

        foreach ($expectedSchema as $table => $expectedColumns) {
            if (!$this->tableExists($table)) {
                continue;
            }

            $liveColumns = $this->getTableColumns($table);

            // Find columns in the live DB that are NOT in the install SQL.
            // These are leftovers from a failed partial upgrade — drop them
            // so the migration SQL's ADD COLUMN won't hit "Duplicate column".
            $extraColumns = array_diff($liveColumns, $expectedColumns);

            foreach ($extraColumns as $column) {
                try {
                    $db->setQuery(
                        'ALTER TABLE ' . $db->quoteName($table)
                        . ' DROP COLUMN ' . $db->quoteName($column)
                    );
                    $db->execute();
                } catch (\Exception) {
                    // Ignore — column may have been dropped by concurrent request
                }
            }
        }

        // Second pass: fix columns that SHOULD exist but are missing.
        // This catches bugs where a migration's schema version advanced
        // but the column was never added (e.g., missing from install SQL).
        $requiredFixes = [
            '#__bsms_podcast' => [
                'platform_links' => 'TEXT DEFAULT NULL',
            ],
            '#__bsms_teachers' => [
                'social_links' => 'TEXT DEFAULT NULL',
            ],
        ];

        foreach ($requiredFixes as $table => $columns) {
            if (!$this->tableExists($table)) {
                continue;
            }

            $liveColumns = $this->getTableColumns($table);

            foreach ($columns as $column => $definition) {
                if (!\in_array($column, $liveColumns, true)) {
                    try {
                        $db->setQuery(
                            'ALTER TABLE ' . $db->quoteName($table)
                            . ' ADD COLUMN ' . $db->quoteName($column) . ' ' . $definition
                        );
                        $db->execute();
                    } catch (\Exception) {
                        // Ignore
                    }
                }
            }
        }
    }

    /**
     * Parse install.mysql.utf8.sql to extract expected columns per table.
     *
     * Reads CREATE TABLE statements and extracts column names (not keys,
     * constraints, or other non-column definitions).
     *
     * @param   string  $sql  The full install SQL content
     *
     * @return  array<string, array<string>>  Map of table name => [column names]
     *
     * @since   10.2.1
     */
    private function parseInstallSql(string $sql): array
    {
        $schema = [];

        // Match CREATE TABLE blocks: table name and body inside parentheses
        if (!preg_match_all(
            '/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`([^`]+)`\s*\((.*?)\)\s*ENGINE/si',
            $sql,
            $matches,
            PREG_SET_ORDER
        )) {
            return [];
        }

        foreach ($matches as $match) {
            $table = $match[1];

            // Ensure #__ prefix for consistency
            if (!str_starts_with($table, '#__')) {
                $table = '#__' . $table;
            }

            $body = $match[2];

            // Extract column names: lines starting with `column_name` followed by a type
            // Skip PRIMARY KEY, KEY, INDEX, UNIQUE, CONSTRAINT lines
            $columns = [];

            foreach (explode("\n", $body) as $line) {
                $line = trim($line);

                if ($line === '' || str_starts_with($line, '--')) {
                    continue;
                }

                // Column definitions start with `column_name` then a space and type keyword
                if (preg_match('/^`([^`]+)`\s+\w/', $line)) {
                    $columns[] = preg_replace('/^`([^`]+)`.*/', '$1', $line);
                }
            }

            if (!empty($columns)) {
                $schema[$table] = $columns;
            }
        }

        return $schema;
    }

    /**
     * Get column names for a table.
     *
     * @param   string  $table  Table name with #__ prefix
     *
     * @return  array  List of column names
     *
     * @since   10.2.1
     */
    private function getTableColumns(string $table): array
    {
        try {
            $columns = $this->dbo->getTableColumns($table);

            return array_keys($columns);
        } catch (\Exception) {
            return [];
        }
    }

    /**
     * Check if a database table exists
     *
     * @param   string  $table  The table name (with #__ prefix)
     *
     * @return  bool  True if table exists
     *
     * @since   10.0.0
     */
    private function tableExists(string $table): bool
    {
        $table = str_replace('#__', $this->dbo->getPrefix(), $table);

        try {
            $tables = $this->dbo->getTableList();

            return \in_array($table, $tables, true);
        } catch (Exception) {
            return false;
        }
    }

    /**
     * Create the `com_proclaim.<section>` assets access.xml declares.
     *
     * Every section is created with empty rules, which inherit from
     * `com_proclaim`, so effective permissions are unchanged for every group,
     * section and action.
     *
     * Seeding on update as well as install matters because access.xml can gain
     * a section in any release, and a section with no asset is a permission
     * the UI can offer but nothing can store.
     *
     * @return  void
     *
     * @since   10.5.8
     */
    private function seedSectionAssets(): void
    {
        try {
            $resolved = Cwmassets::seedSections();

            Log::add("Resolved {$resolved} Proclaim section asset(s)", Log::INFO, 'com_proclaim');

            // Sections can leave access.xml as well as join it. A row for one
            // that is gone still carries rules, and no screen lists it.
            $removed = Cwmassets::pruneUndeclaredSections();

            if ($removed !== []) {
                Log::add('Removed undeclared section asset(s): ' . implode(', ', $removed), Log::INFO, 'com_proclaim');
            }

            // Names written before they were bound to access.xml. Must run
            // before reparenting, which keys off the corrected section name.
            $renames = Cwmassets::renameLegacyAssetNames();

            if ($renames['renamed'] > 0 || $renames['removed'] > 0) {
                Log::add(
                    "Corrected {$renames['renamed']} asset name(s), removed {$renames['removed']}",
                    Log::INFO,
                    'com_proclaim'
                );
            }

            if ($renames['collided'] !== []) {
                Log::add(
                    'Dropped stale duplicate asset(s): ' . implode(', ', $renames['collided']),
                    Log::WARNING,
                    'com_proclaim'
                );
            }

            // Item assets written before sections existed hang off the component
            // and so ignore their section's rules.
            $reparented = Cwmassets::reparentItemAssets();

            if ($reparented['moved'] > 0) {
                Log::add("Reparented {$reparented['moved']} item asset(s) under their section", Log::INFO, 'com_proclaim');
            }

            if ($reparented['skipped'] !== []) {
                Log::add(
                    'Left item asset(s) belonging to no record: ' . implode(', ', $reparented['skipped'])
                    . ' — run Database Maintenance to clean them',
                    Log::WARNING,
                    'com_proclaim'
                );
            }
        } catch (\Throwable $e) {
            // Must not take down an otherwise successful install.
            Log::add('Could not reconcile section assets: ' . $e->getMessage(), Log::WARNING, 'com_proclaim');
        }
    }

    /**
     * Drop the pre-10.5.6 (study_id, topic_id) index once its unique replacement exists.
     *
     * 10.5.6-20260807.sql replaces the non-unique idx_study_topic with a unique
     * uq_study_topic over the same pair. Removing the old one is cleanup rather
     * than correctness — the unique key already serves every lookup it served.
     *
     * It runs here instead of in the migration SQL because MySQL has no
     * DROP INDEX IF EXISTS. A database whose table lacks that index while
     * #__schemas still names an earlier version replays the file raw through
     * Installer::parseSchemaUpdates(), which stops on error 1091 and aborts the
     * entire update.
     *
     * Deliberately not written as guarded SQL. Joomla's MysqlChangeItem parses
     * plain ALTER TABLE statements to decide whether a change has already been
     * applied, and that is what makes the restore path idempotent — Cwmrestore
     * clears #__schemas and calls DatabaseModel::fix(), which replays every
     * migration through ChangeSet. Wrapping DDL in SET/PREPARE would make it
     * unparseable, so ChangeItem would score it -1 and never run it at all.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    private function dropRedundantStudyTopicIndex(): void
    {
        if (!$this->tableExists('#__bsms_studytopics')) {
            return;
        }

        $table = str_replace('#__', $this->dbo->getPrefix(), '#__bsms_studytopics');

        try {
            $indexes = $this->dbo
                ->setQuery('SHOW INDEX FROM ' . $this->dbo->quoteName($table))
                ->loadObjectList();

            foreach ($indexes as $index) {
                if ($index->Key_name !== 'idx_study_topic') {
                    continue;
                }

                $this->dbo->setQuery(
                    'ALTER TABLE ' . $this->dbo->quoteName($table)
                    . ' DROP INDEX ' . $this->dbo->quoteName('idx_study_topic')
                )->execute();

                return;
            }
        } catch (\Exception) {
            // Cleanup only. The unique key carries the lookups either way, so a
            // failure here must not take down an otherwise successful update.
        }
    }

    /**
     * Bring #__bsms_analytics_monthly's uq_aggregate key to the ten dimensions the
     * rollup groups by, whatever state it is in.
     *
     * 10.1.0 widened this key to include series_id, as one ALTER that added the
     * column, dropped the old key and added the new one. That statement could not
     * stay in SQL:
     *
     *   - MySQL has no DROP INDEX IF EXISTS, so a database missing the key stops
     *     it with error 1091 and takes the whole update down with it.
     *   - Joomla reads a statement's meaning from its third and fourth words, so
     *     the compound ALTER read as "ADD COLUMN". Once series_id existed the
     *     statement counted as applied and the index half could never run —
     *     including on the restore path, where Cwmrestore clears #__schemas
     *     precisely so migrations replay.
     *   - Splitting it does not help either: a lone DROP INDEX becomes a check
     *     that expects the index to be absent, and the next statement puts it
     *     back, so every check would report it unapplied and every fix re-drop it.
     *
     * Here the state can simply be read first. That also covers the one case no
     * SQL formulation reaches — a key that exists over the wrong columns, which
     * ChangeSet cannot detect because its index check only looks at the name.
     *
     * Column order matters and is compared as a sequence: the same ten columns in
     * a different order is a different key.
     *
     * @return  void
     *
     * @since   10.5.7
     */
    private function reconcileAnalyticsAggregateIndex(): void
    {
        if (!$this->tableExists('#__bsms_analytics_monthly')) {
            return;
        }

        // The dimensions CwmanalyticsHelper's rollup groups by, in order.
        $wanted = [
            'series_id', 'study_id', 'media_id', 'location_id', 'event_type',
            'referrer_type', 'country_code', 'device_type', 'year', 'month',
        ];

        $table = str_replace('#__', $this->dbo->getPrefix(), '#__bsms_analytics_monthly');
        $name  = $this->dbo->quoteName('uq_aggregate');

        try {
            $columns = [];

            foreach (
                $this->dbo
                    ->setQuery('SHOW INDEX FROM ' . $this->dbo->quoteName($table) . ' WHERE Key_name = ' . $this->dbo->quote('uq_aggregate'))
                    ->loadObjectList() as $row
            ) {
                $columns[(int) $row->Seq_in_index] = $row->Column_name;
            }

            ksort($columns);

            if (array_values($columns) === $wanted) {
                return;
            }

            if ($columns !== []) {
                $this->dbo->setQuery(
                    'ALTER TABLE ' . $this->dbo->quoteName($table) . ' DROP INDEX ' . $name
                )->execute();
            }

            $this->dbo->setQuery(
                'ALTER TABLE ' . $this->dbo->quoteName($table)
                . ' ADD UNIQUE KEY ' . $name
                . ' (' . implode(', ', array_map([$this->dbo, 'quoteName'], $wanted)) . ')'
            )->execute();
        } catch (Exception $e) {
            /*
             * Re-adding the key fails when the table already holds rows that
             * violate it — a real possibility on a database that has been running
             * without the correct key, which is exactly the database this method
             * exists for. Report it and carry on rather than failing the update:
             * the rollup deletes each matching group before inserting it, so the
             * counts stay right without the key (CwmanalyticsHelper::rollup()),
             * and taking down an otherwise good update over an analytics index
             * would be a far worse trade.
             */
            $message = 'Proclaim could not restore the analytics aggregate index (uq_aggregate): '
                . $e->getMessage()
                . ' Merge the duplicate #__bsms_analytics_monthly rows, then run a Proclaim update '
                . 'again to rebuild it.';

            /*
             * Two channels on purpose, because neither covers both routes.
             * enqueueMessage is what an administrator updating through the
             * browser sees; under CLI nothing renders that queue. A file logger
             * survives CLI — and this method only ever does work on an update, so
             * CwmlogHelper is already installed and loadable by the time it runs.
             */
            try {
                Factory::getApplication()->enqueueMessage($message, 'warning');
            } catch (\Throwable) {
                // No application to talk to; the log below is the record.
            }

            try {
                CwmlogHelper::warning($message);
            } catch (\Throwable) {
                Log::add($message, Log::WARNING, 'com_proclaim');
            }
        }
    }

    /**
     * Bring a site's stored upload policy up to date with the formats a media
     * component must accept.
     *
     * Two gates decide an upload, both read from this component's own params:
     * `upload_extensions` (the extension allow-list) and `upload_mime` (the MIME
     * allow-list, checked when Check MIME is on). A format missing from either
     * is rejected. A stored value overrides the config default and is never
     * refreshed, so a site carried across an upgrade or a migration keeps
     * whatever it had — which is why `.jpeg` and `.webp` uploads fail on old
     * sites while working on a fresh install.
     *
     * This heals the stored value in place:
     *   - jpg and jpeg are one format; if the list allows one it must allow the
     *     other (canUpload matches the lower-cased file extension exactly, so a
     *     list carrying only `JPG`/`JPEG` in upper case matches nothing).
     *   - webp and avif are added to any list that already permits images.
     *   - the matching image MIME types are added so the second gate agrees.
     *
     * Only image-permitting lists are touched, so an audio/video-only policy is
     * left alone. Nothing is removed -- trimming obsolete entries is a separate,
     * deliberate change.
     *
     * @return  void
     *
     * @since   10.7.2
     */
    private function normaliseUploadMediaTypes(): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));

        $params  = new \Joomla\Registry\Registry($db->setQuery($query)->loadResult() ?: '{}');
        $changed = false;

        // Extension gate. An empty stored list means "fall back to the
        // built-in default", which already covers these formats, so leave it be.
        $exts      = self::splitCsv((string) $params->get('upload_extensions', ''));
        $augmented = self::augmentImageExtensions($exts);

        if ($augmented !== $exts) {
            $params->set('upload_extensions', implode(',', $augmented));
            $changed = true;
        }

        // MIME gate -- kept in step with the image formats above.
        $mimes    = self::splitCsv((string) $params->get('upload_mime', ''));
        $augMimes = self::augmentImageMimes($mimes);

        if ($augMimes !== $mimes) {
            $params->set('upload_mime', implode(',', $augMimes));
            $changed = true;
        }

        if (!$changed) {
            return;
        }

        $update = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote($params->toString()))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($update)->execute();
    }

    /**
     * Drop the retired jwplayer_* params from the stored display settings.
     *
     * JW Player is no longer bundled, and the front end now reads the plain
     * player_* keys. The four jwplayer_* keys the player still consulted are
     * carried across to their player_* equivalent where that is unset, so a
     * site that customised a JW Player value keeps it; the other ten keys are
     * dropped outright. Operates on the #__bsms_admin singleton, where these
     * settings live, and is a no-op once the keys are gone.
     *
     * @return  void
     *
     * @since   11.0.0-beta1
     */
    private function migrateJwplayerParams(): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_admin'))
            ->where($db->quoteName('id') . ' = 1');

        $stored = $db->setQuery($query)->loadResult();

        // No settings row yet (a fresh install seeds it without jwplayer_*).
        if ($stored === null || $stored === '') {
            return;
        }

        try {
            $before = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // A malformed params column is left for getAdmin()'s own repair path
            // rather than rewritten blindly here.
            return;
        }

        if (!\is_array($before)) {
            return;
        }

        $after = self::stripJwplayerParams($before);

        if ($after === $before) {
            return;
        }

        try {
            $encoded = json_encode($after, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Could not re-encode; leave the stored value alone rather than
            // write an empty string over it.
            return;
        }

        $update = $db->createQuery()
            ->update($db->quoteName('#__bsms_admin'))
            ->set($db->quoteName('params') . ' = ' . $db->quote($encoded))
            ->where($db->quoteName('id') . ' = 1');
        $db->setQuery($update)->execute();
    }

    /**
     * Record any pre-existing wizard-sample content in the import manifest.
     *
     * CwmsetupwizardModel::createSampleContent() only recently started
     * recording what it creates in the manifest. A site that used the
     * setup wizard's opt-in "create sample content" step on an earlier
     * release has a 'welcome-to-proclaim' study and a 'sample-series' series
     * with no manifest row — and the checklist's exclusion logic moved from
     * an alias string match to manifest-based exclusion, so without this
     * backfill those rows would silently start counting as real content the
     * moment this update runs, flipping "first message" from correctly
     * incomplete to incorrectly done for an admin who never added anything
     * real.
     *
     * Idempotent (checked via Cwmimportmanifest::allRowIds() rather than
     * attempting the insert and catching a duplicate-key error) and a no-op
     * on a fresh install, where neither alias exists yet.
     *
     * @return  void
     *
     * @since   11.0.0-beta1
     */
    private function backfillWizardSampleManifest(): void
    {
        $studyIds = $this->wizardSampleIds('#__bsms_studies', 'studytitle', 'welcome-to-proclaim', 'Welcome to Proclaim');

        $manifestStudyIds = Cwmimportmanifest::allRowIds('#__bsms_studies');

        foreach ($studyIds as $studyId) {
            if (!\in_array((int) $studyId, $manifestStudyIds, true)) {
                Cwmimportmanifest::recordRow('wizard-sample', '#__bsms_studies', (int) $studyId);
            }
        }

        $seriesIds = $this->wizardSampleIds('#__bsms_series', 'series_text', 'sample-series', 'Sample Series');

        $manifestSerieIds = Cwmimportmanifest::allRowIds('#__bsms_series');

        foreach ($seriesIds as $seriesId) {
            if (!\in_array((int) $seriesId, $manifestSerieIds, true)) {
                Cwmimportmanifest::recordRow('wizard-sample', '#__bsms_series', (int) $seriesId);
            }
        }
    }

    /**
     * The ids of the setup wizard's sample rows in one table.
     *
     * Aliases are unique, so a second wizard run, or the uniqueness pass on an
     * older site, gives later copies of the sample a numeric suffix
     * (welcome-to-proclaim-2). The sample's own alias always counts; a suffixed
     * copy counts only while it still has the sample's title, so real content
     * that happens to wear such an alias is left alone.
     *
     * @param   string  $table        The table
     * @param   string  $titleColumn  The table's title column
     * @param   string  $alias        The sample's alias
     * @param   string  $title        The sample's title
     *
     * @return  int[]
     *
     * @since   11.0.0-beta1
     */
    private function wizardSampleIds(string $table, string $titleColumn, string $alias, string $title): array
    {
        $db   = Factory::getContainer()->get(DatabaseInterface::class);
        $rows = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['id', 'alias', $titleColumn], ['id', 'alias', 'title']))
                ->from($db->quoteName($table))
                ->where($db->quoteName('alias') . ' LIKE ' . $db->quote($alias . '%'))
        )->loadObjectList();

        $ids = [];

        foreach ($rows as $row) {
            $copy = preg_match('/^' . preg_quote($alias, '/') . '-\\d+$/', $row->alias) && $row->title === $title;

            if ($row->alias === $alias || $copy) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Copy the read jwplayer_* values onto their player_* equivalents, then
     * remove every jwplayer_* key.
     *
     * Pure so it can be tested without a database. The copy only fills a
     * player_* key that is not already set, so an explicit player_* value wins
     * and re-running the migration changes nothing.
     *
     * @param   array<string, mixed>  $params  The decoded display-settings params.
     *
     * @return  array<string, mixed>
     *
     * @since   11.0.0-beta1
     */
    private static function stripJwplayerParams(array $params): array
    {
        // The four keys the front end read, and the player_* key each fell
        // through to.
        $carryOver = [
            'jwplayer_image'    => 'player_image',
            'jwplayer_mute'     => 'player_mute',
            'jwplayer_logo'     => 'player_logo',
            'jwplayer_logolink' => 'player_logolink',
        ];

        foreach ($carryOver as $old => $new) {
            if (\array_key_exists($old, $params) && !\array_key_exists($new, $params)) {
                $params[$new] = $params[$old];
            }
        }

        foreach (array_keys($params) as $key) {
            if (str_starts_with((string) $key, 'jwplayer_')) {
                unset($params[$key]);
            }
        }

        return $params;
    }

    /**
     * Split a comma-separated list into trimmed, non-empty entries.
     *
     * @param   string  $csv  The stored comma-separated value.
     *
     * @return  string[]
     *
     * @since   10.7.2
     */
    private static function splitCsv(string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $csv)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * The extension list, with jpg/jpeg made equivalent and modern image
     * formats added -- but only when it already permits images.
     *
     * jpg and jpeg are one format, so a list allowing either must allow both;
     * canUpload matches the lower-cased file extension exactly, so the added
     * tokens are lower case whatever case is already present. webp and avif are
     * added because a current media component should accept them. An audio- or
     * video-only list is returned unchanged, and nothing is ever removed.
     *
     * @param   string[]  $exts  The stored extension list.
     *
     * @return  string[]
     *
     * @since   10.7.2
     */
    private static function augmentImageExtensions(array $exts): array
    {
        if ($exts === []) {
            return $exts;
        }

        $lower = array_map('strtolower', $exts);

        if (array_intersect(['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'avif'], $lower) === []) {
            return $exts;
        }

        $add = [];

        foreach (['jpg', 'jpeg', 'webp', 'avif'] as $ext) {
            if (!\in_array($ext, $exts, true)) {
                $add[] = $ext;
            }
        }

        return array_merge($exts, $add);
    }

    /**
     * The MIME list, with the image types that match augmentImageExtensions().
     *
     * An empty list is left empty; nothing is removed.
     *
     * @param   string[]  $mimes  The stored MIME list.
     *
     * @return  string[]
     *
     * @since   10.7.2
     */
    private static function augmentImageMimes(array $mimes): array
    {
        if ($mimes === []) {
            return $mimes;
        }

        $add = [];

        foreach (['image/jpeg', 'image/webp', 'image/avif'] as $mime) {
            if (!\in_array($mime, $mimes, true)) {
                $add[] = $mime;
            }
        }

        return array_merge($mimes, $add);
    }


    /**
     * Find the installation path for an extension
     *
     * @param   string  $src       The source directory
     * @param   string  $type      The extension type ('module' or 'plugin')
     * @param   string  $folder    The folder (client for modules, group for plugins)
     * @param   string  $element   The extension element name
     *
     * @return  string|null  The path if found, null otherwise
     *
     * @since   10.0.0
     */
    private function findExtensionPath(string $src, string $type, string $folder, string $element): ?string
    {
        $prefix = $type === 'module' ? 'mod_' : 'plg_';
        $subdir = $type === 'module' ? 'modules' : 'plugins';

        $paths = [
            "$src/$subdir/$folder/$element",
            "$src/$subdir/$folder/{$prefix}$element",
            "$src/$subdir/$element",
            "$src/$subdir/{$prefix}$element",
        ];

        foreach ($paths as $path) {
            if (is_dir($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Set the database object from the installation adapter, if possible
     *
     * @param   InstallerAdapter|mixed  $adapter  The class calling this method
     *
     * @return  void
     * @since   7.2.0
     */
    private function setDboFromAdapter(mixed $adapter): void
    {
        $this->dbo = null;

        if (class_exists(InstallerAdapter::class) && ($adapter instanceof InstallerAdapter)) {
            /**
             * If this is Joomla 4.2+ the adapter has a protected getDatabase() method which we can access with the
             * magic property $adapter->db. On Joomla 4.1 and lower, this is not available. So, we have to first figure
             * out if we can actually use the magic property...
             */

            try {
                $refObj = new ReflectionObject($adapter);

                if ($refObj->hasMethod('getDatabase')) {
                    $this->dbo = $adapter->db;

                    return;
                }
            } catch (Throwable) {
                // If something breaks, we will fall through
            }
        }

        $this->dbo = Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * Uninstall rout
     *
     * @param   FileAdapter  $parent  The class calling this method
     *
     * @return bool
     *
     * @throws Exception
     * @since  1.5
     */
    public function uninstall($parent): bool
    {
        // Drop tables if the admin setting is enabled
        $this->dropTablesIfRequested();

        // Uninstall sub-extensions
        $this->uninstallSubExtensions();

        // Clean up post-install messages
        $this->cleanupPostInstallMessages();

        // Clean up the action log registration
        $this->cleanupActionLogConfig();

        // Proclaim is going away — stop blocking the library's removal.
        $this->scriptureConsumer('unregister');

        // Show the post-uninstalling page
        $this->renderPostUninstallation($this->status);

        return true;
    }

    /**
     * Remove Proclaim's rows from Joomla's action-log tables.
     *
     * `install.mysql.utf8.sql` seeds `#__action_log_config` with one row per
     * loggable entity, and `10.1.0-20260207.sql` adds to it.
     *
     * Deliberately not part of `dropTablesIfRequested()`. That is gated on the
     * administrator's `drop_tables` setting because it destroys sermons; these
     * rows are Joomla's own configuration describing an extension that no longer
     * exists, so they should always go. Leaving them makes com_actionlogs offer
     * filters for a component that is not installed.
     *
     * @return  void
     *
     * @since   10.5.7
     */
    private function cleanupActionLogConfig(): void
    {
        foreach (['#__action_log_config' => 'type_alias', '#__action_logs_extensions' => 'extension'] as $table => $column) {
            try {
                // Same narrowing as the #__assets delete: the seeded values are
                // `com_proclaim` and `com_proclaim.<entity>`, and a bare prefix
                // would take another extension's rows with them. orWhere() so
                // the builder brackets the two halves rather than this code.
                $query = $this->dbo->createQuery()
                    ->delete($this->dbo->quoteName($table))
                    ->where($this->dbo->quoteName($column) . ' = ' . $this->dbo->quote('com_proclaim'))
                    ->orWhere($this->dbo->quoteName($column) . ' LIKE ' . $this->dbo->quote('com_proclaim.%'));

                $this->dbo->setQuery($query)->execute();
            } catch (\Throwable $e) {
                // Housekeeping only — never fail an uninstall over it.
                Log::add(
                    'com_proclaim: could not clean ' . $table . ': ' . $e->getMessage(),
                    Log::WARNING,
                    'com_proclaim'
                );
            }
        }
    }

    /**
     * Run a cache operation without its housekeeping noise reaching the user.
     *
     * Joomla's file cache cannot always remove a cache directory during a live
     * request — administrator/cache/language is in use by the very request doing
     * the clearing — and reports it with
     * `Log::add(..., Log::WARNING, 'jerror')`, which Joomla routes into the
     * message queue. The administrator sees a red
     * "Could not delete folder" beside a successful update.
     *
     * It cannot be caught: FileStorage::_deleteFolder() logs and returns false
     * rather than throwing, so the try/catch around clean() never sees it.
     *
     * Only that one message is dropped, and only if the operation itself
     * produced it. Anything else the queue gains — including messages from
     * plugins reacting to the cache events — is put back untouched, in order.
     *
     * @param   callable  $operation  The cache operation to run.
     *
     * @return  void
     *
     * @throws Exception
     * @since   10.5.1
     */
    private function withoutCacheHousekeepingNoise(callable $operation): void
    {
        $app = Factory::getApplication();

        if (!method_exists($app, 'getMessageQueue')) {
            $operation();

            return;
        }

        $before = $app->getMessageQueue();

        try {
            $operation();
        } finally {
            $after = $app->getMessageQueue(true);
            $noise = Text::_('JLIB_FILESYSTEM_ERROR_FOLDER_DELETE');
            // The string is a sprintf template; compare on the part before the
            // path placeholder so the message matches whatever path it names.
            $needle = trim((string) strstr($noise, '%', true)) ?: $noise;

            foreach ($after as $index => $message) {
                $isNew   = !\array_key_exists($index, $before);
                $isNoise = $needle !== ''
                    && str_contains((string) ($message['message'] ?? ''), $needle);

                if ($isNew && $isNoise) {
                    continue;
                }

                $app->enqueueMessage($message['message'] ?? '', $message['type'] ?? 'message');
            }
        }
    }

    /**
     * Clear caches after an install or update, and say so when something outside
     * our reach still needs clearing.
     *
     * Joomla's installer only calls flushAssets(), which regenerates the media
     * version so browsers re-request asset URLs. Nothing clears server-side page
     * caches, and nothing tells an optimisation plugin that the files it combined
     * have been replaced.
     *
     * That gap is not theoretical. An optimisation plugin can go on serving
     * cached HTML that names combined bundles the update has already replaced,
     * so every bundled script returns a 404 and the feature it powers renders
     * correctly and does nothing — with no error anywhere to say so.
     *
     * What we can do:
     *
     *   - Clean every Joomla cache group, which is what com_cache's "Delete all"
     *     does (Factory::getCache('')->clean()).
     *   - Dispatch the two events core dispatches when caches are cleaned, so a
     *     plugin holding derived caches gets its cue: onContentCleanCache (from
     *     BaseDatabaseModel::cleanCache) and onAfterPurge (from com_cache).
     *
     * What we cannot do: make a third-party plugin act. Whether it purges is its
     * decision, and reaching into another extension's cache directory would break
     * on its next release. So when a known aggressive cache plugin is installed
     * and enabled, the administrator is told to clear it — a message they can act
     * on beats a silence they cannot.
     *
     * Never fatal: an update must not fail over cache hygiene.
     *
     * @return  void
     *
     * @throws Exception
     * @since   10.5.0
     */
    private function clearCaches(): void
    {
        $app = Factory::getApplication();

        try {
            // No group argument = every group, matching com_cache's Delete all.
            $this->withoutCacheHousekeepingNoise(static fn () => Factory::getCache('')->clean());
        } catch (\Throwable $e) {
            Log::add('Proclaim: cache clean skipped — ' . $e->getMessage(), Log::WARNING, 'com_proclaim');
        }

        try {
            $dispatcher = $app->getDispatcher();

            $dispatcher->dispatch('onContentCleanCache', new AfterCleanCacheEvent('onContentCleanCache', [
                'defaultgroup' => '',
                'cachebase'    => $app->get('cache_path', JPATH_CACHE),
                'result'       => true,
            ]));

            $dispatcher->dispatch('onAfterPurge', new AfterPurgeEvent('onAfterPurge', ['subject' => '']));
        } catch (\Throwable $e) {
            Log::add('Proclaim: cache events not dispatched — ' . $e->getMessage(), Log::WARNING, 'com_proclaim');
        }

        $this->warnAboutExternalCaches($app);
    }

    /**
     * Tell the administrator when a cache plugin we cannot clear is running.
     *
     * Keyed on the plugin element, so a plugin that is absent or disabled costs a
     * single query and says nothing. The list is deliberately short: only plugins
     * that combine or cache whole pages, where a stale entry can reference assets
     * that no longer exist.
     *
     * @param   CMSApplicationInterface  $app  The application
     *
     * @return  void
     *
     * @since   10.5.0
     */
    private function warnAboutExternalCaches(CMSApplicationInterface $app): void
    {
        $known = [
            'jchoptimize'    => 'JCH Optimize',
            'litespeedcache' => 'LiteSpeed Cache',
            'cache'          => 'System - Page Cache',
        ];

        try {
            $db    = $this->dbo ?? Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('element'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('enabled') . ' = 1')
                ->whereIn($db->quoteName('element'), array_keys($known), ParameterType::STRING);
            $db->setQuery($query);

            // Deduplicate: the query filters on element but not folder, and a
            // suite like JCH Optimize registers several plugins under the same
            // element — which printed "JCH Optimize, JCH Optimize". Any
            // one of them being enabled is reason enough to warn, so collapsing
            // to distinct names is the right answer rather than filtering by
            // folder, whose names vary between releases.
            $found = array_values(array_unique(array_map(
                static fn (string $element): string => $known[$element] ?? $element,
                (array) $db->loadColumn()
            )));

            if ($found === []) {
                return;
            }

            $app->enqueueMessage(
                Text::sprintf(
                    'COM_PROCLAIM_CLEAR_EXTERNAL_CACHE',
                    implode(', ', $found)
                ),
                'warning'
            );
        } catch (\Throwable $e) {
            Log::add('Proclaim: external cache check skipped — ' . $e->getMessage(), Log::WARNING, 'com_proclaim');
        }
    }

    /**
     * Declare, or withdraw, com_proclaim's dependency on lib_cwmscripture.
     *
     * Joomla tracks no dependencies between extensions, so the library cannot
     * discover who relies on it. Registering means an administrator is stopped
     * from uninstalling the library out from under us, and the shared
     * #__bsms_bible_* tables are not dropped while we still read them.
     *
     * The library's own entry point does the work — autoloading, version
     * tolerance and error handling all live there, so this stays two lines. It is
     * not load-bearing either way: an unregistered consumer is still found by the
     * library's on-disk scan, and a stale row is pruned when the extension is
     * gone.
     *
     * @param   string  $action  'register' on install/update, 'unregister' on removal
     *
     * @return  void
     *
     * @since   10.4.1
     */
    private function scriptureConsumer(string $action): void
    {
        if (!is_file($helper = JPATH_LIBRARIES . '/cwmscripture/src/consumer.php')) {
            return;
        }

        $consumer = require $helper;

        // Not one dynamic call: unregister() takes no display name.
        if ($action === 'register') {
            $consumer->register('com_proclaim', 'component', name: 'Proclaim (com_proclaim)');

            return;
        }

        $consumer->unregister('com_proclaim', 'component');
    }

    /**
     * Drop all Proclaim database tables if the admin setting is enabled.
     *
     * Reads the drop_tables flag from #__bsms_admin. When enabled,
     * removes all component assets and drops tables using the uninstall SQL.
     *
     * @return void
     *
     * @since 10.3.0
     */
    private function dropTablesIfRequested(): void
    {
        try {
            // Check if the admin table exists
            if (!CwmdbHelper::tableExists('#__bsms_admin')) {
                return;
            }

            $query = $this->dbo->createQuery()
                ->select($this->dbo->quoteName('drop_tables'))
                ->from($this->dbo->quoteName('#__bsms_admin'))
                ->where($this->dbo->quoteName('id') . ' = 1');
            $this->dbo->setQuery($query);
            $dropTables = (int) $this->dbo->loadResult();

            if ($dropTables < 1) {
                return;
            }

            // ⚠️ Tables first, asset rows second, and the order is the whole
            // point. Either half can fail, but only one order fails
            // recoverably: dropped tables with stale #__assets rows left behind
            // is drift Cwmassets already knows how to sweep, while deleted
            // asset rows with the tables still present is a site whose
            // permissions are gone and whose content is still there.
            //
            // It ran the other way round until a missing DatabaseDriver import
            // made the second half throw, and an uninstall destroyed the
            // permissions without dropping a single table.
            $sqlFile = JPATH_ADMINISTRATOR . '/components/com_proclaim/sql/uninstall.mysql.utf8.sql';
            $buffer  = is_file($sqlFile) ? file_get_contents($sqlFile) : false;

            if ($buffer !== false) {
                foreach (DatabaseDriver::splitSql($buffer) as $singleQuery) {
                    $singleQuery = trim($singleQuery);

                    if ($singleQuery !== '' && $singleQuery[0] !== '#') {
                        try {
                            $this->dbo->setQuery($singleQuery);
                            $this->dbo->execute();
                        } catch (\Exception) {
                            // Continue dropping remaining tables
                        }
                    }
                }
            }

            // Remove component assets. Reached whether or not the uninstall SQL
            // was there to run, which the early returns this replaced did not
            // do — a missing file used to skip the asset cleanup entirely.
            $query = $this->dbo->createQuery()
                ->select($this->dbo->quoteName('id'))
                ->from($this->dbo->quoteName('#__assets'))
                ->where($this->dbo->quoteName('name') . ' = ' . $this->dbo->quote('com_proclaim'));
            $this->dbo->setQuery($query);
            $parentId = (int) $this->dbo->loadResult();

            if ($parentId > 0) {
                $query = $this->dbo->createQuery()
                    ->delete($this->dbo->quoteName('#__assets'))
                    ->where($this->dbo->quoteName('parent_id') . ' = ' . (int) $parentId)
                    ->where($this->dbo->quoteName('name') . ' != ' . $this->dbo->quote('root.1'));
                $this->dbo->setQuery($query);
                $this->dbo->execute();
            }

            // ⚠️ `com_proclaim%` would also match another extension that merely
            // starts with our name — com_proclaimtools and the like — and this
            // is an uninstall, so the match is a DELETE. Ours are exactly
            // `com_proclaim` and `com_proclaim.<section>[.<id>]`; every other
            // asset query in this codebase already uses the dotted form.
            //
            // andWhere() rather than a bracketed string: the query builder
            // groups the disjunction itself, so the SQL is the driver's to
            // emit rather than ours to assemble. ⚠️ It goes through
            // extendWhere(), which needs a WHERE to extend — the root.1 guard
            // has to be the call before it, not after.
            $query = $this->dbo->createQuery()
                ->delete($this->dbo->quoteName('#__assets'))
                // Kept even though the group below can no longer reach it.
                // Deleting the ACL root takes every extension's permissions
                // with it, and that guard should not depend on the predicate
                // beside it staying narrow.
                ->where($this->dbo->quoteName('name') . ' != ' . $this->dbo->quote('root.1'))
                ->andWhere(
                    [
                        $this->dbo->quoteName('name') . ' = ' . $this->dbo->quote('com_proclaim'),
                        $this->dbo->quoteName('name') . ' LIKE ' . $this->dbo->quote('com_proclaim.%'),
                    ],
                    'OR'
                );
            $this->dbo->setQuery($query);
            $this->dbo->execute();
        } catch (\Exception) {
            // If anything fails, don't block uninstall
        }
    }

    /**
     * Clean up post-install messages for the component.
     *
     * @return void
     *
     * @since 10.3.0
     */
    private function cleanupPostInstallMessages(): void
    {
        try {
            $query = $this->dbo->createQuery()
                ->delete($this->dbo->quoteName('#__postinstall_messages'))
                ->where($this->dbo->quoteName('language_extension') . ' = ' . $this->dbo->quote('com_proclaim'));
            $this->dbo->setQuery($query);
            $this->dbo->execute();
        } catch (\Exception) {
            // Don't block uninstall
        }
    }

    /**
     * Uninstalls extensions (modules, plugins) bundled with the main extension
     *
     * @return void
     *
     * @since 9.0.18
     */
    private function uninstallSubExtensions(): void
    {
        $this->status          = new stdClass();
        $this->status->modules = [];
        $this->status->plugins = [];

        // Libraries and the CWM Scripture plugins are managed by pkg_proclaim (Joomla package).
        // Joomla's package uninstaller handles their cleanup.

        // Modules uninstalling
        if (!empty(self::$installActionQueue['modules'])) {
            foreach (self::$installActionQueue['modules'] as $client => $modules) {
                if (!empty($modules)) {
                    $this->uninstallModules($client, $modules);
                }
            }
        }

        // Plugins uninstalling
        if (!empty(self::$installActionQueue['plugins'])) {
            foreach (self::$installActionQueue['plugins'] as $group => $plugins) {
                if (!empty($plugins)) {
                    $this->uninstallPlugins($group, $plugins);
                }
            }
        }
    }

    /**
     * Uninstall modules for a specific client
     *
     * @param   string  $client   Client (site/admin)
     * @param   array   $modules  List of modules
     *
     * @return void
     * @since 10.1.0
     */
    private function uninstallModules(string $client, array $modules): void
    {
        foreach ($modules as $module => $modulePreferences) {
            $element = 'mod_' . $module;
            $id      = $this->getExtensionId('module', $element);

            if ($id) {
                $installer = new Installer();
                $installer->setDatabase($this->dbo);

                // pkg_proclaim declares <blockChildUninstall>, which makes
                // Access's guard refuse any removal of a package child that is
                // not itself part of a package teardown:
                //
                //   package_id && !isPackageUninstall() && !canUninstallPackageChild()
                //
                // That protection is for administrators picking off a single
                // module; this IS the teardown, so say so. Without it every call
                // here returned false with
                // JLIB_INSTALLER_ERROR_CANNOT_UNINSTALL_CHILD_OF_PACKAGE and the
                // rows leaked.
                $installer->setPackageUninstall(true);

                $result = $installer->uninstall('module', $id);

                $this->status->modules[] = [
                    'name'   => $element,
                    'client' => $client,
                    'result' => $result,
                ];
            }
        }
    }

    /**
     * Uninstall plugins for a specific group
     *
     * @param   string  $group    Plugin group
     * @param   array   $plugins  List of plugins
     *
     * @return void
     * @since 10.1.0
     */
    private function uninstallPlugins(string $group, array $plugins): void
    {
        foreach ($plugins as $plugin => $published) {
            $id = $this->getExtensionId('plugin', $plugin, $group);

            if ($id) {
                $installer = new Installer();
                $installer->setDatabase($this->dbo);

                // See uninstallModules() — same guard, same reason.
                $installer->setPackageUninstall(true);

                $result = $installer->uninstall('plugin', $id);

                $this->status->plugins[] = [
                    'name'   => 'plg_' . $plugin,
                    'group'  => $group,
                    'result' => $result,
                ];
            }
        }
    }

    /**
     * Get extension ID
     *
     * @param   string       $type     Extension type
     * @param   string       $element  Extension element
     * @param   string|null  $folder   Extension folder (optional)
     *
     * @return int|null
     * @since 10.1.0
     */
    private function getExtensionId(string $type, string $element, ?string $folder = null): ?int
    {
        $query = $this->dbo->createQuery()
            ->select($this->dbo->qn('extension_id'))
            ->from($this->dbo->qn('#__extensions'))
            ->where($this->dbo->qn('element') . ' = ' . $this->dbo->q($element))
            ->where($this->dbo->qn('type') . ' = ' . $this->dbo->q($type));

        if ($folder) {
            $query->where($this->dbo->qn('folder') . ' = ' . $this->dbo->q($folder));
        }

        $this->dbo->setQuery($query);
        $result = $this->dbo->loadResult();

        return $result ? (int) $result : null;
    }

    /**
     * Render Post Uninstalling
     *
     * @param   stdClass  $status  Object of things to uninstall
     *
     * @return void
     *
     * @since 1.7.0
     */
    private function renderPostUninstallation(stdClass $status): void
    {
        $rows = 0;
        echo '<h2>' . Text::_('JBS_INS_UNINSTALL') . '</h2>
		<table class="adminlist">
			<thead>
			<tr>
				<th class="title" colspan="2">' . Text::_('JBS_INS_EXTENSION') . '</th>
				<th >' . Text::_('JBS_INS_STATUS') . '</th>
			</tr>
			</thead>
			<tfoot>
			<tr>
				<td colspan="3"></td>
			</tr>
			</tfoot>
			<tbody>
			<tr class="row0">
				<td class="key" colspan="2">' . Text::_('JBS_CMN_COM_PROCLAIM') . '</td>
				<td><strong style="color: green;">' . Text::_('JBS_INS_REMOVED') . '</strong></td>
			</tr>';

        if (!empty($status->modules)) {
            ?>
                <tr>
                    <th><?php
                    echo Text::_('JBS_INS_MODULE'); ?></th>
                    <th><?php
                    echo Text::_('JBS_INS_CLIENT'); ?></th>
                    <th></th>
                </tr>
                <?php
                foreach ($status->modules as $module) {
                    ?>
                    <tr class="row<?php
                    echo $rows++; ?>">
                        <td class="key"><?php
                            echo $module['name']; ?></td>
                        <td class="key"><?php
                            echo ucfirst($module['client']); ?></td>
                        <td>
                            <strong style="color: <?php
                            echo '' . ($module['result'] ? 'green' : 'red'); ?>">
                                <?php
                                echo ' ' . ($module['result'] ? Text::_('JBS_INS_REMOVED') : Text::_(
                                    'JBS_INS_NOT_REMOVED'
                                ));
                    ?>
                            </strong>
                        </td>
                    </tr>
                    <?php
                }
        }//end if
        ?>
        <?php
        if (!empty($status->plugins)) {
            ?>
                <tr>
                    <th><?php
                    echo Text::_('Plugin'); ?></th>
                    <th><?php
                    echo Text::_('Group'); ?></th>
                    <th></th>
                </tr>
                <?php
                foreach ($status->plugins as $plugin) {
                    ?>
                    <tr class="row<?php
                    echo $rows++; ?>">
                        <td class="key"><?php
                            echo ucfirst($plugin['name']); ?></td>
                        <td class="key"><?php
                            echo ucfirst($plugin['group']); ?></td>
                        <td><strong style="color: <?php
                            echo '' . ($plugin['result'] ? 'green' : 'red'); ?>;">
                                <?php
                                echo '' . ($plugin['result'] ? Text::_('JBS_INS_REMOVED') : Text::_(
                                    'JBS_INS_NOT_REMOVED'
                                ));
                    ?>
                            </strong>
                        </td>
                    </tr>
                    <?php
                }
        }//end if

        echo '</tbody></table>';
    }

    /**
     * Warn when the installed scripture library is older than this release expects.
     *
     * The component degrades rather than breaks — Cwmshowscripture checks for
     * `getPassageFor()` before using it — so this reports rather than blocks.
     * Blocking would strand a site on the old version with no path forward, and
     * the usual cause is transient: pkg_proclaim installs the library in the
     * same package, so by postflight it is normally already current.
     *
     * Everything here is guarded by class_exists()/method_exists() because the
     * whole point is that the library on disk may be older than the one this
     * code was written against — including too old to have LibraryVersion.
     *
     * @return  void
     *
     * @since  10.5.8
     */
    private function checkScriptureLibraryVersion(): void
    {
        $minimum = '1.1.13';
        $class   = 'CWM\\Library\\Scripture\\LibraryVersion';

        // Too old to report its own version. The presence check in preflight has
        // already run, so the library exists; it simply predates LibraryVersion.
        $satisfied = class_exists($class)
            && method_exists($class, 'satisfies')
            && $class::satisfies($minimum);

        if ($satisfied) {
            return;
        }

        $installed = class_exists($class) && \defined($class . '::VERSION')
            ? $class::VERSION
            : 'unknown';

        $msg = \sprintf(
            'Proclaim: the installed scripture library is %s, older than the %s this release expects. '
            . 'Scripture still displays, using the previous lookup path. Update pkg_cwmscripture '
            . 'to get the faster and more reliable one.',
            $installed,
            $minimum
        );

        try {
            Factory::getApplication()->enqueueMessage($msg, 'warning');
        } catch (\Throwable) {
            // CLI install: no application to enqueue against.
        }
    }

    /**
     * Delete the files and folders this build no longer ships.
     *
     * ⚠️ Until now nothing called removeFiles(). The lists were populated
     * release after release and consumed in exactly one place — the 9.x
     * com_biblestudy branch, which overwrites both first — so every path in
     * them is still sitting on upgraded sites. Wiring this up is what makes
     * them take effect, which is why the lists were audited against the
     * shipped tree before it was: `/media/com_proclaim/backup` was on the
     * folder list while proclaim.xml ships it, and it holds the .htaccess and
     * web.config that keep backups off the web.
     *
     * ⚠️ Update only. A fresh install has nothing to clean, and postflight
     * also runs on uninstall — where deleting anything is the adapter's job,
     * not ours.
     *
     * @return  string  What was removed, for the install log
     *
     * @since   10.6.0
     */
    private function removeObsoleteFiles(): string
    {
        // Only paths whose name matches exactly, case included. Several entries
        // differ from a current path only by case (CWMSermons, Cwmsermons), and
        // on a case-insensitive filesystem (macOS, Windows) is_dir() answers yes
        // for the current folder, which removeFiles() then deleted.
        $this->deleteFiles   = array_values(array_filter($this->deleteFiles, fn (string $path): bool => $this->existsWithExactCase($path)));
        $this->deleteFolders = array_values(array_filter($this->deleteFolders, fn (string $path): bool => $this->existsWithExactCase($path)));

        $present = 0;

        foreach ($this->deleteFiles as $file) {
            if (is_file(JPATH_ROOT . $file)) {
                $present++;
            }
        }

        foreach ($this->deleteFolders as $folder) {
            if (is_dir(JPATH_ROOT . $folder)) {
                $present++;
            }
        }

        if ($present === 0) {
            return 'nothing to remove';
        }

        $this->removeFiles();

        $left = 0;

        foreach ($this->deleteFiles as $file) {
            if (is_file(JPATH_ROOT . $file)) {
                $left++;
            }
        }

        foreach ($this->deleteFolders as $folder) {
            if (is_dir(JPATH_ROOT . $folder)) {
                $left++;
            }
        }

        // Counted rather than trusted: removeFiles() reports a failure by
        // echoing, which the installer captures and nobody reads.
        return $left === 0
            ? $present . ' obsolete path(s) removed'
            : ($present - $left) . ' of ' . $present . ' removed, ' . $left . ' could not be deleted';
    }

    /**
     * Whether a path under the site root exists with exactly this spelling,
     * every segment compared case-sensitively against its directory listing.
     *
     * @param   string  $relative  Path from the site root, with a leading slash.
     *
     * @return  bool  True only when each segment is on disk as written
     *
     * @since   10.7.17
     */
    private function existsWithExactCase(string $relative): bool
    {
        $dir = rtrim(JPATH_ROOT, '/');

        foreach (array_filter(explode('/', $relative), static fn (string $part): bool => $part !== '') as $part) {
            $entries = @scandir($dir);

            if ($entries === false || !\in_array($part, $entries, true)) {
                return false;
            }

            $dir .= '/' . $part;
        }

        return true;
    }

    /**
     * Make Proclaim's administrator classes loadable for the rest of postflight
     *
     * Joomla adds a new extension's namespace to its autoload map only after
     * the install has finished. On a site that has never had Proclaim, the
     * postflight steps could not load the component's own classes until this
     * registers them, as preflight does for the scripture library. An update
     * already has them in the map, so nothing is registered twice.
     *
     * @return  void
     *
     * @since   10.7.4
     */
    private function registerComponentNamespace(): void
    {
        $src = JPATH_ADMINISTRATOR . '/components/com_proclaim/src';

        if (!class_exists(CwmdbHelper::class) && is_dir($src)) {
            \JLoader::registerNamespace('CWM\\Component\\Proclaim\\Administrator', $src);
        }
    }

    /**
     * Post Flight
     *
     * @param   string            $type    The type of change (install, update, or discover_install, not uninstall)
     * @param   ComponentAdapter  $parent  The class calling this method
     *
     * @return void
     *
     * @throws Exception
     * @since 1.5
     */
    public function postflight(string $type, ComponentAdapter $parent): void
    {
        // ⚠️ Everything between preflight and here is Joomla's, not ours:
        // unpacking the archive, copying the files, replaying the schema. The
        // database side of postflight measures under a tenth of a second on a
        // site of a few thousand rows, so when an update takes a minute, this
        // gap is the first place to look.
        //
        // ⚠️ It does NOT include downloading the package. Joomla fetches that
        // from the update server before any of this code exists, so a slow
        // download shows up in neither number and has to be timed separately.
        $beforeUs = microtime(true) - $this->startedAt;

        $this->logInstall(\sprintf(
            'postflight: %.2fs elapsed since preflight (unpack, file copy, schema) — download NOT included',
            $beforeUs
        ));

        $postflightStarted = microtime(true);

        // Joomla calls postflight on UNINSTALL too — InstallerAdapter::uninstall()
        // runs triggerManifestScript('postflight') after removing the extension
        // (InstallerAdapter.php:1249). Everything below this guard is install-time
        // work, and it was all running on the way out:
        //
        //   - installSubExtensions() reinstalling the modules and plugins that
        //     uninstallSubExtensions() had just removed
        //   - renderPostInstallation() showing the "installation complete" page
        //   - scriptureConsumer('register') putting the consumer row straight
        //     back after uninstall() had removed it
        //
        // Most of it failed quietly because removeExtensionFiles() has already
        // taken the source away by then, which is why only the row — a plain DB
        // write needing no files — survived visibly. lib_cwmscripture's own
        // script has carried this guard from the start; the component never did.
        //
        // Caches are still cleared below: that is worth doing on the way out.
        if ($type === 'uninstall') {
            $this->clearCaches();

            return;
        }

        $this->registerComponentNamespace();

        $this->task('Scripture library check', fn () => $this->checkScriptureLibraryVersion());

        // Rename old folders before deletion (must happen before removeFiles is called)
        if ($type === 'update') {
            $this->task('Rename legacy folders', fn () => $this->renameLegacyFolders());
            $this->task('Remove obsolete files', fn () => $this->removeObsoleteFiles());

            // 10.7.x releases up to 10.7.12 shipped a development site's seed
            // backup, which sites then offered to restore. Before the rename,
            // so it isn't renamed only to be deleted.
            $this->task('Shipped seed backup', static fn () => Cwmbackup::removeShippedSeedBackups(
                JPATH_SITE . '/media/com_proclaim/backup'
            ));

            // Backups were named from the site name, date and version alone,
            // which can be guessed, in folders some servers serve.
            $this->task('Backup names', static fn () => Cwmbackup::renameGuessableBackups(
                JPATH_SITE . '/media/com_proclaim/backup',
                (string) Factory::getApplication()->get('tmp_path')
            ));
        }

        // After the migration SQL has added uq_study_topic, retire the index it
        // replaces. No-op on a fresh install, where install.sql never creates it.
        $this->task('Study topic index', fn () => $this->dropRedundantStudyTopicIndex());

        // The analytics aggregate key cannot be reworked in SQL at all; this is
        // where it is brought to its intended columns. No-op when already correct.
        $this->task('Analytics index', fn () => $this->reconcileAnalyticsAggregateIndex());
        $this->task('Upload media types', fn () => $this->normaliseUploadMediaTypes());
        $this->task('JW Player cleanup', fn () => $this->migrateJwplayerParams());
        $this->task('Wizard-sample manifest backfill', fn () => $this->backfillWizardSampleManifest());

        // One alias per message and per series, then the unique index that keeps
        // it so. Not a gated step, and on install too: a reinstall over tables an
        // uninstall kept skips their CREATE TABLE, and a restored older backup
        // has no index either. No-op once the index exists.
        $this->task('Unique aliases', fn () => $this->ensureUniqueAliases());

        // Seeded on update as well as install: access.xml can gain a section in
        // any release, and a section with no asset is a permission the UI can
        // offer but nothing can store.
        $this->task('Section assets', fn () => $this->seedSectionAssets());

        // Install subExtensions
        $this->task('Sub-extensions', fn () => $this->installSubExtensions($parent));

        // Copy language files to the system folder
        $this->task('Language files', fn () => $this->copyLanguageFiles());

        // Show the post-installation page
        $this->task('Post-install page', fn () => $this->renderPostInstallation($this->status));

        //Remove old com_biblestudy menu items on the admin side
        $this->task('Legacy menu removal', fn () => $this->removeBibleStudyVersion());

        // Declare our dependency on lib_cwmscripture so its uninstall guard and
        // shared-table cleanup can see us
        $this->task('Scripture consumer', fn () => $this->scriptureConsumer('register'));

        // Stale caches survive an update and can serve markup that references
        // assets this update replaced — see the method for what happened on a
        // live site.
        $this->task('Clear caches', fn () => $this->clearCaches());

        if ($type === 'install' || $type === 'update') {
            $this->task('Guided tours', static function () {
                // This is a fresh install. Register for the guided tour directly.
                try {
                    $helperPath = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Helper/CwmguidedtourHelper.php';

                    if (file_exists($helperPath)) {
                        require_once $helperPath;
                        $tourHelper = new CwmguidedtourHelper();

                        $tours      = $tourHelper->registerGuidedTours();
                        $messages   = $tourHelper->registerPostInstallMessages();

                        if ($tours > 0) {
                            Factory::getApplication()->enqueueMessage($tours . ' guided tour(s) have been installed.', 'message');
                        } else {
                            Factory::getApplication()->enqueueMessage('No new guided tours were installed.', 'notice');
                        }

                        if ($messages > 0) {
                            Factory::getApplication()->enqueueMessage($messages . ' post-installation message(s) have been installed.', 'message');
                        }
                    } else {
                        Factory::getApplication()->enqueueMessage('Guided tour helper file not found.', 'warning');
                    }
                } catch (\Exception $e) {
                    Factory::getApplication()->enqueueMessage('Failed to register guided tour: ' . $e->getMessage(), 'error');
                }
            });
        }

        // ⚠️ The scripture migration is the one that also runs on a fresh install.
        // install.mysql.utf8.sql seeds the sample study with legacy flat columns
        // and no junction row, so an install that skipped this shipped a study
        // whose reference the junction never knew about.
        $this->task('Scripture references', static function () use ($type) {
            try {
                $migrationPath = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Lib/CwmscriptureMigration.php';

                if (file_exists($migrationPath)) {
                    require_once $migrationPath;
                    // These helpers moved to lib_cwmscripture in 10.3.0 and the
                    // migration autoloads the library class via the namespace
                    // registered in preflight(). Only require a legacy in-component
                    // copy if one is still present — a bare require_once of the
                    // (now missing) file is a fatal that the catch below can't trap.
                    $helperDir = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Helper/';

                    foreach (['ScriptureReference.php', 'CwmscriptureHelper.php'] as $legacyHelper) {
                        if (is_file($helperDir . $legacyHelper)) {
                            require_once $helperDir . $legacyHelper;
                        }
                    }

                    $migrated = CwmscriptureMigration::migrate();

                    if ($migrated > 0 && $type === 'update') {
                        Factory::getApplication()->enqueueMessage(
                            $migrated . ' study scripture reference(s) migrated to new format.',
                            'message'
                        );
                    }
                }
            } catch (\Exception $e) {
                Factory::getApplication()->enqueueMessage(
                    'Scripture migration notice: ' . $e->getMessage(),
                    'warning'
                );
            }
        });

        // ⚠️ Runs on install as well as update, and that is the point. A site
        // coming from 9.x has the flat columns full and no junction, and takes
        // the install route, so nothing in sql/updates ever replays for it.
        $this->task('Retire legacy columns', static function () {
            try {
                $migrationPath = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Lib/CwmscriptureMigration.php';

                if (file_exists($migrationPath)) {
                    require_once $migrationPath;

                    $moved = CwmscriptureMigration::retireLegacyColumns();
                    $moved += CwmmigrationHelper::retireLegacyTeacherColumn();

                    if ($moved > 0) {
                        Factory::getApplication()->enqueueMessage(
                            $moved . ' scripture reference(s) moved out of the legacy columns.',
                            'message'
                        );
                    }
                }
            } catch (\Exception $e) {
                Factory::getApplication()->enqueueMessage(
                    'Could not retire the legacy scripture columns: ' . $e->getMessage(),
                    'warning'
                );
            }
        });

        // The remaining legacy data migrations run on UPGRADES only. A fresh
        // install's SQL already creates the current schema, so there is nothing
        // to migrate — running these against freshly seeded default rows only
        // produces spurious warnings (e.g. the podcast-link "could not be
        // matched" notice).
        // ⚠️ Each of these is gated on the version being upgraded FROM. A
        // migration that shipped in 10.1.0 has nothing to do on a site already
        // past 10.1.0, but none of them could tell — they loaded whole tables to
        // find out, on every update, forever. Nine of them made a routine update
        // take minutes on a site with real content.
        if ($type === 'update') {
            // Legacy image paths in mediafile params (images/biblestudy/ -> media/com_proclaim/images/)
            $this->step('Media file paths', '10.1.0', static function () {
                CwmmigrationHelper::fixMediafileLegacyPaths();
            });

            // studyimage param values to the thumbnailm column
            $this->step('Study images', '10.1.0', function () {
                $this->migrateStudyImageParams();
            });

            // Vestigial text/pdf columns on the templates table. Done in PHP
            // because ALTER TABLE DROP COLUMN is not idempotent.
            $this->step('Template columns', '10.3.2', function () {
                $this->dropLegacyTemplateColumns();
            });

            // The 'easy' starter template and the two orphaned fluid layouts,
            // which were swept into the package rather than authored as layouts.
            // Gated on 10.6.0, the version this actually ships in. 10.5.11 was
            // developed but never released — its work went out as 10.6.0 — so a
            // gate naming it would be describing a version no site can be on.
            // Behaviourally the same either way: nothing is between the two.
            $this->step('Stray layouts', '10.6.0', function () {
                return $this->removeStrayTemplateLayouts();
            });

            // pre-10.1 / pre-10.0 orphaned tables, which linger on sites upgraded
            // across several major versions — Joomla skips already-applied
            // migrations on a jump upgrade, so the per-version DROPs never ran.
            $this->step('Orphaned tables', '10.1.0', function () {
                $this->dropLegacyTables();
            });

            // Alternate link data into platform_links JSON
            $this->step('Podcast alternate links', '10.1.0', function () {
                $this->migratePodcastAlternateLinks();
            });

            // Retire the alternate-link columns now platform_links has carried
            // them. Carry any straggler first (idempotent), then drop --
            // the drop cannot go in update SQL because that runs before this and
            // would remove the columns before the carry could read them.
            $this->step('Retire podcast alt links', '11.0.0', function () {
                $this->migratePodcastAlternateLinks();
                $this->dropPodcastAlternateColumns();
            });

            // Legacy image field into podcastimage, where podcastimage is empty
            $this->step('Podcast images', '10.1.0', function () {
                $this->migratePodcastImageField();
            });

            // Legacy podcastlink URLs matched to Joomla menu item IDs. This is the
            // one that reported "N podcast link(s) could not be matched" on every
            // update, about rows it had already declined to match before.
            $this->step('Podcast menu links', '10.3.0', function () {
                $this->migratePodcastLinkToMenuItem();
            });

            // Scripture settings from component params to plugin params
            $this->step('Scripture settings', '10.5.8', function () {
                $this->migrateScriptureParamsToPlugin();
            });
        }

        if ($type === 'install' || $type === 'update') {
            // Ensure all Proclaim tables have primary keys.
            // Sites upgraded from v7/v8/v9 may lack PKs because the original
            // CREATE TABLE IF NOT EXISTS skipped existing tables.  We check
            // information_schema first so this is safe on fresh installs where
            // the install SQL already created the PKs.
            $this->ensurePrimaryKeys();

            // Set helpURL for wiki-based help if not already configured
            try {
                $db     = Factory::getContainer()->get(DatabaseInterface::class);
                $query  = $db->createQuery()
                    ->select($db->quoteName('params'))
                    ->from($db->quoteName('#__extensions'))
                    ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
                    ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
                $params = new \Joomla\Registry\Registry($db->setQuery($query)->loadResult() ?: '{}');

                if (empty($params->get('helpURL'))) {
                    $params->set('helpURL', 'https://github.com/Joomla-Bible-Study/Proclaim/wiki/Help-{keyref}');
                    $update = $db->createQuery()
                        ->update($db->quoteName('#__extensions'))
                        ->set($db->quoteName('params') . ' = ' . $db->quote($params->toString()))
                        ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
                        ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
                    $db->setQuery($update)->execute();
                }
            } catch (\Exception) {
                // Non-critical — help will fall back to default behavior
            }
        }
        // Detect 9.x legacy schema. This release has no 9.x upgrade path: the
        // same advice as the system plugin's COM_PROCLAIM_UPGRADE_9X_UNSUPPORTED.
        if ($type === 'install') {
            try {
                $db        = Factory::getContainer()->get(DatabaseInterface::class);
                $prefix    = $db->getPrefix();
                $tableList = $db->getTableList();

                if (
                    \in_array($prefix . 'bsms_version', $tableList, true)
                    || \in_array($prefix . 'bsms_schemaversion', $tableList, true)
                ) {
                    Factory::getApplication()->enqueueMessage(
                        'Proclaim 9.x data has been detected in your database. This version cannot migrate it. '
                        . 'Install Proclaim ' . self::MINIMUM_UPGRADE_SOURCE . ' or later first to complete the '
                        . 'migration, then update again.',
                        'warning'
                    );
                }
            } catch (\Exception) {
                // Silently ignore detection failures during install
            }
        }

        // Last of the tasks, so a slow mail server holds up none of the others.
        $this->task('Alias rename email', fn () => $this->emailAliasRenames());

        // ⚠️ The leading "N step(s) in Ns" is parsed by build/verify-install-log.php,
        // which cross-checks it against the per-step lines. Keep it at the front.
        $this->logInstall(\sprintf(
            'postflight: %d step(s) in %.3fs, %d task(s) in %.2fs; postflight total %.2fs; whole install %.2fs',
            \count($this->stepLog),
            array_sum(array_column($this->stepLog, 'secs')),
            \count($this->taskLog),
            array_sum(array_column($this->taskLog, 'secs')),
            microtime(true) - $postflightStarted,
            microtime(true) - $this->startedAt
        ));

        $this->reportMigrations();

        // For updates, we use the migration process
        $parent->getParent()->setRedirectURL(
            'index.php?option=com_proclaim&view=cwminstall&task=cwminstall.browse&scanstate=start&' .
            Session::getFormToken() . '=1'
        );
    }

    /**
     * Installs extensions (modules, plugins) bundled with the main extension
     *
     * @param   InstallerAdapter  $parent  The class calling this method
     *
     * @return void
     *
     * @since 1.7.0
     */
    private function installSubExtensions(InstallerAdapter $parent): void
    {
        $src                     = $parent->getParent()->getPath('source');
        $this->status            = new stdClass();
        $this->status->modules   = [];
        $this->status->plugins   = [];

        // Libraries and the CWM Scripture plugins are installed by pkg_proclaim (Joomla package installer).

        // Modules installation
        if (!empty(self::$installActionQueue['modules'])) {
            foreach (self::$installActionQueue['modules'] as $client => $modules) {
                if (!empty($modules)) {
                    $this->installModules($client, $modules, $src, $parent->route === 'install');
                }
            }
        }

        // Plugin's installation
        if (!empty(self::$installActionQueue['plugins'])) {
            foreach (self::$installActionQueue['plugins'] as $group => $plugins) {
                if (!empty($plugins)) {
                    $this->installPlugins($group, $plugins, $src);
                }
            }
        }
    }

    /**
     * Copy language files to the system folder
     *
     * @return void
     * @since 10.1.0
     */
    private function copyLanguageFiles(): void
    {
        $src  = JPATH_ADMINISTRATOR . '/components/com_proclaim/language';
        $dest = JPATH_ADMINISTRATOR . '/language';

        if (!is_dir($src)) {
            Log::add('Language source folder not found: ' . $src, Log::WARNING, 'com_proclaim');
            return;
        }

        $folders = Folder::folders($src);

        if (empty($folders)) {
            Log::add('No language folders found in: ' . $src, Log::WARNING, 'com_proclaim');
            return;
        }

        foreach ($folders as $folder) {
            $targetDir = $dest . '/' . $folder;

            if (!is_dir($targetDir)) {
                Folder::create($targetDir);
            }

            $files = Folder::files($src . '/' . $folder);
            foreach ($files as $file) {
                $srcFile  = $src . '/' . $folder . '/' . $file;
                $destFile = $targetDir . '/' . $file;

                try {
                    if (File::copy($srcFile, $destFile)) {
                        Log::add('Copied language file: ' . $file, Log::INFO, 'com_proclaim');
                    } else {
                        Log::add('Failed to copy language file: ' . $file, Log::WARNING, 'com_proclaim');
                    }
                } catch (\Exception $e) {
                    Log::add('Exception copying language file: ' . $file . ' - ' . $e->getMessage(), Log::ERROR, 'com_proclaim');
                }
            }
        }
    }

    /**
     * Install modules for a specific client
     *
     * @param   string  $client        Client (site/admin)
     * @param   array   $modules       List of modules
     * @param   string  $src           Source path
     * @param   bool    $isNewInstall  True if new install
     *
     * @return void
     * @since 10.1.0
     */
    private function installModules(string $client, array $modules, string $src, bool $isNewInstall): void
    {
        $client = $client ?: 'site';

        foreach ($modules as $module => $preferences) {
            $path = $this->findExtensionPath($src, 'module', $client, $module);

            if ($path === null) {
                continue;
            }

            $installer = new Installer();
            $installer->setDatabase($this->dbo);
            $result = $installer->install($path);

            $this->status->modules[] = [
                'name'   => 'mod_' . $module,
                'client' => $client,
                'result' => $result,
            ];

            if ($result) {
                $this->configureModule($module, $client, $preferences, $isNewInstall);
            }
        }
    }

    /**
     * Configure a module after installation
     *
     * @param   string  $module        Module name
     * @param   string  $client        Client
     * @param   array   $preferences   Preferences
     * @param   bool    $isNewInstall  True on first install, false on update
     *
     * @return void
     * @since 10.1.0
     */
    private function configureModule(string $module, string $client, array $preferences, bool $isNewInstall = true): void
    {
        [$position, $published] = (array) $preferences;
        $element                = 'mod_' . $module;

        // On upgrade, leave user-placed instances alone. The legacy flow
        // UPDATE-matched by `module` only (no client_id, no id filter),
        // which reset position='' and published=0 on every existing instance
        // the admin had configured. Only run the bootstrap config on fresh
        // install.
        if (!$isNewInstall) {
            // Exception: proclaimicon has a params payload we want to seed
            // the first time the user upgrades from a version that didn't
            // ship default params. Skip if params are already populated.
            if ($module !== 'proclaimicon') {
                return;
            }

            $check = $this->dbo->createQuery()
                ->select($this->dbo->qn('params'))
                ->from($this->dbo->qn('#__modules'))
                ->where($this->dbo->qn('module') . ' = ' . $this->dbo->q($element));
            $this->dbo->setQuery($check);
            $existing = (string) $this->dbo->loadResult();

            if ($existing !== '' && $existing !== '{}') {
                return;
            }
        }

        $query = $this->dbo->createQuery()
            ->update($this->dbo->qn('#__modules'))
            ->set($this->dbo->qn('position') . ' = ' . $this->dbo->q($position))
            ->where($this->dbo->qn('module') . ' = ' . $this->dbo->q($element));

        if ($published !== null) {
            $query->set($this->dbo->qn('published') . ' = ' . (int) $published);
        }

        if ($module === 'proclaimicon') {
            $params = '{"context":"mod_proclaimicon","header_icon":"fas fa-bible","show_messages":"1","show_mediafiles":"0","show_teachers":"1","show_series":"0","show_messagetypes":"0","show_locations":"0","show_topics":"0","show_comments":"0","show_servers":"0","show_podcasts":"0","show_templates":"0","show_templatecode":"0","show_admin":"0","module_tag":"div","bootstrap_size":"0","header_tag":"h3","header_class":"","style":"0"}';
            $query->set($this->dbo->qn('params') . ' = ' . $this->dbo->q($params));
        }

        $this->dbo->setQuery($query);
        $this->dbo->execute();

        if ($client === 'admin') {
            $this->reorderAdminModule($position, $element);
        }

        $this->assignModuleToAllPages($element);
    }

    /**
     * Reorder admin module
     *
     * @param   string  $position  Module position
     * @param   string  $element   Module element
     *
     * @return void
     * @since 10.1.0
     */
    private function reorderAdminModule(string $position, string $element): void
    {
        $query = $this->dbo->createQuery()
            ->select('MAX(' . $this->dbo->qn('ordering') . ')')
            ->from($this->dbo->qn('#__modules'))
            ->where($this->dbo->qn('position') . '=' . $this->dbo->q($position));
        $this->dbo->setQuery($query);
        $maxOrder = (int) $this->dbo->loadResult();

        $query = $this->dbo->createQuery()
            ->update($this->dbo->qn('#__modules'))
            ->set($this->dbo->qn('ordering') . ' = ' . ($maxOrder + 1))
            ->where($this->dbo->qn('module') . ' = ' . $this->dbo->q($element));
        $this->dbo->setQuery($query);
        $this->dbo->execute();
    }

    /**
     * Assign module to all pages
     *
     * @param   string  $element  Module element
     *
     * @return void
     * @since 10.1.0
     */
    private function assignModuleToAllPages(string $element): void
    {
        $query = $this->dbo->createQuery()
            ->select('id')
            ->from($this->dbo->qn('#__modules'))
            ->where($this->dbo->qn('module') . ' = ' . $this->dbo->q($element));
        $this->dbo->setQuery($query);
        $moduleId = (int) $this->dbo->loadResult();

        if ($moduleId) {
            $query = $this->dbo->createQuery()
                ->select('COUNT(*)')
                ->from($this->dbo->qn('#__modules_menu'))
                ->where($this->dbo->qn('moduleid') . ' = ' . $moduleId);
            $this->dbo->setQuery($query);

            if (!$this->dbo->loadResult()) {
                $obj = (object) ['moduleid' => $moduleId, 'menuid' => 0];
                $this->dbo->insertObject('#__modules_menu', $obj);
            }
        }
    }

    /**
     * Install plugins for a specific group
     *
     * @param   string  $group    Plugin group
     * @param   array   $plugins  List of plugins
     * @param   string  $src      Source path
     *
     * @return void
     * @since 10.1.0
     */
    private function installPlugins(string $group, array $plugins, string $src): void
    {
        foreach ($plugins as $plugin => $published) {
            $path = $this->findExtensionPath($src, 'plugin', $group, $plugin);

            if ($path === null) {
                continue;
            }

            // Check if already installed
            $query = $this->dbo->createQuery()
                ->select('COUNT(*)')
                ->from($this->dbo->qn('#__extensions'))
                ->where($this->dbo->qn('element') . ' = ' . $this->dbo->q($plugin))
                ->where($this->dbo->qn('folder') . ' = ' . $this->dbo->q($group));
            $this->dbo->setQuery($query);
            $isInstalled = (bool) $this->dbo->loadResult();

            $installer = new Installer();
            $installer->setDatabase($this->dbo);
            $result = $installer->install($path);

            $this->status->plugins[] = [
                'name'   => 'plg_' . $plugin,
                'group'  => $group,
                'result' => $result,
            ];

            // The system plugin is required infrastructure (PHP-version guard,
            // auto-install helpers) and must never be left disabled. Ensure it is
            // enabled on install AND update. Optional plugins (finder, schemaorg,
            // task) are only enabled on first install, so an intentional disable
            // by the site admin is preserved across updates.
            $isSystemPlugin = ($group === 'system' && $plugin === 'proclaim');

            if (($published && !$isInstalled) || $isSystemPlugin) {
                $query = $this->dbo->createQuery()
                    ->update($this->dbo->qn('#__extensions'))
                    ->set($this->dbo->qn('enabled') . ' = 1')
                    ->where($this->dbo->qn('element') . ' = ' . $this->dbo->q($plugin))
                    ->where($this->dbo->qn('folder') . ' = ' . $this->dbo->q($group));
                $this->dbo->setQuery($query);
                $this->dbo->execute();
            }
        }
    }

    /**
     * Renders the post-installation message
     *
     * @param   stdClass  $status  Object of things to install
     *
     * @return void
     * @since  1.7.0
     */
    private function renderPostInstallation(stdClass $status): void
    {
        try {
            $language = Factory::getApplication()->getLanguage();
            $language->load('com_proclaim', JPATH_ADMINISTRATOR . '/components/com_proclaim', 'en-GB', true);
            $language->load('com_proclaim', JPATH_ADMINISTRATOR . '/components/com_proclaim', null, true);
        } catch (Exception) {
            return;
        }

        echo '<img src="../media/com_proclaim/images/proclaim.jpg" width="48" height="48"
             alt="Proclaim"/>

        <h2>Welcome to CWM Proclaim System</h2>

        <table class="adminlist table" style="width: 300px;">
            <thead>
            <tr>
                <th class="title">Extension</th>
                <th class="title">Client</th>
                <th class="title">' . Text::_('JBS_INS_STATUS') . '</th>
            </tr>
            </thead>
            <tfoot>
            <tr>
                <td colspan="3"></td>
            </tr>
            </tfoot>
            <tbody>
            <tr>
                <td class="key">' . Text::_('JBS_CMN_com_proclaim') . '</td>
                <td class="key">Site</td>
                <td><strong style="color: green;">' . Text::_('JBS_INS_INSTALLED') . '</strong></td>
            </tr>';

        if (!empty($status->modules)) {
            echo "<tr>
                <th>Module</th>
                <th>Client</th>
                <th><?php echo Text::_('JBS_INS_STATUS'); ?></th>
            </tr>";

            foreach ($status->modules as $module) {
                echo '<tr>';
                echo '<td class="key">' . $module['name'] . '</td>';
                echo '<td class="key">' . ucfirst($module['client']) . '</td>';
                echo '<td class="key">';
                echo '<strong style="color: ' . ($module['result'] ? 'green' : 'red') . ';">';
                echo ' ' . ($module['result'] ? Text::_('JBS_INS_INSTALLED') : Text::_(
                    'JBS_INS_NOT_INSTALLED'
                )) . ' ';
                echo '</strong>';
                echo '</td>';
                echo '</tr>';
            }
        }

        if (!empty($status->plugins)) {
            ?>
                <tr>
                    <th>Plugin</th>
                    <th>Group</th>
                    <th><?php
                    echo Text::_('JBS_INS_STATUS'); ?></th>
                </tr>
                <?php
                foreach ($status->plugins as $plugin) {
                    echo '<tr>';
                    echo '<td class="key">' . ucfirst($plugin['name']) . '</td>';
                    echo '<td class="key">' . ucfirst($plugin['group']) . '</td>';
                    echo '<td>';
                    echo '<strong style="color: ' . ($plugin['result'] ? 'green' : 'red') . ';">';
                    echo ' ' . ($plugin['result'] ? Text::_('JBS_INS_INSTALLED') : Text::_(
                        'JBS_INS_NOT_INSTALLED'
                    )) . '';
                    echo '</strong>';
                    echo '</td>';
                    echo '</tr>';
                }
        }//end if

        echo '</tbody></table>';
    }

    /**
     * Remove leftovers due to upgrading from an older Proclaim version.
     *
     * @return void
     * @throws Exception
     * @since 10.0.0
     */
    private function removeBibleStudyVersion(): void
    {
        $biblestudyID = $this->getExtensionId('component', 'com_biblestudy');

        // Check if the migration helper exists and include it
        $migrationHelperPath = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Helper/CwmmigrationHelper.php';
        if (file_exists($migrationHelperPath)) {
            require_once $migrationHelperPath;
        }

        if ($biblestudyID) {
            $proclaimID = $this->getExtensionId('component', 'com_proclaim');

            // Remove old com_biblestudy folders and files as we can't uninstall them
            $this->deleteFolders = ['/components/com_biblestudy', '/administrator/components/com_biblestudy'];
            $this->deleteFiles   = ['/language/en-GB/en-GB.com_biblestudy.ini'];

            // Call parent removeFiles with the required argument
            $this->removeFiles();

            // Clean up Admin Menus from old install
            $query = $this->dbo->createQuery()
                ->delete($this->dbo->qn('#__menu'))
                ->where($this->dbo->qn('link') . ' LIKE ' . $this->dbo->q('%com_biblestudy%'))
                ->where($this->dbo->qn('client_id') . ' = 1')
                ->where($this->dbo->qn('menutype') . ' = ' . $this->dbo->q('main'));
            $this->dbo->setQuery($query);

            try {
                $this->dbo->execute();
            } catch (RuntimeException $e) {
                Factory::getApplication()->enqueueMessage(
                    'Failed to execute Admin Menu removal: ' . $e->getMessage(),
                    'error'
                );
            }

            // Update Site Menus for BibleStudy to Proclaim
            if ($proclaimID) {
                $query = $this->dbo->createQuery()
                    ->update($this->dbo->qn('#__menu'))
                    ->set($this->dbo->qn('component_id') . ' = ' . (int) $proclaimID)
                    ->set($this->dbo->qn('link') . ' = REPLACE(' . $this->dbo->qn('link') . ', ' . $this->dbo->q('com_biblestudy&view=') . ', ' . $this->dbo->q('com_proclaim&view=cwm') . ')')
                    ->where($this->dbo->qn('link') . ' LIKE ' . $this->dbo->q('%com_biblestudy%'))
                    ->where($this->dbo->qn('client_id') . ' = 0');
                $this->dbo->setQuery($query);
                $this->dbo->execute();
            }

            // Update Site Modules for BibleStudy to Proclaim
            $query = $this->dbo->createQuery()
                ->update($this->dbo->qn('#__modules'))
                ->set($this->dbo->qn('module') . ' = REPLACE(' . $this->dbo->qn('module') . ', ' . $this->dbo->q('mod_biblestudy') . ', ' . $this->dbo->q('mod_proclaim') . ')')
                ->where($this->dbo->qn('module') . ' LIKE ' . $this->dbo->q('%mod_biblestudy%'));
            $this->dbo->setQuery($query);
            $this->dbo->execute();

            // The old podcast and backup plugin schedules are not carried over:
            // the setup wizard offers Proclaim's own scheduled tasks instead.

            // Delete Old stale com_biblestudy extension.
            $this->deleteExtension('component', 'com_biblestudy');

            // Delete Old stale pkg_biblestudy_package extension.
            $this->deleteExtension('package', 'pkg_biblestudy_package');

            // Reset Status info
            $this->status          = new stdClass();
            $this->status->modules = [];
            $this->status->plugins = [];

            // Update Install Actions to uninstall the BibleStudy components
            $originalQueue            = self::$installActionQueue;
            self::$installActionQueue = [
            // -- modules => { (folder) => { (module) => { (position), (published) } }* }*
            'modules' => [
                'administrator' => [],
                'site'          => [
                    'biblestudy'         => 0,
                    'biblestudy_podcast' => 0,
                ],
            ],
            // -- plugins => { (folder) => { (element) => (published) }* }*
            'plugins' => [
                'finder' => ['biblestudy' => 0],
                'search' => ['biblestudysearch' => 0],
                'system' => [
                    'jbspodcast' => 0,
                    'jbsbackup'  => 0,
                ],
            ],
            ];

            // Remove old Components
            $this->uninstallSubExtensions();

            // Restore queue
            self::$installActionQueue = $originalQueue;

            if (
                !empty($this->status->modules) ||
                !empty($this->status->plugins)
            ) {
                Factory::getApplication()->enqueueMessage(
                    'We have removed leftovers from the Proclaim old version',
                    'notice'
                );
            }
        }
    }

    /**
     * Delete an extension from the database
     *
     * @param   string  $type     Extension type
     * @param   string  $element  Extension element
     *
     * @return void
     * @throws Exception
     * @since 10.1.0
     */
    private function deleteExtension(string $type, string $element): void
    {
        $query = $this->dbo->createQuery()
            ->delete($this->dbo->qn('#__extensions'))
            ->where($this->dbo->qn('element') . ' = ' . $this->dbo->q($element))
            ->where($this->dbo->qn('type') . ' = ' . $this->dbo->q($type));
        $this->dbo->setQuery($query);

        try {
            $this->dbo->execute();
        } catch (RuntimeException $e) {
            Factory::getApplication()->enqueueMessage(
                "Failed to execute $element removal: " . $e->getMessage(),
                'error'
            );
        }
    }

    /**
     * Rename legacy folders to the new naming convention before deletion.
     * This preserves any user customizations by renaming rather than deleting.
     *
     * @return void
     *
     * @since 10.0.2
     */
    private function renameLegacyFolders(): void
    {
        foreach ($this->renameFolders as $oldPath => $newPath) {
            $oldFullPath = JPATH_ROOT . $oldPath;
            $newFullPath = JPATH_ROOT . $newPath;

            // Only rename if the old folder exists and the new folder doesn't
            if (is_dir($oldFullPath) && !is_dir($newFullPath)) {
                Folder::move($oldFullPath, $newFullPath);
            }
        }
    }

    /**
     * Remove the stray template layouts that shipped by accident.
     *
     * `default_easy.php`, `default_fluidsermonlist.php` and
     * `default_fluidsermondetail.php` are named by no templatecode record, so
     * nothing can reach them.
     *
     * ⚠️ Deleting the files is not enough. The install SQL seeds an `easy`
     * templatecode row whose stored PHP calls `JHtml`, gone since Joomla 4, and
     * both `CwmtemplatecodeTable::store()` and the backup restore rewrite the
     * layout file from that row — so saving the record or restoring a backup
     * puts the fatal code back.
     *
     * A record whose code no longer carries the `JHtml` signature has been edited
     * by the site and is left alone, along with the file it owns.
     *
     * @return  string  Summary for the install report
     *
     * @since   10.6.0
     */
    private function removeStrayTemplateLayouts(): string
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $removed = [];

        // filename => every layout path that record may have generated. The
        // shipped folders are lower case, but CwmtemplatecodeTable::store()
        // still writes the pre-2022 capitalised names, so a case-sensitive
        // host can hold both.
        $strays = [
            'easy' => [
                '/components/com_proclaim/tmpl/cwmsermons/default_easy.php',
                '/components/com_proclaim/tmpl/Cwmsermons/default_easy.php',
            ],
            'fluidsermonlist' => [
                '/components/com_proclaim/tmpl/cwmsermons/default_fluidsermonlist.php',
                '/components/com_proclaim/tmpl/Cwmsermons/default_fluidsermonlist.php',
            ],
            'fluidsermondetail' => [
                '/components/com_proclaim/tmpl/cwmsermon/default_fluidsermondetail.php',
                '/components/com_proclaim/tmpl/Cwmsermon/default_fluidsermondetail.php',
            ],
        ];

        foreach ($strays as $filename => $relativePaths) {
            try {
                $query = $db->createQuery()
                    ->select($db->quoteName(['id', 'templatecode']))
                    ->from($db->quoteName('#__bsms_templatecode'))
                    ->where($db->quoteName('filename') . ' = :filename')
                    ->bind(':filename', $filename);
                $db->setQuery($query);
                $records = $db->loadObjectList();
            } catch (\Exception) {
                continue;
            }

            $customised = false;

            foreach ($records as $record) {
                // Only the untouched seed is safe to drop; anything else is the
                // site's own work and keeps both its record and its file.
                if (!str_contains((string) $record->templatecode, 'JHtml::addIncludePath')) {
                    $customised = true;

                    continue;
                }

                try {
                    $delete = $db->createQuery()
                        ->delete($db->quoteName('#__bsms_templatecode'))
                        ->where($db->quoteName('id') . ' = :id')
                        ->bind(':id', $record->id, ParameterType::INTEGER);
                    $db->setQuery($delete)->execute();
                    $removed[] = $filename . ' (record)';
                } catch (\Exception) {
                    $customised = true;
                }
            }

            if ($customised) {
                continue;
            }

            foreach ($relativePaths as $relativePath) {
                $path = JPATH_ROOT . $relativePath;

                if (is_file($path) && File::delete($path)) {
                    $removed[] = $filename . ' (layout)';
                }
            }
        }

        $cleared = $this->clearStrayTemplatePointers(array_keys($strays));

        if ($cleared > 0) {
            $removed[] = $cleared . ' template pointer(s) reset';
        }

        return $removed === [] ? 'nothing to remove' : implode(', ', $removed);
    }

    /**
     * Reset template params that still select a removed layout.
     *
     * `loadTemplate()` throws a 500 when the file is gone, so a template left
     * pointing at one of these would break the front end rather than fall back.
     * Only pointers whose layout no longer exists on disk are cleared.
     *
     * @param   string[]  $removedNames  Layout names that were candidates for removal
     *
     * @return  int  Number of templates changed
     *
     * @since   10.6.0
     */
    private function clearStrayTemplatePointers(array $removedNames): int
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $changed = 0;

        // param => the directory its value resolves a layout file in
        $pointers = [
            'sermonstemplate' => '/components/com_proclaim/tmpl/cwmsermons/',
            'sermontemplate'  => '/components/com_proclaim/tmpl/cwmsermon/',
        ];

        try {
            $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName(['id', 'params']))
                    ->from($db->quoteName('#__bsms_templates'))
            );
            $templates = $db->loadObjectList();
        } catch (\Exception) {
            return 0;
        }

        foreach ($templates as $template) {
            try {
                $params = json_decode((string) $template->params, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }

            if (!\is_array($params)) {
                continue;
            }

            $dirty = false;

            foreach ($pointers as $key => $directory) {
                $value = (string) ($params[$key] ?? '');

                if ($value === '' || $value === '0' || !\in_array($value, $removedNames, true)) {
                    continue;
                }

                // A site that kept its own record still has the file; leave it.
                if (is_file(JPATH_ROOT . $directory . 'default_' . $value . '.php')) {
                    continue;
                }

                $params[$key] = '0';
                $dirty        = true;
            }

            if (!$dirty) {
                continue;
            }

            try {
                $encoded = json_encode($params, JSON_THROW_ON_ERROR);

                $update = $db->createQuery()
                    ->update($db->quoteName('#__bsms_templates'))
                    ->set($db->quoteName('params') . ' = :params')
                    ->where($db->quoteName('id') . ' = :id')
                    ->bind(':params', $encoded)
                    ->bind(':id', $template->id, ParameterType::INTEGER);
                $db->setQuery($update)->execute();
                $changed++;
            } catch (\Exception) {
                // A template we cannot rewrite is left as it was.
                continue;
            }
        }

        return $changed;
    }

    /**
     * Drop unused text, pdf and tmpl columns from the templates table.
     *
     * None of the three was ever rendered on the frontend. `tmpl` additionally
     * broke template export/import: it is NOT NULL with no default and the
     * exporter never emitted it, so the generated INSERT failed with error 1364
     * under STRICT_TRANS_TABLES, and imported an empty string everywhere else.
     *
     * The drop is done in PHP rather than SQL because ALTER TABLE … DROP COLUMN
     * is not idempotent in MySQL — it errors if the column was already removed.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    private function dropLegacyTemplateColumns(): void
    {
        try {
            $db     = Factory::getContainer()->get(DatabaseInterface::class);
            $prefix = $db->getPrefix();
            $table  = $prefix . 'bsms_templates';

            $columns = ['text', 'pdf', 'tmpl'];

            foreach ($columns as $column) {
                $query = $db->createQuery()
                    ->select('COUNT(*)')
                    ->from('INFORMATION_SCHEMA.COLUMNS')
                    ->where('TABLE_SCHEMA = DATABASE()')
                    ->where($db->quoteName('TABLE_NAME') . ' = ' . $db->quote($table))
                    ->where($db->quoteName('COLUMN_NAME') . ' = ' . $db->quote($column));
                $db->setQuery($query);

                if ((int) $db->loadResult() > 0) {
                    $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' DROP COLUMN ' . $db->quoteName($column));
                    $db->execute();
                }
            }
        } catch (\Exception) {
            // Non-fatal — column may already be gone
        }
    }

    /**
     * Drop the retired podcast alternate-link columns.
     *
     * Runs after migratePodcastAlternateLinks() has carried the data into
     * platform_links. Done in PHP, one guarded ALTER per column, because
     * DROP COLUMN is not idempotent and a re-run must not error.
     *
     * @return  void
     *
     * @since   11.0.0-beta1
     */
    private function dropPodcastAlternateColumns(): void
    {
        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $table = $db->getPrefix() . 'bsms_podcast';

            foreach (['alternatelink', 'alternateimage', 'alternatewords'] as $column) {
                $query = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from('INFORMATION_SCHEMA.COLUMNS')
                    ->where('TABLE_SCHEMA = DATABASE()')
                    ->where($db->quoteName('TABLE_NAME') . ' = ' . $db->quote($table))
                    ->where($db->quoteName('COLUMN_NAME') . ' = ' . $db->quote($column));
                $db->setQuery($query);

                if ((int) $db->loadResult() > 0) {
                    $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' DROP COLUMN ' . $db->quoteName($column));
                    $db->execute();
                }
            }
        } catch (\Exception) {
            // Non-fatal — column may already be gone
        }
    }

    /**
     * Drop legacy/orphaned Proclaim tables that the current codebase no
     * longer references.
     *
     * Done here rather than in migration SQL because Joomla skips
     * already-applied migrations on upgrades that jump versions, so a site
     * that went straight from 10.0 to 10.2/10.3 still carries rows the 10.1.0
     * files were meant to remove. Others, `jbsbackup_timeset` among them,
     * predate 10.0 and no migration ever covered them.
     *
     * A table earns a place here by being unreferenced across admin/, site/,
     * libraries/, plugins/ and modules/ — but unreferenced is not sufficient:
     *
     * ⚠️ `#__bsms_version` is read by the v7→v10 upgrade detector.
     *
     * ⚠️ `#__bsms_styles` is deliberately absent. Nothing reads it any more,
     * yet no migration ever moved its rows into the params that replaced it,
     * so a site upgraded from 7.x may hold the only copy of its stylesheets
     * there. Dropping it needs a migration first.
     *
     * @return  void
     *
     * @since   10.3.2
     */
    private function dropLegacyTables(): void
    {
        $tables = [
            'bsms_storage',         // pre-10.1; dropped by 10.1.0-20260301 migration
            'bsms_update',          // pre-10.1 version tracking; replaced by #__schemas
            'bsms_install',         // pre-10.0 install bookkeeping
            'bsms_folders',         // pre-10.0 file-management
            'bsms_media',           // pre-10.0 (replaced by bsms_mediafiles)
            'bsms_order',           // pre-10.0 ordering helper
            'bsms_mimetype',        // pre-10.0 MIME-type lookup
            'bsms_search',          // pre-10.0 search index
            'bsms_share',           // pre-10.0 share counts
            'jbsbackup_timeset',    // pre-10.0 standalone backup extension
        ];

        try {
            $db      = Factory::getContainer()->get(DatabaseInterface::class);
            $prefix  = $db->getPrefix();
            $dropped = [];

            foreach ($tables as $name) {
                $full = $prefix . $name;

                if (!CwmdbHelper::tableExists($full)) {
                    continue;
                }

                try {
                    $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName($full));
                    $db->execute();
                    $dropped[] = $name;
                } catch (\Exception $e) {
                    Log::add(
                        'dropLegacyTables: failed to drop ' . $full . ': ' . $e->getMessage(),
                        Log::WARNING,
                        'com_proclaim'
                    );
                }
            }

            if (!empty($dropped)) {
                try {
                    Factory::getApplication()->enqueueMessage(
                        'Removed ' . \count($dropped) . ' legacy database table(s): ' . implode(', ', $dropped) . '.',
                        'message'
                    );
                } catch (\Throwable) {
                    // Application may not be available in all install contexts
                }
            }
        } catch (\Exception $e) {
            // Non-fatal — leave legacy tables in place rather than block the upgrade
            Log::add('dropLegacyTables: ' . $e->getMessage(), Log::WARNING, 'com_proclaim');
        }
    }

    /**
     * Give every message and every series its own alias, and add the unique
     * index that keeps it so.
     *
     * A renamed message or series gets a new address, so each rename is written
     * to the install log, and the administrator is shown the renamed records
     * with links to give them clearer titles and aliases; the email goes out
     * last, from emailAliasRenames(). The shared address keeps opening the
     * record the router already served there. A row that had no alias only
     * gains one, so it is logged but not reported.
     *
     * @return  void
     *
     * @since   10.7.4
     */
    private function ensureUniqueAliases(): void
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $changed = Cwmalias::ensureAllUniqueAliases($db);

        foreach ($changed as $table => $rows) {
            foreach ($rows as $row) {
                $this->logInstall(\sprintf('  alias %s %d: %s -> %s', $table, $row['id'], $row['from'], $row['to']));
            }
        }

        $this->aliasRenames = Cwmalias::sharedRenames($db, $changed);
        Cwmalias::announceRenames($this->aliasRenames);
    }

    /**
     * Email the renamed messages and series to the Super Users who receive
     * system emails, since an update run remotely shows its notices to no one.
     *
     * @return  void
     *
     * @since   10.7.4
     */
    private function emailAliasRenames(): void
    {
        if ($this->aliasRenames === []) {
            return;
        }

        // A mail failure is logged here, not thrown: the update itself is done.
        try {
            $sent = Cwmalias::emailRenames(Factory::getContainer()->get(DatabaseInterface::class), $this->aliasRenames);
        } catch (\Throwable $e) {
            $this->logInstall('  alias rename list not emailed: ' . $e->getMessage());

            return;
        }

        if ($sent === 0) {
            $this->logInstall('  alias rename list not emailed: no Super User receives system emails');

            return;
        }

        $this->logInstall(\sprintf('  alias rename list emailed to %d Super User(s)', $sent));
        Factory::getApplication()->enqueueMessage(Text::plural('JBS_INS_ALIASES_EMAILED', $sent), 'notice');
    }

    /**
     * Add missing primary keys to Proclaim tables.
     *
     * Legacy sites upgraded from v7/v8/v9 may lack PKs because the original
     * install used CREATE TABLE IF NOT EXISTS which skipped existing tables.
     * We query information_schema to avoid "Multiple primary key" errors on
     * tables that already have the correct PK.
     *
     * @return  void
     *
     * @throws Exception
     * @since   10.1.0
     */
    private function ensurePrimaryKeys(): void
    {
        try {
            $db     = Factory::getContainer()->get(DatabaseInterface::class);
            $prefix = $db->getPrefix();

            // table_suffix => PK column
            $tables = [
                'bsms_admin'              => 'id',
                'bsms_comments'           => 'id',
                'bsms_locations'          => 'id',
                'bsms_mediafiles'         => 'id',
                'bsms_message_type'       => 'id',
                'bsms_podcast'            => 'id',
                'bsms_series'             => 'id',
                'bsms_servers'            => 'id',
                'bsms_studies'            => 'id',
                'bsms_studytopics'        => 'id',
                'bsms_teachers'           => 'id',
                'bsms_templatecode'       => 'id',
                'bsms_templates'          => 'id',
                'bsms_topics'             => 'id',
                'bsms_study_scriptures'   => 'id',
                'bsms_study_teachers'     => 'id',
                'bsms_analytics_events'   => 'id',
                'bsms_analytics_monthly'  => 'id',
                'bsms_platform_stats'     => 'id',
                'bsms_bible_translations' => 'id',
                'bsms_bible_verses'       => 'id',
                'bsms_scripture_cache'    => 'id',
                'bsms_timeset'            => 'timeset',
            ];

            $added    = 0;
            $existing = $db->getTableList();

            foreach ($tables as $suffix => $pkColumn) {
                $fullName = $prefix . $suffix;

                // A table in this list may not exist — #__bsms_books is retired.
                // The catch sits outside this loop, so without the skip one
                // missing table would stop every later table being checked.
                if (!\in_array($fullName, $existing, true)) {
                    continue;
                }

                // Check if a PK already exists
                $query = $db->createQuery()
                    ->select('COUNT(*)')
                    ->from($db->quoteName('information_schema.TABLE_CONSTRAINTS'))
                    ->where($db->quoteName('TABLE_SCHEMA') . ' = DATABASE()')
                    ->where($db->quoteName('TABLE_NAME') . ' = ' . $db->quote($fullName))
                    ->where($db->quoteName('CONSTRAINT_TYPE') . ' = ' . $db->quote('PRIMARY KEY'));
                $db->setQuery($query);

                if ((int) $db->loadResult() > 0) {
                    continue;
                }

                // Table exists but has no PK — add it
                $db->setQuery(
                    'ALTER TABLE ' . $db->quoteName($fullName)
                    . ' ADD PRIMARY KEY (' . $db->quoteName($pkColumn) . ')'
                );
                $db->execute();
                $added++;
            }

            if ($added > 0) {
                Factory::getApplication()->enqueueMessage(
                    'Added primary keys to ' . $added . ' table(s) missing them.',
                    'message'
                );
            }
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage(
                'Primary key check notice: ' . $e->getMessage(),
                'warning'
            );
        }
    }

    /**
     * Migrate studyimage param values to thumbnailm column
     *
     * Messages that only have a studyimage (stock image) but no thumbnailm
     * need the value preserved since the studyimage field is being removed.
     *
     * @return void
     *
     * @throws Exception
     * @since 10.1.0
     */
    private function migrateStudyImageParams(): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->qn(['id', 'params']))
            ->from($db->qn('#__bsms_studies'))
            ->where('(' . $db->qn('thumbnailm') . ' IS NULL OR ' . $db->qn('thumbnailm') . ' = ' . $db->q('') . ')');
        $db->setQuery($query);
        $rows = $db->loadObjectList();

        $migrated = 0;

        foreach ($rows as $row) {
            if (empty($row->params)) {
                continue;
            }

            try {
                $params = json_decode($row->params, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }

            if (!$params || empty($params['studyimage']) || $params['studyimage'] === '-1') {
                continue;
            }

            $studyImage = $params['studyimage'];

            // Strip hash fragment if present
            if (str_contains($studyImage, '#')) {
                $studyImage = substr($studyImage, 0, strpos($studyImage, '#'));
            }

            // Skip invalid values
            if (empty($studyImage) || $studyImage === '-1') {
                continue;
            }

            // If it's just a filename, prepend the old stock images path
            if (!str_contains($studyImage, '/')) {
                $studyImage = 'media/com_proclaim/images/stockimages/' . $studyImage;
            }

            // Only migrate if the file actually exists
            if (!is_file(JPATH_ROOT . '/' . $studyImage)) {
                continue;
            }

            // Update thumbnailm and remove studyimage from params
            unset($params['studyimage']);

            try {
                $newParams = json_encode($params, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                // Without the flag this returned false, which quoted to an empty
                // string and wrote it over the row's entire params blob. Skip the
                // row instead, matching the decode above.
                continue;
            }

            $update = $db->createQuery()
                ->update($db->qn('#__bsms_studies'))
                ->set($db->qn('thumbnailm') . ' = ' . $db->q($studyImage))
                ->set($db->qn('params') . ' = ' . $db->q($newParams))
                ->where($db->qn('id') . ' = ' . (int) $row->id);
            $db->setQuery($update);
            $db->execute();

            $migrated++;
        }

        if ($migrated > 0) {
            Factory::getApplication()->enqueueMessage(
                $migrated . ' study image(s) migrated from stock image field to thumbnail.',
                'message'
            );
        }
    }

    /**
     * Migrate existing alternate link data to the new platform_links JSON column.
     *
     * Converts alternatelink/alternatewords/alternateimage into a single-entry
     * platform_links JSON array.  Idempotent: skips rows that already have
     * platform_links populated or have no alternate link set.
     *
     * @return  void
     *
     * @throws Exception
     * @since   10.1.0
     */
    private function migratePodcastAlternateLinks(): void
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            // Check if the platform_links column exists yet
            $query = $db->createQuery()
                ->select('COUNT(*)')
                ->from('INFORMATION_SCHEMA.COLUMNS')
                ->where('TABLE_SCHEMA = DATABASE()')
                ->where($db->quoteName('TABLE_NAME') . ' = ' . $db->quote($db->getPrefix() . 'bsms_podcast'))
                ->where($db->quoteName('COLUMN_NAME') . ' = ' . $db->quote('platform_links'));
            $db->setQuery($query);

            if ((int) $db->loadResult() === 0) {
                return;
            }

            // Nothing to carry once the legacy column is gone (retired in 11.0).
            if (!CwmdbHelper::columnExists('#__bsms_podcast', 'alternatelink')) {
                return;
            }

            // Find podcasts with alternate link but no platform_links yet
            $query = $db->createQuery()
                ->select($db->quoteName(['id', 'alternatelink', 'alternatewords', 'alternateimage']))
                ->from($db->quoteName('#__bsms_podcast'))
                ->where($db->quoteName('alternatelink') . ' IS NOT NULL')
                ->where($db->quoteName('alternatelink') . ' != ' . $db->quote(''))
                ->where('(' . $db->quoteName('platform_links') . ' IS NULL OR '
                    . $db->quoteName('platform_links') . ' = ' . $db->quote('') . ')');
            $db->setQuery($query);
            $rows = $db->loadObjectList();

            // Load platform patterns from XML for auto-detection
            $platformPatterns = [];
            $xmlFile          = JPATH_ADMINISTRATOR . '/components/com_proclaim/forms/podcast-platforms.xml';

            if (file_exists($xmlFile)) {
                $xml = simplexml_load_string(file_get_contents($xmlFile));

                if ($xml !== false) {
                    foreach ($xml->platform as $p) {
                        $pattern = (string) ($p['pattern'] ?? '');

                        if ($pattern !== '') {
                            $platformPatterns[] = [
                                'key'     => (string) $p['key'],
                                'pattern' => $pattern,
                            ];
                        }
                    }
                }
            }

            $migrated = 0;

            foreach ($rows as $row) {
                // Auto-detect platform from URL (e.g. itpc:// → apple, spotify.com → spotify)
                $detectedPlatform = 'custom';
                $lower            = strtolower($row->alternatelink);

                foreach ($platformPatterns as $pp) {
                    foreach (explode('|', $pp['pattern']) as $pat) {
                        if (str_contains($lower, trim($pat))) {
                            $detectedPlatform = $pp['key'];
                            break 2;
                        }
                    }
                }

                $links = [
                    [
                        'platform'    => $detectedPlatform,
                        'url'         => $row->alternatelink,
                        'label'       => $row->alternatewords ?: '',
                        'badge_image' => $row->alternateimage ?: '',
                    ],
                ];

                try {
                    $encoded = json_encode($links, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    // Legacy rows can hold bytes that will not encode. Leaving the
                    // link where it is beats counting the row as migrated and
                    // storing an empty string.
                    continue;
                }

                $update = $db->createQuery()
                    ->update($db->quoteName('#__bsms_podcast'))
                    ->set($db->quoteName('platform_links') . ' = ' . $db->quote($encoded))
                    ->where($db->quoteName('id') . ' = ' . (int) $row->id);
                $db->setQuery($update);
                $db->execute();

                $migrated++;
            }

            if ($migrated > 0) {
                Factory::getApplication()->enqueueMessage(
                    $migrated . ' podcast alternate link(s) migrated to platform links.',
                    'message'
                );
            }
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage(
                'Podcast alternate link migration notice: ' . $e->getMessage(),
                'warning'
            );
        }
    }

    /**
     * Copy legacy `image` field value to `podcastimage` where podcastimage is empty.
     *
     * The `image` field has been removed from the form in favour of a single
     * `podcastimage` field.  Existing data is preserved by copying values
     * during upgrade.
     *
     * @return void
     *
     * @throws Exception
     * @since 10.1.0
     */
    private function migratePodcastImageField(): void
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_podcast'))
                ->set($db->quoteName('podcastimage') . ' = ' . $db->quoteName('image'))
                ->where($db->quoteName('image') . ' IS NOT NULL')
                ->where($db->quoteName('image') . ' != ' . $db->quote(''))
                ->where('(' . $db->quoteName('podcastimage') . ' IS NULL OR '
                    . $db->quoteName('podcastimage') . ' = ' . $db->quote('') . ')');
            $db->setQuery($query);
            $db->execute();

            $count = $db->getAffectedRows();

            if ($count > 0) {
                Factory::getApplication()->enqueueMessage(
                    $count . ' podcast image(s) migrated from legacy image field to podcast artwork.',
                    'message'
                );
            }
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage(
                'Podcast image migration notice: ' . $e->getMessage(),
                'warning'
            );
        }
    }

    /**
     * Match legacy podcastlink URL strings to Joomla menu item IDs.
     *
     * Before 10.1, podcastlink stored raw URLs. Now it stores menu item IDs.
     * This migration attempts to match stored URLs against published site
     * menu items by comparing URL path segments against menu item routes.
     * Unmatched URLs are left as-is so the edit form can display a warning.
     *
     * @return void
     *
     * @throws Exception
     * @since 10.1.0
     */
    private function migratePodcastLinkToMenuItem(): void
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            // Find podcasts with non-empty, non-numeric podcastlink (legacy URLs)
            $query = $db->createQuery()
                ->select($db->quoteName(['id', 'podcastlink']))
                ->from($db->quoteName('#__bsms_podcast'))
                ->where($db->quoteName('podcastlink') . ' IS NOT NULL')
                ->where($db->quoteName('podcastlink') . ' != ' . $db->quote(''))
                ->where($db->quoteName('podcastlink') . ' NOT REGEXP ' . $db->quote('^[0-9]+$'));
            $db->setQuery($query);
            $podcasts = $db->loadObjectList();

            if (empty($podcasts)) {
                return;
            }

            // Load all published site menu items
            $query = $db->createQuery()
                ->select($db->quoteName(['id', 'link', 'path', 'alias']))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('client_id') . ' = 0');
            $db->setQuery($query);
            $menuItems = $db->loadObjectList();

            if (empty($menuItems)) {
                return;
            }

            // Build lookup maps for matching
            // 1. Full link match (index.php?option=com_proclaim&view=...)
            // 2. Path/alias match against URL path segments
            $byLink  = [];
            $byAlias = [];

            foreach ($menuItems as $mi) {
                $byLink[$mi->link] = $mi->id;

                // Extract last segment of menu path (the alias)
                $alias = $mi->alias ?: basename($mi->path ?? '');

                if ($alias !== '') {
                    // Store by alias — if duplicates, first wins
                    if (!isset($byAlias[$alias])) {
                        $byAlias[$alias] = $mi->id;
                    }
                }

                // Also index by full path for multi-level menus
                if (!empty($mi->path) && !isset($byAlias[$mi->path])) {
                    $byAlias[$mi->path] = $mi->id;
                }
            }

            $matched   = 0;
            $unmatched = 0;

            foreach ($podcasts as $podcast) {
                $url     = trim($podcast->podcastlink);
                $matchId = null;

                // Try direct link match (stored as index.php?option=...)
                if (isset($byLink[$url])) {
                    $matchId = $byLink[$url];
                }

                if ($matchId === null) {
                    // Extract path from URL
                    $parsed = parse_url($url);
                    $path   = trim($parsed['path'] ?? $url, '/');

                    // Try full path match
                    if ($path !== '' && isset($byAlias[$path])) {
                        $matchId = $byAlias[$path];
                    }

                    // Try last segment only (e.g. "https://example.com/sermons" → "sermons")
                    if ($matchId === null && $path !== '') {
                        $lastSegment = basename($path);

                        if ($lastSegment !== '' && isset($byAlias[$lastSegment])) {
                            $matchId = $byAlias[$lastSegment];
                        }
                    }
                }

                if ($matchId !== null) {
                    $update = $db->createQuery()
                        ->update($db->quoteName('#__bsms_podcast'))
                        ->set($db->quoteName('podcastlink') . ' = ' . $db->quote((string) $matchId))
                        ->where($db->quoteName('id') . ' = ' . (int) $podcast->id);
                    $db->setQuery($update);
                    $db->execute();
                    $matched++;
                } else {
                    $unmatched++;
                }
            }

            if ($matched > 0) {
                Factory::getApplication()->enqueueMessage(
                    $matched . ' podcast link(s) matched to menu items.',
                    'message'
                );
            }

            if ($unmatched > 0) {
                Factory::getApplication()->enqueueMessage(
                    $unmatched . ' podcast link(s) could not be matched to a menu item. '
                    . 'Please edit those podcasts and select the correct sermon page menu item.',
                    'warning'
                );
            }
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage(
                'Podcast link migration notice: ' . $e->getMessage(),
                'warning'
            );
        }
    }

    /**
     * Migrate scripture settings from #__bsms_admin.params to the CWM Scripture content plugin's params.
     *
     * Copies provider_getbible, gdpr_mode, provider_api_bible, api_bible_api_key,
     * scripture_cache_days, and default_bible_version from the component admin row
     * to the plugin's #__extensions.params, then removes them from the component.
     *
     * Idempotent — skips if plugin row doesn't exist or keys aren't present.
     * The plugin is plg_content_cwmscripture, which the bundled scripture
     * package installs before this runs. Another extension uses the plugin's
     * earlier element, so that element is never written to.
     *
     * @return  void
     *
     * @throws Exception
     * @since  10.3.0
     */
    private function migrateScriptureParamsToPlugin(): void
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            // Load component admin params
            $query = $db->createQuery()
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__bsms_admin'))
                ->where($db->quoteName('id') . ' = 1');
            $db->setQuery($query);
            $adminJson = $db->loadResult();

            if (empty($adminJson)) {
                return;
            }

            $adminParams = new \Joomla\Registry\Registry($adminJson);

            // Check if any scripture keys exist in component params
            $keyMap = [
                'provider_getbible'     => 'provider_getbible',
                'gdpr_mode'             => 'gdpr_mode',
                'provider_api_bible'    => 'provider_api_bible',
                'api_bible_api_key'     => 'api_bible_api_key',
                'scripture_cache_days'  => 'cache_days',
                'default_bible_version' => 'default_version',
            ];

            $hasAny = false;

            foreach (array_keys($keyMap) as $compKey) {
                if ($adminParams->get($compKey) !== null) {
                    $hasAny = true;
                    break;
                }
            }

            if (!$hasAny) {
                return;
            }

            // Load plugin params
            $query = $db->createQuery()
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('content'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('cwmscripture'));
            $db->setQuery($query);
            $pluginJson = $db->loadResult();

            if ($pluginJson === null) {
                // Plugin not installed yet — migration will happen when it is
                return;
            }

            $pluginParams = new \Joomla\Registry\Registry($pluginJson);

            // Copy values from component to plugin.
            // gdpr_mode is shared — copy to plugin but keep in component params
            // (Proclaim uses it for analytics/privacy beyond just scripture).
            foreach ($keyMap as $compKey => $pluginKey) {
                $value = $adminParams->get($compKey);

                if ($value !== null) {
                    $pluginParams->set($pluginKey, $value);

                    if ($compKey !== 'gdpr_mode') {
                        $adminParams->remove($compKey);
                    }
                }
            }

            // Save plugin params
            $query = $db->createQuery()
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote($pluginParams->toString()))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('content'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('cwmscripture'));
            $db->setQuery($query);
            $db->execute();

            // Save cleaned component params
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_admin'))
                ->set($db->quoteName('params') . ' = ' . $db->quote($adminParams->toString()))
                ->where($db->quoteName('id') . ' = 1');
            $db->setQuery($query);
            $db->execute();

            Factory::getApplication()->enqueueMessage(
                'Scripture settings migrated to the CWM Scripture content plugin.',
                'message'
            );
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage(
                'Scripture settings migration notice: ' . $e->getMessage(),
                'warning'
            );
        }
    }
}
