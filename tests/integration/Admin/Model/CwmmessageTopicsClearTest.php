<?php

/**
 * Integration tests for clearing a message's topics.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmmessageModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\ServiceProviderInterface;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Removing every topic from an existing message clears its topics, even when
 * its text names a topic. Topics are matched from the text only for a new
 * message that was given none.
 *
 * The topic writer runs through reflection on a model built with
 * ignore_request, with the message's ID in state, the way save() reaches it,
 * inside a transaction that is rolled back.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmessageTopicsClearTest extends IntegrationTestCase
{
    /**
     * A word no real topic is named, so matching from text finds only the
     * fixture topic.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string TOPIC = 'Zephyrinewords';

    /**
     * The database.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The fixture message's ID.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $studyId = 0;

    /**
     * The fixture topic's ID.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $topicId = 0;

    /**
     * Factory's language before the test replaced it to silence date warnings.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * Skip without a test database. Otherwise silence date language warnings,
     * register the real Proclaim component, open a transaction, and insert the
     * fixture message and a published topic its text names.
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

        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        // The topic writer builds its table through bootComponent('com_proclaim'),
        // which this harness can't resolve on its own; the legacy-server guard
        // test explains the same registration
        $container = Factory::getContainer()->createChild();

        /** @var ServiceProviderInterface $provider */
        $provider = require \dirname(__DIR__, 4) . '/admin/services/provider.php';
        $provider->register($container);

        ExtensionHelper::$extensions[ComponentInterface::class]['proclaim'] = $container->get(ComponentInterface::class);

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        $study = (object) [
            'published'  => 0,
            'studytitle' => 'topic clearing fixture',
            'alias'      => $this->uniqueAlias('cwmmessagetopicsclear-study'),
            'language'   => '*',
        ];
        $this->db->insertObject('#__bsms_studies', $study, 'id');
        $this->studyId = (int) $this->db->insertid();

        $topic = (object) ['topic_text' => self::TOPIC, 'published' => 1, 'language' => '*'];
        $this->db->insertObject('#__bsms_topics', $topic, 'id');
        $this->topicId = (int) $this->db->insertid();
    }

    /**
     * Roll back the fixtures and restore the language.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->db->transactionRollback(true);
            Factory::$language = $this->previousFactoryLanguage;
        }

        parent::tearDown();
    }

    /**
     * On an existing message, an empty list clears its topics, though the
     * text names one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('removing every topic from an existing message clears them')]
    public function testRemovingEveryTopicFromAnExistingMessageClearsThem(): void
    {
        $this->assign($this->topicId);

        $this->saveTopics('', false);

        $this->assertSame([], $this->topicsOf());
    }

    /**
     * A new message given no topics still has them matched from its text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('a new message given no topics has them matched from its text')]
    public function testANewMessageGivenNoTopicsHasThemMatchedFromItsText(): void
    {
        $this->saveTopics('', true);

        $this->assertSame([$this->topicId], $this->topicsOf());
    }

    /**
     * A list of topics is saved as given, new message or not.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('a list of topics is saved as given')]
    public function testAListOfTopicsIsSavedAsGiven(): void
    {
        $this->saveTopics((string) $this->topicId, false);

        $this->assertSame([$this->topicId], $this->topicsOf());
    }

    /**
     * save() decides once whether the message is new, after the front end's
     * a_id is folded in, and passes that to every topic save.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('save() tells every topic save whether the message is new')]
    public function testSaveTellsEveryTopicSaveWhetherTheMessageIsNew(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/src/Model/CwmmessageModel.php');

        $this->assertMatchesRegularExpression(
            '/\$data\[\'id\'] = \$input->get\(\'a_id\'\);\s*}\s*(?:\/\/[^\n]*\s*)*\$matchTopics = empty\(\$data\[\'id\']\);/',
            $source,
            'save() must decide whether the message is new right after the front end\'s a_id is folded in.'
        );
        $this->assertSame(
            substr_count($source, '$this->saveTopics('),
            substr_count($source, '$this->saveTopics($topicsData, $studyIntro, $studyText, $language, $matchTopics);')
        );
    }

    /**
     * Run the model's topic writer for the fixture message, with text that
     * names the fixture topic.
     *
     * @param   string  $topics         The submitted topics, comma-separated
     * @param   bool    $matchFromText  Whether to match topics from the text
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    private function saveTopics(string $topics, bool $matchFromText): void
    {
        // ignore_request marks the state set, so getState() reads it instead of populating it
        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase(Factory::getContainer()->get(DatabaseInterface::class));

        $model = $factory->createModel('Cwmmessage', 'Administrator', ['ignore_request' => true]);
        $model->setState('cwmmessage.id', $this->studyId);

        (new \ReflectionMethod(CwmmessageModel::class, 'saveTopics'))
            ->invoke($model, $topics, 'A message about ' . self::TOPIC . '.', '', '*', $matchFromText);
    }

    /**
     * Give the fixture message a topic.
     *
     * @param   int  $topicId  The topic
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function assign(int $topicId): void
    {
        $row = (object) ['study_id' => $this->studyId, 'topic_id' => $topicId];
        $this->db->insertObject('#__bsms_studytopics', $row, 'id');
    }

    /**
     * The fixture message's topics.
     *
     * @return  int[]  Topic IDs
     *
     * @since   __DEPLOY_VERSION__
     */
    private function topicsOf(): array
    {
        return array_map('intval', $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('topic_id'))
                ->from($this->db->quoteName('#__bsms_studytopics'))
                ->where($this->db->quoteName('study_id') . ' = ' . $this->studyId)
        )->loadColumn());
    }
}
