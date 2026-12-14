<?php

/**
 * Integration tests for the context AI Assist gathers from the site.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmbibleVersionHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmtopicSuggestionHelper;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use CWM\Library\Scripture\Helper\ScriptureParamsHelper;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * AI Assist offers the site's topics most used first, falls back to a media
 * file's stored duration and keys its requests by it, and writes a message for
 * all languages in the language of its details.
 *
 * Each test seeds rows inside a transaction it rolls back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmtopicSuggestionHelper::class)]
#[CoversClass(CwmaiHelper::class)]
#[CoversClass(CwmbibleVersionHelper::class)]
class CwmaiAssistContextTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private DatabaseDriver $db;

    /**
     * Begin the transaction, and give the language a tag.
     *
     * Translating a topic name reads the language's tag, and the test
     * checkout's languages carry no metadata, so each topic would print a
     * warning and turn the test risky.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $language = Factory::getApplication()->getLanguage();
        $metadata = new \ReflectionProperty($language, 'metadata');
        $current  = $metadata->getValue($language);

        if (!\is_array($current) || ($current['tag'] ?? null) === null) {
            $metadata->setValue($language, array_merge(\is_array($current) ? $current : [], ['tag' => 'en-GB']));
        }

        Factory::$language = $language;

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart();
    }

    /**
     * Roll the seeded rows back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
        }

        parent::tearDown();
    }

    /**
     * A topic used by more messages comes before one used by fewer, an
     * unpublished topic is left out, and a name appears once.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function theSitesTopicsComeMostUsedFirst(): void
    {
        $suffix  = bin2hex(random_bytes(3));
        $popular = $this->topic('Zealous Hope ' . $suffix);
        $rare    = $this->topic('Quiet Trust ' . $suffix);
        $this->topic('Hidden Topic ' . $suffix, 0);
        $this->topic('zealous hope ' . $suffix);

        foreach (range(1, 3) as $i) {
            $this->link($popular, $this->message($i));
        }

        $this->link($rare, $this->message(4));

        $names = CwmtopicSuggestionHelper::siteTopicNames(100000);
        $mine  = array_values(array_filter($names, static fn (string $n): bool => str_ends_with(mb_strtolower($n), $suffix)));

        $this->assertSame(['Zealous Hope ' . $suffix, 'Quiet Trust ' . $suffix], $mine);
    }

    /**
     * A media file on a server that can't be asked gives its stored duration
     * as the video's length.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function aStoredDurationStandsInForThePlatforms(): void
    {
        $mediaId = $this->mediaFile('{"filename":"sermon.mp3","media_hours":"01","media_minutes":"02","media_seconds":"03"}');

        $this->assertSame(3723, CwmaiHelper::getVideoContext($mediaId)['video_duration']);
    }

    /**
     * Giving a media file a duration changes the request key, so asking
     * again after setting it isn't answered with the request that skipped
     * chapters for want of one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function settingTheDurationChangesTheRequestKey(): void
    {
        $mediaId = $this->mediaFile('{"filename":"sermon.mp3"}');
        $context = ['title' => 'Grace', 'media_file_id' => $mediaId];
        $before  = CwmaiHelper::requestKey($context);

        $this->assertSame(0, CwmaiHelper::storedDuration($mediaId));

        $params = '{"filename":"sermon.mp3","media_hours":"1","media_minutes":"2","media_seconds":"3"}';
        $query  = $this->db->createQuery()
            ->update($this->db->quoteName('#__bsms_mediafiles'))
            ->set($this->db->quoteName('params') . ' = :params')
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':params', $params)
            ->bind(':id', $mediaId, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();

        $this->assertSame(3723, CwmaiHelper::storedDuration($mediaId));
        $this->assertNotSame($before, CwmaiHelper::requestKey($context));
        $this->assertSame(0, CwmaiHelper::storedDuration(0));
        $this->assertSame(0, CwmaiHelper::storedDuration(2147483647), 'A file that does not exist has none');
    }

    /**
     * A translation is named from the catalogue, a code the catalogue doesn't
     * know comes back in capitals, and a message without a version gets the
     * site's default translation.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function theTranslationIsNamedFromTheCatalogue(): void
    {
        $code = 'zt' . bin2hex(random_bytes(3));

        $row = (object) ['abbreviation' => $code, 'name' => 'Zed Test Version', 'language' => 'en', 'source' => 'manual'];
        $this->db->insertObject('#__bsms_bible_translations', $row);

        $this->assertSame('Zed Test Version', CwmbibleVersionHelper::versionName($code));
        $this->assertSame('Zed Test Version', CwmaiHelper::translationName(' ' . $code . ' '));
        $this->assertSame('QQ-NONE', CwmbibleVersionHelper::versionName('qq-none'));
        $this->assertSame('', CwmbibleVersionHelper::versionName('  '));
        $this->assertSame(
            CwmbibleVersionHelper::versionName(CwmbibleVersionHelper::getDefaultVersion()),
            CwmaiHelper::translationName('')
        );
    }

    /**
     * A message without a Bible version of its own keys its request by the
     * site's default translation, so changing that default isn't answered
     * from a result written to the old one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function theDefaultTranslationKeysARequestWithoutAVersion(): void
    {
        $cache = new \ReflectionProperty(ScriptureParamsHelper::class, 'cache');

        try {
            $cache->setValue(null, new Registry(['default_version' => 'kjv']));
            $kjv    = CwmaiHelper::requestKey(['title' => 'Grace']);
            $pinned = CwmaiHelper::requestKey(['title' => 'Grace', 'bible_version' => 'kjv']);

            $cache->setValue(null, new Registry(['default_version' => 'web']));

            $this->assertNotSame($kjv, CwmaiHelper::requestKey(['title' => 'Grace']));
            $this->assertSame($pinned, CwmaiHelper::requestKey(['title' => 'Grace', 'bible_version' => 'kjv']), 'Its own version wins');
        } finally {
            ScriptureParamsHelper::reset();
        }
    }

    /**
     * A message for all languages is written in the language of its details,
     * with the site's language as the fallback.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function aMessageForAllLanguagesFollowsItsDetails(): void
    {
        $this->assertMatchesRegularExpression(
            '/^Write in the language the details are written in; if that is unclear, use \S.*\.$/',
            CwmaiHelper::languageInstruction('*')
        );
        $this->assertSame(CwmaiHelper::languageInstruction(''), CwmaiHelper::languageInstruction('*'));
    }

    /**
     * A media file on a local server, which AI Assist can't ask for a length.
     *
     * @param   string  $params  The media file's params, as JSON.
     *
     * @return  int  The media file id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function mediaFile(string $params): int
    {
        $server = (object) ['server_name' => 'Ai Context Test', 'type' => 'local', 'params' => '{}', 'media' => '{}', 'published' => 1];
        $this->db->insertObject('#__bsms_servers', $server);

        $media = (object) ['server_id' => (int) $this->db->insertid(), 'params' => $params, 'metadata' => '{}', 'published' => 1];
        $this->db->insertObject('#__bsms_mediafiles', $media);

        return (int) $this->db->insertid();
    }

    /**
     * A published or unpublished topic.
     *
     * @param   string  $text       Its name.
     * @param   int     $published  Its state.
     *
     * @return  int  The topic id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function topic(string $text, int $published = 1): int
    {
        $row = (object) ['topic_text' => $text, 'params' => '{}', 'published' => $published];
        $this->db->insertObject('#__bsms_topics', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A message to link topics to.
     *
     * @param   int  $n  A number to keep its alias unique.
     *
     * @return  int  The message id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function message(int $n): int
    {
        $row = (object) ['studytitle' => 'Ai Context Test ' . $n, 'alias' => $this->uniqueAlias('ai-context-' . $n), 'published' => 1];
        $this->db->insertObject('#__bsms_studies', $row);

        return (int) $this->db->insertid();
    }

    /**
     * Link a topic to a message.
     *
     * @param   int  $topicId    The topic.
     * @param   int  $messageId  The message.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function link(int $topicId, int $messageId): void
    {
        $row = (object) ['topic_id' => $topicId, 'study_id' => $messageId];
        $this->db->insertObject('#__bsms_studytopics', $row);
    }
}
