<?php

/**
 * Unit tests for CwmsetupwizardController
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmsetupwizardController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Test class for CwmsetupwizardController
 *
 * @since  10.3.0
 */
class CwmsetupwizardControllerTest extends ProclaimTestCase
{
    /**
     * Test that the class extends BaseController.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function testExtendsBaseController(): void
    {
        $this->assertTrue(
            is_subclass_of(CwmsetupwizardController::class, BaseController::class),
            'CwmsetupwizardController must extend Joomla BaseController'
        );
    }

    /**
     * Test that the default view is set correctly.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function testDefaultView(): void
    {
        $ref  = new \ReflectionClass(CwmsetupwizardController::class);
        $prop = $ref->getProperty('default_view');

        $this->assertEquals('cwmsetupwizard', $prop->getDefaultValue());
    }

    /**
     * Test that the view_list prevents pluralization.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function testViewListProperty(): void
    {
        $ref  = new \ReflectionClass(CwmsetupwizardController::class);
        $prop = $ref->getProperty('view_list');

        $this->assertEquals('cwmsetupwizard', $prop->getDefaultValue());
    }

    /**
     * Test that execute only allows known tasks.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function testExecuteMethodExists(): void
    {
        $ref = new \ReflectionMethod(CwmsetupwizardController::class, 'execute');

        $this->assertTrue($ref->isPublic());

        // Verify allowed tasks are defined in the source
        $source = file_get_contents($ref->getFileName());
        $this->assertStringContainsString("'display'", $source);
        $this->assertStringContainsString("'apply'", $source);
        $this->assertStringContainsString("'dismiss'", $source);
        $this->assertStringContainsString("'getStepData'", $source);
    }

    /**
     * Test that apply method exists and checks token.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function testApplyMethodExists(): void
    {
        $ref = new \ReflectionMethod(CwmsetupwizardController::class, 'apply');

        $this->assertTrue($ref->isPublic());

        // Verify it checks session token
        $source       = file_get_contents($ref->getFileName());
        $startLine    = $ref->getStartLine();
        $endLine      = $ref->getEndLine();
        $lines        = \array_slice(file($ref->getFileName()), $startLine - 1, $endLine - $startLine + 1);
        $methodSource = implode('', $lines);

        $this->assertStringContainsString('Session::checkToken', $methodSource);
        $this->assertStringContainsString('core.admin', $methodSource);
    }

    /**
     * Test that apply sanitizes ministry_style input.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function testApplySanitizesMinistryStyle(): void
    {
        $source = file_get_contents(
            (new \ReflectionClass(CwmsetupwizardController::class))->getFileName()
        );

        // Verify whitelist validation for ministry_style
        $this->assertStringContainsString("'simple', 'full_media', 'multi_campus'", $source);
        // Verify whitelist validation for primary_media
        $this->assertStringContainsString("'local', 'youtube', 'vimeo', 'direct'", $source);
    }

    /**
     * Every language key the demo content conflict warning can use is in
     * en-GB with exactly one placeholder, for the name that collided.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDemoConflictKeysAreDeclaredWithOnePlaceholder(): void
    {
        $keys    = (new \ReflectionClassConstant(CwmsetupwizardController::class, 'DEMO_CONFLICT_KEYS'))->getValue();
        $strings = parse_ini_file(
            \dirname(__DIR__, 4) . '/admin/language/en-GB/en-GB.com_proclaim.ini',
            false,
            \INI_SCANNER_RAW
        );

        $this->assertCount(9, $keys);

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $strings, $key . ' is missing from en-GB.');
            $this->assertSame(1, substr_count($strings[$key], '%s'), $key . ' needs exactly one %s.');
        }
    }

    /**
     * Anything but a conflict the wizard has words for gives no warning of its
     * own, so the generic failure message is used instead.
     *
     * @return  array<string, array{mixed}>  The fetcher's conflict value
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function undescribedConflicts(): array
    {
        return [
            'no conflict'      => [null],
            'not an array'     => ['teachers'],
            'no value'         => [['section' => 'teachers', 'field' => 'title']],
            'a value not text' => [['section' => 'teachers', 'field' => 'title', 'value' => ['x']]],
            'unknown section'  => [['section' => 'topics', 'field' => 'title', 'value' => 'Prayer']],
            'unknown field'    => [['section' => 'files', 'field' => 'title', 'value' => 'x.png']],
        ];
    }

    /**
     * The conflict warning is null for anything it cannot describe.
     *
     * @param   mixed  $conflict  The fetcher's conflict value.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('undescribedConflicts')]
    public function testDemoConflictWarningIsNullWhenItCannotDescribeTheConflict(mixed $conflict): void
    {
        $this->assertNull($this->demoConflictWarning($conflict));
    }

    /**
     * A described conflict gives its sentence with the name in it, escaped,
     * since the wizard renders its messages as HTML.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDemoConflictWarningNamesTheRecordEscaped(): void
    {
        $key      = 'JBS_WIZARD_DEMO_CONTENT_CONFLICT_TEACHERS_TITLE';
        $language = @Factory::getLanguage();
        $strings  = new \ReflectionProperty($language, 'strings');
        $saved    = $strings->getValue($language);

        $strings->setValue($language, [$key => 'A teacher named "%s" exists.'] + $saved);

        try {
            $warning = $this->demoConflictWarning(['section' => 'teachers', 'field' => 'title', 'value' => 'A <b>"B"</b>']);
        } finally {
            $strings->setValue($language, $saved);
        }

        $this->assertSame('A teacher named "A &lt;b&gt;&quot;B&quot;&lt;/b&gt;" exists.', $warning);
    }

    /**
     * Call the controller's private conflict warning without constructing it.
     *
     * @param   mixed  $conflict  The fetcher's conflict value.
     *
     * @return  ?string  What the controller returns
     *
     * @since   __DEPLOY_VERSION__
     */
    private function demoConflictWarning(mixed $conflict): ?string
    {
        $controller = (new \ReflectionClass(CwmsetupwizardController::class))->newInstanceWithoutConstructor();

        return (new \ReflectionMethod($controller, 'demoConflictWarning'))->invoke($controller, $conflict);
    }

    /**
     * The removal task is allowed, checks the form token and core.admin before
     * it removes anything, and works out its own plan rather than reading one
     * from the request.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRemoveDemoContentChecksTokenAndPermissionFirst(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/src/Controller/CwmsetupwizardController.php');

        $this->assertMatchesRegularExpression('/\$allowed = \[[^\]]*\'removeDemoContent\'/', $source);

        $body = substr($source, (int) strpos($source, 'public function removeDemoContent'));
        $body = substr($body, 0, (int) strpos($body, "\n    }"));

        $tokenAt  = strpos($body, '$this->checkToken()');
        $aclAt    = strpos($body, "authorise('core.admin', 'com_proclaim')");
        $removeAt = strpos($body, 'Cwmdemocontent::remove()');

        $this->assertNotFalse($tokenAt);
        $this->assertNotFalse($aclAt);
        $this->assertNotFalse($removeAt);
        $this->assertLessThan($removeAt, $tokenAt);
        $this->assertLessThan($removeAt, $aclAt);
        $this->assertStringNotContainsString('getInput()', $body, 'The plan comes from the server, never the request.');
    }
}
