<?php

/**
 * Integration tests executing the CSV importer's write path.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmcsvimportHelper;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The importer's INSERTs, UPDATEs and lookups are being moved from quote()d
 * literals to bound parameters, and until now nothing executed them — the
 * existing tests cover date parsing and a source-level rule. A conversion
 * mistake here would surface on the next real import of somebody's data,
 * which is the worst possible place.
 *
 * So the write path runs, against the real database, inside a rolled-back
 * transaction: a full row import, the duplicate-then-update branch, and each
 * resolve-or-create lookup both finding and creating. Values include quotes
 * and commas on purpose — the characters quoting exists for are the ones a
 * broken bind mangles first.
 *
 * @since  10.7.0
 */
#[CoversClass(CwmcsvimportHelper::class)]
class CsvImportWritePathTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver|null
     * @since  10.7.0
     */
    private ?DatabaseDriver $db = null;

    /**
     * Factory::$language before setUp() gave the language a tag.
     *
     * @var    mixed
     * @since  10.7.11
     */
    private mixed $previousLanguage = null;

    /**
     * Whether setUp() gave the language a tag, for tearDown() to undo.
     *
     * @var    bool
     * @since  10.7.11
     */
    private bool $languageForced = false;

    /**
     * Skip without a test database. Otherwise open a transaction, reset the importer's
     * state and give the language a tag: a topic lookup that misses compares each topic's
     * shown name, which reads it.
     *
     * @return  void
     *
     * @since   10.7.0
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);
        CwmcsvimportHelper::resetState();

        $this->previousLanguage = $this->silenceDateLanguageWarnings();
        $this->languageForced   = true;
    }

    /**
     * Roll back the transaction setUp() opened, reset the importer's state and restore
     * the language.
     *
     * @return  void
     *
     * @since   10.7.0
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

        CwmcsvimportHelper::resetState();

        if ($this->languageForced) {
            Factory::$language = $this->previousLanguage;
        }

        parent::tearDown();
    }

    /**
     * A row whose values carry the characters quoting exists for.
     *
     * @return  array<string, string>  An import row's values, keyed by importer field name
     *
     * @since   10.7.0
     */
    private static function row(): array
    {
        return [
            'studytitle'  => "O'Brien's \"Test\", part 1",
            'studydate'   => '2030-07-04',
            'studyintro'  => "Intro with 'quotes', commas, and a\nnewline",
            'studytext'   => 'Body text',
            'studynumber' => '42',
            'series'      => "Importer's Fixture Series",
            'location'    => '',
            'messagetype' => '',
            'teacher'     => "D'Angelo Fixture",
            'language'    => '*',
        ];
    }

    /**
     * importRow() imports a new row: the stored title keeps its quotes, the intro keeps its
     * quotes and commas, and the auto-created series is linked.
     *
     * @return  void
     *
     * @since   10.7.0
     */
    #[TestDox('a new row imports, and every quoted character survives')]
    public function testInsertNewRow(): void
    {
        $result = CwmcsvimportHelper::importRow(self::row(), ['auto_create' => true, 'default_published' => 0]);

        $this->assertSame('imported', $result['status'] ?? '', json_encode($result));

        $stored = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'studytitle', 'studyintro', 'series_id']))
                ->from($this->db->quoteName('#__bsms_studies'))
                ->where($this->db->quoteName('studydate') . ' = ' . $this->db->quote('2030-07-04 00:00:00'))
        )->loadObject();

        $this->assertNotNull($stored, 'The imported study is not in the table.');
        $this->assertSame(self::row()['studytitle'], $stored->studytitle, 'Quoting mangled the title.');
        $this->assertStringContainsString("'quotes', commas", $stored->studyintro);
        $this->assertGreaterThan(0, (int) $stored->series_id, 'The auto-created series was not linked.');
    }

    /**
     * With duplicate_handling set to update, importing the same row again reports it
     * imported and replaces the stored intro.
     *
     * @return  void
     *
     * @since   10.7.0
     */
    #[TestDox('a duplicate row takes the update branch and the fields land')]
    public function testUpdateExistingRow(): void
    {
        CwmcsvimportHelper::importRow(self::row(), ['auto_create' => true, 'default_published' => 0]);

        $second               = self::row();
        $second['studyintro'] = "Updated intro, still with 'quotes'";

        // duplicate_handling defaults to skip; the update branch is opt-in,
        // and it reports 'imported' — the caller-facing outcome, not the path.
        $result = CwmcsvimportHelper::importRow(
            $second,
            ['auto_create' => true, 'default_published' => 0, 'duplicate_handling' => 'update']
        );

        $this->assertSame('imported', $result['status'] ?? '', json_encode($result));

        $intro = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('studyintro'))
                ->from($this->db->quoteName('#__bsms_studies'))
                ->where($this->db->quoteName('studydate') . ' = ' . $this->db->quote('2030-07-04 00:00:00'))
        )->loadResult();

        $this->assertSame($second['studyintro'], $intro);
    }

    /**
     * Each resolve-or-create lookup, for teacher, series, location, message type and topic,
     * creates a row for a name holding an apostrophe, then returns the same id when asked
     * again with creation off.
     *
     * @return  void
     *
     * @since   10.7.0
     */
    #[TestDox('each lookup creates once and then finds what it created')]
    public function testResolveOrCreateRoundTrips(): void
    {
        foreach (
            [
                'resolveOrCreateTeacher'     => "Rose O'Fixture",
                'resolveOrCreateSeries'      => "Series with, comma and 'quote'",
                'resolveOrCreateLocation'    => "St. Mary's Fixture Hall",
                'resolveOrCreateMessageType' => "Q&A 'Fixture'",
                'resolveOrCreateTopic'       => "Topic o' fixtures",
            ] as $method => $name
        ) {
            $created = CwmcsvimportHelper::$method($name, true);
            $this->assertGreaterThan(0, $created, "$method failed to create.");

            // ⚠️ The round trip is the quoting test: a LOWER() lookup whose
            // bind mangles the apostrophe creates a second row instead of
            // finding the first.
            $found = CwmcsvimportHelper::$method($name, false);
            $this->assertSame($created, $found, "$method did not find the row it just created.");
        }
    }

    /**
     * A new row whose episode number overlaps another message's in the same
     * series fails with the conflict named, as the message form refuses it,
     * and nothing is written for it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a new row overlapping another episode number is refused')]
    public function testANewRowOverlappingAnEpisodeIsRefused(): void
    {
        CwmcsvimportHelper::importRow(self::row(), ['auto_create' => true, 'default_published' => 0]);

        $second                = self::row();
        $second['studytitle']  = 'Second fixture message';
        $second['studydate']   = '2030-07-11';
        $second['studynumber'] = '41+42';

        $result = CwmcsvimportHelper::importRow($second, ['auto_create' => true, 'default_published' => 0]);

        $this->assertSame('error', $result['status'] ?? '', json_encode($result));
        $this->assertSame('studynumber', $result['field'] ?? '');
        $this->assertSame(
            Text::sprintf('JBS_CSV_EPISODE_CONFLICT', '41+42', self::row()['studytitle'], '42'),
            $result['message'] ?? ''
        );
        $this->assertSame(0, $this->countTitled('Second fixture message'), 'The refused row was written.');
    }

    /**
     * Updating a row to a number another message in its series covers fails
     * the same way, and leaves the stored number alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an update overlapping another episode number is refused')]
    public function testAnUpdateOverlappingAnEpisodeIsRefused(): void
    {
        $settings = ['auto_create' => true, 'default_published' => 0];

        CwmcsvimportHelper::importRow(self::row(), $settings);

        $other                = self::row();
        $other['studytitle']  = 'Neighbouring fixture message';
        $other['studydate']   = '2030-07-18';
        $other['studynumber'] = '44';
        CwmcsvimportHelper::importRow($other, $settings);

        $update                = self::row();
        $update['studynumber'] = '43+44';

        $result = CwmcsvimportHelper::importRow($update, $settings + ['duplicate_handling' => 'update']);

        $this->assertSame('error', $result['status'] ?? '', json_encode($result));
        $this->assertSame(
            Text::sprintf('JBS_CSV_EPISODE_CONFLICT', '43+44', 'Neighbouring fixture message', '44'),
            $result['message'] ?? ''
        );

        $stored = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('studynumber'))
                ->from($this->db->quoteName('#__bsms_studies'))
                ->where($this->db->quoteName('studydate') . ' = ' . $this->db->quote('2030-07-04 00:00:00'))
        )->loadResult();

        $this->assertSame('42', $stored, 'The refused update changed the stored number.');
    }

    /**
     * An update that leaves the number and series as they were imports even when
     * another message already overlaps that number, as re-saving it on the form does.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an update keeping its number imports beside an overlap that already exists')]
    public function testAnUpdateKeepingItsNumberImportsBesideAnExistingOverlap(): void
    {
        $settings = ['auto_create' => true, 'default_published' => 0];

        CwmcsvimportHelper::importRow(self::row(), $settings);

        $seriesId = (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('series_id'))
                ->from($this->db->quoteName('#__bsms_studies'))
                ->where($this->db->quoteName('studydate') . ' = ' . $this->db->quote('2030-07-04 00:00:00'))
        )->loadResult();

        // Saved before overlaps were refused, so it skips every check.
        $overlap = (object) [
            'studytitle'  => 'Earlier overlapping message',
            'alias'       => 'earlier-overlapping-message-' . bin2hex(random_bytes(4)),
            'studydate'   => '2030-07-11 00:00:00',
            'series_id'   => $seriesId,
            'studynumber' => '41+42',
            'published'   => 0,
            'access'      => 1,
            'language'    => '*',
        ];
        $this->db->insertObject('#__bsms_studies', $overlap);

        $update               = self::row();
        $update['studyintro'] = 'Intro updated, number unchanged';

        $result = CwmcsvimportHelper::importRow($update, $settings + ['duplicate_handling' => 'update']);

        $this->assertSame('imported', $result['status'] ?? '', json_encode($result));
    }

    /**
     * How many messages carry the given title.
     *
     * @param   string  $title  The title.
     *
     * @return  int  The count
     *
     * @since   __DEPLOY_VERSION__
     */
    private function countTitled(string $title): int
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__bsms_studies'))
                ->where($this->db->quoteName('studytitle') . ' = ' . $this->db->quote($title))
        )->loadResult();
    }
}
