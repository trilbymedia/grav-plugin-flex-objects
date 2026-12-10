<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Common\Yaml;
use Grav\Console\ConsoleCommand;
use RocketTheme\Toolbox\File\YamlFile;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * `bin/plugin flex-objects new <type>`: write a short-form directory blueprint to user/blueprints/flex-objects.
 */
class NewCommand extends ConsoleCommand
{
    private const STORAGES = ['json', 'yaml', 'folder'];

    protected function configure(): void
    {
        $this
            ->setName('new')
            ->addArgument('type', InputArgument::REQUIRED, 'Flex type, used as the file name and route (lower case, e.g. books)')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Title of the directory (default: from the type)')
            ->addOption('storage', null, InputOption::VALUE_REQUIRED, 'Storage: json (one JSON file), yaml (one YAML file) or folder (a folder per object, with media)', 'json')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Also add the directory to plugins.flex-objects.directories')
            ->setDescription('Creates a short-form Flex directory blueprint')
            ->setHelp('The <info>new</info> command writes user/blueprints/flex-objects/<type>.yaml with a couple of example fields. It never overwrites an existing file.');
    }

    protected function serve(): int
    {
        $this->initializePlugins();

        $io = $this->getIO();
        $input = $this->getInput();

        $type = strtolower(trim((string) $input->getArgument('type')));
        if (!preg_match('/^[a-z][a-z0-9-]*$/D', $type)) {
            $io->error('The type must start with a letter and use only lower case letters, numbers and dashes.');

            return 1;
        }

        $storage = strtolower((string) $input->getOption('storage'));
        if (!in_array($storage, self::STORAGES, true)) {
            $io->error('Storage must be one of: ' . implode(', ', self::STORAGES) . '.');

            return 1;
        }

        $title = trim((string) ($input->getOption('title') ?? ''));
        if ($title === '') {
            $title = ucwords(str_replace('-', ' ', $type));
        }

        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];
        $folder = $locator->findResource('user://blueprints/flex-objects', true, true);
        $file = $folder . '/' . $type . '.yaml';
        if (file_exists($file)) {
            $io->error("{$file} already exists. Pick another type or edit that file.");

            return 1;
        }

        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            $io->error("Can't create {$folder}.");

            return 1;
        }

        file_put_contents($file, $this->blueprint($type, $title, $storage));
        $io->success("Created {$file}");

        $url = "blueprints://flex-objects/{$type}.yaml";
        if ($input->getOption('enable')) {
            $this->enable($url);
            $io->writeln("Enabled it in user/config/plugins/flex-objects.yaml. Run <info>bin/grav clear</info> to see it in Admin2.");
        } else {
            $io->writeln('To enable it, add this line to <info>directories</info> in user/config/plugins/flex-objects.yaml:');
            $io->writeln("  - '{$url}'");
            $io->writeln('or enable it from the Flex Objects page in Admin2.');
        }

        return 0;
    }

    private function blueprint(string $type, string $title, string $storage): string
    {
        $yaml = Yaml::dump(['title' => $title, 'description' => '', 'type' => 'flex-objects'], 10, 2);
        $yaml .= <<<YAML
icon: list
label: '{{ object.name }}'
# Deleted objects stay restorable for 30 days; `trash: { days: 7 }` keeps them a week, `trash: false` deletes for good.
trash: true
# export: true

YAML;

        if ($storage === 'yaml') {
            $yaml .= <<<YAML
config:
  data:
    storage: 'user-data://flex-objects/{$type}.yaml'

YAML;
        } elseif ($storage === 'folder') {
            $yaml .= <<<YAML
config:
  data:
    storage:
      class: 'Grav\Framework\Flex\Storage\FolderStorage'
      options:
        folder: 'user-data://flex-objects/{$type}'

YAML;
        }

        $yaml .= <<<YAML
form:
  validation: loose
  fields:
    published:
      type: toggle
      label: Published
      default: 1
      options:
        1: PLUGIN_ADMIN.YES
        0: PLUGIN_ADMIN.NO
      validate:
        type: bool
      list: true
    name:
      type: text
      label: Name
      validate:
        required: true
      list: link
      search: true
    description:
      type: textarea
      label: Description
      search: true

YAML;

        return $yaml;
    }

    /**
     * Add the blueprint to the site's directory list, keeping the directories enabled so far.
     */
    private function enable(string $url): void
    {
        $grav = Grav::instance();
        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];

        $directories = array_values((array) $grav['config']->get('plugins.flex-objects.directories', []));
        if (!in_array($url, $directories, true)) {
            $directories[] = $url;
        }

        $config = $locator->findResource('user://config', true);
        $file = YamlFile::instance($config . '/plugins/flex-objects.yaml');
        $content = (array) $file->content();
        $content['directories'] = $directories;
        $file->save($content);
        $file->free();
    }
}
