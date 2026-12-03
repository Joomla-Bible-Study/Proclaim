<?php

/**
 * Unit tests for how Cwmlisting prints message titles and topic names
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Site\Helper;

use CWM\Component\Proclaim\Site\Helper\Cwmlisting;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A message title or a topic name printed in a message list is text: any markup
 * in it is shown, not run. The archive badge the list adds to a title stays
 * markup.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmlistingEscapingTest extends ProclaimTestCase
{
    /**
     * A title with a script in it.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string TITLE = 'Grace <img src=x onerror=alert(document.domain)>';

    /**
     * A title cell shows the title's markup as text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a title cell shows the title\'s markup as text')]
    public function testATitleCellShowsTheTitlesMarkupAsText(): void
    {
        $element = (string) (new Cwmlisting())->getElement(
            'title',
            (object) ['studytitle' => self::TITLE, 'published' => 1],
            new Registry(),
            new \stdClass(),
            'sermons'
        );

        $this->assertStringNotContainsString('<img', $element);
        $this->assertStringContainsString('Grace &lt;img src=x onerror=alert(document.domain)&gt;', $element);
    }

    /**
     * The archive badge added to an archived message's title is still markup,
     * while the title beside it is text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the archive badge stays markup beside an escaped title')]
    public function testTheArchiveBadgeStaysMarkupBesideAnEscapedTitle(): void
    {
        $element = (string) (new Cwmlisting())->getElement(
            'title',
            (object) ['studytitle' => self::TITLE, 'published' => 2],
            new Registry(['show_archive_badge' => 1]),
            new \stdClass(),
            'sermons'
        );

        $this->assertStringNotContainsString('<img', $element);
        $this->assertStringContainsString('<span class="badge bg-secondary proclaim-archive-badge">', $element);
    }

    /**
     * A topics cell shows each topic name's markup as text, for one topic and
     * for several.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a topics cell shows a topic name\'s markup as text')]
    public function testATopicsCellShowsATopicNamesMarkupAsText(): void
    {
        $listing = new Cwmlisting();

        foreach (['<script>alert(1)</script>', 'Grace,<script>alert(1)</script>'] as $topics) {
            $element = (string) $listing->getElement(
                'topics',
                (object) ['topics_text' => $topics],
                new Registry(),
                new \stdClass(),
                'sermons'
            );

            $this->assertStringNotContainsString('<script', $element, $topics);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $element, $topics);
        }
    }
}
