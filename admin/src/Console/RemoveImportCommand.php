<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Console;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Lib\Cwmdemocontent;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportmanifest;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportremover;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Console\Command\AbstractCommand;
use Joomla\Database\DatabaseInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php cli/joomla.php proclaim:import:remove` — remove a tagged import, such
 * as the setup wizard's demo content, the way the control panel does.
 *
 * With no tag, lists the import sets on the site. With `--dry-run`, shows what
 * would be deleted and kept, and changes nothing.
 *
 * @since  __DEPLOY_VERSION__
 */
final class RemoveImportCommand extends AbstractCommand
{
    use CommandUserTrait;

    /**
     * The command's name.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    protected static $defaultName = 'proclaim:import:remove';

    /**
     * @param   Cwmimportremover   $remover  Works out and carries out the removal.
     * @param   DatabaseInterface  $db       Finds the user to act as.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function __construct(private readonly Cwmimportremover $remover, private readonly DatabaseInterface $db)
    {
        parent::__construct();
    }

    /**
     * Declare the tag argument and the dry-run and user options.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    protected function configure(): void
    {
        $this->addArgument('tag', InputArgument::OPTIONAL, 'The import tag to remove. Leave it out to list the import sets.');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be deleted and kept, and change nothing.');
        $this->addOption(
            'user',
            null,
            InputOption::VALUE_REQUIRED,
            'User id or username to remove as. Defaults to the first active Super User.'
        );
        $this->setDescription('Remove a tagged import, such as the setup wizard\'s demo content.');
        $this->setHelp(
            <<<HELP
            <info>%command.name%</info> removes what a tagged import created, keeping anything
            edited since the import or used by content outside it. What is kept
            becomes the site's own; anything a model refuses to delete stays part
            of the import, so a later run can try again.

              <info>php %command.full_name%</info>                                  list the import sets
              <info>php %command.full_name% {$this->demoTag()} --dry-run</info>   show the plan for the demo content
              <info>php %command.full_name% {$this->demoTag()}</info>             remove it
            HELP
        );
    }

    /**
     * List the import sets, or plan and remove one.
     *
     * @param   InputInterface   $input   Command input
     * @param   OutputInterface  $output  Command output
     *
     * @return  int  A Symfony Command::* exit code
     *
     * @since  __DEPLOY_VERSION__
     */
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $tag = (string) $input->getArgument('tag');

        if ($tag === '') {
            $tags = Cwmimportmanifest::tags();

            if ($tags === []) {
                $output->writeln('No import sets are recorded on this site.');

                return Command::SUCCESS;
            }

            foreach ($tags as $name => $entries) {
                $output->writeln(\sprintf('%s  (%d recorded row(s) and file(s))', $name, $entries));
            }

            return Command::SUCCESS;
        }

        if (!Cwmimportmanifest::exists($tag)) {
            $output->writeln(\sprintf('<error>No import tagged "%s" is recorded on this site.</error>', $tag));

            return Command::INVALID;
        }

        $plan     = $this->remover->plan($tag);
        $describe = Cwmdemocontent::describe($plan);

        foreach ($describe['delete'] as $type => $count) {
            $output->writeln(\sprintf('  delete  %-20s %d', $type, $count));
        }

        foreach ($describe['keep'] as $kept) {
            $output->writeln(\sprintf('  keep    %s (%s)', $kept['name'], $kept['reason']));
        }

        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run: nothing was changed.');

            return Command::SUCCESS;
        }

        $userOption = $input->getOption('user');
        $userId     = $userOption !== null
            ? $this->resolveNamedUser((string) $userOption)
            : $this->resolveDefaultSuperUser();

        if ($userId === null) {
            $output->writeln($userOption !== null
                ? \sprintf('<error>No active user matches "%s".</error>', $userOption)
                : '<error>No active Super User found — pass --user explicitly.</error>');

            return Command::INVALID;
        }

        // The models check permissions on delete, so they need the real user.
        $app = $this->getApplication();

        if ($app instanceof ConsoleApplication) {
            $app->loadIdentity(Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId));
        }

        $output->writeln(\sprintf('Removing "%s" as user #%d...', $tag, $userId));

        try {
            $result = $this->remover->execute($tag, $plan);
        } catch (\Throwable $e) {
            $output->writeln(\sprintf('<error>%s: %s</error>', \get_class($e), $e->getMessage()));

            return Command::FAILURE;
        }

        $released = $this->remover->releaseKept($tag, $result['kept']);
        $deleted  = 0;

        foreach ($result['removed'] as $key => $count) {
            if (!str_starts_with((string) $key, '#__bsms_analytics')) {
                $deleted += (int) $count;
            }
        }

        $output->writeln(\sprintf('<info>Removed</info> %d row(s) and file(s); %d kept item(s) are now the site\'s own.', $deleted, $released));

        if (Cwmimportmanifest::exists($tag)) {
            $output->writeln('<comment>Some items could not be deleted and are still part of the import; run this again once they can be.</comment>');
        }

        return Command::SUCCESS;
    }

    /**
     * The setup wizard's demo content tag, for the help text.
     *
     * @return  string
     *
     * @since  __DEPLOY_VERSION__
     */
    private function demoTag(): string
    {
        return Cwmdemocontent::TAG;
    }
}
