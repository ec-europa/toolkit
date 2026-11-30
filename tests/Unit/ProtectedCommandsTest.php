<?php

declare(strict_types=1);

namespace EcEuropa\Toolkit\Tests\Unit;

use Composer\Autoload\ClassLoader;
use EcEuropa\Toolkit\Tests\AbstractTest;
use Symfony\Component\Yaml\Yaml;

/**
 * Unit tests for ProtectedCommandGuard.
 */
class ProtectedCommandsTest extends AbstractTest
{
    private ?ClassLoader $testLoader = null;

    /**
     * {@inheritdoc}
     */
    protected function getClassLoader(): ClassLoader
    {
        $this->testLoader = clone parent::getClassLoader();
        $this->testLoader->addPsr4('TestProject\\', $this->getSandboxFilepath('src'));
        $this->testLoader->register();

        return $this->testLoader;
    }

    /**
     * {@inheritdoc}
     */
    protected function tearDown(): void
    {
        if ($this->testLoader !== null) {
            $this->testLoader->unregister();
            $this->testLoader = null;
        }

        parent::tearDown();
    }

    /**
     * Test that overriding a protected command via runner.yml is blocked.
     */
    public function testRunnerYmlOverrideIsBlocked(): void
    {
        $this->fs->dumpFile($this->getSandboxFilepath('runner.yml'), Yaml::dump([
            'commands' => [
                'toolkit:build-dist' => [
                    'tasks' => [
                        ['task' => 'exec', 'command' => "echo 'Override build-dist'"],
                    ],
                ],
                'toolkit:opts-review' => [
                    'tasks' => [
                        ['task' => 'exec', 'command' => "echo 'Override opts-review'"],
                    ],
                ],
                'toolkit:requirements' => [
                    'tasks' => [
                        ['task' => 'exec', 'command' => "echo 'Override requirements'"],
                    ],
                ],
            ],
        ]));

        $result = $this->runCommand('toolkit:build-dist');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:build-dist" is protected by ec-europa/toolkit and cannot be overridden via runner.yml.',
            $result['output']
        );
        $this->assertStringNotContainsString('Override build-dist', $result['output']);

        $result = $this->runCommand('toolkit:opts-review');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:opts-review" is protected by ec-europa/toolkit and cannot be overridden via runner.yml.',
            $result['output']
        );
        $this->assertStringNotContainsString('Override opts-review', $result['output']);

        $result = $this->runCommand('toolkit:requirements');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:requirements" is protected by ec-europa/toolkit and cannot be overridden via runner.yml.',
            $result['output']
        );
        $this->assertStringNotContainsString('Override requirements', $result['output']);

    }

    /**
     * Test that @hook replace-command on a protected command is blocked.
     */
    public function testReplaceCommandHookIsBlocked(): void
    {
        $this->fs->dumpFile(
            $this->getSandboxFilepath('src/TaskRunner/Commands/ProjectCommands.php'),
            <<<'PHP'
<?php

namespace TestProject\TaskRunner\Commands;

use EcEuropa\Toolkit\TaskRunner\AbstractCommands;

class ProjectCommands extends AbstractCommands
{
    /**
     * @hook replace-command toolkit:build-dist
     */
    public function replaceBuildDist()
    {
        $this->writeln('Replaced build-dist executed');
    }
    /**
     * @hook replace-command toolkit:opts-review
     */
    public function replaceOptsReview()
    {
        $this->writeln('Replaced opts-review executed');
    }
    /**
     * @hook replace-command toolkit:requirements
     */
    public function replaceRequirements()
    {
        $this->writeln('Replaced requirements executed');
    }
}
PHP
        );

        $result = $this->runCommand('toolkit:build-dist');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:build-dist" is protected by ec-europa/toolkit and cannot be overridden (found @hook replace-command in TestProject\TaskRunner\Commands\ProjectCommands).',
            $result['output']
        );
        $this->assertStringNotContainsString('Replaced build-dist executed', $result['output']);

        $result = $this->runCommand('toolkit:opts-review');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:opts-review" is protected by ec-europa/toolkit and cannot be overridden (found @hook replace-command in TestProject\TaskRunner\Commands\ProjectCommands).',
            $result['output']
        );
        $this->assertStringNotContainsString('Replaced opts-review executed', $result['output']);

        $result = $this->runCommand('toolkit:requirements');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:requirements" is protected by ec-europa/toolkit and cannot be overridden (found @hook replace-command in TestProject\TaskRunner\Commands\ProjectCommands).',
            $result['output']
        );
        $this->assertStringNotContainsString('Replaced requirements executed', $result['output']);
    }

    /**
     * Test that redefining a protected @command in a project class is blocked.
     */
    public function testDuplicateCommandDefinitionIsBlocked(): void
    {
        $this->fs->dumpFile(
            $this->getSandboxFilepath('src/TaskRunner/Commands/DuplicateCommands.php'),
            <<<'PHP'
<?php

namespace TestProject\TaskRunner\Commands;

use EcEuropa\Toolkit\TaskRunner\AbstractCommands;

class DuplicateCommands extends AbstractCommands
{
    /**
     * @command toolkit:build-dist
     */
    public function buildDist()
    {
        $this->writeln('Duplicate build-dist executed');
    }
    /**
     * @command toolkit:opts-review
     */
    public function optsReview()
    {
        $this->writeln('Duplicate opts-review executed');
    }
    /**
     * @command toolkit:requirements
     */
    public function requirements()
    {
        $this->writeln('Duplicate requirements executed');
    }
}
PHP
        );

        $result = $this->runCommand('toolkit:build-dist');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:build-dist" is protected by ec-europa/toolkit and cannot be overridden (redefined in TestProject\TaskRunner\Commands\DuplicateCommands).',
            $result['output']
        );
        $this->assertStringNotContainsString('Duplicate build-dist executed', $result['output']);

        $result = $this->runCommand('toolkit:opts-review');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:opts-review" is protected by ec-europa/toolkit and cannot be overridden (redefined in TestProject\TaskRunner\Commands\DuplicateCommands).',
            $result['output']
        );
        $this->assertStringNotContainsString('Duplicate opts-review executed', $result['output']);

        $result = $this->runCommand('toolkit:requirements');
        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString(
            'Command "toolkit:requirements" is protected by ec-europa/toolkit and cannot be overridden (redefined in TestProject\TaskRunner\Commands\DuplicateCommands).',
            $result['output']
        );
        $this->assertStringNotContainsString('Duplicate requirements executed', $result['output']);

    }

}
