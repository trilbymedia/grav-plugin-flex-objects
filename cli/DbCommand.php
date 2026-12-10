<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Symfony\Component\Console\Input\InputArgument;

/**
 * `bin/plugin flex-objects db <status|migrate>`: look at and set up the database behind database storage directories.
 */
class DbCommand extends ConsoleCommand
{
    private const ACTIONS = ['status', 'migrate'];

    protected function configure(): void
    {
        $this
            ->setName('db')
            ->addArgument('action', InputArgument::REQUIRED, 'status (engine, target and pending schema steps) or migrate (apply pending schema steps on any engine)')
            ->setDescription('Shows the status of the Flex database, or applies its pending migrations')
            ->setHelp('The <info>db</info> command works on the database set in <info>database:</info> of the flex-objects plugin config. <info>db status</info> applies no schema steps, <info>db migrate</info> applies pending ones whatever <info>auto_migrate</info> says. Under the default policy only SQLite sets itself up; a MySQL or PostgreSQL database is set up by this command.');
    }

    protected function serve(): int
    {
        $this->initializePlugins();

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
            }

            return 0;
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
}
