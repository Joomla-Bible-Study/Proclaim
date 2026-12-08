<?php

/**
 * The setup wizard's sample message is credited to a teacher the way a saved
 * message is: through the message-teacher junction table, which is where the
 * site reads a message's teachers from.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * @since 10.7.8
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Lib\Cwmimportremover;
use CWM\Component\Proclaim\Administrator\Model\CwmsetupwizardModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The setup wizard's sample message is credited to a teacher the way a saved
 * message is: through the message-teacher junction table.
 *
 * @since  10.7.8
 */
class CwmsetupwizardSampleContentTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseInterface|null
     * @since  10.7.8
     */
    private ?DatabaseInterface $db = null;

    /**
     * Factory's language before the test replaced it to silence date warnings.
     *
     * @var    mixed
     * @since  10.7.8
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * Skip without a test database. Otherwise silence date language warnings, and open a transaction.
     *
     * @return  void
     *
     * @since   10.7.8
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->db->transactionStart(true);
    }

    /**
     * Roll back, and restore the language.
     *
     * @return  void
     *
     * @since   10.7.8
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection may have gone away.
            }
        }

        Factory::$language = $this->previousFactoryLanguage;

        parent::tearDown();
    }

    /**
     * The sample message is credited to the teacher the wizard created.
     *
     * @return  void
     *
     * @since   10.7.8
     * @throws  \ReflectionException
     */
    #[TestDox('The sample message is credited to the teacher the wizard created')]
    public function testSampleMessageCreditsTheWizardsTeacher(): void
    {
        $teacherId = $this->seedTeacher();
        $ids       = $this->createSampleContent(['teacher_id' => $teacherId]);

        $this->assertGreaterThan(0, $ids['message_id'], 'The sample message should have been created');
        $this->assertSame([$teacherId], $this->creditedTeachers($ids['message_id']));
    }

    /**
     * With no teacher handed over, the sample message is credited to the teacher
     * the wizard picks.
     *
     * @return  void
     *
     * @since   10.7.8
     * @throws  \ReflectionException
     */
    #[TestDox('With no teacher handed over, the sample message is credited to the teacher the wizard picks')]
    public function testSampleMessageCreditsThePickedTeacher(): void
    {
        // Guarantees a published teacher to pick, though not which one.
        $this->seedTeacher();

        $ids = $this->createSampleContent();

        $this->assertGreaterThan(0, $ids['teacher_id'], 'The wizard should have picked a published teacher');
        $this->assertSame([$ids['teacher_id']], $this->creditedTeachers($ids['message_id']));
    }

    /**
     * Crediting the teacher leaves the sample content removable.
     *
     * The remover keeps a row whose modified_by is set, reading it as edited
     * since the wizard created it, so writing the credit must not touch the
     * message row.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('Crediting the teacher leaves the sample content removable')]
    public function testTheSampleContentStaysRemovable(): void
    {
        $ids  = $this->createSampleContent(['teacher_id' => $this->seedTeacher()]);
        $tag  = (new \ReflectionClassConstant(CwmsetupwizardModel::class, 'SAMPLE_CONTENT_TAG'))->getValue();
        $plan = (new Cwmimportremover())->plan($tag);

        foreach (['#__bsms_studies' => $ids['message_id'], '#__bsms_series' => $ids['series_id']] as $table => $id) {
            $decisions = array_values(array_filter(
                $plan,
                static fn (array $decision): bool => $decision['table'] === $table && $decision['id'] === $id
            ));

            $this->assertCount(1, $decisions, "The removal plan decides $table row $id once.");
            $this->assertSame('delete', $decisions[0]['action'], "$table row $id is kept: " . ($decisions[0]['reason'] ?? ''));
        }
    }

    /**
     * Run the wizard's createSampleContent() with these defaults.
     *
     * @param   array  $defaults  IDs from the wizard's essential defaults
     *
     * @return  array  IDs of the sample content created
     *
     * @since   10.7.8
     * @throws  \ReflectionException
     */
    private function createSampleContent(array $defaults = []): array
    {
        $ref = new \ReflectionMethod(CwmsetupwizardModel::class, 'createSampleContent');

        return $ref->invoke(
            (new \ReflectionClass(CwmsetupwizardModel::class))->newInstanceWithoutConstructor(),
            [],
            $defaults
        );
    }

    /**
     * The teachers credited on a message, read from the junction table.
     *
     * @param   int  $messageId  The message id
     *
     * @return  int[]  The ids of the teachers credited on the message, in order
     *
     * @since   10.7.8
     */
    private function creditedTeachers(int $messageId): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('teacher_id'))
            ->from($this->db->quoteName('#__bsms_study_teachers'))
            ->where($this->db->quoteName('study_id') . ' = :id')
            ->order($this->db->quoteName('ordering'))
            ->bind(':id', $messageId, ParameterType::INTEGER);

        return array_map('intval', $this->db->setQuery($query)->loadColumn());
    }

    /**
     * Insert a published teacher.
     *
     * @return  int  The new teacher id
     *
     * @since   10.7.8
     */
    private function seedTeacher(): int
    {
        // Some databases still hold address as NOT NULL with no default
        $teacher = (object) [
            'teachername' => 'zz wizard sample teacher',
            'alias'       => $this->uniqueAlias('teacher'),
            'published'   => 1,
            'access'      => 1,
            'language'    => '*',
            'address'     => '',
        ];

        $this->db->insertObject('#__bsms_teachers', $teacher);

        return (int) $this->db->insertid();
    }
}
