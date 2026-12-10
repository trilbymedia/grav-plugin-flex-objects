<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Database\FlexDbException;
use Grav\Plugin\FlexObjects\Migration\MigrationRefused;
use Grav\Plugin\FlexObjects\Migration\MigrationState;
use Grav\Plugin\FlexObjects\Migration\MigrationTargets;
use Grav\Plugin\FlexObjects\Migration\StorageMigration;
use Grav\Plugin\FlexObjects\Migration\StorageSwitch;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * `bin/plugin flex-objects migrate-storage <type> --to=database|files`: move the objects of a directory between file storage and database storage, check the copy, and switch the directory over.
 *
 * Exit codes: 0 done, 1 the check of the copy found differences (or the move failed), 2 refused before anything was written.
 */
class MigrateStorageCommand extends ConsoleCommand
{
    private const PENDING_STEPS = 'The database has pending schema steps. Run bin/plugin flex-objects db migrate first.';

    protected function configure(): void
    {
        $this
            ->setName('migrate-storage')
            ->addArgument('type', InputArgument::REQUIRED, 'Flex type to move')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'database or files')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show counts, media size and the target, and what would stop the move. Writes nothing.')
            ->addOption('switch', null, InputOption::VALUE_NONE, 'After a clean check of the copy, make the directory use the new storage (writes user/config/flex/<type>.yaml)')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'For --to=files: a stream or folder for the files (a .json or .yaml name makes one file for all objects, anything else a folder per object)')
            ->addOption('restart', null, InputOption::VALUE_NONE, 'Copy everything again instead of carrying on after the last key of an interrupted run')
            ->addOption('unlock', null, InputOption::VALUE_NONE, 'Remove the lock a crashed run left, which keeps the directory read-only')
            ->addOption('prune', null, InputOption::VALUE_NONE, 'Let the target lose objects the source does not have, and replace rows that differ')
            ->addOption('quick', null, InputOption::VALUE_NONE, 'Compare media files by size only')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Objects copied per step', (string)StorageMigration::BATCH)
            ->setDescription('Moves a Flex directory between file storage and database storage')
            ->setHelp(<<<'HELP'
The <info>migrate-storage</info> command copies every object of a directory to the other storage, keeps their media and times, checks the copy object by object (a hash of each row, index values, media files), and with <info>--switch</info> makes the directory use the new storage once the check is clean.

While it runs the directory can't be changed: saves and deletes are refused, and the API answers 503. A run that stops (a crash, Ctrl-C) leaves it read-only until the same command is run again, which carries on after the last key it copied, or <info>--unlock</info> is used. The old data is never deleted.

  <info>bin/plugin flex-objects migrate-storage contacts --to=database --dry-run</info>
  <info>bin/plugin flex-objects migrate-storage contacts --to=database --switch</info>
  <info>bin/plugin flex-objects migrate-storage contacts --to=files --switch</info>
HELP);
    }

    protected function serve(): int
    {
        // Themes too: directories are registered once the theme is initialized.
        $this->initializeThemes();

        $io = $this->getIO();
        $input = $this->getInput();
        $type = (string)$input->getArgument('type');
        $grav = Grav::instance();

        $state = MigrationState::forType($type);
        if ($state === null) {
            $io->error("'{$type}' is not a name migrate-storage can keep a lock for.");

            return 2;
        }

        if ($input->getOption('unlock')) {
            $lock = $state->forceUnlock();
            if ($lock === null) {
                $io->writeln("No lock on '{$type}'.");

                return 0;
            }
            $io->success(sprintf(
                "Removed the lock on '%s': taken %s by process %s on %s for a move to %s. '%s' can be changed again.",
                $type,
                (string)($lock['started_at'] ?? 'at an unknown time'),
                (string)($lock['pid'] ?? '?'),
                (string)($lock['host'] ?? '?'),
                (string)($lock['direction'] ?? '?'),
                $type
            ));

            return 0;
        }

        $to = strtolower((string)$input->getOption('to'));
        if (!in_array($to, ['database', 'files'], true)) {
            $io->error('Say where to move it: --to=database or --to=files.');

            return 2;
        }
        $batch = (int)$input->getOption('batch');
        if ($batch < 1 || $batch > 5000) {
            $io->error('--batch must be between 1 and 5000.');

            return 2;
        }

        /** @var \Grav\Plugin\FlexObjects\Flex $flex */
        $flex = $grav['flex_objects'];
        $directory = $flex->getDirectory($type);
        if (!$directory instanceof FlexDirectory) {
            $io->error("Flex type '{$type}' is not an enabled directory.");

            return 2;
        }

        $dryRun = (bool)$input->getOption('dry-run');
        try {
            $schema = [];
            if ($to === 'database' || MigrationTargets::isDatabase($directory->getConfig('data.storage'))) {
                $schema = $dryRun ? $this->inspectDatabase($grav) : $this->checkDatabase($grav);
            }
            $targets = MigrationTargets::resolve($directory, $to, $input->getOption('path') !== null ? (string)$input->getOption('path') : null);
            if ($dryRun) {
                foreach ([$targets['source'], $targets['target']] as $storage) {
                    if ($storage instanceof DatabaseStorage) {
                        $storage->readOnly();
                    }
                }
            }
            $migration = new StorageMigration($type, $targets['source'], $targets['target'], $state, [
                'batch' => $batch,
                'quick' => (bool)$input->getOption('quick'),
                'prune' => (bool)$input->getOption('prune'),
                'restart' => (bool)$input->getOption('restart'),
            ]);

            if ($dryRun) {
                return $this->dryRun($migration, $type, $to, $schema);
            }

            return $this->move($migration, $directory, $targets, $state, (bool)$input->getOption('switch'));
        } catch (MigrationRefused $e) {
            return $this->refused($e->reasons());
        } catch (FlexDbException $e) {
            return $this->refused([$e->getMessage()]);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            $io->writeln("The move stopped. Nothing was deleted. The directory stays read-only until the command is run again, or <info>--unlock</info> is used.");

            return 1;
        }
    }

    /**
     * @return list<string> Nothing: the schema is in place.
     */
    private function checkDatabase(Grav $grav): array
    {
        /** @var FlexDb $db */
        $db = $grav['flex_db'];
        $error = $db->configError() ?? $db->driverError();
        if ($error !== null) {
            throw new MigrationRefused([$error]);
        }
        // Apply the auto_migrate policy first, as a web request would: SQLite sets itself up under the default policy.
        $db->ensureSchema();
        $status = $db->status();
        if (array_sum(array_map('count', $status['pending'])) > 0) {
            throw new MigrationRefused([self::PENDING_STEPS]);
        }

        return [];
    }

    /**
     * What {@see checkDatabase()} would do, for a dry run, read without writing: no database file, table, schema step
     * or state row is created.
     *
     * @return list<string> What a run would do to the schema first.
     * @throws MigrationRefused When a run would be refused.
     */
    private function inspectDatabase(Grav $grav): array
    {
        /** @var FlexDb $db */
        $db = $grav['flex_db'];
        $error = $db->configError() ?? $db->driverError();
        if ($error !== null) {
            throw new MigrationRefused([$error]);
        }
        $state = $db->inspect();
        if ($state['ready']) {
            return [];
        }
        if (!$state['would_apply']) {
            throw new MigrationRefused([self::PENDING_STEPS]);
        }
        if (!$state['exists']) {
            return ["The database {$db->target()} does not exist yet: a run creates it and its tables first (auto_migrate: {$db->policy()})."];
        }
        $steps = $state['pending'] !== null ? sprintf('%d pending schema step(s)', $state['pending']) : 'every schema step';

        return ["A run applies {$steps} to {$db->target()} first (auto_migrate: {$db->policy()})."];
    }

    /**
     * @param list<string> $reasons
     */
    private function refused(array $reasons): int
    {
        $io = $this->getIO();
        $io->error('Nothing was written.');
        foreach ($reasons as $reason) {
            $io->writeln(' - ' . $reason);
        }

        return 2;
    }

    /**
     * @param list<string> $schema What a run would do to the database schema first.
     */
    private function dryRun(StorageMigration $migration, string $type, string $to, array $schema = []): int
    {
        $io = $this->getIO();
        $plan = $migration->plan();

        $io->title("Dry run: move '{$type}' to {$to}");
        foreach ($schema as $note) {
            $io->note($note);
        }
        $io->definitionList(
            ['From' => $plan['source']],
            ['To' => $plan['target']],
            ['Objects' => (string)$plan['objects']],
            ['Media' => sprintf('%d file(s) of %d object(s), %s', $plan['media_files'], $plan['media_objects'], self::bytes($plan['media_bytes']))],
            ['Already in the target' => sprintf('%d object(s), %d not in the source, %d that differ', $plan['target_rows'], count($plan['target_extra']), $plan['target_differs'])],
            ['Earlier run' => $plan['resuming'] !== null ? "interrupted after '{$plan['resuming']}', a run would carry on from there" : 'none to carry on from']
        );

        $this->listProblems('Keys the target can\'t take', $plan['bad_keys']);
        $this->listProblems('Objects that can\'t be copied', $plan['bad_rows']);

        if ($plan['refusals']) {
            $io->error('A run would be refused:');
            foreach ($plan['refusals'] as $reason) {
                $io->writeln(' - ' . $reason);
            }

            return 2;
        }

        $io->success('Nothing in the way. Nothing was written.');

        return 0;
    }

    /**
     * @param array<string, string> $problems
     */
    private function listProblems(string $title, array $problems): void
    {
        if (!$problems) {
            return;
        }

        $io = $this->getIO();
        $io->section(sprintf('%s (%d)', $title, count($problems)));
        $rows = [];
        foreach (array_slice($problems, 0, StorageMigration::DIFFERENCES_SHOWN, true) as $key => $reason) {
            $key = (string)$key;
            $rows[] = [mb_strlen($key) > 60 ? mb_substr($key, 0, 57) . '...' : $key, $reason];
        }
        $io->table(['Key', 'Why'], $rows);
        if (count($problems) > StorageMigration::DIFFERENCES_SHOWN) {
            $io->writeln(sprintf('... and %d more', count($problems) - StorageMigration::DIFFERENCES_SHOWN));
        }
    }

    /**
     * @param array<string, mixed> $targets
     */
    private function move(StorageMigration $migration, FlexDirectory $directory, array $targets, MigrationState $state, bool $switch): int
    {
        $io = $this->getIO();
        $type = $directory->getFlexType();
        $to = $migration->direction();

        $io->title("Moving '{$type}' to {$to}");

        $bar = null;
        $migration->onProgress(function (string $event, array $info) use ($io, &$bar): void {
            if ($event !== 'copied') {
                return;
            }
            $bar ??= $this->progressBar((int)$info['total']);
            $bar->setProgress((int)$info['done']);
        });

        $switched = null;
        $result = $migration->run(function () use ($switch, $directory, $targets, &$switched, $to): void {
            if ($switch) {
                $switched = $this->switchStorage($directory, $targets, $to);
            }
        });
        if ($bar !== null) {
            $bar->finish();
            $io->newLine(2);
        }

        if ($result['took_over'] !== null) {
            $io->writeln(sprintf('Took over the lock an earlier run left (%s).', (string)($result['took_over']['started_at'] ?? 'time unknown')));
        }
        if ($result['resumed_after'] !== null) {
            $io->writeln("Carried on after '{$result['resumed_after']}'.");
        }

        $verify = $result['verify'];
        if (!$result['ok']) {
            $io->error(sprintf('The copy does not match the source: %d difference(s) in %d object(s) checked. Nothing was switched, and \'%s\' stays read-only.', $verify['differences'], $verify['checked'], $type));
            $io->table(['Key', 'Difference', 'Detail'], array_map(static fn (array $d): array => [$d['key'], $d['what'], $d['detail']], $verify['shown']));
            if ($verify['differences'] > count($verify['shown'])) {
                $io->writeln(sprintf('... and %d more', $verify['differences'] - count($verify['shown'])));
            }
            $io->writeln('Fix the cause and run the command again, or use <info>--restart</info> to copy everything again. <info>--unlock</info> makes the directory writable again.');

            return 1;
        }

        $io->success(sprintf(
            'Moved and checked %d object(s)%s%s.',
            $result['objects'],
            $result['media_files'] ? sprintf(' and %d media file(s)', $result['media_files']) : '',
            $verify['pruned'] ? sprintf('; removed %d object(s) from the target that the source did not have', $verify['pruned']) : ''
        ));
        $io->writeln('From: ' . $result['source']);
        $io->writeln('To:   ' . $result['target']);

        if ($switched !== null) {
            foreach ($switched as $line) {
                $io->writeln($line);
            }
        } else {
            $io->writeln("Not switched. Run the command again with <info>--switch</info> to make '{$type}' use {$to} storage" . ($targets['manual'] ? ', or change the line in the blueprint yourself (it is shown then).' : '.'));
        }
        $io->writeln('The old data was not deleted. Remove it once the site looks right: ' . $result['source']);

        return 0;
    }

    /**
     * Point the directory at the new storage, then clear the cache so every request builds it again.
     *
     * @param array<string, mixed> $targets
     * @return list<string> what to tell the person
     */
    private function switchStorage(FlexDirectory $directory, array $targets, string $to): array
    {
        $type = $directory->getFlexType();
        $lines = [];

        $blueprintStorage = $targets['blueprint_storage'];
        $new = $targets['storage'];

        if ($targets['manual']) {
            $lines[] = "<comment>Not switched:</comment> the blueprint of '{$type}' names its storage with a map, and a map in the site config would merge into it. Change <info>config.data.storage</info> in the blueprint to:";
            foreach (explode("\n", rtrim(\Grav\Common\Yaml::dump(['storage' => $new], 4, 2))) as $line) {
                $lines[] = '    ' . $line;
            }

            return $lines;
        }

        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];
        $file = $locator->findResource($directory->getDirectoryConfigUri(), true, true);
        $switch = new StorageSwitch((string)$file);
        $backup = $targets['remove'] ? $switch->remove() : $switch->set($new);

        $lines[] = $targets['remove']
            ? "Switched: removed <info>data.storage</info> from {$file}, so the storage the blueprint names applies again."
            : "Switched: set <info>data.storage</info> in {$file}.";
        if ($backup !== null) {
            $lines[] = "The file as it was is in {$backup}.";
        }
        if ($blueprintStorage !== null && !$targets['remove'] && !MigrationTargets::isDatabase($blueprintStorage)) {
            $lines[] = 'The blueprint still names its own storage; the site config wins over it. To make the change permanent in the blueprint, replace its <info>data.storage</info> line yourself.';
        }

        Grav::instance()['cache']->clearCache('standard');
        $lines[] = 'Cache cleared.';

        return $lines;
    }

    private function progressBar(int $total): ProgressBar
    {
        $bar = $this->getIO()->createProgressBar($total);
        $bar->setFormat(' %current%/%max% objects [%bar%] %percent:3s%% %elapsed:6s%');
        $bar->start();

        return $bar;
    }

    private static function bytes(int $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
            if ($bytes < 1024 || $unit === 'GB') {
                return $i === 0 ? "{$bytes} B" : sprintf('%.1f %s', $bytes, $unit);
            }
            $bytes /= 1024;
        }

        return "{$bytes} B";
    }
}
