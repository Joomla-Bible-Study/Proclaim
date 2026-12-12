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

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

/**
 * Background jobs for AI Assist.
 *
 * Where the server allows it, AI Assist answers the browser at once with a job
 * id and generates after that reply, and the browser polls for the result, so
 * no browser request waits on the provider. A job's state lives in Joomla's
 * cache, forced on: the session is closed by the time the job finishes, and
 * writing it then would undo whatever the user's other requests changed in
 * the meantime.
 *
 * @package  Proclaim.Admin
 * @since    __DEPLOY_VERSION__
 */
final class CwmaiJobHelper
{
    /**
     * How often the browser asks about a running job, in milliseconds.
     *
     * @since __DEPLOY_VERSION__
     */
    public const int POLL_INTERVAL_MS = 2000;

    /**
     * Seconds after which a job still pending counts as stalled.
     *
     * Covers the video lookup (up to 20 seconds) and generation
     * (CwmaiHelper::GENERATION_TIMEOUT) with a margin. A host can stop the
     * background PHP process without a trace, by a wall-clock limit for
     * example, and its job would otherwise stay pending for good.
     *
     * @since __DEPLOY_VERSION__
     */
    public const int STALLED_AFTER = 180;

    /**
     * Seconds a finished job's result is handed back for the same request, as
     * the session cache does for the synchronous path.
     *
     * @since __DEPLOY_VERSION__
     */
    private const int REUSE_WINDOW = 300;

    /**
     * The cache group the jobs live in.
     *
     * @since __DEPLOY_VERSION__
     */
    private const string CACHE_GROUP = 'com_proclaim_ai_jobs';

    /**
     * Set up a job store over a key-value store and a clock.
     *
     * @param   \Closure  $read   Reads a stored value: fn (string $key): ?string
     * @param   \Closure  $write  Stores a value: fn (string $key, string $value): void
     * @param   \Closure  $clock  The current Unix time: fn (): int
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(
        private readonly \Closure $read,
        private readonly \Closure $write,
        private readonly \Closure $clock,
    ) {
    }

    /**
     * The job store backed by Joomla's cache, with caching forced on whatever
     * the site's global setting. Entries live 15 minutes; the job records carry
     * their own timestamps for the shorter windows.
     *
     * @return  self
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function create(): self
    {
        $cache = Factory::getContainer()
            ->get(CacheControllerFactoryInterface::class)
            ->createCacheController('callback', ['defaultgroup' => self::CACHE_GROUP, 'caching' => true, 'lifetime' => 15])
            ->cache;

        return new self(
            static function (string $key) use ($cache): ?string {
                $value = $cache->get($key);

                return \is_string($value) ? $value : null;
            },
            static function (string $key, string $value) use ($cache): void {
                $cache->store($value, $key);
            },
            static fn (): int => time(),
        );
    }

    /**
     * Start a job for a user's request, or hand back the user's job for the
     * same request when it is still running or finished a few minutes ago.
     *
     * One running job per user: each one holds a PHP worker for up to two
     * minutes, and a small host may have only a handful.
     *
     * @param   int     $userId      The user starting the request
     * @param   string  $requestKey  CwmaiHelper::requestKey() of the request
     *
     * @return  array{id: string, isNew: bool}  The job's id, and whether the caller must run it
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \RuntimeException  When the user has a different request still running
     * @throws  \Random\RandomException  When no random id can be made
     * @throws  \JsonException  When the new record cannot be encoded
     */
    public function start(int $userId, string $requestKey): array
    {
        $now       = ($this->clock)();
        $currentId = ($this->read)('user.' . $userId);
        $current   = $currentId !== null ? $this->load($currentId) : null;

        if ($current !== null) {
            $age     = $now - $current['started'];
            $running = $current['state'] === 'pending' && $age < self::STALLED_AFTER;
            $fresh   = $current['state'] === 'done' && $age < self::REUSE_WINDOW;

            if ($current['key'] === $requestKey && ($running || $fresh)) {
                return ['id' => $currentId, 'isNew' => false];
            }

            if ($running) {
                throw new \RuntimeException(Text::_('JBS_CMN_AI_BUSY'));
            }
        }

        $id = bin2hex(random_bytes(16));

        $this->save($id, ['user' => $userId, 'key' => $requestKey, 'state' => 'pending', 'started' => $now]);
        ($this->write)('user.' . $userId, $id);

        return ['id' => $id, 'isNew' => true];
    }

    /**
     * Record a job's generated content.
     *
     * @param   string  $id      The job's id
     * @param   array   $result  The content CwmaiHelper generated
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException  When the content cannot be encoded
     */
    public function complete(string $id, array $result): void
    {
        $job = $this->load($id);

        if ($job !== null) {
            $this->save($id, ['state' => 'done', 'result' => $result] + $job);
        }
    }

    /**
     * Record that a job failed, with the message the user will see.
     *
     * @param   string  $id       The job's id
     * @param   string  $message  What went wrong
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException  When the message cannot be encoded
     */
    public function fail(string $id, string $message): void
    {
        $job = $this->load($id);

        if ($job !== null) {
            $this->save($id, ['state' => 'error', 'error' => $message] + $job);
        }
    }

    /**
     * What the browser's poll gets back for a job.
     *
     * A job id is only good for the user who started it, and an id that is
     * malformed, unknown or another user's gets the same answer.
     *
     * @param   string  $id      The job's id, as the browser sent it
     * @param   int     $userId  The user asking
     *
     * @return  array  ['pending' => true], the generated content, or ['error' => string]
     *
     * @since   __DEPLOY_VERSION__
     */
    public function status(string $id, int $userId): array
    {
        $job = preg_match('/^[0-9a-f]{32}$/', $id) ? $this->load($id) : null;

        if ($job === null || $job['user'] !== $userId) {
            return ['error' => Text::_('JBS_CMN_AI_JOB_LOST')];
        }

        return match ($job['state']) {
            'done'  => (array) ($job['result'] ?? []),
            'error' => ['error' => (string) ($job['error'] ?? Text::_('JBS_CMN_AI_ERROR'))],
            default => ($this->clock)() - $job['started'] >= self::STALLED_AFTER
                ? ['error' => Text::_('JBS_CMN_AI_JOB_STALLED')]
                : ['pending' => true],
        };
    }

    /**
     * Read a job record.
     *
     * @param   string  $id  The job's id
     *
     * @return  ?array  The record, or null when there is none or it cannot be read
     *
     * @since   __DEPLOY_VERSION__
     */
    private function load(string $id): ?array
    {
        $raw = ($this->read)('job.' . $id);

        if ($raw === null) {
            return null;
        }

        try {
            $job = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($job) && isset($job['user'], $job['key'], $job['state'], $job['started']) ? $job : null;
    }

    /**
     * Write a job record.
     *
     * @param   string  $id   The job's id
     * @param   array   $job  The record
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException  When the record cannot be encoded
     */
    private function save(string $id, array $job): void
    {
        ($this->write)('job.' . $id, json_encode($job, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
