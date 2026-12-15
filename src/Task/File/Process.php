<?php

declare(strict_types=1);

namespace EcEuropa\Toolkit\Task\File;

use RecursiveArrayIterator;
use RecursiveIteratorIterator;
use Robo\Common\BuilderAwareTrait;
use Robo\Contract\BuilderAwareInterface;
use Robo\Result;
use Robo\Task\BaseTask;

/**
 * Process a source file to its destination replacing tokens.
 *
 * ``` php
 * <?php
 * $this->taskProcess('behat.yml')->run();
 * $this->taskProcess('behat.yml.dist', 'behat.yml')->run();
 * $this->taskProcess('behat.yml.dist', 'behat.yml')->overwrite(false)->run();
 * ?>
 * ```
 */
class Process extends BaseTask implements BuilderAwareInterface
{
    use BuilderAwareTrait;

    /**
     * Source file.
     *
     * @var string
     */
    protected string $source;

    /**
     * Destination file.
     *
     * @var string
     */
    protected string $destination;

    /**
     * The content from the source.
     *
     * @var string
     */
    protected string $content;

    /**
     * Whether an already existing destination is overwritten.
     *
     * @var bool
     */
    protected bool $overwrite = true;

    /**
     * Constructs a new Process task.
     *
     * @param string $source
     *   The source file.
     * @param string $destination
     *   The destination file, if empty assumes the $source as destination.
     */
    public function __construct(string $source, string $destination = '')
    {
        $this->source = $source;
        $this->destination = $destination;
        if (empty($this->destination)) {
            $this->destination = $source;
        }
    }

    /**
     * Set whether an already existing destination is overwritten.
     *
     * @param bool $overwrite
     *   TRUE (the default) to overwrite an existing destination file,
     *   FALSE to keep an existing destination file untouched.
     *
     * @return $this
     */
    public function overwrite(bool $overwrite)
    {
        $this->overwrite = $overwrite;
        return $this;
    }

    /**
     * Get the content from the source.
     *
     * @return bool
     *   True as the content was load.
     */
    protected function loadContent()
    {
        if (!file_exists($this->source)) {
            return false;
        }
        $this->content = file_get_contents($this->source);
        return true;
    }

    /**
     * Return the tokens found in the content.
     *
     * @return string[]
     *   An array with the tokens found in the content.
     */
    protected function extractTokens()
    {
        preg_match_all('/\${(([A-Za-z]([A-Za-z0-9_\-]+)?\.?)+)}/', $this->content, $matches);
        if (!empty($matches[0]) && !empty($matches[1])) {
            return array_combine($matches[0], $matches[1]);
        }
        return [];
    }

    /**
     * Process the content by replacing the tokens with the values in config.
     *
     * @return string[]
     *   The tokens.
     */
    protected function processTokens()
    {
        $config = $this->getConfig();
        return array_map(function ($key) use ($config) {
            $value = $config->get($key);
            if (is_array($value)) {
                $array = iterator_to_array(new RecursiveIteratorIterator(new RecursiveArrayIterator($value)));
                return implode(',', $array);
            }
            return $value;
        }, $this->extractTokens());
    }

    /**
     * Execute the task.
     *
     * @return \Robo\Result
     *   The result of the task.
     */
    public function run()
    {
        // An existing destination is kept untouched when overwriting is disabled.
        if ($this->source !== $this->destination && !$this->overwrite && file_exists($this->destination)) {
            $this->printTaskInfo('File {filename} already exists, skipping.', ['filename' => $this->destination]);
            return Result::success($this, sprintf('File %s already exists, skipping.', $this->destination));
        }

        if (!$this->loadContent()) {
            return Result::error($this, sprintf('File %s does not exist.', $this->source));
        }

        if ($this->source !== $this->destination) {
            $this->printTaskInfo('Creating {filename}', ['filename' => $this->destination]);
            $this->collectionBuilder()->taskFilesystemStack()
                ->copy($this->source, $this->destination, true)->run();
        }

        $tokens = $this->processTokens();
        $result = $this->collectionBuilder()->taskReplaceInFile($this->destination)
            ->from(array_keys($tokens))->to(array_values($tokens))->run();

        return new Result($this, $result->getExitCode(), $result->getMessage());
    }

}
