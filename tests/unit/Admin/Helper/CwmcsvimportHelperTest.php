<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmcsvimportHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Factory;

/**
 * Regression tests for #1539, found during a Helper-folder-wide bug-hunting
 * review (sequel to #1521-#1528).
 *
 * @since  10.5.6
 */
class CwmcsvimportHelperTest extends ProclaimTestCase
{
    /**
     * PHP 8.4 deprecates calling fputcsv() without $escape, so every template
     * download raised a deprecation on 8.4 and 8.5 sites. This collects the
     * deprecations raised while the template is built. PHP 8.3 raises none
     * either way, so the test only bites on the 8.4 and 8.5 CI jobs. Passing
     * '\\', the old default, must not change a byte of the template.
     *
     * @return  void
     *
     * @since   10.7.8
     */
    public function testGenerateTemplateRaisesNoDeprecationAndIsUnchanged(): void
    {
        $deprecations = [];

        set_error_handler(
            static function (int $errno, string $message) use (&$deprecations): bool {
                $deprecations[] = $message;

                return true;
            },
            E_DEPRECATED | E_USER_DEPRECATED
        );

        try {
            $csv = CwmcsvimportHelper::generateTemplate();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
        $this->assertSame(
            "Title,Date,Teacher,Series,Location,Type,Scripture,Topics,Introduction,Body,Number,Published\n"
            . '"The Good Samaritan",2024-01-15,"Pastor John Smith","Parables of Jesus","Main Sanctuary",Sermon,'
            . '"Luke 10:25-37; Luke 10:38-42","Parables, Compassion, Love",'
            . "\"A study of the parable of the Good Samaritan\",,1,Published\n",
            $csv
        );
    }

    /**
     * A day above 12 falls through to d/m/Y instead of overflowing m/d/Y.
     *
     * parseDate() tried 'm/d/Y' before 'd/m/Y' using createFromFormat()
     * non-strictly and without checking getLastErrors(). PHP's lenient
     * component overflow means a clearly non-US date like "25/03/2024"
     * (day > 12) was silently accepted by the 'm/d/Y' branch -- month 25
     * rolls over into a different year/month entirely -- instead of falling
     * through to 'd/m/Y', silently corrupting the imported studydate.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testParseDateFallsThroughToDayMonthYearWhenMonthOverflows(): void
    {
        $this->assertSame(
            '2024-03-25',
            CwmcsvimportHelper::parseDate('25/03/2024'),
            'day > 12 must fall through to d/m/Y instead of overflowing m/d/Y into a nonsense date -- see #1539'
        );
    }

    /**
     * parseDate() still reads 01/15/2024 month first, as 15 January.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testParseDateStillPrefersMonthDayYearForGenuinelyAmbiguousDates(): void
    {
        // Both m/d/Y and d/m/Y could parse this; the fix must not change the
        // existing (documented) US-first preference for the truly ambiguous case.
        $this->assertSame('2024-01-15', CwmcsvimportHelper::parseDate('01/15/2024'));
    }

    /**
     * parseDate() reads 15/01/2024 day first, as 15 January.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testParseDateAcceptsValidDayMonthYear(): void
    {
        $this->assertSame('2024-01-15', CwmcsvimportHelper::parseDate('15/01/2024'));
    }

    /**
     * parseDate() returns null for 13/13/2024, which no format can read without rolling over.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testParseDateRejectsAnOutOfRangeDateInEveryFormat(): void
    {
        // Neither m/d/Y nor d/m/Y can make sense of month=13; must not silently
        // roll over into a different date via strtotime() either.
        $this->assertNull(CwmcsvimportHelper::parseDate('13/13/2024'));
    }

    /**
     * parseDate() accepts an ISO date.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testParseDateAcceptsIsoFormat(): void
    {
        $this->assertSame('2024-01-15', CwmcsvimportHelper::parseDate('2024-01-15'));
    }

    /**
     * parseDate() accepts a date with a named month, such as Jan 15, 2024.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testParseDateAcceptsNamedMonthFormat(): void
    {
        $this->assertSame('2024-01-15', CwmcsvimportHelper::parseDate('Jan 15, 2024'));
    }

    /**
     * parseDate() returns null for null, an empty string or whitespace.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testParseDateReturnsNullForEmptyInput(): void
    {
        $this->assertNull(CwmcsvimportHelper::parseDate(null));
        $this->assertNull(CwmcsvimportHelper::parseDate(''));
        $this->assertNull(CwmcsvimportHelper::parseDate('   '));
    }

    /**
     * updateExistingRow() resolved the location via resolveOrCreateLocation()
     * directly, bypassing the access-control check that processLocation()
     * enforces on the insert path (importRow()) -- "must be within the
     * current user's accessible locations to avoid cross-campus leaks", per
     * processLocation()'s own docblock. A restricted (non-core.admin) user's
     * CSV update could silently move a study to a campus/location they
     * aren't authorized to write to.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testUpdateExistingRowUsesProcessLocationForAccessControl(): void
    {
        $reflection = new \ReflectionMethod(CwmcsvimportHelper::class, 'updateExistingRow');
        $lines      = file($reflection->getFileName());
        $body       = implode(
            '',
            \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
        );

        $this->assertDoesNotMatchRegularExpression(
            '/\$locationId\s*=\s*self::resolveOrCreateLocation\(/',
            $body,
            'must not resolve the location via the unchecked resolveOrCreateLocation() -- see #1539'
        );
        $this->assertMatchesRegularExpression(
            '/\$locationId\s*=\s*self::processLocation\(/',
            $body,
            'must go through processLocation() so the access-control check applies -- see #1539'
        );
    }

    /**
     * A bare book name in the scripture column is imported as the whole book.
     *
     * It used to be dropped, because only the parts that parse are kept.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testParseScripturesReadsABareBookNameAsTheWholeBook(): void
    {
        $refs = CwmcsvimportHelper::parseScriptures('Psalms');

        $this->assertCount(1, $refs);
        $this->assertSame(
            [119, 0, 0, 0, 0],
            [$refs[0]->booknumber, $refs[0]->chapterBegin, $refs[0]->verseBegin, $refs[0]->chapterEnd, $refs[0]->verseEnd]
        );
    }

    /**
     * Every reference in a cell is kept, whatever its shape.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testParseScripturesKeepsEachReferenceInACell(): void
    {
        $refs = CwmcsvimportHelper::parseScriptures('Psalms; John 3:16; John 3-4');

        $this->assertSame(
            [[119, 0, 0, 0], [143, 3, 16, 3], [143, 3, 0, 4]],
            array_map(
                static fn ($ref): array => [$ref->booknumber, $ref->chapterBegin, $ref->verseBegin, $ref->chapterEnd],
                $refs
            )
        );
    }

    /**
     * A part that names no reference is still left out.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testParseScripturesLeavesOutTextThatNamesNoBook(): void
    {
        $this->withLanguageTag(function (): void {
            $this->assertSame([], CwmcsvimportHelper::parseScriptures('Sermon on the Mount'));
            $this->assertCount(1, CwmcsvimportHelper::parseScriptures('Sermon on the Mount; Matthew 5'));
        });
    }

    /**
     * Run a callback while the application language reports a tag.
     *
     * A name the English table doesn't know is looked up among the active
     * language's book names, which reads the language's tag. The test
     * application's language has no metadata, so that read would print
     * warnings. The metadata is restored afterwards, so no later test sees it.
     *
     * @param   callable  $callback  The assertions to run with the tag set
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     * @throws  \ReflectionException
     */
    private function withLanguageTag(callable $callback): void
    {
        $language = Factory::getApplication()->getLanguage();
        $property = new \ReflectionProperty($language, 'metadata');
        $metadata = $property->getValue($language);

        $property->setValue($language, array_merge(\is_array($metadata) ? $metadata : [], ['tag' => 'en-GB']));

        try {
            $callback();
        } finally {
            $property->setValue($language, $metadata);
        }
    }
}
