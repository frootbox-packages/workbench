<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Workbench\Console;

use Closure;
use Frootbox\Workbench\Build\Builder;
use Frootbox\Workbench\Build\BuildRuns;
use Frootbox\Workbench\Workbench;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds a website for a webspace (decision 0267).
 */
#[AsCommand(name: 'build', description: 'Builds a website as a folder to upload, with its own vendor/ and no symlinks')]
final class BuildCommand extends Command
{
    /** Set by the workbench for its projects; a build sets its own. */
    private const array CLEARED = ['APP_ENV', 'APP_SECRET', 'DATABASE_URL', 'MAILER_DSN'];

    /**
     * @param Closure(): Workbench $workbench
     */
    public function __construct(private readonly Closure $workbench)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('project', InputArgument::REQUIRED, 'Name of the project, e.g. holl24')
            ->addOption('with-content', null, InputOption::VALUE_NONE, 'Also the database and the media of storage/ and public/media/, for the first upload')
            ->addOption('force-with-content', null, InputOption::VALUE_NONE, 'With --since: the diff also holds the database and the media, it replaces those of the website on the server')
            ->addOption('zip', null, InputOption::VALUE_NONE, 'Also a ZIP file next to the folder')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Also a folder with only what changed since an earlier build, by its name as in BUILD on the server')
            ->addOption('latest', null, InputOption::VALUE_NONE, 'With --since: the folder with what changed is always <vendor>/<site>/latest, replaced on every build');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $workbench = ($this->workbench)();
        $name = Environment::text($input->getArgument('project'));
        $project = $workbench->projects->get($name);

        if (null === $project) {
            $output->writeln(\sprintf('<error>There is no project %s. See: bin/workbench projects</error>', $name));

            return Command::INVALID;
        }

        $builder = new Builder(
            Composer::run(...),
            self::console(...),
            static function (string $line) use ($output): void {
                $output->writeln('<info>' . $line . '</info>');
            },
        );

        $since = $input->getOption('since');
        $builds = $workbench->config->var('builds');

        $latest = true === $input->getOption('latest');
        $force = true === $input->getOption('force-with-content');
        $withContent = $force || true === $input->getOption('with-content');

        if ($latest && !\is_string($since)) {
            $output->writeln('<error>--latest needs --since with the build on the server.</error>');

            return Command::INVALID;
        }

        // A diff never holds the content, so --with-content would only fill the full build beside it (decision 0367).
        if (true === $input->getOption('with-content') && \is_string($since)) {
            $output->writeln('<error>--with-content and --since do not combine: the diff never holds the database or the media. For them in the diff too, over the content on the server: --force-with-content.</error>');

            return Command::INVALID;
        }

        if ($force && !\is_string($since)) {
            $output->writeln('<error>--force-with-content needs --since with the build on the server. For a full build with the content: --with-content.</error>');

            return Command::INVALID;
        }

        try {
            // Checked first, so a wrong name does not wait for a whole build.
            $earlier = \is_string($since) ? Builder::earlier($project, $builds, $since) : null;
            $build = $builder->build($project, $builds, $withContent, true === $input->getOption('zip'));
            $diff = null === $earlier ? null : Builder::diff($earlier, $build['folder'], true === $input->getOption('zip'), $latest ? Builder::latest($project, $builds) : null, $force);
        } catch (RuntimeException $error) {
            $output->writeln('<error>' . $error->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $lines = [];
        $note = static function (string $line) use ($output, &$lines): void {
            $output->writeln($line);
            $lines[] = strip_tags($line);
        };

        $output->writeln('');
        $note('Built: ' . $build['folder']);

        if (null !== $build['zip']) {
            $size = filesize($build['zip']);
            $note(\sprintf('ZIP:   %s (%.1f MB)', $build['zip'], (false === $size ? 0 : $size) / 1048576));
        }

        if (null !== $diff) {
            $note(\sprintf('Diff:  %s (%d files, only what changed)', $diff['folder'], $diff['files']));

            if (null !== $diff['zip']) {
                $size = filesize($diff['zip']);
                $note(\sprintf('ZIP:   %s (%.1f MB)', $diff['zip'], (false === $size ? 0 : $size) / 1048576));
            }

            if (null !== $diff['list']) {
                $note(\sprintf('Gone:  %s (%d files, may be deleted on the server)', $diff['list'], \count($diff['deleted'])));
            }

            if ($force) {
                $note('<comment>Warning: The diff holds the database and the media. Uploaded, it replaces the content of the website on the server, its connection to the hub and every session.</comment>');
            }
        }

        $note('Next:  DEPLOY.md in the folder says how to upload it.');

        foreach ($build['warnings'] as $warning) {
            $note('<comment>Warning: ' . $warning . '</comment>');
        }

        // A build from the console shows on the screen "Build" too (decision 0411); the one the backend starts is recorded there already.
        if (false === getenv(BuildRuns::RECORDED)) {
            new BuildRuns($workbench, $project)->record(\is_string($since) ? $since : null, $lines, Command::SUCCESS);
        }

        return Command::SUCCESS;
    }

    /**
     * Runs bin/frootbox of a build, with the environment of the shell
     * without the one of the workbench.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    private static function console(string $folder, array $arguments, array $environment): int
    {
        $base = array_diff_key(getenv(), array_flip(self::CLEARED));
        $process = proc_open([\PHP_BINARY, $folder . '/bin/frootbox', ...$arguments, '--no-interaction'], [1 => \STDOUT, 2 => \STDERR], $pipes, $folder, [...$base, ...$environment]);

        if (!\is_resource($process)) {
            throw new RuntimeException('bin/frootbox of the build cannot be started.');
        }

        return proc_close($process);
    }
}
