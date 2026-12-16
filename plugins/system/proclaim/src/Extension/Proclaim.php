<?php

/**
 * @package     Proclaim
 * @subpackage  plg_system_proclaim
 *
 * @copyright   (C) 2026 CWM Team All rights reserved
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Plugin\System\Proclaim\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Console\ImportCommand;
use CWM\Component\Proclaim\Administrator\Console\RemoveImportCommand;
use CWM\Component\Proclaim\Administrator\Helper\CwmDebug;
use CWM\Component\Proclaim\Administrator\Helper\CwmlogHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmcontentimporter;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportremover;
use Joomla\Application\ApplicationEvents;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Event\ErrorEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Input\Input;

/**
 * System plugin for Proclaim runtime checks.
 *
 * - Displays a PHP version warning across all admin pages when the server
 *   does not meet the minimum requirement.
 * - Hides admin submenu items when Simple Mode is enabled.
 * - Rate-limits rapid POST submissions to com_proclaim controllers.
 * - Loads keyboard shortcuts on com_proclaim admin pages.
 *
 * @since  10.1.0
 */
final class Proclaim extends CMSPlugin implements SubscriberInterface
{
    /**
     * Minimum PHP version ID required by Proclaim (8.4.0 = 80400).
     *
     * @var int
     * @since 10.1.0
     */
    private const int MIN_PHP_ID = 80400;

    /**
     * Minimum PHP version as a display string for error messages.
     *
     * @var string
     * @since 10.1.0
     */
    private const string MIN_PHP = '8.4.0';

    /**
     * HTTP methods, mapped to the verb an API refusal is logged with.
     *
     * @var array<string, string>
     * @since 10.7.9
     */
    private const array API_VERBS = [
        'GET'    => 'read',
        'HEAD'   => 'read',
        'POST'   => 'create',
        'PATCH'  => 'update',
        'PUT'    => 'update',
        'DELETE' => 'delete',
    ];

    /**
     * The tasks Proclaim's API routes give the read and write verbs. Any other
     * task is an action, which a refusal's log entry names instead.
     *
     * @since 10.7.16
     */
    private const array CRUD_TASKS = ['displaylist', 'displayitem', 'add', 'edit', 'delete'];

    /**
     * Default maximum POST submissions per window.
     *
     * @var int
     * @since 10.1.0
     */
    private const int DEFAULT_RATE_LIMIT_MAX = 10;

    /**
     * Default rate limit window in seconds.
     *
     * @var int
     * @since 10.1.0
     */
    private const int DEFAULT_RATE_LIMIT_WINDOW = 60;

    /**
     * Views hidden from the admin submenu when Simple Mode is enabled.
     *
     * @var string[]
     * @since 10.1.0
     */
    private const array SIMPLE_MODE_HIDDEN_VIEWS = [
        'cwmmessagetypes',
        'cwmlocations',
        'cwmtopics',
        'cwmcomments',
        'cwmtemplates',
        'cwmtemplatecodes',
    ];

    /**
     * Map of old com_biblestudy view names to new com_proclaim equivalents.
     *
     * Used by the legacy URL redirect handler to transparently redirect
     * indexed/bookmarked URLs from the old Bible Study component.
     *
     * @var array<string, string>
     * @since 10.2.0
     */
    private const array LEGACY_VIEW_MAP = [
        'sermon'               => 'cwmsermon',
        'sermons'              => 'cwmsermons',
        'teacher'              => 'cwmteacher',
        'teachers'             => 'cwmteachers',
        'seriesdisplay'        => 'cwmseriesdisplay',
        'seriesdisplays'       => 'cwmseriesdisplays',
        'landing'              => 'cwmsermons',
        'landingpage'          => 'cwmlandingpage',
        'latest'               => 'cwmlatest',
        'popup'                => 'cwmpopup',
        'terms'                => 'cwmterms',
        'seriespodcastdisplay' => 'cwmseriespodcastdisplay',
        'seriespodcastlist'    => 'cwmseriespodcastlist',
    ];

    /**
     * Query parameters to carry over from old Bible Study URLs.
     *
     * @var string[]
     * @since 10.2.0
     */
    private const array LEGACY_CARRY_PARAMS = ['id', 't', 'mid', 'Itemid', 'filter', 'limit', 'start'];

    /**
     * Old view names that address one record, with the record's table and the
     * view that shows it now.
     *
     * @var array<string, array{0: string, 1: string}>
     * @since 10.7.7
     */
    private const array LEGACY_ITEM_VIEWS = [
        'sermon'               => ['#__bsms_studies', 'cwmsermon'],
        'sermons'              => ['#__bsms_studies', 'cwmsermon'],
        'latest'               => ['#__bsms_studies', 'cwmsermon'],
        'teacher'              => ['#__bsms_teachers', 'cwmteacher'],
        'teachers'             => ['#__bsms_teachers', 'cwmteacher'],
        'seriesdisplay'        => ['#__bsms_series', 'cwmseriesdisplay'],
        'seriesdisplays'       => ['#__bsms_series', 'cwmseriesdisplay'],
        'seriespodcastdisplay' => ['#__bsms_series', 'cwmseriespodcastdisplay'],
        'seriespodcastlist'    => ['#__bsms_series', 'cwmseriespodcastdisplay'],
    ];

    /**
     * The old single-record view names, whose links may carry the record id with
     * no alias. On a list view the number can be a template id instead.
     *
     * @var string[]
     * @since 10.7.7
     */
    private const array LEGACY_SINGLE_VIEWS = ['sermon', 'teacher', 'seriesdisplay', 'seriespodcastdisplay'];

    /**
     * Task names allowed to carry over from old com_biblestudy URLs.
     *
     * The view prefix is applied automatically (e.g., 'download' on view
     * 'sermon' becomes 'cwmsermon.download').
     *
     * @var string[]
     * @since 10.2.0
     */
    private const array LEGACY_ALLOWED_TASKS = ['download'];

    /**
     * Views hidden from the admin submenu for non-admin users (require core.admin).
     *
     * @var string[]
     * @since 10.1.0
     */
    private const array ADMIN_ONLY_VIEWS = [
        'cwmadmin',
        'cwmservers',
        'cwmlocations',
        'cwmmessagetypes',
        'cwmtopics',
        'cwmcomments',
    ];

    /**
     * Cached Simple Mode state for this request (null = not yet loaded).
     *
     * @var ?bool
     * @since 10.1.0
     */
    private ?bool $simpleMode = null;

    /**
     * Cached 9.x schema detection result for this request (null = not yet checked).
     *
     * @var ?bool
     * @since 10.1.0
     */
    private ?bool $has9xSchema = null;

    /**
     * Cached admin params for this request (null = not yet loaded).
     *
     * @var ?array
     * @since 10.2.0
     */
    private ?array $adminParams = null;

    /**
     * Returns the events this plugin subscribes to.
     *
     * @return  array
     *
     * @since   10.1.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise'               => 'onAfterInitialise',
            'onAfterRoute'                    => 'onAfterRoute',
            'onBeforeRender'                  => 'onBeforeRender',
            'onAfterRender'                   => 'onAfterRender',
            'onContentCleanCache'             => 'onContentCleanCache',
            'onError'                         => 'onError',
            ApplicationEvents::BEFORE_EXECUTE => 'registerCommands',
        ];
    }

    /**
     * Register `proclaim:import`. System plugins run under every
     * application, so this only ever does anything under the console — the
     * command itself, and addCommand(), do not exist on the web applications.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function registerCommands(): void
    {
        $app = $this->getApplication();

        if (!$app instanceof ConsoleApplication) {
            return;
        }

        $app->addCommand(new ImportCommand(
            new Cwmcontentimporter(null),
            Factory::getContainer()->get(DatabaseInterface::class)
        ));

        $app->addCommand(new RemoveImportCommand(
            new Cwmimportremover(null),
            Factory::getContainer()->get(DatabaseInterface::class)
        ));
    }

    /**
     * Intercept legacy com_biblestudy URLs before routing.
     *
     * Must run before onAfterRoute because Joomla's router throws a 404
     * for /component/biblestudy/ paths when com_biblestudy is not installed.
     *
     * @return  void
     *
     * @since   10.2.0
     */
    public function onAfterInitialise(): void
    {
        $this->redirectLegacyUrls();
    }

    /**
     * Check PHP version after routing, enforce rate limiting for POST requests.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function onAfterRoute(): void
    {
        $app = $this->getApplication();

        // Only check in the administrator application
        if (!$app->isClient('administrator')) {
            return;
        }

        // PHP version warning
        if (PHP_VERSION_ID < self::MIN_PHP_ID) {
            $app->getLanguage()->load('com_proclaim', JPATH_ADMINISTRATOR);

            $app->enqueueMessage(
                Text::sprintf('COM_PROCLAIM_ERROR_PHP_VERSION', self::MIN_PHP, PHP_VERSION),
                'error'
            );

            return;
        }

        // A 9.x database cannot be migrated by this version, so say so rather
        // than leaving the site to fail later in a way nobody can act on.
        if ($this->has9xLegacySchema()) {
            $app->getLanguage()->load('com_proclaim', JPATH_ADMINISTRATOR);

            $app->enqueueMessage(Text::_('COM_PROCLAIM_UPGRADE_9X_UNSUPPORTED'), 'warning');
        }

        // Rate limiting for POST requests to com_proclaim
        $this->checkRateLimit();

        // About to install/update something? Make sure the scripture library
        // cannot take the downloaded Bibles with it.
        if ($app->getInput()->getCmd('option', '') === 'com_installer') {
            $this->disarmLegacyScriptureUninstallSql();
        }
    }

    /**
     * Blank the scripture library's legacy, destructive uninstall SQL.
     *
     * lib_cwmscripture up to 1.1.4 declared <uninstall><sql> pointing at DROP
     * TABLE statements. Joomla's LibraryAdapter uninstalls the installed library
     * before writing the new one, so that SQL ran on every UPDATE and wiped
     * #__bsms_bible_verses / #__bsms_bible_translations — the Local Translations
     * panel came back empty and every downloaded translation had to be fetched
     * again.
     *
     * pkg_proclaim's installer disarms the file for package updates, but Joomla
     * lists lib_cwmscripture separately in the Update Manager (it carries its own
     * update server), and a library-only update runs no Proclaim code at all. So
     * this fires while the admin is on com_installer — before they click Update —
     * which is the only place left to intervene. It is a one-shot repair: once the
     * file holds no statements the DROP TABLE check below short-circuits.
     *
     * @return  void
     *
     * @since   10.4.1
     */
    private function disarmLegacyScriptureUninstallSql(): void
    {
        $sqlFile = JPATH_LIBRARIES . '/cwmscripture/sql/uninstall.mysql.utf8.sql';

        if (!is_file($sqlFile)) {
            return;
        }

        $buffer = @file_get_contents($sqlFile);

        if ($buffer === false) {
            return;
        }

        // Comments stripped before looking for the statement, so the phrase in
        // prose does not count. The file this replaces documents itself with
        // "Do not reintroduce DROP TABLE statements here", so matching the raw
        // buffer made the one-shot repair above fire on every page load of
        // com_installer, rewriting a file that was already harmless — and on a
        // symlinked development checkout, rewriting it inside the library's own
        // git working tree.
        $statements = preg_replace(['~/\*.*?\*/~s', '~^\s*--.*$~m'], '', $buffer);

        if ($statements === null || stripos($statements, 'DROP TABLE') === false) {
            return;
        }

        @file_put_contents(
            $sqlFile,
            "--\n"
            . "-- Neutralised by plg_system_proclaim.\n"
            . "--\n"
            . "-- Joomla runs a library's uninstall SQL on every update, so the DROP TABLE\n"
            . "-- statements this file used to hold wiped every downloaded Bible translation\n"
            . "-- each time lib_cwmscripture was upgraded. Table removal now lives in the\n"
            . "-- library's script.php, which can tell an upgrade from a real uninstall.\n"
            . "--\n"
        );
    }

    /**
     * Inject CSS/JS on admin pages: Simple Mode sidebar hiding + keyboard shortcuts.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function onBeforeRender(): void
    {
        // Component must be functional (PHP >= 8.3)
        if (PHP_VERSION_ID < self::MIN_PHP_ID) {
            return;
        }

        $option = $this->getApplication()->getInput()->getCmd('option', '');

        // Admin-only features below
        if (!$this->getApplication()->isClient('administrator')) {
            return;
        }

        // Flush debug messages to the Joomla message queue for admin pages
        if ($option === 'com_proclaim') {
            CwmDebug::showToAdmin();
        }

        if ($option === 'com_proclaim') {
            $wa = $this->getApplication()->getDocument()->getWebAssetManager();
            $wa->useScript('com_proclaim.admin-shortcuts');

            // Repairs the subform header tooltip icons Joomla renders with
            // invalid ARIA (WCAG 4.1.2): focusable yet aria-hidden up to 6.1,
            // and named but given no role in 6.2. The script names each icon
            // from its tooltip, and leaves alone an icon core gives a role.
            //
            // Loaded here rather than from the four views whose forms contain a
            // subform. Those views do not share an asset or a base class, so
            // per-view loading means four edits that a fifth subform would
            // silently not inherit. One hook covers every current and future
            // Proclaim admin view, and the script costs nothing on pages with no
            // subform — it finds no matching elements and returns.
            $wa->useScript('com_proclaim.subform-tooltip-a11y');

            // Same shape of repair for modal-picker iframes: renderModal's PHP
            // template carries name and title together, but the client-side
            // injection that builds the live iframe when a modal opens drops
            // title (WCAG 4.1.2, axe frame-title). Copies name back to title;
            // no-ops when the iframe already has one.
            $wa->useScript('com_proclaim.modal-iframe-a11y');

            // Non-drag list reordering (WCAG 2.2 SC 2.5.7): Joomla 4+ list
            // ordering is drag-only, so this injects Move Up / Move Down
            // buttons beside the grip on every Proclaim list with ordering
            // active, persisting through the same saveOrderAjax endpoint the
            // drag path uses. No-ops on pages without an orderable list.
            $wa->useScript('com_proclaim.list-order-a11y');
            Text::script('JBS_CMN_ORDER_MOVE_UP');
            Text::script('JBS_CMN_ORDER_MOVE_DOWN');
            Text::script('JBS_CMN_ORDER_MOVED');
        }

        $hiddenViews = [];

        // Hide admin-only views from non-admin users (global Super Admin only)
        $user = $this->getApplication()->getIdentity();

        if ($user && !$user->authorise('core.admin')) {
            $hiddenViews = array_merge($hiddenViews, self::ADMIN_ONLY_VIEWS);
        }

        // Hide Simple Mode views
        if ($this->isSimpleModeEnabled()) {
            $hiddenViews = array_merge($hiddenViews, self::SIMPLE_MODE_HIDDEN_VIEWS);
        }

        $hiddenViews = array_unique($hiddenViews);

        if (empty($hiddenViews)) {
            return;
        }

        // Build CSS selectors targeting each hidden view's sidebar link.
        // Match both view= URLs (list views) and task= URLs (edit views like cwmadmin).
        $selectors = [];

        foreach ($hiddenViews as $view) {
            $selectors[] = 'li:has(> a[href*="view=' . $view . '"])';
            $selectors[] = 'li:has(> a[href*="task=' . $view . '."])';
        }

        $css = implode(",\n", $selectors) . ' { display: none !important; }';

        $this->getApplication()->getDocument()->getWebAssetManager()->addInlineStyle($css);
    }

    /**
     * Inject Content-Security-Policy header on frontend com_proclaim pages.
     *
     * Only active when the admin setting `enable_csp` is turned on.
     * Allows YouTube, Vimeo, and any extra domains specified in `csp_extra_sources`.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function onAfterRender(): void
    {
        $app = $this->getApplication();

        // Only apply on frontend com_proclaim pages
        if ($app->isClient('administrator')) {
            return;
        }

        if ($app->getInput()->getCmd('option', '') !== 'com_proclaim') {
            return;
        }

        $params = $this->getAdminParams();

        if (empty($params['enable_csp'])) {
            return;
        }

        // Build extra sources from admin setting (one domain per line)
        $extraRaw = trim($params['csp_extra_sources'] ?? '');
        $extra    = [];

        if ($extraRaw !== '') {
            foreach (preg_split('/[\r\n]+/', $extraRaw) as $line) {
                $line = trim($line);

                if ($line !== '') {
                    $extra[] = $line;
                }
            }
        }

        $extraStr = $extra ? ' ' . implode(' ', $extra) : '';

        $csp = implode('; ', [
            "default-src 'self'" . $extraStr,
            "script-src 'self' 'unsafe-inline'" . $extraStr,
            "style-src 'self' 'unsafe-inline'" . $extraStr,
            "frame-src 'self' https://www.youtube.com https://www.youtube-nocookie.com https://player.vimeo.com" . $extraStr,
            "media-src 'self' blob: *",
            "img-src 'self' data: *",
            "font-src 'self' data:",
            "connect-src 'self'" . $extraStr,
        ]);

        $app->setHeader('Content-Security-Policy', $csp, true);
    }

    /**
     * Clear file-based YouTube video cache when Joomla cache is cleared.
     *
     * Triggered by System → Clear Cache and by component cache clear events.
     * Only clears the short-lived video cache (vcache_*) files — preserves
     * quota counters, throttle data, and last-known-video files which are
     * critical for API quota protection.
     *
     * @param   \Joomla\Event\Event  $event  The cache clean event
     *
     * @return  void
     *
     * @since   10.2.2
     */
    public function onContentCleanCache(\Joomla\Event\Event $event): void
    {
        $args  = $event->getArguments();
        $group = (string) ($args['group'] ?? ($args[0] ?? ''));

        // Clear on any Proclaim-related group, or when clearing all cache (empty group)
        if ($group === '' || str_contains($group, 'proclaim') || str_contains($group, 'mod_proclaim')) {
            $cacheClass = 'CWM\\Component\\Proclaim\\Administrator\\Helper\\CwmyoutubeFileCache';

            if (!class_exists($cacheClass)) {
                $file = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Helper/CwmyoutubeFileCache.php';

                if (is_file($file)) {
                    require_once $file;
                }
            }

            if (class_exists($cacheClass)) {
                \CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeFileCache::clearVideoCache();
            }
        }
    }

    /**
     * Log a Proclaim API request refused for lack of permission.
     *
     * From Joomla 5.4.11 and 6.2.1, a request without Access Web Services
     * (core.api) on Proclaim is refused by Joomla's API dispatcher before any
     * Proclaim controller exists, so the controllers' own refusal logging never
     * sees it. Joomla dispatches onError for every uncaught exception, so this
     * catches those refusals on every supported version. A refusal the controller
     * already logged is not logged twice, and a guest is never logged: failed
     * authentication is noise the web server log already has.
     *
     * @param   EventInterface  $event  The onError event.
     *
     * @return  void
     *
     * @since   10.7.9
     */
    public function onError(EventInterface $event): void
    {
        try {
            if (!$event instanceof ErrorEvent || !$event->getError() instanceof NotAllowed) {
                return;
            }

            $app = $this->getApplication();

            if ($app === null || !$app->isClient('api')) {
                return;
            }

            $input = $app->getInput();

            if ($input->getCmd('option', '') !== 'com_proclaim') {
                return;
            }

            $user = $app->getIdentity();

            if ($user === null || $user->guest) {
                return;
            }

            [$verb, $target] = self::describeApiRequest($input);

            CwmlogHelper::apiRefusal(
                $event->getError(),
                (string) $user->username,
                (int) $user->id,
                $verb,
                $target,
                $input->server->getString('REMOTE_ADDR', 'unknown address')
            );
        } catch (\Throwable) {
            // Logging must never change the error the caller receives.
        }
    }

    /**
     * What a Proclaim API request tried to do, for its refusal's log entry.
     *
     * @param   Input  $input  The request input.
     *
     * @return  array{0: string, 1: string}  The verb, such as read or delete, then the resource with " #id" when one was named
     *
     * @since   10.7.9
     */
    private static function describeApiRequest(Input $input): array
    {
        $method   = strtoupper($input->getMethod());
        $resource = $input->getCmd('controller', '') ?: 'resource';
        $task     = strtolower($input->getCmd('task', ''));

        // A POST route's variables, such as the id, are in the POST input.
        $id = $input->getInt('id', 0) ?: $input->post->getInt('id', 0);

        // An action route such as series.renumber names its own verb; the
        // read and write routes are described by their HTTP method.
        $verb = $task === '' || \in_array($task, self::CRUD_TASKS, true)
            ? self::API_VERBS[$method] ?? strtolower($method)
            : $task;

        return [$verb, $id > 0 ? $resource . ' #' . $id : $resource];
    }

    /**
     * Redirect legacy com_biblestudy URLs to com_proclaim equivalents.
     *
     * Intercepts requests where option=com_biblestudy, maps the old view name
     * to the new Proclaim view, carries over relevant query parameters, and
     * issues a 301 (permanent) redirect. This ensures that search engine indexes,
     * bookmarks, and external links from the old Bible Study component continue
     * to work after migration.
     *
     * @return  void
     *
     * @since   10.2.0
     */
    private function redirectLegacyUrls(): void
    {
        $app = $this->getApplication();

        // Only process legacy URLs on the frontend
        if (!$app->isClient('site')) {
            return;
        }

        $input = $app->getInput();

        $oldView = '';
        $oldTask = '';
        $params  = [];

        // Method 1: Check parsed input (non-SEF or Joomla-resolved URLs)
        if ($input->getCmd('option', '') === 'com_biblestudy') {
            $oldView = strtolower($input->getCmd('view', 'sermons'));
            $oldTask = strtolower($input->getCmd('task', ''));
        }

        // Method 2: Check raw URI path for /component/biblestudy/ pattern
        // Joomla 5+ doesn't resolve this SEF pattern for uninstalled components
        if ($oldView === '') {
            $path = Uri::getInstance()->getPath();

            // Match /component/biblestudy/view/id/template patterns
            // e.g., /component/biblestudy/teacher/46/1
            if (preg_match('#/component/biblestudy(?:/([a-z]+))?(?:/(\d+))?(?:/(\d+))?#i', $path, $matches)) {
                $oldView = !empty($matches[1]) ? strtolower($matches[1]) : 'sermons';

                // Extract ID and template from path segments
                if (!empty($matches[2])) {
                    $params['id'] = $matches[2];
                }

                if (!empty($matches[3])) {
                    $params['t'] = $matches[3];
                }

                // Parse query string params since Joomla may not have populated input
                $rawQuery = Uri::getInstance()->getQuery();
                parse_str($rawQuery, $queryParams);
                $params   = array_merge($params, $queryParams);
                $oldTask  = strtolower($params['task'] ?? '');
            }
        }

        // Method 3: Check for legacy view segments in SEF URLs under a Proclaim menu
        // e.g., /resources/sermons/sermon/671-broken-but-not-destroyed/1
        if ($oldView === '') {
            $path = $path ?? Uri::getInstance()->getPath();
            $this->redirectLegacySefSegments($path);
        }

        if ($oldView === '') {
            return;
        }

        $newView = self::LEGACY_VIEW_MAP[$oldView] ?? 'cwmsermons';

        // Build the new URL with carried-over parameters
        $query = ['option' => 'com_proclaim', 'view' => $newView];

        // Map old task names (e.g., 'download' → 'cwmsermon.download')
        if ($oldTask !== '' && \in_array($oldTask, self::LEGACY_ALLOWED_TASKS, true)) {
            $query['task'] = $newView . '.' . $oldTask;
        }

        foreach (self::LEGACY_CARRY_PARAMS as $param) {
            // Check both parsed input and raw query params
            $value = $input->getString($param, '') ?: ($params[$param] ?? '');

            if ($value !== '') {
                $query[$param] = $value;
            }
        }

        // Find the correct menu item for this view so Joomla's router resolves properly
        if (!isset($query['Itemid'])) {
            $itemId = $this->findMenuItemId($newView);

            if ($itemId) {
                $query['Itemid'] = $itemId;
            }
        }

        $app->redirect($this->sefRoute('index.php?' . http_build_query($query)), 301);
    }

    /**
     * Find a published menu item ID for the given Proclaim view.
     *
     * Searches the menu table for an item pointing to the specified view,
     * falling back to any com_proclaim menu item if no exact match is found.
     *
     * @param   string  $view  The Proclaim view name (e.g., 'cwmsermons').
     *
     * @return  int  The menu item ID, or 0 if not found.
     *
     * @since   10.2.0
     */
    private function findMenuItemId(string $view): int
    {
        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery();
            $query->select($db->quoteName('id'))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('link') . ' LIKE ' . $db->quote('%option=com_proclaim&view=' . $view . '%'))
                ->setLimit(1);
            $db->setQuery($query);
            $itemId = (int) $db->loadResult();

            if ($itemId) {
                return $itemId;
            }

            // Fallback: any com_proclaim menu item
            $query = $db->createQuery();
            $query->select($db->quoteName('id'))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('link') . ' LIKE ' . $db->quote('%option=com_proclaim%'))
                ->setLimit(1);
            $db->setQuery($query);

            return (int) $db->loadResult();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Detect and redirect legacy SEF URLs that contain old view segments
     * under a valid Proclaim menu item.
     *
     * Matches patterns like /resources/sermons/sermon/671-alias/1 where
     * "sermon" is a Proclaim 9.x / com_biblestudy view name embedded in
     * the SEF path, and 301-redirects to the address the site's router
     * gives what it refers to.
     *
     * @param   string  $path  The raw URI path
     *
     * @return  void
     *
     * @since   10.2.0
     */
    private function redirectLegacySefSegments(string $path): void
    {
        $app    = $this->getApplication();
        $input  = $app->getInput();
        $target = $this->legacySefRedirectTarget($path, $input->getCmd('task', ''), $input->getInt('mid', 0));

        if ($target !== null) {
            $app->redirect($this->sefRoute($target), 301);
        }
    }

    /**
     * Work out what an old SEF URL refers to.
     *
     * The answer is an internal URL (index.php?option=com_proclaim&...) for the
     * caller to route. The address is left to the router, so it follows the
     * site's SEF settings and menus wherever the old link pointed.
     *
     * @param   string  $path  The raw URI path
     * @param   string  $task  The request's task
     * @param   int     $mid   The request's media file id
     *
     * @return  ?string  The internal URL, or null when this is not an old URL
     *
     * @since   10.7.5
     */
    private function legacySefRedirectTarget(string $path, string $task, int $mid): ?string
    {
        // Build a regex alternation from legacy view names
        $legacyViews = implode('|', array_keys(self::LEGACY_VIEW_MAP));

        // Pattern A: /legacyview?task=download&mid=123 (no ID-alias, just query params)
        // The view name must be a standalone segment (preceded by /)
        if (preg_match('#/(' . $legacyViews . ')$#i', $path, $m)) {
            $task = strtolower($task);

            // Only a bare old task is legacy. A current URL under a menu item aliased
            // like an old view ends the same way, and its task already names a
            // controller (cwmsermons.filterAjax).
            if (!\in_array($task, self::LEGACY_ALLOWED_TASKS, true)) {
                return null;
            }

            $newView = self::LEGACY_VIEW_MAP[strtolower($m[1])] ?? 'cwmsermons';

            // A task names no view for the router to find a menu item by, so the
            // Itemid is chosen here.
            $query = ['option' => 'com_proclaim', 'task' => $newView . '.' . $task];

            if ($mid > 0) {
                $query['mid'] = $mid;
            }

            $itemId = $this->findMenuItemId($newView);

            if (!$itemId) {
                $itemId = $this->findMenuItemId($newView . 's');
            }

            if ($itemId) {
                $query['Itemid'] = $itemId;
            }

            return 'index.php?' . http_build_query($query);
        }

        // Pattern C: /landing/filtertype/id/templateid (old landing page filter URLs)
        // e.g., /resources/sermons/landing/teacher/115/1?filter_languages=*
        //      → /resources/sermons?filter_teacher=115
        // Also handles /landing/sermons/1 (unfiltered paginated list)
        if (preg_match('#/landing/([a-z]+)/(\d+)(?:/(\d+))?$#i', $path, $m)) {
            $filterType = strtolower($m[1]);
            $filterId   = (int) $m[2];

            // Map old filter type names to current query parameter names
            $filterParamMap = [
                'teacher'     => 'filter_teacher',
                'series'      => 'filter_series',
                'book'        => 'filter_book',
                'topic'       => 'filter_topic',
                'messagetype' => 'filter_messagetype',
                'location'    => 'filter_location',
                'year'        => 'filter_year',
            ];

            $filterParam = $filterParamMap[$filterType] ?? '';
            $query       = ['option' => 'com_proclaim', 'view' => 'cwmsermons'];

            // A generic landing page (e.g., /landing/sermons/1) is just the list
            if ($filterParam !== '' && $filterId > 0) {
                $query[$filterParam] = $filterId;
            }

            // A filtered list belongs to its menu item, so the message list the old
            // link sat under keeps it. Anything else there is left to the router.
            $itemId = $this->messageListItemId(substr($path, 0, -\strlen($m[0])));

            if ($itemId) {
                $query['Itemid'] = $itemId;
            }

            return 'index.php?' . http_build_query($query);
        }

        // Pattern B: /legacyview/id-alias, or /singleview/id, either with /templateid
        return $this->legacyItemRedirectTarget($path);
    }

    /**
     * Work out which record an old item URL refers to.
     *
     * An old item URL is /<view>/<id>-<alias>, or /<view>/<id> for a view that
     * shows one record, either with an optional /<template id> after it. The
     * answer is the record's current view and id, for the router to address.
     *
     * A view name that is really the last segment of a menu item's route is not
     * an old view segment. Under a menu item aliased "sermons",
     * /resources/sermons/911-rescue is a current message URL for the router to
     * resolve, not record 911 of the old "sermons" view.
     *
     * @param   string  $path  The raw URI path
     *
     * @return  ?string  The record's internal URL, or null when this is not an old
     *                   item URL or the record is missing, unpublished or trashed
     *
     * @since   10.7.7
     */
    private function legacyItemRedirectTarget(string $path): ?string
    {
        $views  = implode('|', array_keys(self::LEGACY_ITEM_VIEWS));
        $single = implode('|', self::LEGACY_SINGLE_VIEWS);

        if (
            !preg_match('#/(' . $views . ')/(\d+)[-:][^/]+?(?:/\d+)?$#i', $path, $m, PREG_OFFSET_CAPTURE)
            && !preg_match('#/(' . $single . ')/(\d+)(?:/\d+)?$#i', $path, $m, PREG_OFFSET_CAPTURE)
        ) {
            return null;
        }

        if ($this->endsWithMenuRoute(substr($path, 0, $m[1][1] + \strlen($m[1][0])))) {
            return null;
        }

        [$table, $view] = self::LEGACY_ITEM_VIEWS[strtolower($m[1][0])];
        $id             = (int) $m[2][0];

        if ($id < 1 || !$this->isPublishedOrArchived($table, $id)) {
            return null;
        }

        // No Itemid: the router finds the menu item through the view's parent, so
        // this lands on the address the site gives the record everywhere else.
        return 'index.php?' . http_build_query(['option' => 'com_proclaim', 'view' => $view, 'id' => $id]);
    }

    /**
     * Whether a path ends with the route of a published site menu item.
     *
     * Matched as a suffix, so a base path, index.php or a language prefix in
     * front of the route makes no difference.
     *
     * @param   string  $path  The path to test
     *
     * @return  bool
     *
     * @since   10.7.3
     */
    private function endsWithMenuRoute(string $path): bool
    {
        return $this->menuItemAtEndOf($path) !== null;
    }

    /**
     * The published site menu item whose route a path ends with.
     *
     * Matched as a suffix, so a base path, index.php or a language prefix in
     * front of the route makes no difference.
     *
     * @param   string  $path  The path to test
     *
     * @return  ?object  The menu item's id, path and link, or null when the path
     *                   ends with no menu item's route
     *
     * @since   10.7.7
     */
    private function menuItemAtEndOf(string $path): ?object
    {
        $path  = strtolower($path);
        $alias = substr($path, strrpos($path, '/') + 1);

        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName(['id', 'path', 'link']))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('alias') . ' = :alias')
                ->bind(':alias', $alias);

            $items = $db->setQuery($query)->loadObjectList();
        } catch (\Exception) {
            return null;
        }

        foreach ($items as $item) {
            if (str_ends_with($path, '/' . strtolower($item->path))) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The id of the message list menu item whose route a path ends with.
     *
     * @param   string  $path  The path to test
     *
     * @return  int  The menu item id, or 0 when the path ends with no message list
     *
     * @since   10.7.7
     */
    private function messageListItemId(string $path): int
    {
        $item = $path === '' ? null : $this->menuItemAtEndOf($path);

        if ($item === null) {
            return 0;
        }

        parse_str((string) parse_url($item->link, PHP_URL_QUERY), $link);

        if (($link['option'] ?? '') !== 'com_proclaim' || ($link['view'] ?? '') !== 'cwmsermons') {
            return 0;
        }

        return (int) $item->id;
    }

    /**
     * The address an internal URL has under the site's SEF settings.
     *
     * Built by Joomla's router, so URL rewriting, the suffix and the menus come
     * out as the site has them. When the router cannot build it, the internal URL
     * is returned, which still resolves.
     *
     * @param   string  $internal  An index.php?option=... URL
     *
     * @return  string
     *
     * @since   10.7.7
     */
    private function sefRoute(string $internal): string
    {
        try {
            return Route::_($internal, false);
        } catch (\Exception) {
            return $internal;
        }
    }

    /**
     * Whether a record is published or archived: the states the router serves
     * an old id-based URL segment for.
     *
     * @param   string  $table  The table, with its #__ prefix
     * @param   int     $id     The record id
     *
     * @return  bool
     *
     * @since   10.7.7
     */
    private function isPublishedOrArchived(string $table, int $id): bool
    {
        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select('1')
                ->from($db->quoteName($table))
                ->where($db->quoteName('id') . ' = :id')
                ->whereIn($db->quoteName('published'), [1, 2])
                ->bind(':id', $id, ParameterType::INTEGER)
                ->setLimit(1);

            return (bool) $db->setQuery($query)->loadResult();
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Enforce session-based rate limiting for POST requests to com_proclaim.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    private function checkRateLimit(): void
    {
        $app   = $this->getApplication();
        $input = $app->getInput();

        // Only throttle POST requests to com_proclaim
        if ($input->getMethod() !== 'POST' || $input->getCmd('option', '') !== 'com_proclaim') {
            return;
        }

        // Skip AJAX/JSON requests — these are typically QuickIcon counts, not form submissions
        if ($input->getCmd('format', '') === 'json') {
            return;
        }

        // Skip XHR task endpoints — these are programmatic batch operations (Image Tools, etc.)
        $task = $input->getCmd('task', '');

        if (str_ends_with($task, 'XHR')) {
            return;
        }

        // Skip list navigation (pagination, filtering, sorting) — these are
        // read-only POST submissions that Joomla list views use by default
        if ($task === '' || $task === 'display') {
            return;
        }

        $params = $this->getAdminParams();
        $max    = (int) ($params['rate_limit_max'] ?? self::DEFAULT_RATE_LIMIT_MAX);
        $window = (int) ($params['rate_limit_window'] ?? self::DEFAULT_RATE_LIMIT_WINDOW);

        // Rate limiting disabled if max is 0
        if ($max <= 0) {
            return;
        }

        $session = $app->getSession();
        $now     = time();
        $key     = 'com_proclaim.rate_limit';

        /** @var array $timestamps */
        $timestamps = $session->get($key, []);

        // Clean up expired entries
        $timestamps = array_filter($timestamps, function (int $ts) use ($now, $window) {
            return ($now - $ts) < $window;
        });

        if (\count($timestamps) >= $max) {
            $app->getLanguage()->load('com_proclaim', JPATH_ADMINISTRATOR);

            $app->enqueueMessage(
                Text::sprintf('COM_PROCLAIM_RATE_LIMIT_EXCEEDED', $max, $window),
                'warning'
            );

            // Redirect back to prevent form processing
            $app->redirect(Route::_('index.php?option=com_proclaim', false));

            return;
        }

        // Record this submission
        $timestamps[] = $now;
        $session->set($key, $timestamps);
    }

    /**
     * Get admin params as an associative array.
     *
     * @return  array
     *
     * @since   10.1.0
     */
    private function getAdminParams(): array
    {
        if ($this->adminParams !== null) {
            return $this->adminParams;
        }

        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__bsms_admin'))
                ->where($db->quoteName('id') . ' = 1');
            $db->setQuery($query);
            $json = $db->loadResult();

            $decoded            = $json ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
            $this->adminParams  = $decoded ?: [];
        } catch (\Exception $e) {
            $this->adminParams = [];
        }

        return $this->adminParams;
    }

    /**
     * Detect whether a legacy 9.x schema exists in the database.
     *
     * Checks for `#__bsms_version` or `#__bsms_schemaversion` tables which
     * only exist in Proclaim 9.x and earlier. Uses direct DB queries to avoid
     * depending on component helper classes that may not be loaded yet.
     *
     * Result is cached for the request to avoid repeated table list lookups.
     *
     * @return  bool  True if 9.x legacy tables are detected.
     *
     * @since   10.1.0
     */
    private function has9xLegacySchema(): bool
    {
        if ($this->has9xSchema !== null) {
            return $this->has9xSchema;
        }

        try {
            $db        = Factory::getContainer()->get(DatabaseInterface::class);
            $prefix    = $db->getPrefix();
            $tableList = $db->getTableList();

            $this->has9xSchema = \in_array($prefix . 'bsms_version', $tableList, true)
                || \in_array($prefix . 'bsms_schemaversion', $tableList, true);
        } catch (\Exception $e) {
            $this->has9xSchema = false;
        }

        return $this->has9xSchema;
    }

    /**
     * Read the Simple Mode setting from the database.
     *
     * Reads directly from `#__bsms_admin` to avoid depending on
     * component classes that may not be loaded yet.
     *
     * @return  bool  True if Simple Mode is enabled.
     *
     * @since   10.1.0
     */
    private function isSimpleModeEnabled(): bool
    {
        if ($this->simpleMode !== null) {
            return $this->simpleMode;
        }

        $params           = $this->getAdminParams();
        $this->simpleMode = !empty($params['simple_mode']);

        return $this->simpleMode;
    }
}
