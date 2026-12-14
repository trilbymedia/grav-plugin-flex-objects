<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexObject;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Plugin\FlexObjects\TranslationOverlays;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * `bin/plugin flex-objects translations <status|prune> <type> [--lang=xx] [--dry-run]`: translated content of a Flex
 * directory (`translate: true` fields, Grav 2.2.46).
 *
 * `status` counts, per language, the objects whose translation is complete, partial or missing. `prune` removes the
 * overlay values nothing reads any more (see {@see TranslationOverlays}): values of fields that are no longer
 * translatable, an overlay stored for the source language, and languages the site no longer supports.
 */
class TranslationsCommand extends ConsoleCommand
{
    private const ACTIONS = ['status', 'prune'];

    protected function configure(): void
    {
        $this
            ->setName('translations')
            ->addArgument('action', InputArgument::REQUIRED, 'status (complete, partial and missing translations per language) or prune (remove translated values nothing reads any more)')
            ->addArgument('type', InputArgument::REQUIRED, 'Flex type')
            ->addOption('lang', null, InputOption::VALUE_REQUIRED, 'prune: only this language')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'prune: list what would be removed, change nothing')
            ->setDescription('Shows and tidies the translated content of a Flex directory')
            ->setHelp('Fields marked <info>translate: true</info> keep one value per language. <info>translations status books</info> counts the objects whose translation is complete, partial or missing in each language. <info>translations prune books</info> removes translated values of fields that are no longer translatable and of languages the site no longer supports (only while the site has two or more languages, so turning languages off keeps the translations). Add <info>--lang=fr</info> to look at one language, and <info>--dry-run</info> to see what would go first.');
    }

    protected function serve(): int
    {
        // Themes too: directories are registered once the theme is initialized.
        $this->initializeThemes();

        $io = $this->getIO();
        $input = $this->getInput();
        $action = (string) $input->getArgument('action');
        $type = (string) $input->getArgument('type');
        if (!in_array($action, self::ACTIONS, true)) {
            $io->error("Unknown action '{$action}'. Use one of: " . implode(', ', self::ACTIONS) . '.');

            return 2;
        }

        $directory = Grav::instance()['flex']->getDirectory($type);
        if (!$directory instanceof FlexDirectory) {
            $io->error("Flex directory '{$type}' not found.");

            return 1;
        }
        if (!method_exists($directory, 'getTranslateConfig')) {
            $io->error('Translated content needs Grav 2.2.46 or later.');

            return 1;
        }
        if (in_array($type, FlexDirectoryConfig::OWN_STORAGE_TYPES, true)) {
            $io->error("Flex directory '{$type}' keeps its translations its own way.");

            return 1;
        }

        return $action === 'status' ? $this->status($directory) : $this->prune($directory);
    }

    private function status(FlexDirectory $directory): int
    {
        $io = $this->getIO();
        $type = $directory->getFlexType();
        $config = $directory->getTranslateConfig();
        if (!$config->isEnabled()) {
            $io->writeln($config->getFields() === []
                ? "<comment>{$type}</comment> has no translatable fields."
                : "<comment>{$type}</comment> has translatable fields, but the site has one language: there is nothing to translate into yet.");

            return 0;
        }

        $counts = TranslationOverlays::statusCounts($directory);
        $io->writeln(sprintf('<info>%s</info>: %d objects, source language <info>%s</info>, translatable fields: %s', $type, $counts['objects'], $config->getSource(), implode(', ', $config->getFields())));
        $rows = [];
        foreach ($counts['languages'] as $lang => $count) {
            $rows[] = [$lang, $count[FlexTranslateConfig::COMPLETE], $count[FlexTranslateConfig::PARTIAL], $count[FlexTranslateConfig::MISSING]];
        }
        $io->table(['Language', 'Complete', 'Partial', 'Missing'], $rows);

        return 0;
    }

    private function prune(FlexDirectory $directory): int
    {
        $io = $this->getIO();
        $input = $this->getInput();
        $type = $directory->getFlexType();
        $config = $directory->getTranslateConfig();
        $dryRun = (bool) $input->getOption('dry-run');
        $lang = $input->getOption('lang');
        $lang = is_string($lang) && $lang !== '' ? $lang : null;

        $found = [];
        foreach (TranslationOverlays::rows($directory) as $key => $row) {
            $orphans = TranslationOverlays::orphans($config, $row, $lang);
            if ($orphans !== []) {
                $found[$key] = [$orphans, TranslationOverlays::count($row, $orphans)];
            }
        }

        if ($found === []) {
            $io->success(sprintf('Nothing to prune in %s%s.', $type, $lang !== null ? " ({$lang})" : ''));

            return 0;
        }

        $values = 0;
        $failed = 0;
        foreach ($found as $key => [$orphans, $count]) {
            $values += $count;
            foreach ($orphans as $code => $paths) {
                $what = isset($paths['*'])
                    ? ($paths['*'] === 'source' ? 'the whole overlay (it is the source language)' : 'the whole language (no longer supported)')
                    : implode(', ', array_keys($paths));
                $io->writeln(sprintf('  %s <info>%s</info> [%s]: %s', $dryRun ? 'would remove' : 'removing', $key, $code, $what));
            }
            if ($dryRun) {
                continue;
            }

            try {
                $this->write($directory, (string) $key, $orphans);
            } catch (Throwable $e) {
                $failed++;
                $io->writeln(sprintf('  <error>not pruned</error> %s: %s', $key, $e->getMessage()));
            }
        }

        $summary = sprintf('%d translated values in %d objects of %s', $values, count($found), $type);
        if ($dryRun) {
            $io->note("Would remove {$summary}. Run again without --dry-run to remove them.");

            return 0;
        }
        if ($failed > 0) {
            $io->warning("Removed {$summary}, but {$failed} objects could not be saved.");

            return 1;
        }
        $io->success("Removed {$summary}.");

        return 0;
    }

    /**
     * Save the object as stored (its base, in the source language) with the orphaned values removed from its overlay.
     * Saving the object keeps the index, the database values and the caches in step, as any save does.
     *
     * @param array<string, array<string, string>> $orphans
     */
    private function write(FlexDirectory $directory, string $key, array $orphans): void
    {
        $object = $directory->withContentLanguage(null, static fn (FlexDirectory $directory) => $directory->getObject($key, 'storage_key'));
        if (!$object instanceof FlexObject) {
            throw new \RuntimeException('the object can not be loaded');
        }
        $base = $object->getTranslationBase();

        // Read the overlay from the storage again, so nothing stored since the scan is lost.
        $row = $directory->getStorage()->readRows([$key => null])[$key] ?? null;
        if (!is_array($row) || isset($row['__ERROR'])) {
            throw new \RuntimeException('the object is no longer stored');
        }
        $overlay = TranslationOverlays::pruned($row, $orphans);
        if ($overlay === []) {
            $base->unsetNestedProperty(FlexTranslateConfig::KEY);
        } else {
            $base->setNestedProperty(FlexTranslateConfig::KEY, $overlay);
        }
        $base->save();
    }
}
