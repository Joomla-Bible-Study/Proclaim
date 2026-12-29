<?php

/**
 * Unit tests for the template import's statement parser
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmtemplatesController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The importer accepts a single-row insert into the template or template code
 * table with literal values, and nothing else. A statement that only mentions
 * one of those tables is refused.
 *
 * @since  __DEPLOY_VERSION__
 */
class TemplateImportParserTest extends ProclaimTestCase
{
    /**
     * Statements the importer must refuse.
     *
     * @return  array<string, array{0: string}>  Cases keyed by what is wrong
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refused(): array
    {
        return [
            'another table, naming ours in a comment' => ["INSERT INTO #__users (`name`) VALUES ('x') /* #__bsms_templates */"],
            'another table, naming ours in a value'   => ["INSERT INTO #__users SET `name` = '#__bsms_templatecode'"],
            'a table that only starts with ours'      => ["INSERT INTO #__bsms_templatecodex SET `title` = 'x'"],
            'a stacked statement'                     => ["INSERT INTO #__bsms_templates SET `title` = 'x'; DELETE FROM #__users"],
            'a function as a value'                   => ['INSERT INTO #__bsms_templates SET `title` = CONCAT(\'a\', \'b\')'],
            'a sub-select as a value'                 => ['INSERT INTO #__bsms_templates SET `title` = (SELECT `password` FROM #__users LIMIT 1)'],
            'a select as the source'                  => ['INSERT INTO #__bsms_templates (`title`) SELECT `name` FROM #__users'],
            'an update'                               => ["UPDATE #__bsms_templates SET `title` = 'x'"],
            'a string closed early'                   => ["INSERT INTO #__bsms_templates SET `title` = 'x' OR 1=1"],
            'a trailing comment'                      => ["INSERT INTO #__bsms_templates SET `title` = 'x' -- more"],
            'more values than columns'                => ["INSERT INTO #__bsms_templates (`title`) VALUES ('a', 'b')"],
        ];
    }

    /**
     * A statement that is not a plain insert is refused.
     *
     * @param   string  $statement  The statement
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('refused')]
    #[TestDox('refuses: $statement')]
    public function testRefusesAStatementThatIsNotAPlainInsert(string $statement): void
    {
        $this->assertNull(CwmtemplatesController::parseImportInsert($statement));
    }

    /**
     * One refused statement refuses the whole file.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('one refused statement refuses the file')]
    public function testOneRefusedStatementRefusesTheFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CwmtemplatesController::parseImportStatements([
            "INSERT INTO #__bsms_templates SET `title` = 'fine'",
            "INSERT INTO #__users (`name`) VALUES ('x') /* #__bsms_templates */",
        ]);
    }

    /**
     * The statements the export writes are accepted and give their values.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('accepts what the export writes')]
    public function testAcceptsTheExportsOwnStatements(): void
    {
        $code = "<?php\n// it's \"fine\"; 100%\n\$a = 'x\\y';\n?>";
        $sql  = 'INSERT INTO `#__bsms_templatecode` SET `type` = \'1\', `templatecode` = '
            . "'" . str_replace(["\\", "'", "\n"], ['\\\\', "\\'", '\\n'], $code) . "',\n"
            . "`filename` = 'mine', `published` = '1';";

        $parsed = CwmtemplatesController::parseImportStatements([$sql, "INSERT INTO #__bsms_templates SET `type` = 'tmplList', `params` = '{\"a\":\"b\"}', `title` = 'T';"]);

        $this->assertCount(2, $parsed);
        $this->assertSame('#__bsms_templatecode', $parsed[0]['table']);
        $this->assertSame($code, $parsed[0]['row']['templatecode']);
        $this->assertSame('mine', $parsed[0]['row']['filename']);
        $this->assertSame('#__bsms_templates', $parsed[1]['table']);
        $this->assertSame('{"a":"b"}', $parsed[1]['row']['params']);
    }

    /**
     * The column list and values form, doubled quotes, numbers and NULL.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('accepts the column and values form')]
    public function testAcceptsTheValuesForm(): void
    {
        $parsed = CwmtemplatesController::parseImportInsert(
            "INSERT INTO `#__bsms_templates` (`title`, `published`, `access`, `note`, `id`) VALUES ('it''s', 1, -2, NULL, 99)"
        );

        $this->assertSame('#__bsms_templates', $parsed['table']);
        $this->assertSame(['title' => 'it\'s', 'published' => 1, 'access' => -2, 'note' => null], $parsed['row']);
    }

    /**
     * A large template is not lost to the regular expression engine's limits.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('parses a large template code')]
    public function testParsesALargeTemplateCode(): void
    {
        $code   = str_repeat("<div class=\"a\">it's here</div>\n", 20000);
        $quoted = str_replace(["\\", "'", "\n"], ['\\\\', "\\'", '\\n'], $code);

        $parsed = CwmtemplatesController::parseImportInsert(
            "INSERT INTO #__bsms_templatecode SET `type` = 1, `templatecode` = '" . $quoted . "', `filename` = 'big'"
        );

        $this->assertNotNull($parsed);
        $this->assertSame($code, $parsed['row']['templatecode']);
    }
}
