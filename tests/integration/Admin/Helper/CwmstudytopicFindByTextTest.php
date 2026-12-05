<?php

/**
 * Integration tests for finding a topic by the text typed for it.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmcsvimportHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmstudytopicHelper;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Typed text finds the topic people see under that name. A default topic
 * stores a language key and is shown translated, and a topic can carry its own
 * name per language.
 *
 * Each test adds a language key and its translation to the application's
 * language and takes them out after, so the tests don't depend on the topics
 * or language files a site has. The topics are inserted directly, without an
 * asset, and tearDown() deletes them by ID. The CSV import is called with
 * creation off, so a lookup that fails can't leave a topic behind.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmstudytopicHelper::class)]
#[CoversClass(CwmcsvimportHelper::class)]
class CwmstudytopicFindByTextTest extends IntegrationTestCase
{
    /**
     * The database the topics are written to.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The application's language, which the test key goes into.
     *
     * @var    Language|null
     * @since  __DEPLOY_VERSION__
     */
    private ?Language $language = null;

    /**
     * The language's strings before the test key went in.
     *
     * @var    array<string, string>|null
     * @since  __DEPLOY_VERSION__
     */
    private ?array $strings = null;

    /**
     * The language's debug setting before the test turned it off.
     *
     * @var    bool|null
     * @since  __DEPLOY_VERSION__
     */
    private ?bool $debug = null;

    /**
     * Whether setUp() pointed Factory::$language at the application's language.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    private bool $languageForced = false;

    /**
     * Factory::$language before setUp() changed it.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousLanguage = null;

    /**
     * The language key the test adds, in the form of a default topic's.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $key = '';

    /**
     * The name the test key is shown as.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $shown = '';

    /**
     * The topics a test inserted, for tearDown() to delete.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $topicIds = [];

    /**
     * Add the test key to the application's language, with debugging off.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);

        // Text::_() reads Factory::$language and the topic names read the
        // application's tag; this makes them one language object, with a tag.
        $this->previousLanguage = $this->silenceDateLanguageWarnings();
        $this->languageForced   = true;
        $this->language         = Factory::getApplication()->getLanguage();
        $this->debug            = $this->language->setDebug(false);

        $strings       = new \ReflectionProperty($this->language, 'strings');
        $this->strings = $strings->getValue($this->language);
        $this->key     = 'JBS_TOP_ZZ' . strtoupper(uniqid());
        $this->shown   = 'Zz shown topic ' . uniqid();
        $strings->setValue($this->language, [$this->key => $this->shown] + $this->strings);

        CwmcsvimportHelper::resetState();
    }

    /**
     * Restore the language and delete the topics a test inserted.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->language !== null && $this->strings !== null) {
            (new \ReflectionProperty($this->language, 'strings'))->setValue($this->language, $this->strings);
        }

        if ($this->language !== null && $this->debug !== null) {
            $this->language->setDebug($this->debug);
        }

        if ($this->languageForced) {
            Factory::$language = $this->previousLanguage;
        }

        if ($this->db !== null && $this->topicIds !== []) {
            $this->db->setQuery(
                $this->db->createQuery()
                    ->delete($this->db->quoteName('#__bsms_topics'))
                    ->whereIn($this->db->quoteName('id'), $this->topicIds)
            )->execute();
        }

        CwmcsvimportHelper::resetState();

        parent::tearDown();
    }

    /**
     * A topic stored as a language key is found by the name it is shown as,
     * whatever the case of the typed text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a topic stored as a language key is found by the name it is shown as, in any case')]
    public function testATopicStoredAsALanguageKeyIsFoundByItsShownName(): void
    {
        $id = $this->topic($this->key);

        $this->assertSame($id, CwmstudytopicHelper::findTopicIdByText(mb_strtoupper($this->shown)));
    }

    /**
     * A topic is found by its own name for the current language.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a topic is found by its own name for the current language')]
    public function testATopicIsFoundByItsOwnNameForTheCurrentLanguage(): void
    {
        $name = 'Zz own name ' . uniqid();
        $id   = $this->topic($this->uniqueAlias('stored'), [$this->language->getTag() => $name]);

        $this->assertSame($id, CwmstudytopicHelper::findTopicIdByText(mb_strtolower($name)));
    }

    /**
     * A topic is still found by its stored text, a language key included.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a topic is still found by its stored text, a language key included')]
    public function testATopicIsStillFoundByItsStoredText(): void
    {
        $plain   = 'Zz plain topic ' . uniqid();
        $plainId = $this->topic($plain);
        $keyedId = $this->topic($this->key);

        $this->assertSame($plainId, CwmstudytopicHelper::findTopicIdByText(mb_strtoupper($plain)));
        $this->assertSame($keyedId, CwmstudytopicHelper::findTopicIdByText(strtolower($this->key)));
    }

    /**
     * Text no topic has, or no text at all, finds nothing, even with a topic
     * whose text is empty.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('text no topic has, or no text, finds nothing')]
    public function testTextNoTopicHasFindsNothing(): void
    {
        $this->topic($this->key);
        $this->topic('');

        $this->assertSame(0, CwmstudytopicHelper::findTopicIdByText('Zz no such topic ' . uniqid()));
        $this->assertSame(0, CwmstudytopicHelper::findTopicIdByText('   '));
    }

    /**
     * The CSV import reuses a topic stored as a language key when a row names
     * it as it is shown.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the CSV import reuses a topic stored as a language key')]
    public function testTheCsvImportReusesATopicStoredAsALanguageKey(): void
    {
        $id = $this->topic($this->key);

        $this->assertSame($id, CwmcsvimportHelper::resolveOrCreateTopic($this->shown, false));
    }

    /**
     * Insert a published topic, without an asset.
     *
     * @param   string                 $text   Its stored text
     * @param   array<string, string>  $names  Its own name for each language tag
     *
     * @return  int  The topic's ID
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     */
    private function topic(string $text, array $names = []): int
    {
        $topic = (object) [
            'topic_text' => $text,
            'published'  => 1,
            'params'     => $names === [] ? null : json_encode($names, JSON_THROW_ON_ERROR),
            'language'   => '*',
        ];

        $this->db->insertObject('#__bsms_topics', $topic);

        $id               = (int) $this->db->insertid();
        $this->topicIds[] = $id;

        return $id;
    }
}
