<?php

/**
 * Unit tests for how Cwmlisting prints stored plain text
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Stored plain text printed in a message list is text: a message title, a topic
 * name, a teacher's name, title, address, phone number or link label, a series,
 * location or message type name, a message number, or the name of whoever
 * submitted the message. Any markup in it is shown, not run, and an address or
 * a link cannot leave its attribute. The archive badge the list adds to a title
 * stays markup.
 *
 * @since  10.7.10
 */
class CwmlistingEscapingTest extends ProclaimTestCase
{
    /**
     * A title with a script in it.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string TITLE = 'Grace <img src=x onerror=alert(document.domain)>';

    /**
     * A value that runs a script when printed as markup, and leaves a quoted
     * attribute when printed into one.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string HOSTILE = 'Grace "<img src=x onerror=alert(document.domain)>';

    /**
     * The hostile value as it reads once escaped.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string ESCAPED = 'Grace &quot;&lt;img src=x onerror=alert(document.domain)&gt;';

    /**
     * A link address that leaves its href attribute when printed raw.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string ADDRESS = 'https://example.com/"><img src=x onerror=alert(document.domain)>';

    /**
     * The link address as it reads once escaped.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string ESCAPED_ADDRESS = 'https://example.com/&quot;&gt;&lt;img src=x onerror=alert(document.domain)&gt;';

    /**
     * The start of the markup every hostile value carries.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string INJECTED = '<img src=x';

    /**
     * A title cell shows the title's markup as text.
     *
     * @return  void
     *
     * @since   10.7.10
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
     * @since   10.7.10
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
     * @since   10.7.10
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

    /**
     * The layout cells built from stored text, each with the fields that put a
     * hostile value into it and the escaped text the cell must show.
     *
     * @return  array<string, array{string, array<string, mixed>, string[]}>  Cell name, message fields, escaped texts
     *
     * @since   10.7.10
     */
    public static function layoutCells(): array
    {
        $noLinks = [
            'email'        => '',
            'website'      => '',
            'facebooklink' => '',
            'twitterlink'  => '',
            'bloglink'     => '',
            'link1'        => '',
            'link2'        => '',
            'link3'        => '',
            'linklabel1'   => '',
            'linklabel2'   => '',
            'linklabel3'   => '',
        ];

        return [
            'teacher name'         => ['teacher', ['teachername' => self::HOSTILE], [self::ESCAPED]],
            'teacher with a title' => ['teacher-title', ['title' => 'Pastor', 'teachername' => self::HOSTILE], ['Pastor ' . self::ESCAPED]],
            'teacher title'        => ['teacher-title', ['title' => self::HOSTILE, 'teachername' => 'Smith'], [self::ESCAPED . ' Smith']],
            'teacher card'         => ['teachercard', ['title' => 'Pastor', 'teachername' => self::HOSTILE], ['Pastor ' . self::ESCAPED]],
            'teachers list'        => ['teachers-list', ['teachers' => [(object) ['teachername' => self::HOSTILE]]], [self::ESCAPED]],
            'all links in one'     => [
                'teacherallinone',
                ['website' => self::ADDRESS, 'link1' => 'https://example.com', 'linklabel1' => self::HOSTILE] + $noLinks,
                [self::ESCAPED_ADDRESS, self::ESCAPED],
            ],
            'all links, third label' => ['teacherallinone', ['link3' => 'https://example.com', 'linklabel3' => self::HOSTILE] + $noLinks, [self::ESCAPED]],
            'first link label'       => ['teacherlink1', ['link1' => 'https://example.com', 'linklabel1' => self::HOSTILE], [self::ESCAPED]],
            'second link label'      => ['teacherlink2', ['link2' => 'example.com', 'linklabel2' => self::HOSTILE], [self::ESCAPED]],
            'third link label'       => ['teacherlink3', ['link3' => 'https://example.com', 'linklabel3' => self::HOSTILE], [self::ESCAPED]],
            'first link address'     => ['teacherlink1', ['link1' => self::ADDRESS, 'linklabel1' => 'Notes'], [self::ESCAPED_ADDRESS]],
            'email address'          => ['teacheremail', ['email' => 'a"onmouseover="alert(1)@example.com'], ['mailto:a&quot;onmouseover=&quot;alert(1)@example.com']],
            'website'                => ['teacherweb', ['website' => self::ADDRESS], [self::ESCAPED_ADDRESS]],
            'Facebook link'          => ['teacherfb', ['facebooklink' => self::ADDRESS], [self::ESCAPED_ADDRESS]],
            'X link'                 => ['teachertw', ['twitterlink' => self::ADDRESS], [self::ESCAPED_ADDRESS]],
            'blog link'              => ['teacherblog', ['bloglink' => self::ADDRESS], [self::ESCAPED_ADDRESS]],
            'teacher address'        => ['teacheraddress', ['address' => self::HOSTILE], [self::ESCAPED]],
            'teacher phone'          => ['teacherphone', ['phone' => self::HOSTILE], [self::ESCAPED]],
            'teacher organization'   => ['teacherorgname', ['org_name' => self::HOSTILE], [self::ESCAPED]],
            'series name'            => ['series', ['series_text' => self::HOSTILE], [self::ESCAPED]],
            'location name'          => ['locations', ['location_text' => self::HOSTILE], [self::ESCAPED]],
            'message type'           => ['messagetype', ['message_type' => self::HOSTILE], [self::ESCAPED]],
            'message number'         => ['studynumber', ['studynumber' => self::HOSTILE], [self::ESCAPED]],
            'submitted by'           => ['submitted', ['submitted' => self::HOSTILE], [self::ESCAPED]],
        ];
    }

    /**
     * A layout cell shows stored text as text, and a link address stays inside
     * its attribute.
     *
     * @param   string                $cell     The layout element's name
     * @param   array<string, mixed>  $fields   The message fields the cell reads
     * @param   string[]              $escaped  Text the cell must show, escaped
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    #[DataProvider('layoutCells')]
    #[TestDox('a layout cell shows $_dataName as text')]
    public function testALayoutCellShowsStoredTextAsText(string $cell, array $fields, array $escaped): void
    {
        $html = (new Cwmlisting())->getFluidData(
            (object) $fields,
            (object) [
                'linktype'    => 0,
                'colspan'     => 0,
                'element'     => 0,
                'name'        => $cell,
                'custom'      => '',
                'row'         => 1,
                'col'         => 1,
                'linktypeurl' => '',
            ],
            new Registry(),
            (object) ['id' => 1],
            0,
            'sermons'
        );

        $this->assertStringNotContainsString(self::INJECTED, $html);
        $this->assertStringNotContainsString('"onmouseover="', $html);

        foreach ($escaped as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    /**
     * The custom-template elements built from stored text, each with the
     * fields that put a hostile value into it and the escaped text it must show.
     *
     * @return  array<string, array{string, array<string, mixed>, string}>  Element name, message fields, escaped text
     *
     * @since   10.7.10
     */
    public static function elements(): array
    {
        return [
            'teacher'        => ['teacher', ['teachertitle' => 'Pastor', 'teachername' => self::HOSTILE], 'Pastor ' . self::ESCAPED],
            'teacher name'   => ['teachername', ['teachername' => self::HOSTILE], self::ESCAPED],
            'teacher title'  => ['teacher-title-name', ['teachertitle' => self::HOSTILE, 'teachername' => 'Smith'], self::ESCAPED . ' Smith'],
            'series name'    => ['series_text', ['series_text' => self::HOSTILE], self::ESCAPED],
            'message type'   => ['message_type', ['message_type' => self::HOSTILE], self::ESCAPED],
            'location name'  => ['location_text', ['location_text' => self::HOSTILE], self::ESCAPED],
            'message number' => ['studynumber', ['studynumber' => self::HOSTILE], self::ESCAPED],
            'submitted by'   => ['submitted', ['submitted' => self::HOSTILE], self::ESCAPED],
            'secondary'      => ['secondary', ['secondary_reference' => self::HOSTILE], self::ESCAPED],
            'plain title'    => ['studytitle', ['studytitle' => self::HOSTILE], self::ESCAPED],
        ];
    }

    /**
     * A custom-template element shows stored text as text.
     *
     * @param   string                $custom   The element's name
     * @param   array<string, mixed>  $fields   The message fields the element reads
     * @param   string                $escaped  Text the element must show, escaped
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    #[DataProvider('elements')]
    #[TestDox('a custom-template element shows $_dataName as text')]
    public function testAnElementShowsStoredTextAsText(string $custom, array $fields, string $escaped): void
    {
        $element = (string) (new Cwmlisting())->getElement($custom, (object) $fields, new Registry(), new \stdClass(), 'sermons');

        $this->assertStringNotContainsString(self::INJECTED, $element);
        $this->assertStringContainsString($escaped, $element);
    }
}
