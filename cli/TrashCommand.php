<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Plugin\FlexObjects\Trash\TrashException;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use Grav\Plugin\FlexObjects\Trash\TrashStore;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * `bin/plugin flex-objects trash <list|restore|purge> <type> [id] [--scope=entry] [--all]`: the trash of a Flex
 * directory, for sites without Admin2 and for scripts. Same rules as the API, run as a super admin.
 */
class TrashCommand extends ConsoleCommand
{
    private const ACTIONS = ['list', 'restore', 'purge'];

    protected function configure(): void
    {
        $this
            ->setName('trash')
            ->addArgument('action', InputArgument::REQUIRED, 'list (entries of the type, newest first), restore (an entry with its batch) or purge (an entry\'s batch, or the whole trash of the type with --all)')
            ->addArgument('type', InputArgument::REQUIRED, 'Flex type')
            ->addArgument('id', InputArgument::OPTIONAL, 'Trash entry id (restore, purge)')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED, 'restore: batch (the entry with everything deleted with it, the default) or entry (only this one)', 'batch')
            ->addOption('all', null, InputOption::VALUE_NONE, 'purge: empty the trash of the type')
            ->setDescription('Lists, restores and purges the trash of a Flex directory')
            ->setHelp('Directories keep deleted objects in the trash when their blueprint says <info>trash: true</info> (30 days) or <info>trash: { days: N }</info>. <info>trash list books</info> shows the entries, <info>trash restore books <id></info> brings an entry back with its batch (the objects deleted with it, and the references the delete cleared), <info>trash purge books <id></info> removes a batch for good, <info>trash purge books --all</info> empties the trash of the type.');
    }

    protected function serve(): int
    {
        // Themes too: directories are registered once the theme is initialized.
        $this->initializeThemes();

        $io = $this->getIO();
        $input = $this->getInput();
        $action = (string)$input->getArgument('action');
        $type = (string)$input->getArgument('type');
        $id = $input->getArgument('id');
        if (!in_array($action, self::ACTIONS, true)) {
            $io->error("Unknown action '{$action}'. Use one of: " . implode(', ', self::ACTIONS) . '.');

            return 2;
        }

        $grav = Grav::instance();
        $directory = $grav['flex']->getDirectory($type);
        if ($directory === null) {
            $io->error("Flex directory '{$type}' not found.");

            return 1;
        }
        $trash = $grav['flex_trash'];
        if (!$trash instanceof TrashManager || in_array($type, TrashManager::REFUSED_TYPES, true)) {
            $io->error("Flex directory '{$type}' has no trash.");

            return 1;
        }

        if ($action === 'list') {
            $settings = $trash->settings($directory);
            $io->writeln(sprintf('Trash of <info>%s</info>: %s', $type, $settings['enabled'] ? ($settings['days'] > 0 ? "on, kept {$settings['days']} days" : 'on, kept until purged') : 'off'));
            $entries = $trash->entries($type);
            if ($entries === []) {
                $io->writeln('Nothing in the trash.');

                return 0;
            }
            $sizes = $trash->batchSizes();
            $rows = [];
            foreach ($entries as $entry) {
                $size = $sizes[$entry['batch']] ?? 1;
                $rows[] = [
                    $entry['id'],
                    $entry['key'],
                    $entry['label'] ?? '',
                    date('Y-m-d H:i', (int)$entry['deleted_at']),
                    $entry['deleted_by'] ?? '',
                    $size > 1 ? ($entry['root'] ? "root of {$size}" : "with {$entry['batch_root']['type']}/{$entry['batch_root']['key']} ({$size})") : '',
                ];
            }
            $io->table(['Id', 'Key', 'Label', 'Deleted', 'By', 'Batch'], $rows);

            return 0;
        }

        if ($action === 'purge' && $input->getOption('all')) {
            $io->success(sprintf('Purged %d entries of %s.', $trash->emptyType($type), $type));

            return 0;
        }

        if (!TrashStore::isId($id)) {
            $io->error('Give the id of a trash entry (see trash list).');

            return 2;
        }

        try {
            if ($action === 'purge') {
                $purged = $trash->purge($type, $id);
                $io->success(sprintf('Purged %d entries.', count($purged)));

                return 0;
            }

            $scope = (string)$input->getOption('scope');
            if (!in_array($scope, ['batch', 'entry'], true)) {
                $io->error("Scope must be 'batch' or 'entry'.");

                return 2;
            }
            $result = $trash->restore($type, $id, $scope);
        } catch (TrashException $e) {
            $io->error($e->getMessage());
            foreach (['conflicts', 'missing', 'restored'] as $name) {
                foreach ((array)($e->getDetails()[$name] ?? []) as $item) {
                    $io->writeln("  {$name}: {$item['type']}/{$item['key']}");
                }
            }

            return 1;
        }

        foreach ($result['restored'] as $item) {
            $io->writeln("  restored: <info>{$item['type']}/{$item['key']}</info>");
        }
        foreach ($result['relinked'] as $item) {
            $io->writeln("  re-linked: {$item['type']}/{$item['key']} ({$item['relation']})");
        }
        foreach ($result['skipped'] as $item) {
            $io->writeln("  <comment>not re-linked</comment>: {$item['type']}/{$item['key']} ({$item['relation']}): {$item['reason']}");
        }
        foreach ($result['dangling'] as $item) {
            $io->writeln("  <comment>points at missing</comment> {$item['relation']}: {$item['type']}/{$item['key']} -> " . implode(', ', $item['keys']));
        }
        foreach ($result['lost'] as $item) {
            $io->writeln("  <comment>deleted for good with it</comment>: {$item['type']}/{$item['key']}");
        }
        foreach ($result['failed'] as $item) {
            $what = $item['part'] === 'relink' ? "re-link {$item['relation']}" : $item['part'];
            $io->writeln("  <error>not back yet</error>: {$item['type']}/{$item['key']} ({$what}): {$item['message']}");
        }
        if ($result['failed'] !== []) {
            $io->warning(sprintf('Restored %d item(s), but %d part(s) are not back yet. Their entries stay in the trash; run the restore again to finish.', count($result['restored']), count($result['failed'])));

            return 1;
        }
        $io->success(sprintf('Restored %d item(s).', count($result['restored'])));

        return 0;
    }
}
