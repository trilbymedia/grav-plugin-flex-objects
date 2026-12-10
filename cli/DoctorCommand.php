<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Plugin\FlexObjects\Doctor;
use Symfony\Component\Console\Input\InputArgument;

/**
 * `bin/plugin flex-objects doctor [type]`: lint the Flex directories of the site.
 */
class DoctorCommand extends ConsoleCommand
{
    protected function configure(): void
    {
        $this
            ->setName('doctor')
            ->addArgument('type', InputArgument::OPTIONAL, 'Flex type to check (default: every directory the site uses)')
            ->setDescription('Checks Flex directories for blueprint, storage and permission problems')
            ->setHelp('The <info>doctor</info> command lists errors and warnings for each Flex directory. It exits with 1 when there is an error.');
    }

    protected function serve(): int
    {
        $this->initializeThemes();

        $io = $this->getIO();
        $grav = Grav::instance();
        $doctor = new Doctor($grav);

        $type = $this->getInput()->getArgument('type');
        if (is_string($type) && $type !== '') {
            $directory = $grav['flex_objects']->getDirectory($type);
            if ($directory) {
                $results = [$type => $doctor->checkDirectory($directory)];
            } else {
                $all = $doctor->checkAll();
                if (!isset($all[$type])) {
                    $io->error("Flex type '{$type}' is not enabled and not listed in plugins.flex-objects.directories.");

                    return 1;
                }
                $results = [$type => $all[$type]];
            }
        } else {
            $results = $doctor->checkAll();
        }

        $io->title('Flex Objects Doctor');

        $errors = 0;
        $warnings = 0;
        foreach ($results as $name => $items) {
            $problems = array_filter($items, static fn (array $item): bool => $item['level'] !== 'info');
            $io->writeln($problems === [] ? "<info>✔</info> {$name}" : "<comment>●</comment> {$name}");
            foreach ($items as $item) {
                $level = $item['level'];
                if ($level === 'error') {
                    $errors++;
                    $label = '<error> error </error>';
                } elseif ($level === 'warning') {
                    $warnings++;
                    $label = '<comment>warning</comment>';
                } else {
                    $label = '<fg=gray>   info</>';
                }
                $io->writeln("    {$label} {$item['message']}");
                if (!empty($item['hint'])) {
                    $io->writeln("            <fg=gray>{$item['hint']}</>");
                }
            }
        }

        $io->newLine();
        $summary = sprintf('%d directories, %d errors, %d warnings', count($results), $errors, $warnings);
        if ($errors > 0) {
            $io->error($summary);

            return 1;
        }

        $io->success($summary);

        return 0;
    }
}
