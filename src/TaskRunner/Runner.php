<?php

declare(strict_types=1);

namespace EcEuropa\Toolkit\TaskRunner;

use Composer\Autoload\ClassLoader;
use Dflydev\DotAccessData\Data;
use EcEuropa\Toolkit\TaskRunner\Commands\ConfigurationCommands;
use EcEuropa\Toolkit\TaskRunner\Hooks\ProtectedCommandGuard;
use EcEuropa\Toolkit\TaskRunner\Inject\ConfigForCommand;
use EcEuropa\Toolkit\Toolkit;
use Grasmash\Expander\Expander;
use League\Container\Container;
use Robo\ClassDiscovery\RelativeNamespaceDiscovery;
use Robo\Common\ConfigAwareTrait;
use Robo\Config\Config;
use Robo\Robo;
use Robo\Runner as RoboRunner;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Toolkit Runner.
 */
class Runner
{
    use ConfigAwareTrait;

    public const APPLICATION_NAME = 'Toolkit Runner';

    /**
     * The input.
     *
     * @var \Symfony\Component\Console\Input\InputInterface
     */
    private $input;

    /**
     * The output.
     *
     * @var \Symfony\Component\Console\Output\OutputInterface
     */
    private $output;

    /**
     * The autoloader class.
     *
     * @var \Composer\Autoload\ClassLoader
     */
    private $classLoader;

    /**
     * The Robo Runner.
     *
     * @var \Robo\Runner
     */
    private $runner;

    /**
     * The container.
     *
     * @var \League\Container\Container|\League\Container\DefinitionContainerInterface|null
     */
    private $container;

    /**
     * The Robo Application.
     *
     * @var \Robo\Application
     */
    private $application;

    /**
     * The current working directory.
     *
     * @var mixed
     */
    private $workingDir;

    /**
     * The loaded command classes.
     *
     * @var array<mixed>
     */
    private array $commandClasses;

    /**
     * Initialize the Toolkit Runner.
     *
     * @param \Composer\Autoload\ClassLoader $classLoader
     *   The autoload file.
     * @param \Symfony\Component\Console\Input\InputInterface $input
     *   The input from CLI arguments.
     * @param \Symfony\Component\Console\Output\OutputInterface $output
     *   The CLI output.
     */
    public function __construct(ClassLoader $classLoader, InputInterface $input, OutputInterface $output)
    {
        $this->input = $input;
        $this->output = $output;
        $this->classLoader = $classLoader;
        $this->config = new Config();

        $this->workingDir = $this->getWorkingDir();
        chdir($this->workingDir);

        // Create application.
        $this->prepareApplication();
        $this->prepareContainer();
        $this->prepareRunner();
    }

    /**
     * Execute the Runner.
     *
     * @return int
     *   The status code.
     */
    public function run()
    {
        $this->commandClasses = $this->discoverCommandClasses();
        $this->runner->registerCommandClasses($this->application, $this->commandClasses);
        $this->prepareConfigurations();
        $this->registerConfigurationCommands();
        $this->registerProtectedCommandGuard($this->commandClasses);
        return $this->runner->run($this->input, $this->output, $this->application);
    }

    /**
     * Discover Command classes.
     *
     * @return array<mixed>|string[]
     *   An array with the Command classes.
     */
    private function discoverCommandClasses()
    {
        return (new RelativeNamespaceDiscovery($this->classLoader))
            ->setRelativeNamespace('TaskRunner\Commands')
            ->setSearchPattern('/.*Commands\.php$/')
            ->getClasses();
    }

    /**
     * Returns the current working directory.
     *
     * @return string
     *   Return the current working directory.
     */
    private function getWorkingDir(): string
    {
        return (string) $this->input->getParameterOption('--working-dir', getcwd());
    }

    /**
     * Create and prepare the Application.
     *
     * @return $this
     *   Return the runner.
     */
    private function prepareApplication(): self
    {
        $this->application = Robo::createDefaultApplication(self::APPLICATION_NAME, Toolkit::VERSION);
        $this->application->getDefinition()->addOptions([
            new InputOption(
                '--working-dir',
                null,
                InputOption::VALUE_REQUIRED,
                'Working directory, defaults to current working directory.',
                $this->workingDir
            ),
            new InputOption(
                '--show-config-overrides',
                null,
                InputOption::VALUE_NONE,
                'Display the configurations overridden.'
            ),
        ]);

        return $this;
    }

    /**
     * Recursively merge config files.
     *
     * @param array<mixed> $files
     *   The file paths to fetch the configs.
     * @param array<mixed>|null $config
     *   The given, the new configs will be merged.
     *
     * @return array<mixed>
     *   The merged files.
     */
    private function parseConfigFiles(array $files, ?array $config = null): array
    {
        $config = $config ?? [];
        foreach ($files as $file) {
            $content = Yaml::parseFile($file);
            if (!empty($content) && is_array($content)) {
                $config = array_replace_recursive($config, $content);
            }
        }
        return $config;
    }

    /**
     * Create the configurations and process overrides.
     *
     * @return $this
     *   The configurations updated.
     */
    private function prepareConfigurations(): self
    {
        $workingDir = realpath($this->workingDir);
        // Load the Toolkit default configurations.
        $config = $this->parseConfigFiles([Toolkit::getToolkitRoot() . '/config/default.yml']);
        $config['runner']['working_dir'] = $workingDir;
        $tkConfigDir = Toolkit::getToolkitRoot() . '/' . $config['runner']['config_dir'];
        $files = $this->getConfigDirFilesPaths($tkConfigDir);
        $config = $this->parseConfigFiles($files, $config);
        $overrides = $config['overrides'];
        $forceRemove = $config['toolkit']['build']['dist']['force_remove'];

        // Get the command options configurations from loaded command classes.
        foreach ($this->commandClasses as $commandClass) {
            $f = $this->runner->getContainer()->get("{$commandClass}Commands")->getConfigurationFile() ?? '';
            $config = $this->parseConfigFiles([$f], $config);
        }

        // Save the project configurations separately to allow the overrides.
        $projectConfig = [];
        // Load the Project configuration.
        if (file_exists($workingDir . '/runner.yml.dist')) {
            $projectConfig = $this->parseConfigFiles([$workingDir . '/runner.yml.dist'], $projectConfig);
        }

        // Check if the project has dynamic configs.
        $projectConfigDir = $workingDir . '/' . ($projectConfig['runner']['config_dir'] ?? $config['runner']['config_dir']);
        if ($tkConfigDir !== $projectConfigDir) {
            if (!empty($files = $this->getConfigDirFilesPaths($projectConfigDir))) {
                $projectConfig = $this->parseConfigFiles($files, $projectConfig);
            }
        }

        // Usually the runner.yml is used for local development and is not committed
        // to the repo, load it as last so it can override values properly.
        if (file_exists($workingDir . '/runner.yml')) {
            $projectConfig = $this->parseConfigFiles([$workingDir . '/runner.yml'], $projectConfig);
        }

        // Merge the toolkit and project configurations.
        $config = array_replace_recursive($config, $projectConfig);

        // Set the absolute drupal root.
        $config['drupal']['root_absolute'] = Toolkit::getProjectRoot() . '/' . $config['drupal']['root'];
        // Set the build dist force_remove.
        $config['toolkit']['build']['dist']['force_remove'] = $forceRemove;

        // Allow some configurations to be overridden. If a given property is
        // defined on a project level it will replace the default values
        // instead of merge.
        $projectConfigLoaded = new Data($projectConfig);
        $configLoaded = new Data($config);
        foreach ($overrides as $override) {
            if ($value = $projectConfigLoaded->get($override, null)) {
                if ($this->input->hasParameterOption('--show-config-overrides')) {
                    $this->output->writeln("<fg=black;bg=yellow>Project is overriding config $override</>");
                }
                $configLoaded->set($override, $value);
            }
        }

        // Expand the config placeholders and update the config.
        $result = (new Expander())->expandArrayProperties($configLoaded->export());
        $this->config->replace($result);

        return $this;
    }

    /**
     * Prepare the container with the configurations.
     *
     * @return $this
     *   The container configured.
     */
    private function prepareContainer(): self
    {
        $this->container = new Container();
        $this->container->defaultToShared();

        Robo::configureContainer($this->container, $this->application, $this->config, $this->input, $this->output, $this->classLoader);
        $this->container->extend('injectConfigEventListener')
            ->setConcrete(ConfigForCommand::class);

        $this->container->get('commandFactory')
            ->setIncludeAllPublicMethods(false);

        Robo::finalizeContainer($this->container);

        return $this;
    }

    /**
     * Create and configure the Robo runner.
     *
     * @return $this
     *   The Robo runner configured.
     */
    private function prepareRunner(): self
    {
        // Passing an array as RoboClass will avoid Robo from processing a RoboFile.
        $this->runner = new RoboRunner(['']);
        $this->runner
            ->setClassLoader($this->classLoader)
            ->setConfigurationFilename(Toolkit::getToolkitRoot() . '/config/default.yml')
            ->setSelfUpdateRepository(Toolkit::REPOSITORY)
            ->setContainer($this->container);
        return $this;
    }

    /**
     * Register commands in the runner.yml under 'commands:'.
     *
     * @return void
     *   Register commands in the runner.yml.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    private function registerConfigurationCommands(): void
    {
        if (!$commands = $this->getConfig()->get('commands')) {
            return;
        }

        /* @var \Consolidation\AnnotatedCommand\AnnotatedCommandFactory $commandFactory */
        $commandFactory = Robo::getContainer()->get('commandFactory');
        $this->runner->registerCommandClass($this->application, ConfigurationCommands::class);
        $commandClass = Robo::getContainer()->get(ConfigurationCommands::class . "Commands");

        foreach ($commands as $name => $tasks) {
            $aliases = [];
            // This command has been already registered as an annotated command.
            if ($this->application->has($name)) {
                $registeredCommand = $this->application->get($name);
                $aliases = $registeredCommand->getAliases();
                // The dynamic command overrides an alias rather than a
                // registered command main name. Get the command main name.
                if (in_array($name, $aliases, true)) {
                    $name = $registeredCommand->getName();
                }
            }

            $commandInfo = $commandFactory->createCommandInfo($commandClass, 'execute');

            $command = $commandFactory->createCommand($commandInfo, $commandClass)
                ->setName($name);
            if (isset($tasks['aliases']) || !empty($aliases)) {
                $aliases = array_filter(array_merge(
                    $aliases,
                    array_map('trim', explode(',', $tasks['aliases'] ?? ''))
                ));
                $command->setAliases($aliases);
            }
            if (isset($tasks['description'])) {
                $command->setDescription($tasks['description']);
            }
            if (isset($tasks['help'])) {
                $command->setHelp($tasks['help']);
            }
            if (isset($tasks['hidden'])) {
                $command->setHidden((bool) $tasks['hidden']);
            }
            if (isset($tasks['usage'])) {
                foreach ((array) $tasks['usage'] as $usage) {
                    $command->addUsage($usage);
                }
            }

            $this->application->addCommands([$command]);
        }
    }

    /**
     * Get runner config directory files.
     *
     * @param string $runnerConfigDir
     *   The directory to scan.
     *
     * @return array<string>
     *   Return array runner config directory files.
     */
    private function getConfigDirFilesPaths(string $runnerConfigDir): array
    {
        if ($paths = glob($runnerConfigDir . '/*.yml')) {
            return $paths;
        }
        return [];
    }

    /**
     * Add validator for protected commands.
     *
     * @param string[] $commandClasses
     *   The command classes.
     */
    private function registerProtectedCommandGuard(array $commandClasses): void
    {
        $protectedCommands = [];
        foreach ($commandClasses as $commandClass) {
            if (is_subclass_of($commandClass, ProtectedCommandsInterface::class)) {
                $protectedCommands = array_merge($protectedCommands, $commandClass::getProtectedCommands());
            }
        }

        if (empty($protectedCommands)) {
            return;
        }

        /* @var \Consolidation\AnnotatedCommand\Hooks\HookManager $hookManager */
        $hookManager = $this->runner->getContainer()->get('hookManager');
        $guard = new ProtectedCommandGuard(array_unique($protectedCommands), $hookManager);
        $hookManager->addValidator($guard);
    }

}
