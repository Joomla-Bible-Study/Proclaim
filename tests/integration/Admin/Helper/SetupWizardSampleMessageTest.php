<?php

/**
 * Integration tests for how the setup wizard tells a new site from an updated one
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmsetupwizardHelper;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Every new site starts with the sample message the install SQL adds: id 1, with the
 * alias four-steps-to-defeating-the-flesh. The setup wizard's check for a new site
 * counts the messages besides that one, so a new site still gets the wizard.
 *
 * The tests work on whatever messages the database holds, inside a transaction that
 * tearDown() rolls back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmsetupwizardHelper::class)]
class SetupWizardSampleMessageTest extends IntegrationTestCase
{
    /**
     * The alias the install SQL gives its sample message.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string SAMPLE_ALIAS = 'four-steps-to-defeating-the-flesh';

    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Skip without a test database; otherwise open a transaction.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);
    }

    /**
     * Roll back the transaction setUp() opened.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection lost; nothing to roll back.
            }
        }

        parent::tearDown();
    }

    /**
     * With message 1 as the install's sample, the count leaves it out. With message 1
     * as any other message, the count includes it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('messagesBesidesSample() leaves out only the install\'s sample message')]
    public function testOnlyTheInstallSampleIsLeftOut(): void
    {
        $this->setMessageOneAlias(self::SAMPLE_ALIAS);
        $this->assertSame($this->total() - 1, CwmsetupwizardHelper::messagesBesidesSample($this->db));

        $this->setMessageOneAlias('cwm-test-not-the-sample-' . bin2hex(random_bytes(4)));
        $this->assertSame($this->total(), CwmsetupwizardHelper::messagesBesidesSample($this->db));
    }

    /**
     * A message a site adds counts.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('messagesBesidesSample() counts a message the site adds')]
    public function testAnAddedMessageCounts(): void
    {
        $before = CwmsetupwizardHelper::messagesBesidesSample($this->db);

        $row = (object) [
            'studytitle' => 'Sample check',
            'alias'      => 'cwm-test-sample-check-' . bin2hex(random_bytes(4)),
            'studydate'  => '2030-01-01 00:00:00',
            'published'  => 0,
            'access'     => 1,
            'language'   => '*',
        ];

        $this->db->insertObject('#__bsms_studies', $row);

        $this->assertSame($before + 1, CwmsetupwizardHelper::messagesBesidesSample($this->db));
    }

    /**
     * The wizard's check for a new site asks this count, not the plain number of messages.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('shouldShowWizard() asks messagesBesidesSample()')]
    public function testTheWizardCheckUsesTheCount(): void
    {
        $ref    = new \ReflectionMethod(CwmsetupwizardHelper::class, 'shouldShowWizard');
        $source = implode('', \array_slice(file($ref->getFileName()), $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));

        $this->assertStringContainsString('self::messagesBesidesSample($db) > 0', $source);
    }

    /**
     * Give message 1 the given alias, adding a message with id 1 when there is none.
     *
     * @param   string  $alias  The alias
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function setMessageOneAlias(string $alias): void
    {
        $exists = (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__bsms_studies'))
                ->where($this->db->quoteName('id') . ' = 1')
        )->loadResult();

        if ($exists === 0) {
            $row = (object) [
                'id'         => 1,
                'studytitle' => 'Message one',
                'alias'      => $alias,
                'studydate'  => '2030-01-01 00:00:00',
                'published'  => 0,
                'access'     => 1,
                'language'   => '*',
            ];

            $this->db->insertObject('#__bsms_studies', $row);

            return;
        }

        $this->db->setQuery(
            $this->db->createQuery()
                ->update($this->db->quoteName('#__bsms_studies'))
                ->set($this->db->quoteName('alias') . ' = :alias')
                ->where($this->db->quoteName('id') . ' = 1')
                ->bind(':alias', $alias, ParameterType::STRING)
        )->execute();
    }

    /**
     * How many messages the database holds.
     *
     * @return  int  The count
     *
     * @since   __DEPLOY_VERSION__
     */
    private function total(): int
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__bsms_studies'))
        )->loadResult();
    }
}
