<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The encode quality Proclaim passes to Image::toFile() for thumbnails and WebP
 * copies, and that every call in the image helpers passes it.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(Cwmthumbnail::class)]
class CwmthumbnailQualityTest extends ProclaimTestCase
{
    /**
     * Source files that write images with Image::toFile(), relative to the repo root.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array IMAGE_WRITERS = [
        'admin/src/Helper/Cwmthumbnail.php',
        'admin/src/Helper/CwmImageMigration.php',
    ];

    /**
     * Each GD image type and the options it must be written with.
     *
     * @return  array<string, array{int, array<string, int>}>  Type constant and expected options.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function typeProvider(): array
    {
        return [
            'JPEG at 82'                       => [IMAGETYPE_JPEG, ['quality' => 82]],
            'WebP at 80'                       => [IMAGETYPE_WEBP, ['quality' => 80]],
            'PNG gets a 0-9 compression level' => [IMAGETYPE_PNG, ['quality' => 8]],
            'GIF takes no quality'             => [IMAGETYPE_GIF, []],
        ];
    }

    /**
     * JPEG and WebP get a quality below 100, and PNG never gets a 0-100 number,
     * because it reads the same key as a 0-9 compression level.
     *
     * @param   int                 $type      A GD IMAGETYPE_* constant.
     * @param   array<string, int>  $expected  The options toFile() should receive.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('typeProvider')]
    public function testEncodeOptionsForType(int $type, array $expected): void
    {
        $this->assertSame($expected, Cwmthumbnail::encodeOptions($type));
    }

    /**
     * The encode constants hold the chosen values: 82 for JPEG, 80 for WebP and level 8 for PNG.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testQualityConstantValues(): void
    {
        $this->assertSame(82, Cwmthumbnail::JPEG_QUALITY);
        $this->assertSame(80, Cwmthumbnail::WEBP_QUALITY);
        $this->assertSame(8, Cwmthumbnail::PNG_COMPRESSION);
    }

    /**
     * Every Image::toFile() call in the image helpers passes the options from
     * encodeOptions(), so none falls back to Joomla's quality of 100.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testEveryToFileCallPassesEncodeOptions(): void
    {
        $root  = \dirname(__DIR__, 4);
        $calls = 0;

        foreach (self::IMAGE_WRITERS as $relative) {
            $source = (string) file_get_contents($root . '/' . $relative);

            preg_match_all('/->toFile\((.*)$/m', $source, $matches);

            foreach ($matches[1] as $arguments) {
                $calls++;

                $this->assertStringContainsString(
                    'encodeOptions(',
                    $arguments,
                    $relative . ' calls toFile(' . $arguments . ') without encodeOptions()'
                );
            }
        }

        $this->assertGreaterThanOrEqual(9, $calls, 'Expected to find the toFile() calls in the image helpers');
    }
}
