<?php

/**
 * @package    Proclaim.Plugin
 * @subpackage WebServices.Proclaim
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Plugin\WebServices\Proclaim\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmlogHelper;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\ApiRouter;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\SubscriberInterface;
use Joomla\Router\Route;

/**
 * Web Services plugin for Proclaim REST API.
 *
 * Enabling or disabling this plugin is the API's on/off switch — there is no
 * separate Proclaim setting duplicating it. That is where a Joomla administrator
 * looks first, and it needs no product-specific knowledge.
 *
 * Every route requires an API token; there is no public mode. Public,
 * machine-readable access to a site's messages goes through its RSS and podcast
 * feeds, which do not use this API. From Joomla 5.4.11 and 6.2.1 the caller also
 * needs Access Web Services (core.api) on Proclaim, which Joomla checks before
 * any Proclaim code runs.
 *
 * Read endpoints (GET) — every resource in self::RESOURCES:
 *   /api/index.php/v1/proclaim/{resource}
 *   /api/index.php/v1/proclaim/{resource}/:id
 *
 * Write endpoints — only resources flagged writable in self::RESOURCES; see that
 * constant for why the rest are read-only:
 *   POST   /api/index.php/v1/proclaim/{resource}      — Create
 *   PATCH  /api/index.php/v1/proclaim/{resource}/:id  — Update
 *   DELETE /api/index.php/v1/proclaim/{resource}/:id  — Delete
 *
 * Regardless of routing, every list query is filtered to the caller's authorised
 * view levels by the underlying model, so a read never returns rows the caller
 * could not see in the site itself.
 *
 * One extra singleton endpoint, not a RESOURCES entry — component metadata, not
 * a database resource:
 *   GET  /api/index.php/v1/proclaim/info — installed Proclaim version
 *
 * One action endpoint, on a resource that is already writable:
 *   POST /api/index.php/v1/proclaim/series/:id/renumber — renumber a series'
 *        episodes, or preview it (see SeriesController::renumber())
 *
 * @since  10.3.0
 */
class Proclaim extends CMSPlugin implements SubscriberInterface
{
    /**
     * Exposed resources, mapped to whether write routes are registered.
     *
     * Read-only entries are not merely unimplemented — each has a concrete
     * write-side hazard, and the matching controller extends
     * AbstractReadOnlyController so the verbs are refused even if a route were
     * added elsewhere:
     *
     *   servers        credentials live in params (api_key, client_secret,
     *                  access_token); a write would overwrite or exfiltrate them
     *   templates      site markup — an HTTP write is a defacement vector
     *   comments       a write would bypass the front-end moderation gate
     *   playlists      sync_enabled / writeback_enabled arm real mutations
     *                  against a church's live YouTube account
     *
     * Deliberately absent, and not merely pending: templatecodes.
     *
     * CwmtemplatecodeTable::store() writes the `templatecode` column to a real
     * PHP file under components/com_proclaim/tmpl/ via File::write(), which the
     * front end then executes as a template. A write endpoint would therefore let
     * a caller put arbitrary PHP in the web root — remote code execution, not a
     * content problem, and no ACL makes that acceptable.
     *
     * Reads are separately unsafe: the column holds PHP source, and
     * #__bsms_templatecode has no `access` column, so unlike every other entity
     * here it cannot honour view levels at all.
     *
     * Adding an `access` column would address the read side ONLY. It would not
     * make writes safe. Do not treat that column as the single prerequisite for
     * exposing this resource.
     *
     * @var    array<string, bool>
     * @since  10.3.4
     */
    private const RESOURCES = [
        'sermons'      => true,
        'teachers'     => true,
        'series'       => true,
        'podcasts'     => true,
        'media'        => true,
        'topics'       => true,
        'locations'    => true,
        'messagetypes' => true,
        'playlists'    => false,
        'comments'     => false,
        'servers'      => false,
        'templates'    => false,
    ];

    /**
     * @since   10.3.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeApiRoute' => 'onBeforeApiRoute',
        ];
    }

    /**
     * Register Proclaim API routes.
     *
     * @param   mixed  $event  The API route event
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function onBeforeApiRoute($event): void
    {
        // No on/off setting of our own: this plugin being enabled IS the switch.
        // If it is disabled, this method never runs and nothing is registered.
        $router = $event->getRouter();

        CwmlogHelper::debug(
            \sprintf('Registering %d Proclaim API resources.', \count(self::RESOURCES)),
            CwmlogHelper::CATEGORY_API
        );

        foreach (self::RESOURCES as $resource => $writable) {
            $this->createReadOnlyRoutes($router, "v1/proclaim/$resource", $resource);

            if ($writable) {
                $this->createWriteRoutes($router, "v1/proclaim/$resource", $resource);
            }
        }

        $this->createInfoRoute($router);

        if (self::RESOURCES['series']) {
            $this->createRenumberRoute($router);
        }

        $this->explainUnroutableRequest();
    }

    /**
     * Say why the current request will not match a route, if it will not.
     *
     * A request the router cannot match gets a bare 404 with nothing indicating
     * whether the endpoint was misspelled, deliberately absent, or read-only.
     * That is the hardest kind of API problem to diagnose from the outside, and
     * the answer is known right here.
     *
     * DEBUG level, so it costs nothing in production and appears as soon as an
     * administrator turns debug on to find out why their client is failing. This
     * deliberately does not care who is calling — it is diagnosing the API, not
     * policing it, and it runs before authentication anyway.
     *
     * @return  void
     *
     * @since   10.3.4
     */
    private function explainUnroutableRequest(): void
    {
        $method = strtoupper($this->getApplication()->getInput()->getMethod());

        if (!\in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
            return;
        }

        // Match the resource segment of a Proclaim API path, whatever the site's
        // base URI or whether index.php is present.
        if (preg_match('#/v1/proclaim/([a-z0-9_-]+)#i', $this->currentPath(), $m) !== 1) {
            return;
        }

        $resource = strtolower($m[1]);

        if (!\array_key_exists($resource, self::RESOURCES)) {
            CwmlogHelper::debug(
                \sprintf(
                    '%s /v1/proclaim/%s will 404: no such Proclaim API resource. Available: %s.',
                    $method,
                    $resource,
                    implode(', ', array_keys(self::RESOURCES))
                ),
                CwmlogHelper::CATEGORY_API
            );

            return;
        }

        if (self::RESOURCES[$resource] === false) {
            CwmlogHelper::debug(
                \sprintf(
                    '%s /v1/proclaim/%s will 404: this resource is read-only by design, so no write'
                    . ' route is registered. See the RESOURCES constant for why.',
                    $method,
                    $resource
                ),
                CwmlogHelper::CATEGORY_API
            );
        }
    }

    /**
     * The requested path, or an empty string if it cannot be determined.
     *
     * Uri::getInstance() is what ApiRouter itself uses to resolve the route, so
     * this sees the same value the router will.
     *
     * @return  string
     *
     * @since   10.3.4
     */
    private function currentPath(): string
    {
        try {
            return (string) urldecode(Uri::getInstance()->getPath());
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Register read-only (GET) routes for a resource. Like every route here, they
     * require an API token.
     *
     * @param   ApiRouter  $router      The API router
     * @param   string     $baseName    Route base path
     * @param   string     $controller  Controller name
     *
     * @return  void
     *
     * @since   10.3.0
     */
    private function createReadOnlyRoutes(ApiRouter $router, string $baseName, string $controller): void
    {
        $defaults = [
            'component' => 'com_proclaim',
            'public'    => false,
        ];

        $routes = [
            new Route(['GET'], $baseName, $controller . '.displayList', [], $defaults),
            new Route(['GET'], $baseName . '/:id', $controller . '.displayItem', ['id' => '(\d+)'], $defaults),
        ];

        $router->addRoutes($routes);
    }

    /**
     * Register write (POST/PATCH/DELETE) routes for a resource.
     *
     * Like every route here, write routes require an API token (public=false).
     *
     * @param   ApiRouter  $router      The API router
     * @param   string     $baseName    Route base path
     * @param   string     $controller  Controller name
     *
     * @return  void
     *
     * @since   10.3.0
     */
    private function createWriteRoutes(ApiRouter $router, string $baseName, string $controller): void
    {
        $defaults = [
            'component' => 'com_proclaim',
            'public'    => false,
        ];

        $routes = [
            new Route(['POST'], $baseName, $controller . '.add', [], $defaults),
            new Route(['PATCH'], $baseName . '/:id', $controller . '.edit', ['id' => '(\d+)'], $defaults),
            new Route(['DELETE'], $baseName . '/:id', $controller . '.delete', ['id' => '(\d+)'], $defaults),
        ];

        $router->addRoutes($routes);
    }

    /**
     * Register the info route.
     *
     * Not a RESOURCES entry: info is a singleton (component metadata, not a
     * database entity — see CwminfoModel), so it gets one GET route straight to
     * displayItem rather than the list + list/:id pair createReadOnlyRoutes()
     * registers for real resources.
     *
     * @param   ApiRouter  $router  The API router
     *
     * @return  void
     *
     * @since   10.5.6
     */
    private function createInfoRoute(ApiRouter $router): void
    {
        $router->addRoutes([
            new Route(['GET'], 'v1/proclaim/info', 'info.displayItem', [], [
                'component' => 'com_proclaim',
                'public'    => false,
            ]),
        ]);
    }

    /**
     * Register the series renumber route.
     *
     * One POST action, previewing or applying a renumber of a series' episode
     * numbers, so a script needs no PATCH per message. It writes, so it is
     * registered only while series are writable.
     *
     * @param   ApiRouter  $router  The API router
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function createRenumberRoute(ApiRouter $router): void
    {
        $router->addRoutes([
            new Route(['POST'], 'v1/proclaim/series/:id/renumber', 'series.renumber', ['id' => '(\d+)'], [
                'component' => 'com_proclaim',
                'public'    => false,
            ]),
        ]);
    }

}
