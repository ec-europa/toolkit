<?php

declare(strict_types=1);

namespace EcEuropa\Toolkit\TaskRunner\Commands;

use EcEuropa\Toolkit\TaskRunner\AbstractCommands;
use EcEuropa\Toolkit\TaskRunner\ProtectedCommandsInterface;
use EcEuropa\Toolkit\Toolkit;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Provides commands to build a site for development and a production artifact.
 */
class BuildCommands extends AbstractCommands implements ProtectedCommandsInterface
{

    /**
     * Comment starting the Toolkit block.
     *
     * @var string
     */
    protected string $blockStart = '# Start Toolkit block.';

    /**
     * Comment ending the Toolkit block.
     *
     * @var string
     */
    protected string $blockEnd = '# End Toolkit block.';

    /**
     * {@inheritdoc}
     */
    public function getConfigurationFile()
    {
        return Toolkit::getToolkitRoot() . '/config/commands/build.yml';
    }

    /**
     * {@inheritdoc}
     */
    final public static function getProtectedCommands(): array
    {
        return ['toolkit:build-dist'];
    }

    /**
     * Build the distribution package.
     *
     * This will create the distribution package intended to be deployed.
     * The folder structure will match the following:
     *
     * - ./dist
     * - ./dist/composer.json
     * - ./dist/composer.lock
     * - ./dist/manifest.json
     * - ./dist/config
     * - ./dist/vendor
     * - ./dist/web
     * - ./dist/web/VERSION.txt
     *
     * @param array<mixed> $options
     *   Command options.
     *
     * @return \Robo\Collection\CollectionBuilder
     *   Collection builder.
     *
     * @command toolkit:build-dist
     *
     * @option root      Drupal root.
     * @option dist-root Distribution package root.
     * @option keep      Comma separated list of files and folders to keep.
     * @option remove    Comma separated list of files and folders to remove.
     * @option tag       Version tag for manifest.
     * @option sha       Commit hash for manifest.
     *
     * @aliases tk-bdist
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    final public function buildDist(array $options = [
        'root' => InputOption::VALUE_REQUIRED,
        'dist-root' => InputOption::VALUE_REQUIRED,
        'keep' => InputOption::VALUE_REQUIRED,
        'remove' => InputOption::VALUE_REQUIRED,
        'tag' => InputOption::VALUE_REQUIRED,
        'sha' => InputOption::VALUE_REQUIRED,
        'force-remove' => InputOption::VALUE_NONE,
    ])
    {
        Toolkit::ensureArray($options['remove']);
        $tasks = [];

        // Delete and (re)create the dist folder.
        $tasks[] = $this->taskFilesystemStack()
            ->remove($options['dist-root'])
            ->mkdir($options['dist-root']);

        // Copy all (tracked) files to the dist folder.
        $tasks[] = $this->taskExec('git archive HEAD --worktree-attributes | tar -x -C ' . $options['dist-root']);

        // Run production-friendly "composer install" packages.
        $tasks[] = $this->taskComposerInstall('composer')
            ->env('COMPOSER_MIRROR_PATH_REPOS', '1')
            ->workingDir($options['dist-root'])
            ->optimizeAutoloader()
            ->noDev();

        // Setup the site.
        $runnerBin = $this->getBin('run');
        $tasks[] = $this->taskExecStack()
            ->stopOnFail()
            ->exec($runnerBin . ' drupal:permissions-setup --root=' . $options['dist-root'] . '/' . $options['root'])
            ->exec($runnerBin . ' drupal:settings-setup --root=' . $options['dist-root'] . '/' . $options['root']);

        // Clean up non-required files.
        $keep = '! -name "' . $options['dist-root'] . '" ! -name "' . implode('" ! -name "', explode(',', $options['keep'])) . '"';
        $tasks[] = $this->taskExec("find {$options['dist-root']} -maxdepth 1 $keep -exec rm -rf {} +");

        // Prepare sha and tag variables.
        $tag = !empty($options['tag']) ? $options['tag'] : '';
        $hash = !empty($options['sha']) ? $options['sha'] : '';

        // Write manifest.json and VERSION.txt files.
        $drupalProfile = '';
        $config = $this->getConfig();
        $configFile = $config->get('toolkit.clean.config_file');
        if (file_exists($configFile) && ($yml = Yaml::parseFile($configFile))) {
            if (!empty($yml['profile'])) {
                $drupalProfile = $yml['profile'];
            }
        } elseif (!empty($config->get('drupal.site.profile'))) {
            $drupalProfile = $config->get('drupal.site.profile');
        }
        $tasks[] = $this->taskWriteToFile($options['dist-root'] . '/manifest.json')
            ->text(json_encode([
                'drupal_profile' => $drupalProfile,
                'project_id' => $config->get('toolkit.project_id'),
                'drupal_version' => ToolCommands::getPackagePropertyFromComposer('drupal/core'),
                'php_version' => phpversion(),
                'toolkit_version' => ToolCommands::getPackagePropertyFromComposer(Toolkit::REPOSITORY),
                'environment' => ToolCommands::getDeploymentEnvironment(),
                'date' => date('Y-m-d H:i:s'),
                'version' => $tag,
                'sha' => $hash,
            ]));
        $tasks[] = $this->taskWriteToFile("{$options['dist-root']}/{$options['root']}/VERSION.txt")
            ->text($tag);

        // Copy and process drush.yml file.
        if (file_exists('resources/Drush/drush.yml.dist')) {
            $tasks[] = $this->taskFilesystemStack()
                ->copy('resources/Drush/drush.yml.dist', "{$options['dist-root']}/{$options['root']}/sites/all/drush/drush.yml");
        }

        // Collect and execute list of commands set on local runner.yml.
        $commands = $config->get('toolkit.build.dist.commands');
        if (!empty($commands)) {
            $tasks[] = $this->taskExecute($commands);
        }

        // Remove 'unwanted' resources from distribution.
        $maxdepth = $this->getConfigValue('toolkit.build.dist.remove_maxdepth', 5);
        if ($options['force-remove'] === true) {
            $forceRemove = $this->getConfigValue('toolkit.build.dist.force_remove');
            $options['remove'] = array_unique(array_merge($options['remove'], $forceRemove));
        }
        $remove = '-name "' . implode('" -o -name "', $options['remove']) . '"';
        $tasks[] = $this->taskExec("find {$options['dist-root']} -maxdepth $maxdepth \( $remove \) -exec rm -rf {} +");

        // Add custom block to .htaccess file.
        $tasks[] = $this->getHtaccessTask("{$options['dist-root']}/{$options['root']}");

        if (!empty(getenv('USER_ESCALATION'))) {
            $tasks[] = $this->taskExec($this->getBin('run'))
                ->arg('toolkit:setup-user-escalation');
        }

        // Build and return task collection.
        return $this->collectionBuilder()->addTaskList($tasks);
    }

    /**
     * Build site for local development.
     *
     * @param array<mixed> $options
     *   Command options.
     *
     * @return \Robo\Collection\CollectionBuilder
     *   Collection builder.
     *
     * @command toolkit:build-dev
     *
     * @option root Drupal root.
     *
     * @aliases tk-bdev
     */
    public function buildDev(array $options = [
        'root' => InputOption::VALUE_REQUIRED,
    ])
    {
        $tasks = [];
        $root = $options['root'];

        // Run site setup.
        $runnerBin = $this->getBin('run');
        $tasks[] = $this->taskExecStack()
            ->stopOnFail()
            ->exec("$runnerBin toolkit:install-dependencies")
            ->exec("$runnerBin drupal:settings-setup --root=$root");

        // Double check presence of required folders.
        $folders = [
            'public_folder' => $root . '/sites/default/files',
            'private_folder' => getenv('DRUPAL_PRIVATE_FILE_SYSTEM') !== false ? $root . '/' . getenv('DRUPAL_PRIVATE_FILE_SYSTEM') : $root . '/sites/default/private_files',
            'temp_folder' => getenv('DRUPAL_FILE_TEMP_PATH') !== false ? getenv('DRUPAL_FILE_TEMP_PATH') : '/tmp',
        ];

        foreach ($folders as $folder) {
            if (!is_dir($folder)) {
                // Create folder and set permissions.
                // Permissions for files folders taken from:
                // https://www.drupal.org/node/244924#linux-servers
                $tasks[] = $this->taskExecStack()
                    ->stopOnFail()
                    ->exec("mkdir -p $folder")
                    ->exec("chmod ug=rwx,o= $folder");
            }
        }

        if (file_exists('resources/Drush/drush.yml.dist')) {
            $tasks[] = $this->taskFilesystemStack()
                ->copy('resources/Drush/drush.yml.dist', $root . '/sites/all/drush/drush.yml');
        }

        // Collect and execute list of commands set on local runner.yml.
        $commands = $this->getConfig()->get('toolkit.build.dev.commands');
        if (!empty($commands)) {
            $tasks[] = $this->taskExecute($commands);
        }

        // Add custom block to .htaccess file.
        $tasks[] = $this->getHtaccessTask($root);

        // Build and return task collection.
        return $this->collectionBuilder()->addTaskList($tasks);
    }

    /**
     * Build site for local development from scratch with a clean git.
     *
     * @param array<mixed> $options
     *   Command options.
     *
     * @return \Robo\Collection\CollectionBuilder
     *   Collection builder.
     *
     * @command toolkit:build-dev-reset
     *
     * @option root Drupal root.
     * @option yes  Skip the question.
     *
     * @aliases tk-bdev-reset
     */
    public function buildDevReset(array $options = [
        'root' => InputOption::VALUE_REQUIRED,
        'yes' => InputOption::VALUE_OPTIONAL,
    ])
    {
        $tasks = [];
        $answer = true;
        $question = 'Are you sure you want to proceed? This action cleans up your git repository of any tracked AND untracked files AND folders!';
        if (!$options['yes']) {
            $answer = $this->confirm($question, false);
        }
        if ($answer) {
            // Clean git.
            $tasks[] = $this->taskGitStack()
                ->stopOnFail()
                ->exec('clean -fdx --exclude=vendor/ec-europa/toolkit');
            // Run composer install.
            $tasks[] = $this->taskComposerInstall('composer');
            // Run toolkit:build-dev.
            $tasks[] = $this->taskExecStack()
                ->stopOnFail()
                ->exec($this->getBin('run') . ' toolkit:build-dev --root=' . $options['root']);
        }

        // Build and return task collection.
        return $this->collectionBuilder()->addTaskList($tasks);
    }

    /**
     * Build theme assets (Css and Js).
     *
     * Install task runner, additional packages and execute.
     *
     * @param array<mixed> $options
     *   Additional options for the command.
     *
     * @return \Robo\Result|int
     *   The collection builder.
     *
     * @command toolkit:build-assets
     *
     * @option default-theme          The theme where to build assets.
     * @option custom-code-folder     The location of the custom code.
     * @option build-npm-packages     The packages to install.
     * @option theme-task-runner      The task runner to use: 'ecl-builder' or 'gulp' as alternative.
     * @option ecl-command=[COMMAND]  Run 'ecl-builder' with append command(s) (use '--ecl-command=help' to see all options).
     *
     * @aliases tk-assets, tba
     */
    public function buildAssets(array $options = [
        'default-theme' => InputOption::VALUE_OPTIONAL,
        'custom-code-folder' => InputOption::VALUE_REQUIRED,
        'build-npm-packages' => InputOption::VALUE_REQUIRED,
        'theme-task-runner' => InputOption::VALUE_REQUIRED,
        'ecl-command' => InputOption::VALUE_REQUIRED,
    ])
    {
        if (empty($options['default-theme'])) {
            // No parameter sent, check for configuration.
            if (file_exists('config/sync/system.theme.yml')) {
                $parseSystemTheme = Yaml::parseFile('config/sync/system.theme.yml');
                $options['default-theme'] = $parseSystemTheme['default'];
            }
        }

        // No theme available.
        if (empty($options['default-theme'])) {
            $this->say("The default-theme couldn't be found in the project. Skipping build.");
            return 0;
        }

        // Search Theme.
        $finder = new Finder();
        $finder->directories()
            ->in($options['custom-code-folder'])
            ->name($options['default-theme']);
        if (!$finder->hasResults()) {
            $this->say("The theme '{$options['default-theme']}' couldn't be found on the '{$options['custom-code-folder']}' folder.");
            return 0;
        }
        $themeDir = '';
        foreach ($finder as $directory) {
            $themeDir = $directory->getRealPath();
        }
        $files = scandir($themeDir);
        $taskRunners = explode(' ', $options['theme-task-runner']);
        $allowedTaskRunners = [
            'gulp' => 'gulpfile.js',
            // Deprecated 'grunt'.
            'grunt' => 'Gruntfile.js',
            'ecl-builder' => 'ecl-builder.config.js',
        ];
        foreach ($taskRunners as $taskRunner) {
            if (!in_array($taskRunner, array_keys($allowedTaskRunners))) {
                $this->say("$taskRunner is not a supported 'theme-task-runner'. The supported plugins are 'ecl-builder' and 'gulp'.");
                return 1;
            }
        }
        $this->buildAssetsInstall($themeDir, $allowedTaskRunners, $taskRunners, $files, $options);
        $this->buildAssetsCompile($taskRunners, $options, $themeDir);
        return 0;
    }

    /**
     * Install necessary packages to run toolkit:build-assets.
     *
     * @param string $themeDir
     *   The theme directory.
     * @param string[] $allowedTaskRunners
     *   The tasks runners allowed.
     * @param string[] $files
     *   The files to be used.
     * @param string[] $taskRunners
     *   The task runners.
     * @param array<mixed> $options
     *   The extra options for the command.
     *
     * @return void
     *   Tasks are performed.
     */
    private function buildAssetsInstall(string $themeDir, array $allowedTaskRunners, array $taskRunners, array $files, array $options)
    {
        $tasks = [];
        $pnpmBin = $this->getPnpmBin();
        $tasks[] = $this->taskExec("[ -f package.json ] || ($pnpmBin init && $pnpmBin pkg set" . ' name="@scope/`basename $PWD`")')->dir($themeDir);
        $tasks[] = $this->taskExec("$pnpmBin add sass --save-dev")->dir($themeDir);

        // Check if 'theme-task-runner' file exists and create it if missing.
        foreach ($allowedTaskRunners as $allowedTaskRunner => $configFile) {
            if (in_array($allowedTaskRunner, $taskRunners) && !in_array($configFile, $files)) {
                $dir = Toolkit::getToolkitRoot() . '/resources/assets';
                $tasks[] = $this->taskExec("cp $dir/$configFile $themeDir/$configFile");
            }
        }
        foreach (explode(' ', $options['build-npm-packages']) as $package) {
            // Install package if are not installed.
            $tasks[] = $this->taskExec("$pnpmBin add $package --save-dev")->dir($themeDir);
        }

        $this->collectionBuilder()->addTaskList($tasks)->run();
    }

    /**
     * Launch task runner(s) to compile assets.
     *
     * @param array<mixed> $taskRunners
     *   The task runners.
     * @param array<mixed> $options
     *   The extra options for the command.
     * @param string $themeDir
     *   The theme directory.
     *
     * @return int|void
     *   The build assets compile result.
     */
    private function buildAssetsCompile(array $taskRunners, array $options, string $themeDir)
    {
        $collection = $this->collectionBuilder();

        // Move 'ecl-builder' to the array's beginning.
        if (in_array('ecl-builder', $taskRunners)) {
            array_unshift($taskRunners, 'ecl-builder');
            $taskRunners = array_unique($taskRunners);
        }
        foreach ($taskRunners as $taskRunner) {
            // Append commands for option 'ecl-commands'.
            if ($taskRunner == 'ecl-builder') {
                if ($options['ecl-command'] == null) {
                    $this->say("The ecl-command option cannot be empty when using 'ecl-builder' to compile assets.");
                    return 0;
                }
                foreach (explode(' ', $options['ecl-command']) as $eclCommand) {
                    $collection->taskExec($this->getNodeBinPath($taskRunner) . " {$eclCommand}")
                        ->dir($themeDir)
                        ->run()
                        ->stopOnFail();
                }
            } else {
                // Compile assets using specified task runner.
                $collection->taskExec($this->getNodeBinPath($taskRunner))
                    ->dir($themeDir)
                    ->run()
                    ->stopOnFail();
            }
        }
    }

    /**
     * Returns the task for adding custom block to htaccess file.
     *
     * @param string $root
     *   The drupal root where the .htaccess file is.
     *
     * @return \Robo\Collection\CollectionBuilder
     *   The htaccess file status.
     */
    private function getHtaccessTask(string $root)
    {
        return $this->collectionBuilder()->addCode(function () use ($root) {
            $htaccess = "$root/.htaccess";
            if (!file_exists($htaccess)) {
                return;
            }
            $htaccessBlock = $this->getHtaccessBlock();
            if (empty($htaccessBlock)) {
                return;
            }
            // Clean up.
            $this->taskReplaceBlock($htaccess)->excludeStartEnd()
                ->start(PHP_EOL . $this->blockStart)->end($this->blockEnd)
                ->content('')->run();

            // Append Toolkit block to htaccess file.
            $this->taskWriteToFile($htaccess)->append()->text($htaccessBlock)->run();
        });
    }

    /**
     * Returns the block for the .htaccess file.
     *
     * @return string
     *   The htaccess file block content.
     */
    private function getHtaccessBlock(): string
    {
        $fileMatch = $this->getConfig()->get('toolkit.build.htaccess.block.file-match');
        if (empty($fileMatch)) {
            return '';
        }
        return <<<EOF

{$this->blockStart}
<FilesMatch "$fileMatch">
  <IfModule mod_authz_core.c>
    Require all denied
  </IfModule>
  <IfModule !mod_authz_core.c>
    Order allow,deny
  </IfModule>
</FilesMatch>
{$this->blockEnd}
EOF;
    }

}
