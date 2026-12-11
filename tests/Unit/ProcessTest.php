<?php

declare(strict_types=1);

namespace EcEuropa\Toolkit\Tests\Unit;

use EcEuropa\Toolkit\Tests\AbstractTest;
use Symfony\Component\Yaml\Yaml;

/**
 * Unit tests for the Robo process task.
 *
 * @group runner
 */
class ProcessTest extends AbstractTest
{

    /**
     * Create a configuration command running a single process task.
     *
     * @param array $task
     *   The task to execute.
     */
    protected function prepareCommand(array $task): void
    {
        $config = [
            'commands' => [
                'test:process' => [$task],
            ],
        ];
        $this->fs->dumpFile($this->getSandboxFilepath('runner.yml'), Yaml::dump($config));
    }

    /**
     * Get the content of a file in the sandbox.
     *
     * @param string $name
     *   The sandbox file name.
     *
     * @return string
     *   The file content.
     */
    protected function getFileContent(string $name): string
    {
        return (string) file_get_contents($this->getSandboxFilepath($name));
    }

    /**
     * Test that the destination file is created and tokens are replaced.
     */
    public function testProcessCreatesTheDestinationFile(): void
    {
        $this->prepareCommand([
            'task' => 'process',
            'source' => 'source.txt',
            'destination' => 'destination.txt',
        ]);
        $this->prepareResources([
            ['file' => 'source.txt', 'content' => 'The drupal root is ${drupal.root}'],
        ]);

        $result = $this->runCommand('test:process', false);

        $this->assertEquals(0, $result['code']);
        $this->assertStringContainsString('Creating destination.txt', $result['output']);
        $this->assertStringContainsString('The drupal root is web', $this->getFileContent('destination.txt'));
    }

    /**
     * Test that an existing destination is overwritten by default.
     */
    public function testProcessOverwritesAnExistingDestinationByDefault(): void
    {
        $this->prepareCommand([
            'task' => 'process',
            'source' => 'source.txt',
            'destination' => 'destination.txt',
        ]);
        $this->prepareResources([
            ['file' => 'source.txt', 'content' => 'The drupal root is ${drupal.root}'],
            ['file' => 'destination.txt', 'content' => 'Previously customized content.'],
        ]);

        $result = $this->runCommand('test:process', false);

        $this->assertEquals(0, $result['code']);
        $this->assertStringNotContainsString('Previously customized content.', $this->getFileContent('destination.txt'));
        $this->assertStringContainsString('The drupal root is web', $this->getFileContent('destination.txt'));
    }

    /**
     * Test that an existing destination is kept when overwriting is off.
     */
    public function testProcessKeepsAnExistingDestinationWhenOverwritingIsDisabled(): void
    {
        $this->prepareCommand([
            'task' => 'process',
            'source' => 'source.txt',
            'destination' => 'destination.txt',
            'overwrite' => false,
        ]);
        $this->prepareResources([
            ['file' => 'source.txt', 'content' => 'The drupal root is ${drupal.root}'],
            ['file' => 'destination.txt', 'content' => 'Previously customized content.'],
        ]);

        $result = $this->runCommand('test:process', false);

        $this->assertEquals(0, $result['code']);
        $this->assertStringContainsString('destination.txt already exists, skipping.', $result['output']);
        $this->assertStringContainsString('Previously customized content.', $this->getFileContent('destination.txt'));
        $this->assertStringNotContainsString('The drupal root is web', $this->getFileContent('destination.txt'));
    }

    /**
     * Test that in-place processing is not affected by the flag.
     */
    public function testProcessInPlaceIsNotAffectedByOverwrite(): void
    {
        $this->prepareCommand([
            'task' => 'process',
            'source' => 'source.txt',
            'destination' => 'source.txt',
            'overwrite' => false,
        ]);
        $this->prepareResources([
            ['file' => 'source.txt', 'content' => 'The drupal root is ${drupal.root}'],
        ]);

        $result = $this->runCommand('test:process', false);

        $this->assertEquals(0, $result['code']);
        $this->assertStringContainsString('The drupal root is web', $this->getFileContent('source.txt'));
    }

    /**
     * Test that a missing source file is reported.
     */
    public function testProcessReportsMissingSourceFile(): void
    {
        $this->prepareCommand([
            'task' => 'process',
            'source' => 'source.txt',
            'destination' => 'destination.txt',
            'overwrite' => false,
        ]);

        $result = $this->runCommand('test:process', false);

        $this->assertNotEquals(0, $result['code']);
        $this->assertStringContainsString('File source.txt does not exist.', $result['output']);
        $this->assertFileDoesNotExist($this->getSandboxFilepath('destination.txt'));
    }

}
