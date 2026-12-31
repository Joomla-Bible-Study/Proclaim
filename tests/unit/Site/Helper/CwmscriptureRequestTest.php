<?php

/**
 * Unit tests for the passage request checks in CwmscriptureLookupHelper
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Site\Helper;

use CWM\Component\Proclaim\Site\Controller\CwmscriptureController;
use CWM\Component\Proclaim\Site\Helper\CwmscriptureLookupHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use CWM\Library\Scripture\Helper\ScriptureHelper;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;
use Joomla\Registry\Registry;

/**
 * The public passage endpoint answers only a reference that parses, rebuilt in
 * canonical form, in a version the site serves.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmscriptureRequestTest extends ProclaimTestCase
{
    /**
     * The application language's metadata before the test gave it a tag.
     *
     * @var    mixed
     *
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedMetadata = null;

    /**
     * Give the application language a tag. The test Joomla carries no language
     * metadata, and the book names are looked up by tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        $language            = Factory::getApplication()->getLanguage();
        $this->savedMetadata = $this->getProtectedProperty($language, 'metadata');
        $this->setProtectedProperty(
            $language,
            'metadata',
            array_merge(\is_array($this->savedMetadata) ? $this->savedMetadata : [], ['tag' => 'en-GB'])
        );
    }

    /**
     * Put the application language's metadata back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        $this->setProtectedProperty(Factory::getApplication()->getLanguage(), 'metadata', $this->savedMetadata);

        parent::tearDown();
    }

    /**
     * Scripture params with the given default version.
     *
     * @param   string  $default  The default version
     *
     * @return  Registry  The params
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function params(string $default = 'kjv'): Registry
    {
        return new Registry(['default_version' => $default]);
    }

    /**
     * A database whose translation catalog holds the given abbreviations.
     *
     * @param   string[]  $catalog  Abbreviations in the catalog
     *
     * @return  DatabaseInterface  The database double
     *
     * @since   __DEPLOY_VERSION__
     */
    private function catalog(array $catalog): DatabaseInterface
    {
        $bound = '';
        $query = $this->createStub(QueryInterface::class);
        $query->method('select')->willReturnSelf();
        $query->method('from')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $query->method('bind')->willReturnCallback(
            function ($key, &$value) use ($query, &$bound) {
                $bound = $value;

                return $query;
            }
        );

        $db = $this->createStub(DatabaseDriver::class);
        $db->method('createQuery')->willReturn($query);
        $db->method('quoteName')->willReturnArgument(0);
        $db->method('setQuery')->willReturnSelf();
        $db->method('loadResult')->willReturnCallback(
            static function () use ($catalog, &$bound) {
                return \in_array($bound, $catalog, true) ? '1' : null;
            }
        );

        return $db;
    }

    /**
     * A reference is rebuilt from its parse, in the "+" separated form.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testReferenceIsRebuiltFromItsParse(): void
    {
        $john = str_replace(' ', '+', ScriptureHelper::getBookName(143));

        $this->assertSame(
            $john . '+3:16-18',
            CwmscriptureLookupHelper::canonicalRequest('  john   3:16 - 18 ', 'kjv', self::params())
        );
        $this->assertSame(
            $john . '+3:16-18',
            CwmscriptureLookupHelper::canonicalRequest($john . '+3:16-18', 'kjv', self::params())
        );
    }

    /**
     * Text that is not a reference, or is too long to be one, is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testNonReferencesAndLongReferencesAreRefused(): void
    {
        $params = self::params();

        $this->assertNull(CwmscriptureLookupHelper::canonicalRequest('not a passage', 'kjv', $params));
        $this->assertNull(CwmscriptureLookupHelper::canonicalRequest('John 3:16<script>', 'kjv', $params));
        $this->assertNull(CwmscriptureLookupHelper::canonicalRequest(
            'John 3:16' . str_repeat(' ', CwmscriptureLookupHelper::MAX_REFERENCE_LENGTH),
            'kjv',
            $params
        ));
    }

    /**
     * A version that is not shaped like an abbreviation is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testMalformedVersionIsRefused(): void
    {
        $this->assertNull(CwmscriptureLookupHelper::canonicalRequest('John 3:16', "kjv\n[x]", self::params("kjv\n[x]")));
        $this->assertNull(CwmscriptureLookupHelper::canonicalRequest('John 3:16', str_repeat('a', 40), self::params(str_repeat('a', 40))));
    }

    /**
     * The default version is served without asking the catalog; another version
     * only when the catalog lists it, and an unlisted one is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testVersionMustBeTheDefaultOrInTheCatalog(): void
    {
        $params = self::params('web');
        $db     = $this->catalog(['asv']);

        $this->assertTrue(CwmscriptureLookupHelper::servesVersion('web', $params, $db));
        $this->assertTrue(CwmscriptureLookupHelper::servesVersion('asv', $params, $db));
        $this->assertFalse(CwmscriptureLookupHelper::servesVersion('nasb', $params, $db));
    }

    /**
     * A catalog that can't be read leaves only the default version served.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUnreadableCatalogFailsClosed(): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('createQuery')->willThrowException(new \RuntimeException('down'));

        $this->assertFalse(CwmscriptureLookupHelper::servesVersion('asv', self::params(), $db));
        $this->assertTrue(CwmscriptureLookupHelper::servesVersion('kjv', self::params(), $db));
    }

    /**
     * The endpoint checks the request before it asks for a passage, and keeps
     * the provider's copyright as plain text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testEndpointChecksTheRequestBeforeTheLookup(): void
    {
        $reflection = new \ReflectionMethod(CwmscriptureController::class, 'getPassageXHR');
        $lines      = file($reflection->getFileName());
        $body       = implode('', \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

        $check  = strpos($body, 'CwmscriptureLookupHelper::canonicalRequest(');
        $lookup = strpos($body, 'CwmscriptureLookupHelper::lookupPassage(');

        $this->assertNotFalse($check);
        $this->assertNotFalse($lookup);
        $this->assertLessThan($lookup, $check);
        $this->assertStringContainsString('lookupPassage($canonical,', $body);

        $helper = (string) file_get_contents((new \ReflectionClass(CwmscriptureLookupHelper::class))->getFileName());
        $this->assertStringContainsString("'copyright'   => \$result->copyright,", $helper);
        $this->assertStringNotContainsString('htmlspecialchars(', $helper);
    }
}
