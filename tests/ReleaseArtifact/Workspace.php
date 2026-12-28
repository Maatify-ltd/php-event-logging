<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\ReleaseArtifact;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/** A new temporary directory, and commands that no setting of the user can change. */
final readonly class Workspace
{
    public string $path;

    /**
     * @param bool $network Whether Composer may use the network.
     * @param string|null $parent Where to create the directory, or null for the one of the system.
     */
    public function __construct(private bool $network = false, ?string $parent = null)
    {
        $this->path = ($parent ?? sys_get_temp_dir()) . '/release-artifact-' . bin2hex(random_bytes(8));
        if (!mkdir($this->path, 0700) || !mkdir($this->path . '/home', 0700)) {
            throw new RuntimeException('Cannot create a temporary directory.');
        }
    }

    public function remove(): void
    {
        $this->run(['rm', '-rf', '--', $this->path], sys_get_temp_dir());
    }

    /**
     * Returns a clone at the commit. It has only committed files and no local Git attributes.
     *
     * @return string|null null when the repository does not have the commit, or is a shallow clone without a branch or tag that has it
     */
    public function clone(string $repository, string $sha): ?string
    {
        $clone = $this->path . '/clone';
        $this->run(['git', 'clone', '--quiet', '--no-checkout', '--', $repository, $clone], $this->path);
        // The clone of a full repository copies all objects, but not the remote branches, so the commit can be there without a reference.
        $objects = $this->run(['git', 'cat-file', '--batch-all-objects', '--batch-check=%(objectname) %(objecttype)'], $clone);
        if (!str_contains("\n{$objects}", "\n{$sha} commit\n")) {
            return null;
        }
        $this->run(['git', 'checkout', '--quiet', '--detach', $sha], $clone);

        return $clone;
    }

    /** @return array<string, array{string, string}> the mode and the blob ID of every path in the commit */
    public function tree(string $clone, string $sha): array
    {
        $tree = [];
        foreach (explode("\0", rtrim($this->run(['git', 'ls-tree', '-r', '-z', $sha], $clone), "\0")) as $entry) {
            if (preg_match('/^(\d+) \w+ ([0-9a-f]+)\t(.+)$/Ds', $entry, $match) !== 1) {
                throw new RuntimeException('Cannot read the tree of the commit.');
            }
            $tree[$match[3]] = [$match[1], $match[2]];
        }

        return $tree;
    }

    public static function blob(string $content): string
    {
        return sha1('blob ' . strlen($content) . "\0" . $content);
    }

    /** @return list<string> */
    public static function files(string $root): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
        sort($files);

        return $files;
    }

    public static function read(string $file): string
    {
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        return $content;
    }

    /** @param non-empty-list<string> $command */
    public function run(array $command, string $directory): string
    {
        // Settings of the user, of a proxy or of a surrounding Git command must not change the result.
        $environment = array_filter(getenv(), static fn(string $name): bool => preg_match('/^(?:GIT_|COMPOSER|XDG_|SSH_)|_PROXY$/i', $name) !== 1, ARRAY_FILTER_USE_KEY);
        $environment = [
            ...$environment,
            ...($this->network ? [] : ['COMPOSER_DISABLE_NETWORK' => '1']),
            'HOME' => $this->path . '/home',
            'COMPOSER_HOME' => $this->path . '/composer-home',
            'COMPOSER_CACHE_DIR' => $this->path . '/composer-cache',
            'GIT_ATTR_NOSYSTEM' => '1',
            // Git must not find a repository around this directory.
            'GIT_CEILING_DIRECTORIES' => dirname($this->path),
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_TERMINAL_PROMPT' => '0',
        ];

        $output = tmpfile();
        $errors = tmpfile();
        if ($output === false || $errors === false) {
            throw new RuntimeException('Cannot create a temporary file.');
        }
        $process = proc_open($command, [['file', '/dev/null', 'r'], $output, $errors], $pipes, $directory, $environment);
        $status = is_resource($process) ? proc_close($process) : -1;
        rewind($output);
        rewind($errors);
        if ($status !== 0) {
            throw new RuntimeException(sprintf('"%s" failed: %s', implode(' ', array_slice($command, 0, 2)), trim(stream_get_contents($errors) . stream_get_contents($output))));
        }

        return (string) stream_get_contents($output);
    }
}
