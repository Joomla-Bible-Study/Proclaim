<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmtemplatesController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The template import stops at the first thing wrong with an upload, and stages
 * the upload under a name of its own.
 *
 * Moving an upload only works inside a real request, so the request half of
 * templateImport() is checked over the source here. What follows the move runs
 * against the database in CwmtemplatesImportTest.
 *
 * @since  __DEPLOY_VERSION__
 */
class TemplateImportUploadTest extends ProclaimTestCase
{
    /**
     * The source body of a controller method.
     *
     * @param   string  $method  The method's name
     *
     * @return  string  The method's source, from the signature to the closing brace
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private static function methodBody(string $method): string
    {
        $ref   = new \ReflectionMethod(CwmtemplatesController::class, $method);
        $lines = file($ref->getFileName());

        return implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    /**
     * Uploads, as the request's files input returns them, and the problem each
     * should report.
     *
     * @return  array<string, array{0: mixed, 1: bool, 2: string|null}>  The upload, whether uploads are on, and the expected language key
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function uploads(): array
    {
        $usable = ['name' => 'export.sql', 'tmp_name' => '/tmp/php1234', 'error' => UPLOAD_ERR_OK, 'size' => 120];

        return [
            'uploads switched off' => [$usable, false, 'JBS_CMN_UPLOADS_NOT_ENABLED'],
            'no upload field'      => [null, true, 'JBS_CMN_NO_FILE_SELECTED'],
            'no file chosen'       => [['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0], true, 'JBS_CMN_NO_FILE_SELECTED'],
            'upload cut short'     => [['error' => UPLOAD_ERR_PARTIAL] + $usable, true, 'JBS_CMN_WARN_INSTALL_UPLOAD_ERROR'],
            'empty file'           => [['size' => 0] + $usable, true, 'JBS_CMN_WARN_INSTALL_UPLOAD_ERROR'],
            'no temporary file'    => [['tmp_name' => ''] + $usable, true, 'JBS_CMN_WARN_INSTALL_UPLOAD_ERROR'],
            'a usable upload'      => [$usable, true, null],
        ];
    }

    /**
     * Each upload reports the first thing wrong with it, or nothing when it can
     * be imported.
     *
     * @param   mixed        $file            The upload
     * @param   bool         $uploadsEnabled  Whether PHP accepts file uploads
     * @param   string|null  $expected        The language key the import shows, or null
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('uploads')]
    #[TestDox('an upload reports the first thing wrong with it')]
    public function testAnUploadReportsTheFirstThingWrongWithIt(mixed $file, bool $uploadsEnabled, ?string $expected): void
    {
        $this->assertSame($expected, CwmtemplatesController::uploadProblem($file, $uploadsEnabled));
    }

    /**
     * The upload is staged in the configured temp directory under a random name
     * of the import's own, from a builder that takes no caller input.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the upload is staged in the temp directory under a name of its own')]
    public function testTheUploadIsStagedUnderANameOfItsOwn(): void
    {
        $path     = CwmtemplatesController::importTempPath();
        $expected = (string) Factory::getApplication()->get('tmp_path');
        $expected = rtrim($expected === '' ? JPATH_ROOT . '/tmp' : $expected, '/\\');

        $this->assertSame($expected, \dirname($path), 'The upload is staged outside the temp directory.');
        $this->assertMatchesRegularExpression('/^proclaim-template-import-[0-9a-f]{16}\.sql$/', basename($path));
        $this->assertNotSame($path, CwmtemplatesController::importTempPath(), 'Two imports were staged at the same path.');
        $this->assertSame(0, (new \ReflectionMethod(CwmtemplatesController::class, 'importTempPath'))->getNumberOfParameters());
    }

    /**
     * A failed upload check returns before anything is staged.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('a failed upload check returns before the upload is staged')]
    public function testAFailedUploadCheckReturnsBeforeTheUploadIsStaged(): void
    {
        $body    = self::methodBody('templateImport');
        $check   = strpos($body, 'self::uploadProblem(');
        $staging = strpos($body, 'self::importTempPath(');

        $this->assertNotFalse($check, 'templateImport() no longer checks the upload.');
        $this->assertNotFalse($staging, 'templateImport() no longer stages the upload.');

        $return = strpos($body, 'return 0;', $check);

        $this->assertNotFalse($return, 'templateImport() does not return after a failed upload check.');
        $this->assertLessThan($staging, $return, 'A failed upload check carries on to stage the upload.');
    }

    /**
     * The name the browser sent with the upload is never used, so it cannot
     * reach the filesystem.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('the name the browser sent is never used')]
    public function testTheNameTheBrowserSentIsNeverUsed(): void
    {
        $this->assertStringNotContainsString("['name']", self::methodBody('templateImport'));
        $this->assertStringNotContainsString("['name']", self::methodBody('importStagedFile'));
    }
}
