<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Site\Helper;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Direct\CWMAddonDirect;
use CWM\Component\Proclaim\Administrator\Service\HTML\CWMHtml5Inline;
use CWM\Component\Proclaim\Site\Helper\Cwmmedia;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The media players and links print what a media file's editor typed as text.
 *
 * A media file's address, button text, colour, icon, link target and comment
 * all come from its edit form, which strips tags but keeps quotes. Printed raw
 * into an attribute, a quote ends the attribute and starts a new one, such as
 * an onerror handler that runs as soon as the page loads.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmediaEscapingTest extends ProclaimTestCase
{
    /**
     * A value that ends a double-quoted attribute and adds a handler.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string HOSTILE = 'Grace" onmouseover="alert(document.domain)';

    /**
     * The hostile value as it reads once escaped.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string ESCAPED = 'Grace&quot; onmouseover=&quot;alert(document.domain)';

    /**
     * A media address that ends its attribute and adds an error handler.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string HOSTILE_FILE = 'https://example.com/talk.mp3" onerror="alert(document.domain)';

    /**
     * The media address as it reads once escaped.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string ESCAPED_FILE = 'https://example.com/talk.mp3&quot; onerror=&quot;alert(document.domain)';

    /**
     * What a breakout leaves behind: a quote that closes an attribute and
     * opens a handler.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array BREAKOUTS = ['" onmouseover="', '" onerror="'];

    /**
     * The application before a test replaced it with one that has a document.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $originalApplication = null;

    /**
     * Give the application a document, so the player code can ask for its
     * scripts. Everything else is left to the real application. The session
     * starts first, because it is built from the application and won't take
     * a stand-in.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        Session::getFormToken();

        $this->originalApplication = Factory::$application;
        Factory::$application      = new class ($this->originalApplication) {
            /**
             * Keep the application everything else is passed to.
             *
             * @param   object  $application  The real application
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(private object $application)
            {
            }

            /**
             * A document whose asset manager accepts every call.
             *
             * @return  object  The document
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getDocument(): object
            {
                return new class () {
                    /**
                     * An asset manager that accepts every call and returns itself.
                     *
                     * @return  object  The asset manager
                     *
                     * @since   __DEPLOY_VERSION__
                     */
                    public function getWebAssetManager(): object
                    {
                        return new class () {
                            /**
                             * Accept the call and return the manager, so calls can chain.
                             *
                             * @param   string  $name       The method called
                             * @param   array   $arguments  Its arguments, unused
                             *
                             * @return  object  The manager
                             *
                             * @since   __DEPLOY_VERSION__
                             */
                            public function __call(string $name, array $arguments): object
                            {
                                return $this;
                            }
                        };
                    }
                };
            }

            /**
             * Pass any other call to the real application.
             *
             * @param   string  $name       The method called
             * @param   array   $arguments  Its arguments
             *
             * @return  mixed  What the real application returns
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __call(string $name, array $arguments): mixed
            {
                return $this->application->$name(...$arguments);
            }
        };
    }

    /**
     * Put the real application back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        Factory::$application = $this->originalApplication;

        parent::tearDown();
    }

    /**
     * The inline audio player keeps a media address inside its source
     * attribute, where an error handler would run as the page loads.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the inline player keeps a file address inside its source')]
    public function testTheInlinePlayerKeepsAFileAddressInsideItsSource(): void
    {
        $html = CWMHtml5Inline::render(
            $this->media(['mime_type' => 'audio/mp3']),
            new Registry(['filename' => self::HOSTILE_FILE]),
            (object) ['mp3' => true, 'playerwidth' => 400]
        );

        $this->assertStringContainsString('<source src="' . self::ESCAPED_FILE . '"', $html);
        $this->assertNoBreakout($html);
    }

    /**
     * The video player escapes its width, which the media file's form sets as
     * free text, and still sizes itself from the number it starts with.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the video player escapes its width')]
    public function testTheVideoPlayerEscapesItsWidth(): void
    {
        $html = CWMHtml5Inline::render(
            $this->media(['mime_type' => 'video/mp4']),
            new Registry(['filename' => 'https://example.com/talk.mp4', 'playerwidth' => '640' . self::HOSTILE]),
            (object) []
        );

        $this->assertStringContainsString('width="640' . self::ESCAPED . '"', $html);
        $this->assertStringContainsString('height="360"', $html);
        $this->assertNoBreakout($html);
    }

    /**
     * A file the browser can't play falls back to a link, which escapes its
     * address, its image and the message title in its alt text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the fallback link escapes its address, image and title')]
    public function testTheFallbackLinkEscapesItsAddressImageAndTitle(): void
    {
        $html = CWMHtml5Inline::render(
            $this->media(['mime_type' => 'application/pdf']),
            new Registry(['filename' => self::HOSTILE_FILE, 'media_image' => self::HOSTILE]),
            (object) []
        );

        $this->assertStringContainsString('<a href="' . self::ESCAPED_FILE . '">', $html);
        $this->assertStringContainsString(self::ESCAPED . '" alt="' . self::ESCAPED . '"', $html);
        $this->assertNoBreakout($html);
    }

    /**
     * A media button escapes its text, type, colour and custom icon, whether it
     * shows the button, the button and icon, or the icon alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a media button escapes its settings')]
    public function testAMediaButtonEscapesItsSettings(): void
    {
        foreach ([1, 2, 3] as $style) {
            $html = (string) (new Cwmmedia())->mediaButton(
                new Registry([
                    'media_use_button_icon' => $style,
                    'media_button_type'     => self::HOSTILE,
                    'media_button_text'     => self::HOSTILE,
                    'media_button_color'    => self::HOSTILE,
                    'media_icon_type'       => '1',
                    'media_custom_icon'     => self::HOSTILE,
                ]),
                new Registry(),
                new Registry()
            );

            $this->assertStringContainsString(self::ESCAPED, $html, 'Button style ' . $style . ' lost the escaped value.');
            $this->assertNoBreakout($html);
        }
    }

    /**
     * In simple mode, a file with no recognized type is named in its icon's
     * title, escaped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a simple-mode icon escapes the file name')]
    public function testASimpleModeIconEscapesTheFileName(): void
    {
        $html = (string) (new Cwmmedia())->mediaButton(
            new Registry(),
            new Registry(['simple_mode' => '1']),
            new Registry(['filename' => self::HOSTILE])
        );

        $this->assertSame('<span class="fa-solid fa-file" title="' . self::ESCAPED . '"></span>', $html);
    }

    /**
     * The direct new-window link escapes the button text, comment and file
     * size it puts in its title.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the new-window link escapes its title')]
    public function testTheNewWindowLinkEscapesItsTitle(): void
    {
        $html = (string) (new Cwmmedia())->getPlayerCode(
            new Registry(['show_filesize' => 2]),
            (object) ['player' => 0, 'type' => 2, 'playerwidth' => 400, 'playerheight' => 300],
            '<span></span>',
            $this->media(['media_button_text' => self::HOSTILE, 'size' => 2048, 'link_type' => '1'])
        );

        $this->assertStringContainsString('title="' . self::ESCAPED . ' - ' . self::ESCAPED . ' ' . self::ESCAPED . '"', $html);
        $this->assertNoBreakout($html);
    }

    /**
     * The popup link escapes its colour and size, and reads its player as a number.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the popup link escapes its colour and size')]
    public function testThePopupLinkEscapesItsColourAndSize(): void
    {
        $html = (string) (new Cwmmedia())->getPlayerCode(
            new Registry(['player' => '0' . self::HOSTILE]),
            (object) ['player' => 0, 'type' => 1, 'playerwidth' => self::HOSTILE, 'playerheight' => self::HOSTILE],
            '<span></span>',
            $this->media(['media_button_color' => self::HOSTILE])
        );

        $this->assertStringContainsString('style="color:' . self::ESCAPED . '"', $html);
        $this->assertStringContainsString('data-popup-width="' . self::ESCAPED . '"', $html);
        $this->assertStringContainsString('&amp;player=0&amp;', $html);
        $this->assertNoBreakout($html);
    }

    /**
     * The squeezebox link escapes the media address it links to and hands
     * Fancybox, and every setting it carries.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the squeezebox link escapes its address and settings')]
    public function testTheSqueezeboxLinkEscapesItsAddressAndSettings(): void
    {
        $html = (new Cwmmedia())->renderSB(
            $this->media([]),
            new Registry([
                'popuptitle'        => '',
                'popupfooter'       => '',
                'media_popout_text' => self::HOSTILE,
                'autostart'         => self::HOSTILE,
                'controls'          => self::HOSTILE,
                'player_image'      => self::HOSTILE,
                'player_mute'       => self::HOSTILE,
                'player_logo'       => self::HOSTILE,
                'player_logolink'   => self::HOSTILE,
            ]),
            (object) ['player' => self::HOSTILE, 'playerwidth' => self::HOSTILE, 'playerheight' => self::HOSTILE],
            '<span></span>',
            self::HOSTILE_FILE
        );

        $this->assertStringContainsString('<a href="' . self::ESCAPED_FILE . '" data-src="' . self::ESCAPED_FILE . '"', $html);
        $this->assertStringContainsString('data-logolink="' . self::ESCAPED . '"', $html);
        $this->assertNoBreakout($html);
    }

    /**
     * The Direct server's link escapes its target and its text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the direct link escapes its target and text')]
    public function testTheDirectLinkEscapesItsTargetAndText(): void
    {
        $html = (new CWMAddonDirect())->renderInlinePlayer(
            'https://example.com/talk.mp3',
            new Registry(['special' => self::HOSTILE, 'media_button_text' => self::HOSTILE]),
            5
        );

        $this->assertSame('<a href="https://example.com/talk.mp3" target="' . self::ESCAPED . '">' . self::ESCAPED . '</a>', $html);
    }

    /**
     * The retired DOCman, article and VirtueMart links escape the alt text,
     * comment and target they print, and read their IDs as numbers.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the retired links escape what they print')]
    public function testTheRetiredLinksEscapeWhatTheyPrint(): void
    {
        $media = (object) [
            'id'            => '7' . self::HOSTILE,
            'docMan_id'     => '3' . self::HOSTILE,
            'article_id'    => '4' . self::HOSTILE,
            'virtueMart_id' => '5' . self::HOSTILE,
            'malttext'      => self::HOSTILE,
            'comment'       => self::HOSTILE,
            'special'       => self::HOSTILE,
        ];
        $helper = new Cwmmedia();

        foreach ([$helper->getDocman($media, ''), $helper->getArticle($media, ''), $helper->getVirtuemart($media, '')] as $html) {
            $this->assertStringContainsString('target="' . self::ESCAPED . '"', $html);
            $this->assertNoBreakout($html);
        }

        $this->assertStringContainsString('slug=3"', $helper->getDocman($media, ''));
        $this->assertStringContainsString('id=4"', $helper->getArticle($media, ''));
        $this->assertStringContainsString('virtuemart_product_id=5"', $helper->getVirtuemart($media, ''));
    }

    /**
     * A media record with hostile text in every field the players print.
     *
     * @param   array<string, mixed>  $params  The media file's own params.
     *
     * @return  object  The record
     *
     * @since   __DEPLOY_VERSION__
     */
    private function media(array $params): object
    {
        return (object) [
            'id'         => 9,
            'studytitle' => self::HOSTILE,
            'comment'    => self::HOSTILE,
            'sparams'    => new Registry(['path' => '']),
            'params'     => new Registry($params + ['filename' => 'https://example.com/talk.mp3']),
        ];
    }

    /**
     * Fail when a value broke out of its attribute.
     *
     * @param   string  $html  The markup to check
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function assertNoBreakout(string $html): void
    {
        foreach (self::BREAKOUTS as $breakout) {
            $this->assertStringNotContainsString($breakout, $html, 'A value broke out of its attribute.');
        }
    }
}
