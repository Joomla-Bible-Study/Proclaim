<?php

/**
 * Integration tests for the rules a public comment must satisfy.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Site\Model;

use CWM\Component\Proclaim\Administrator\Helper\Cwmparams;
use CWM\Component\Proclaim\Site\Model\CwmsermonModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A comment is accepted only when comments are on for the visitor, the visitor
 * holds the posting level, and the message is one the visitor may see. The
 * template that decides this comes from the menu or the default, never from the
 * request, and the submitted text is reduced to plain text.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmsermonModel::class)]
class CwmsermonCommentRulesTest extends IntegrationTestCase
{
    /**
     * A view level no visitor holds.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private const UNHELD_LEVEL = 4242424;

    /**
     * The database; every test runs inside a transaction that is rolled back.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Whether Cwmparams had a cached template before the test.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    private bool $hadTemplate = false;

    /**
     * Cwmparams' cached template before the test seeded its own.
     *
     * @var    object|null
     * @since  __DEPLOY_VERSION__
     */
    private ?object $savedTemplate = null;

    /**
     * Factory::$language before the test forced a language tag.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedLanguage = null;

    /**
     * The view levels of the guest the tests act as.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $levels = [];

    /**
     * Skip without a database, open a transaction, and act as a guest.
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

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        $this->savedLanguage = $this->silenceDateLanguageWarnings();

        $this->hadTemplate = isset(Cwmparams::$templateTable);

        if ($this->hadTemplate) {
            $this->savedTemplate = Cwmparams::$templateTable;
        }

        $guest = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById(0);
        Factory::getApplication()->loadIdentity($guest);

        $this->levels = array_map('intval', $guest->getAuthorisedViewLevels());
        $this->assertNotEmpty($this->levels, 'The guest holds no view levels.');
    }

    /**
     * Roll back, and put back any template Cwmparams had cached.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection lost; nothing to roll back.
            }
        }

        if ($this->hadTemplate && $this->savedTemplate !== null) {
            Cwmparams::$templateTable = $this->savedTemplate;
        }

        Factory::$language = $this->savedLanguage;

        parent::tearDown();
    }

    /**
     * A published message in a level the visitor holds takes comments.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment on a visible message is allowed')]
    public function testVisibleMessageIsAllowed(): void
    {
        $this->seedTemplate($this->levels[0], $this->levels[0]);

        self::assertNull($this->createModel()->getCommentPostingError($this->insertStudy(1, $this->levels[0])));
    }

    /**
     * A message in a view level the visitor does not hold is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment on a message in a view level the visitor lacks is refused')]
    public function testMessageInUnheldLevelIsRefused(): void
    {
        $this->seedTemplate($this->levels[0], $this->levels[0]);

        self::assertNotNull($this->createModel()->getCommentPostingError($this->insertStudy(1, self::UNHELD_LEVEL)));
    }

    /**
     * An unpublished message is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment on an unpublished message is refused')]
    public function testUnpublishedMessageIsRefused(): void
    {
        $this->seedTemplate($this->levels[0], $this->levels[0]);

        self::assertNotNull($this->createModel()->getCommentPostingError($this->insertStudy(0, $this->levels[0])));
    }

    /**
     * A message that is not yet due, or is past its end date, is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment on a message outside its publish dates is refused')]
    public function testMessageOutsidePublishDatesIsRefused(): void
    {
        $this->seedTemplate($this->levels[0], $this->levels[0]);
        $model = $this->createModel();

        $future = $this->insertStudy(1, $this->levels[0], '2999-01-01 00:00:00');
        $past   = $this->insertStudy(1, $this->levels[0], null, '2000-01-01 00:00:00');

        self::assertNotNull($model->getCommentPostingError($future));
        self::assertNotNull($model->getCommentPostingError($past));
    }

    /**
     * A message that does not exist is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment on a missing message is refused')]
    public function testMissingMessageIsRefused(): void
    {
        $this->seedTemplate($this->levels[0], $this->levels[0]);

        self::assertNotNull($this->createModel()->getCommentPostingError(0));
    }

    /**
     * Comments switched off, or open only to a level the visitor lacks, are refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment is refused when comments are off or the posting level is not held')]
    public function testDisabledCommentsAreRefused(): void
    {
        $study = $this->insertStudy(1, $this->levels[0]);

        $this->seedTemplate(0, $this->levels[0]);
        self::assertNotNull($this->createModel()->getCommentPostingError($study), 'show_comments off');

        $this->seedTemplate($this->levels[0], self::UNHELD_LEVEL);
        self::assertNotNull($this->createModel()->getCommentPostingError($study), 'posting level not held');

        $this->seedTemplate(self::UNHELD_LEVEL, $this->levels[0]);
        self::assertNotNull($this->createModel()->getCommentPostingError($study), 'viewing level not held');
    }

    /**
     * The request cannot pick the template whose settings apply.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the template id in the request does not choose the comment template')]
    public function testRequestCannotChooseTemplate(): void
    {
        $this->seedTemplate($this->levels[0], $this->levels[0]);
        Factory::getApplication()->getInput()->set('t', 7);

        try {
            self::assertSame(1, $this->createModel()->getCommentTemplateId());
        } finally {
            Factory::getApplication()->getInput()->set('t', null);
        }
    }

    /**
     * A link's template that auto-publishes does not override a default that moderates.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a request template that auto-publishes cannot lift moderation set by the default')]
    public function testRequestTemplateCannotLiftModeration(): void
    {
        $this->setDefaultTemplate($this->levels[0], $this->levels[0], 0);
        $other = $this->insertTemplate($this->levels[0], $this->levels[0], 1);

        self::assertSame(0, $this->stateWithRequestTemplate($other));
    }

    /**
     * Both templates allowing it publishes the comment.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment is published when both templates auto-publish')]
    public function testBothTemplatesAutoPublish(): void
    {
        $this->setDefaultTemplate($this->levels[0], $this->levels[0], 1);
        $other = $this->insertTemplate($this->levels[0], $this->levels[0], 1);

        self::assertSame(1, $this->stateWithRequestTemplate($other));
    }

    /**
     * A request template that requires a level the visitor lacks refuses the comment.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a comment is refused when the request template needs a posting level the visitor lacks')]
    public function testRequestTemplatePostingLevelIsEnforced(): void
    {
        $this->setDefaultTemplate($this->levels[0], $this->levels[0], 0);
        $other = $this->insertTemplate($this->levels[0], self::UNHELD_LEVEL, 0);
        $study = $this->insertStudy(1, $this->levels[0]);

        $input = Factory::getApplication()->getInput();
        $input->set('t', $other);

        try {
            self::assertNotNull($this->createModel()->getCommentPostingError($study));
        } finally {
            $input->set('t', null);
        }
    }

    /**
     * A request template that does not exist adds nothing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('an unknown request template is ignored')]
    public function testUnknownRequestTemplateIsIgnored(): void
    {
        $this->setDefaultTemplate($this->levels[0], $this->levels[0], 1);

        self::assertSame(1, $this->stateWithRequestTemplate(987654321));
    }

    /**
     * Markup is removed from the submitted fields, plain text with a "<" survives,
     * and an invalid email is dropped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('submitted comment fields are reduced to plain text')]
    public function testSubmittedFieldsArePlainText(): void
    {
        $input = Factory::getApplication()->getInput();
        $input->set('full_name', '<script>alert(1)</script>Eve');
        $input->set('comment_text', 'Love<3 <img src=x onerror=alert(1)> this');
        $input->set('user_email', '"><script>@x.test');

        $submitted = $this->createModel()->getSubmittedComment();

        foreach (['full_name', 'comment_text', 'user_email'] as $key) {
            $input->set($key, null);
        }

        self::assertStringNotContainsString('<script', $submitted['full_name']);
        self::assertStringNotContainsString('<img', $submitted['comment_text']);
        self::assertStringContainsString('Love<3', $submitted['comment_text']);
        self::assertSame('', $submitted['user_email']);
    }

    /**
     * The admin comments list escapes the name, text and date it prints.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the admin comments list escapes what it prints')]
    public function testAdminListEscapesComment(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/tmpl/cwmcomments/default.php');

        self::assertNotSame('', $source);

        self::assertStringContainsString('$this->escape($item->full_name)', $source);
        self::assertStringContainsString('$this->escape(mb_substr((string) $item->comment_text', $source);
        self::assertStringNotContainsString('echo $item->full_name', $source);
    }

    /**
     * Cache a template with these view levels, as the one the comment resolves to.
     *
     * @param   int  $show    show_comments level, 0 for off
     * @param   int  $access  comment_access level
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function seedTemplate(int $show, int $access): void
    {
        $params = new Registry();
        $params->set('show_comments', (string) $show);
        $params->set('comment_access', (string) $access);

        $template         = new \stdClass();
        $template->id     = 1;
        $template->params = $params;

        Cwmparams::$templateTable = $template;
        Cwmparams::$templateId    = 1;
    }

    /**
     * Make the default template (id 1) carry these comment settings, inside the
     * test's transaction, and drop Cwmparams' cached template.
     *
     * @param   int  $show     show_comments level
     * @param   int  $access   comment_access level
     * @param   int  $publish  comment_publish value
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function setDefaultTemplate(int $show, int $access, int $publish): void
    {
        $this->db->setQuery(
            'UPDATE ' . $this->db->quoteName('#__bsms_templates')
            . ' SET ' . $this->db->quoteName('params') . ' = ' . $this->db->quote($this->templateParams($show, $access, $publish))
            . ', ' . $this->db->quoteName('published') . ' = 1'
            . ' WHERE ' . $this->db->quoteName('id') . ' = 1'
        )->execute();

        if ($this->db->getAffectedRows() < 1) {
            $this->markTestSkipped('The default template (id 1) does not exist in the test database.');
        }

        Cwmparams::$templateId = 0;
    }

    /**
     * Insert a published template with these comment settings.
     *
     * @param   int  $show     show_comments level
     * @param   int  $access   comment_access level
     * @param   int  $publish  comment_publish value
     *
     * @return  int  The new template's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertTemplate(int $show, int $access, int $publish): int
    {
        $row = (object) [
            'type'      => 'comment rules fixture',
            'published' => 1,
            'params'    => $this->templateParams($show, $access, $publish),
            'title'     => 'comment rules fixture',
        ];
        $this->db->insertObject('#__bsms_templates', $row, 'id');

        return (int) $this->db->insertid();
    }

    /**
     * Template params JSON carrying the comment settings.
     *
     * @param   int  $show     show_comments level
     * @param   int  $access   comment_access level
     * @param   int  $publish  comment_publish value
     *
     * @return  string  The params JSON
     *
     * @since   __DEPLOY_VERSION__
     */
    private function templateParams(int $show, int $access, int $publish): string
    {
        return (string) json_encode([
            'show_comments'   => (string) $show,
            'comment_access'  => (string) $access,
            'comment_publish' => (string) $publish,
        ]);
    }

    /**
     * The publish state a comment would be stored with when the request names a template.
     *
     * @param   int  $templateId  The template in the request's t
     *
     * @return  int  The state the comment would be stored with
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function stateWithRequestTemplate(int $templateId): int
    {
        $input = Factory::getApplication()->getInput();
        $input->set('t', $templateId);

        try {
            return $this->createModel()->getCommentPublishState();
        } finally {
            $input->set('t', null);
        }
    }

    /**
     * Insert a message for the test.
     *
     * @param   int          $published  Published state
     * @param   int          $access     View level
     * @param   string|null  $up         publish_up, null for none
     * @param   string|null  $down       publish_down, null for none
     *
     * @return  int  The new message's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertStudy(int $published, int $access, ?string $up = null, ?string $down = null): int
    {
        $study = (object) [
            'published'    => $published,
            'access'       => $access,
            'studytitle'   => 'comment rules fixture',
            'alias'        => $this->uniqueAlias('commentrules-study'),
            'language'     => '*',
            'publish_up'   => $up ?? $this->db->getNullDate(),
            'publish_down' => $down ?? $this->db->getNullDate(),
        ];
        $this->db->insertObject('#__bsms_studies', $study, 'id');

        return (int) $this->db->insertid();
    }

    /**
     * A site CwmsermonModel built through the MVC factory, ignoring the request.
     *
     * @return  CwmsermonModel  The model under test
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function createModel(): CwmsermonModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        /** @var CwmsermonModel $model */
        $model = $factory->createModel('Cwmsermon', 'Site', ['ignore_request' => true]);

        $this->assertInstanceOf(CwmsermonModel::class, $model);

        return $model;
    }
}
