<?php

/**
 * Unit tests for the caption write endpoints' permission checks.
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmmediafileController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The caption upload and caption generation tasks must check the user's
 * permissions after the token check and before any file or database work.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmediafileCaptionAuthTest extends ProclaimTestCase
{
    /**
     * Each caption write task with the permission call it must make.
     *
     * @return  array<string, array{0: string, 1: string}>  Task name, then the expected check
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function captionTaskProvider(): array
    {
        return [
            'uploadVttXHR'                   => ['uploadVttXHR', '$this->allowAdd()'],
            'generateCaptionsFromTranscript' => ['generateCaptionsFromTranscript', '$this->allowEdit('],
        ];
    }

    /**
     * Return the source text of a controller method.
     *
     * @param   string  $method  Method name
     *
     * @return  string  The method's source
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function body(string $method): string
    {
        $ref   = new \ReflectionMethod(CwmmediafileController::class, $method);
        $lines = file($ref->getFileName());

        return implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    /**
     * The task refuses a user without edit or create rights, and does so
     * before touching the upload or the database.
     *
     * @param   string  $method    Controller task
     * @param   string  $expected  Permission call expected in the body
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('captionTaskProvider')]
    public function testTaskChecksPermissionBeforeWork(string $method, string $expected): void
    {
        $body = $this->body($method);

        $this->assertStringContainsString($expected, $body);
        $this->assertStringContainsString('denyCaptionRequest()', $body);

        $check = strpos($body, $expected);
        $work  = $method === 'uploadVttXHR' ? strpos($body, "files->get('vttfile'") : strpos($body, '$db = ');

        $this->assertNotFalse($work);
        $this->assertLessThan($work, $check, 'The permission check must precede the work it protects');
        $this->assertGreaterThan(strpos($body, 'checkToken'), $check, 'The permission check follows the token check');
    }

    /**
     * The refusal carries HTTP 403.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testDenialSendsForbiddenStatus(): void
    {
        $this->assertStringContainsString('http_response_code(403)', $this->body('denyCaptionRequest'));
    }
}
