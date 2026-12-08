<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Helper\CwmscriptureHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmmessageModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Saving a message again keeps the book of a reference whose text no longer parses.
 *
 * The edit form reloads each reference's stored text, and the save parses it again.
 * The parser knows English names and the editor's own language only, so a reference
 * typed in another language, such as "Johannes 3:16" from a German editor, doesn't
 * parse when an English editor saves the message. Unchanged text keeps the book,
 * chapter and verse it was saved with; changed text that doesn't parse is still
 * stored unresolved, so the editor can correct it. A reference stored with a book
 * but no text shows its formatted text, or its book's name, so saving doesn't drop
 * it; where that text doesn't parse, the save keeps the stored book for it.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmessageScriptureResaveTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The id of the fixture study.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $studyId = 0;

    /**
     * The ids of the copy studies a test inserted, for tearDown() to delete.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $copyIds = [];

    /**
     * Factory::$language before setUp() forced a language tag.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousLanguage = null;

    /**
     * Skip without a test database. Otherwise force en-GB, open a transaction and insert the fixture study.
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

        $this->previousLanguage = $this->silenceDateLanguageWarnings();

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        $study = (object) [
            'published'  => 0,
            'studytitle' => 'scripture re-save fixture',
            'alias'      => $this->uniqueAlias('cwmmessagescriptureresave-study'),
            'language'   => '*',
        ];
        $this->db->insertObject('#__bsms_studies', $study, 'id');
        $this->studyId = (int) $this->db->insertid();
    }

    /**
     * Roll back, delete the fixture rows by id, and restore the language.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->db->transactionRollback(true);

            foreach (array_filter([$this->studyId, ...$this->copyIds]) as $id) {
                $this->db->setQuery(
                    $this->db->createQuery()
                        ->delete($this->db->quoteName('#__bsms_study_scriptures'))
                        ->where($this->db->quoteName('study_id') . ' = ' . (int) $id)
                )->execute();
                $this->db->setQuery(
                    $this->db->createQuery()
                        ->delete($this->db->quoteName('#__bsms_studies'))
                        ->where($this->db->quoteName('id') . ' = ' . (int) $id)
                )->execute();
            }

            Factory::$language = $this->previousLanguage;
        }

        parent::tearDown();
    }

    /**
     * Store one reference row for the fixture study, as an earlier save left it.
     *
     * @param   int     $book        Book number, or 0 for an unresolved reference
     * @param   int     $chapter     Chapter the reference begins in
     * @param   int     $verse       Verse the reference begins and ends at
     * @param   string  $text        The reference text as typed
     * @param   int     $chapterEnd  Chapter the reference ends in, or 0 for the one it begins in
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function storeReference(int $book, int $chapter, int $verse, string $text, int $chapterEnd = 0): void
    {
        $row = (object) [
            'study_id'       => $this->studyId,
            'ordering'       => 0,
            'booknumber'     => $book,
            'chapter_begin'  => $chapter,
            'verse_begin'    => $verse,
            'chapter_end'    => $chapterEnd > 0 ? $chapterEnd : $chapter,
            'verse_end'      => $verse,
            'bible_version'  => '',
            'reference_text' => $text,
        ];
        $this->db->insertObject('#__bsms_study_scriptures', $row);
    }

    /**
     * Save the scripture subform the way save() does, with the study id in state.
     *
     * @param   array<int, array<string, string>>  $entries  Subform rows of ['reference_text' => ..., 'bible_version' => ...]
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function resave(array $entries): void
    {
        // No mock: the model only carries the state saveScriptures() reads. save()
        // has populated that state by the time it gets here, so mark it as set.
        $model = (new \ReflectionClass(CwmmessageModel::class))->newInstanceWithoutConstructor();
        $model->setState('cwmmessage.id', $this->studyId);
        (new \ReflectionProperty($model, '__state_set'))->setValue($model, true);

        (new \ReflectionMethod(CwmmessageModel::class, 'saveScriptures'))->invokeArgs($model, [$entries]);
    }

    /**
     * The fixture study's reference rows, in order.
     *
     * @return  array<int, array<string, int|string>>  One row per reference
     *
     * @since   __DEPLOY_VERSION__
     */
    private function storedRows(): array
    {
        return $this->storedRowsFor($this->studyId);
    }

    /**
     * A study's reference rows, in order.
     *
     * @param   int  $studyId  The study whose rows to read
     *
     * @return  array<int, array<string, int|string>>  One row per reference
     *
     * @since   __DEPLOY_VERSION__
     */
    private function storedRowsFor(int $studyId): array
    {
        $rows = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName([
                    'ordering', 'booknumber', 'chapter_begin', 'verse_begin',
                    'chapter_end', 'verse_end', 'bible_version', 'reference_text',
                ]))
                ->from($this->db->quoteName('#__bsms_study_scriptures'))
                ->where($this->db->quoteName('study_id') . ' = ' . $studyId)
                ->order($this->db->quoteName('ordering') . ' ASC')
        )->loadAssocList();

        return array_map(
            static fn (array $row): array => [
                'ordering'       => (int) $row['ordering'],
                'booknumber'     => (int) $row['booknumber'],
                'chapter_begin'  => (int) $row['chapter_begin'],
                'verse_begin'    => (int) $row['verse_begin'],
                'chapter_end'    => (int) $row['chapter_end'],
                'verse_end'      => (int) $row['verse_end'],
                'bible_version'  => (string) $row['bible_version'],
                'reference_text' => (string) $row['reference_text'],
            ],
            $rows
        );
    }

    /**
     * An unchanged text that doesn't parse keeps the book, chapter and verse it was saved with.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('An unchanged text that no longer parses keeps its book')]
    public function testUnchangedTextThatNoLongerParsesKeepsItsBook(): void
    {
        $this->assertNull(
            CwmscriptureHelper::parseReference('Johannes 3:16'),
            'The test needs a language that does not parse the German name.'
        );

        $this->storeReference(143, 3, 16, 'Johannes 3:16');

        $this->resave([['reference_text' => 'Johannes 3:16', 'bible_version' => '']]);

        $this->assertSame(
            [[
                'ordering'       => 0,
                'booknumber'     => 143,
                'chapter_begin'  => 3,
                'verse_begin'    => 16,
                'chapter_end'    => 3,
                'verse_end'      => 16,
                'bible_version'  => '',
                'reference_text' => 'Johannes 3:16',
            ]],
            $this->storedRows(),
            'Saving the message again must not turn John 3:16 into an unresolved reference.'
        );
    }

    /**
     * The kept reference takes its position and Bible version from the submitted form.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A kept reference takes its ordering and version from the form')]
    public function testOrderingAndVersionComeFromTheSubmission(): void
    {
        $this->storeReference(143, 3, 16, 'Johannes 3:16');

        $this->resave([
            ['reference_text' => 'Genesis 1:1', 'bible_version' => ''],
            ['reference_text' => 'Johannes 3:16', 'bible_version' => 'kjv'],
        ]);

        $rows = $this->storedRows();

        $this->assertCount(2, $rows);
        $this->assertSame([0, 101], [$rows[0]['ordering'], $rows[0]['booknumber']]);
        $this->assertSame(
            [1, 143, 3, 16, 'kjv', 'Johannes 3:16'],
            [
                $rows[1]['ordering'],
                $rows[1]['booknumber'],
                $rows[1]['chapter_begin'],
                $rows[1]['verse_begin'],
                $rows[1]['bible_version'],
                $rows[1]['reference_text'],
            ]
        );
    }

    /**
     * A changed text that doesn't parse is stored unresolved, so the editor can correct it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('An edited text that does not parse is stored unresolved')]
    public function testEditedTextThatDoesNotParseIsStoredUnresolved(): void
    {
        $this->storeReference(143, 3, 16, 'Johannes 3:16');

        $this->resave([['reference_text' => 'Johannes 3:17', 'bible_version' => '']]);

        $rows = $this->storedRows();

        $this->assertCount(1, $rows);
        $this->assertSame(
            [0, 0, 'Johannes 3:17'],
            [$rows[0]['booknumber'], $rows[0]['chapter_begin'], $rows[0]['reference_text']],
            'Only the exact stored text may borrow the stored book; anything else is the editor\'s new input.'
        );
    }

    /**
     * A text that parses is stored as parsed, even where the stored row says otherwise.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A text that parses is stored as parsed, not as stored')]
    public function testTextThatParsesIsStoredAsParsed(): void
    {
        $this->storeReference(101, 1, 1, 'John 3:16');

        $this->resave([['reference_text' => 'John 3:16', 'bible_version' => '']]);

        $rows = $this->storedRows();

        $this->assertCount(1, $rows);
        $this->assertSame(
            [143, 3, 16],
            [$rows[0]['booknumber'], $rows[0]['chapter_begin'], $rows[0]['verse_begin']],
            'The stored row is only a fallback for text the parser cannot read.'
        );
    }

    /**
     * A reference that was already unresolved stays unresolved.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A stored unresolved reference stays unresolved')]
    public function testStoredUnresolvedReferenceStaysUnresolved(): void
    {
        $this->storeReference(0, 0, 0, 'Johannes 3:16');

        $this->resave([['reference_text' => 'Johannes 3:16', 'bible_version' => '']]);

        $rows = $this->storedRows();

        $this->assertCount(1, $rows);
        $this->assertSame([0, 'Johannes 3:16'], [$rows[0]['booknumber'], $rows[0]['reference_text']]);
    }

    /**
     * Load the fixture study the way the edit form does, through a real model.
     *
     * @return  object  What getItem() returns
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function loadItem(): object
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        $model = $factory->createModel('Cwmmessage', 'Administrator', ['ignore_request' => true]);
        $input = Factory::getApplication()->getInput();
        $saved = $input->get('id');

        // getItem() takes the id from the request, as the edit form's load does.
        $input->set('id', $this->studyId);

        try {
            return $model->getItem();
        } finally {
            $input->set('id', $saved);
        }
    }

    /**
     * A reference stored with a book but no text shows its formatted text in the edit form.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('A reference stored without text shows its formatted text in the form')]
    public function testAReferenceStoredWithoutTextShowsItsFormattedText(): void
    {
        $this->storeReference(101, 1, 1, '');

        $expected = CwmscriptureHelper::formatReference(101, 1, 1, 1, 1);

        $this->assertNotSame('', $expected, 'The library must name Genesis for this check to mean anything.');
        $this->assertSame(
            [['reference_text' => $expected, 'bible_version' => '']],
            $this->loadItem()->scriptures,
            'An empty row submits as empty, and saving drops empty rows.'
        );
    }

    /**
     * A reference stored with a book but no text survives saving the form the editor was shown.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('A reference stored without text survives a save')]
    public function testAReferenceStoredWithoutTextSurvivesASave(): void
    {
        $this->storeReference(101, 1, 1, '');

        $this->resave($this->loadItem()->scriptures);

        $rows = $this->storedRows();

        $this->assertCount(1, $rows, 'Saving the message must not delete the reference.');
        $this->assertSame(
            [101, 1, 1, CwmscriptureHelper::formatReference(101, 1, 1, 1, 1)],
            [$rows[0]['booknumber'], $rows[0]['chapter_begin'], $rows[0]['verse_begin'], $rows[0]['reference_text']]
        );
    }

    /**
     * A book-only reference stored without text shows the book's name and survives a save.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('A book-only reference stored without text survives a save')]
    public function testABookOnlyReferenceStoredWithoutTextSurvivesASave(): void
    {
        $this->storeReference(119, 0, 0, '');

        $book  = CwmscriptureHelper::getBookName(119);
        $shown = $this->loadItem()->scriptures;

        $this->assertNotSame('', $book, 'The library must name Psalms for this check to mean anything.');
        $this->assertSame([['reference_text' => $book, 'bible_version' => '']], $shown);

        $this->resave($shown);

        $rows = $this->storedRows();

        $this->assertCount(1, $rows, 'Saving the message must not delete the reference.');
        $this->assertSame(
            [119, 0, $book],
            [$rows[0]['booknumber'], $rows[0]['chapter_begin'], $rows[0]['reference_text']],
            'The book name the form showed parses back as the whole book.'
        );
    }

    /**
     * A bare book name typed into the form is stored as the whole book.
     *
     * It used to be stored unresolved, with book 0, and so dropped out of the book
     * filter and the books landing page.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A bare book name typed into the form is stored as the whole book')]
    public function testATypedBareBookNameIsStoredAsTheWholeBook(): void
    {
        $this->resave([['reference_text' => 'Psalms', 'bible_version' => '']]);

        $rows = $this->storedRows();

        $this->assertCount(1, $rows);
        $this->assertSame(
            [119, 0, 0, 0, 0, 'Psalms'],
            [
                $rows[0]['booknumber'], $rows[0]['chapter_begin'], $rows[0]['verse_begin'],
                $rows[0]['chapter_end'], $rows[0]['verse_end'], $rows[0]['reference_text'],
            ]
        );
    }

    /**
     * A chapter range stored without text survives a save, and its formatted text
     * parses back to the same chapters.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('A chapter range stored without text survives a save')]
    public function testAChapterRangeStoredWithoutTextSurvivesASave(): void
    {
        $this->storeReference(143, 3, 0, '', 4);

        $shown  = $this->loadItem()->scriptures;
        $text   = $shown[0]['reference_text'];
        $parsed = CwmscriptureHelper::parseReference($text);

        $this->assertNotNull($parsed, 'The library reads a chapter range such as "John 3-4" since 1.1.30.');
        $this->assertSame([143, 3, 4], [$parsed->booknumber, $parsed->chapterBegin, $parsed->chapterEnd]);

        $this->resave($shown);

        $rows = $this->storedRows();

        $this->assertCount(1, $rows);
        $this->assertSame(
            [143, 3, 4, $text],
            [$rows[0]['booknumber'], $rows[0]['chapter_begin'], $rows[0]['chapter_end'], $rows[0]['reference_text']]
        );
    }

    /**
     * Insert a second study to stand for a copy, and remember it for tearDown().
     *
     * @return  int  The copy's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertCopyStudy(): int
    {
        $study = (object) [
            'published'  => 0,
            'studytitle' => 'scripture re-save fixture (copy)',
            'alias'      => $this->uniqueAlias('cwmmessagescriptureresave-copy'),
            'language'   => '*',
        ];

        $this->db->insertObject('#__bsms_studies', $study, 'id');

        return $this->copyIds[] = (int) $this->db->insertid();
    }

    /**
     * Save the scripture subform into a copy, as save() does after a Save as Copy.
     *
     * @param   int                                $copyId        The copy's id
     * @param   int                                $copySourceId  The original save() let stand in, or 0 for none
     * @param   array<int, array<string, string>>  $entries       Subform rows of ['reference_text' => ..., 'bible_version' => ...]
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function saveCopy(int $copyId, int $copySourceId, array $entries): void
    {
        $model = (new \ReflectionClass(CwmmessageModel::class))->newInstanceWithoutConstructor();
        $model->setState('cwmmessage.id', $copyId);
        (new \ReflectionProperty($model, '__state_set'))->setValue($model, true);
        (new \ReflectionProperty($model, 'copySourceId'))->setValue($model, $copySourceId);

        (new \ReflectionMethod(CwmmessageModel::class, 'saveScriptures'))->invokeArgs($model, [$entries]);
    }

    /**
     * A copy keeps the book of a text that doesn't parse, from the original it copies.
     *
     * The copy has no stored references of its own, so without the original's the
     * German name an English editor can't parse would be stored unresolved.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A copy keeps the book of text that does not parse, from its original')]
    public function testACopyKeepsTheBookOfTextThatDoesNotParse(): void
    {
        $this->assertNull(
            CwmscriptureHelper::parseReference('Johannes 3:16', allowBookOnly: true),
            'The test needs a language that does not parse the German name.'
        );

        $this->storeReference(143, 3, 16, 'Johannes 3:16');
        $original = $this->storedRows();
        $copyId   = $this->insertCopyStudy();

        $this->saveCopy($copyId, $this->studyId, [['reference_text' => 'Johannes 3:16', 'bible_version' => '']]);

        $this->assertSame($original, $this->storedRowsFor($copyId), 'The copy carries the original\'s reference.');
        $this->assertSame($original, $this->storedRows(), 'The original\'s rows are untouched.');
    }

    /**
     * Without an original to stand in, a copy stores such a text unresolved.
     *
     * save() leaves the source at 0 when the original isn't held for editing in
     * this session, so a copy request naming another message reads nothing of it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A copy without a held original stores such text unresolved')]
    public function testACopyWithoutAHeldOriginalStoresTheTextUnresolved(): void
    {
        $this->storeReference(143, 3, 16, 'Johannes 3:16');
        $copyId = $this->insertCopyStudy();

        $this->saveCopy($copyId, 0, [['reference_text' => 'Johannes 3:16', 'bible_version' => '']]);

        $rows = $this->storedRowsFor($copyId);

        $this->assertCount(1, $rows);
        $this->assertSame([0, 'Johannes 3:16'], [$rows[0]['booknumber'], $rows[0]['reference_text']]);
    }
}
