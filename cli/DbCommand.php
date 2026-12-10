<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * `bin/plugin flex-objects db <status|migrate|reindex> [type] [--full]`: look at and set up the database behind database storage directories, and bring their stored query values up to date.
 */
class DbCommand extends ConsoleCommand
{
    private const ACTIONS = ['status', 'migrate', 'reindex'];

    protected function configure(): void
    {
        $this
            ->setName('db')
            ->addArgument('action', InputArgument::REQUIRED, 'status (engine, target, pending schema steps and each database directory), migrate (apply pending schema steps on any engine) or reindex (backfill the query values of new fields)')
            ->addArgument('type', InputArgument::OPTIONAL, 'Flex type for reindex and status (default: every database directory)')
            ->addOption('full', null, InputOption::VALUE_NONE, 'reindex: rebuild the values of every object, not only new fields (needed after changing the site timezone)')
            ->setDescription('Shows the status of the Flex database, applies its pending migrations, or rebuilds query values')
            ->setHelp('The <info>db</info> command works on the database set in <info>database:</info> of the flex-objects plugin config. <info>db status</info> applies no schema steps, <info>db migrate</info> applies pending ones whatever <info>auto_migrate</info> says. Under the default policy only SQLite sets itself up; a MySQL or PostgreSQL database is set up by this command. <info>db reindex [type] [--full]</info> backfills the stored values of fields a blueprint has gained, without the two second limit a web request has.');
    }

    protected function serve(): int
    {
        // Themes too: directories are registered once the theme is initialized.
        $this->initializeThemes();

        $io = $this->getIO();
        $action = (string)$this->getInput()->getArgument('action');
        if (!in_array($action, self::ACTIONS, true)) {
            $io->error("Unknown action '{$action}'. Use one of: " . implode(', ', self::ACTIONS) . '.');

            return 2;
        }

        /** @var FlexDb $db */
        $db = Grav::instance()['flex_db'];

        $error = $db->configError() ?? $db->driverError();
        if ($error !== null) {
            $io->error($error);

            return 1;
        }

        $io->title('Flex Objects database');
        $io->writeln(sprintf('Engine: <info>%s</info>', $db->engine()));
        $io->writeln(sprintf('Target: <info>%s</info>', $db->target()));
        $io->writeln(sprintf('Table prefix: <info>%s</info>, auto_migrate: <info>%s</info>', $db->prefix(), $db->policy()));

        try {
            $status = $db->status();
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return 1;
        }

        $pending = array_sum(array_map('count', $status['pending']));

        if ($action === 'status') {
            foreach ($status['tables'] as $table => $exists) {
                $io->writeln(sprintf('  %s: %s', $table, $exists ? '<info>present</info>' : '<comment>missing</comment>'));
            }
            $io->writeln(sprintf('Schema: <info>%d</info> step(s) applied, %s pending', $status['applied_steps'], $pending > 0 ? "<comment>{$pending}</comment>" : '0'));
            foreach ($status['pending'] as $migration => $steps) {
                foreach ($steps as $step) {
                    $io->writeln("  pending: {$migration} :: {$step}");
                }
            }
            if ($pending > 0) {
                $io->note('Run bin/plugin flex-objects db migrate to apply them.');

                return 0;
            }

            return $this->directoryStatus();
        }

        if ($action === 'reindex') {
            if ($pending > 0) {
                $io->error('The schema has pending steps. Run bin/plugin flex-objects db migrate first.');

                return 1;
            }

            return $this->reindex();
        }

        if ($pending === 0) {
            $io->success('Schema is up to date. Nothing to migrate.');

            return 0;
        }

        try {
            $applied = $db->migrate(static function (string $migration, string $step) use ($io): void {
                $io->writeln("  applied: <info>{$migration}</info> :: {$step}");
            });
        } catch (\Throwable $e) {
            $io->error('Migration failed: ' . $e->getMessage());

            return 1;
        }

        $io->success("Applied {$applied} migration step(s).");

        return 0;
    }

    /**
     * Database directories of the site, or the one named on the command line.
     *
     * @return array<string, DatabaseStorage>|null null when the named type isn't a database directory
     */
    private function storages(): ?array
    {
        $type = $this->getInput()->getArgument('type');
        $type = is_string($type) && $type !== '' ? $type : null;

        /** @var \Grav\Plugin\FlexObjects\Flex $flex */
        $flex = Grav::instance()['flex_objects'];
        $directories = $type !== null ? array_filter([$type => $flex->getDirectory($type)]) : $flex->getDirectories();

        $list = [];
        foreach ($directories as $name => $directory) {
            if (!$directory instanceof FlexDirectory) {
                continue;
            }
            $class = $directory->getConfig('data.storage.class');
            if (!is_string($class) || !is_a($class, DatabaseStorage::class, true)) {
                continue;
            }
            $storage = $directory->getStorage();
            if ($storage instanceof DatabaseStorage) {
                $list[$directory->getFlexType()] = $storage;
            }
        }

        if ($type !== null && !isset($list[$type])) {
            $this->getIO()->error("Flex type '{$type}' is not an enabled directory on database storage.");

            return null;
        }

        return $list;
    }

    private function directoryStatus(): int
    {
        $io = $this->getIO();
        $storages = $this->storages();
        if ($storages === null) {
            return 1;
        }
        if ($storages === []) {
            $io->writeln('No directory uses database storage.');

            return 0;
        }

        foreach ($storages as $type => $storage) {
            try {
                $stats = $storage->stats();
                $reindexer = $storage->reindexer();
                $io->writeln(sprintf('<info>%s</info>: %d object(s)', $type, $stats['count']));
                $io->writeln('    query fields: ' . (implode(', ', $storage->getQueryFields()) ?: 'none'));
                $io->writeln('    index fields: ' . (implode(', ', $storage->getIndexFields()) ?: 'none'));
                $pending = $reindexer->pendingFields();
                if ($pending !== [] || $reindexer->isPending()) {
                    $progress = $reindexer->progress();
                    $io->writeln(sprintf('    <comment>being rebuilt:</comment> %s (%d of %d objects done)', implode(', ', $pending) ?: 'every field', $progress['done'], $stats['count']));
                }
            } catch (\Throwable $e) {
                $io->writeln("<error>{$type}</error>: " . $e->getMessage());
            }
        }

        return 0;
    }

    private function reindex(): int
    {
        $io = $this->getIO();
        $storages = $this->storages();
        if ($storages === null) {
            return 1;
        }
        if ($storages === []) {
            $io->writeln('No directory uses database storage.');

            return 0;
        }

        $full = (bool)$this->getInput()->getOption('full');
        $failed = 0;
        foreach ($storages as $type => $storage) {
            try {
                $done = $storage->reindex($full, static function (int $count) use ($io, $type): void {
                    $io->writeln("  {$type}: {$count} object(s) done");
                });
            } catch (\Throwable $e) {
                $io->error("{$type}: " . $e->getMessage());
                $failed++;
                continue;
            }

            if (!$done) {
                $io->warning("{$type}: another process is rebuilding the values right now; try again in a minute.");
                $failed++;
                continue;
            }

            $io->writeln(sprintf('<info>%s</info>: values are up to date (%s).', $type, $full ? "{$storage->stats()['count']} object(s) rebuilt" : 'query fields: ' . (implode(', ', $storage->getQueryFields()) ?: 'none')));
        }

        return $failed > 0 ? 1 : 0;
    }
}
