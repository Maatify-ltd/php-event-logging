<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\ReleaseArtifact;

use RuntimeException;

/**
 * Performs Published Artifact Verification: it installs one exact version as a consumer does, and compares what Composer
 * installed with the qualified commit.
 *
 * Packagist offers the archive that GitHub builds from the commit of the tag, so the files are compared with the `git archive` of the
 * qualification. This is decided here, before anything is installed.
 */
final class PublishedArtifactVerifier
{
    public const string ORIGIN = 'https://github.com/Maatify-ltd/php-event-logging';

    /** The input of this check is missing, or does not belong to this version and commit. Nothing was installed. */
    public const string INPUT = 'INPUT';
    /** The tag is correct, but the channel delivers something else. Correct the channel and check again. */
    public const string CHANNEL = 'CHANNEL';
    /** The tag is at another commit. A published version cannot be changed, so a new one is needed. */
    public const string CONTENT = 'CONTENT';
    /** Something failed, and this check cannot tell why. */
    public const string UNDETERMINED = 'UNDETERMINED';

    /** @var list<array{string, string}> */
    private array $failures = [];

    /** @var array<string, string> */
    private array $evidence = [];

    /**
     * @param string $repository Full local clone that has the qualified commit.
     * @param list<array<string, mixed>> $channel Composer repositories to use instead of Packagist. Only for tests.
     * @param string $origin Git repository of the release tag.
     * @param string|null $parent Where to create the temporary directory, or null for the one of the system.
     */
    public function __construct(
        private readonly string $repository,
        private readonly array $channel = [],
        private readonly string $origin = self::ORIGIN,
        private readonly ?string $parent = null,
    ) {}

    /**
     * @param string $qualification What `composer verify:release` printed for this version and commit.
     * @param string $acceptance The record in which the Lead accepted them. Only its binding is checked, not its meaning.
     *
     * @return array{failures: list<array{string, string}>, evidence: array<string, string>} each failure with its cause
     *
     * @throws RuntimeException When the temporary directory cannot be created or removed.
     */
    public function verify(string $target, string $sha, string $qualification, string $acceptance): array
    {
        $this->failures = [];
        $this->evidence = [];
        $work = new Workspace(network: true, parent: $this->parent);

        try {
            $expected = $this->qualifiedFiles($target, $sha, $qualification, $acceptance, $work);
            if ($expected !== null) {
                $this->verifyPublication($target, $sha, $expected, $work);
            }
        } catch (RuntimeException $exception) {
            $this->fail(self::UNDETERMINED, $exception->getMessage());
        } finally {
            $work->remove();
        }

        return ['failures' => $this->failures, 'evidence' => $this->evidence];
    }

    /** @return array<string, string>|null the blob ID of every file that a consumer must get, or null when the input is not usable */
    private function qualifiedFiles(string $target, string $sha, string $qualification, string $acceptance, Workspace $work): ?array
    {
        if (!ReleaseArtifactVerifier::isExactVersion($target)) {
            $this->fail(self::INPUT, "'{$target}' is not an exact SemVer version such as 1.0.0-rc.1.");
        }
        if (preg_match('/^[0-9a-f]{40}$/D', $sha) !== 1) {
            $this->fail(self::INPUT, "'{$sha}' is not a full commit SHA.");
        }
        if ($this->failures !== []) {
            return null;
        }

        $this->evidence['qualification SHA-256'] = hash('sha256', $qualification);
        $this->evidence['acceptance SHA-256'] = hash('sha256', $acceptance);

        preg_match_all('/Release artifact of (\S+ \S+ at \S+)/', $qualification, $titles);
        preg_match_all('/Mechanical result: (\w+)/', $qualification, $results);
        preg_match_all('/\b(?:PASS|FAIL|NOT RUN)  [A-Z-]+\s*$/m', $qualification, $checks);
        $passed = array_map(static fn(string $obligation): string => "PASS  {$obligation}", ReleaseArtifactVerifier::OBLIGATIONS);
        if ($titles[1] !== [ReleaseArtifactVerifier::PACKAGE . " {$target} at {$sha}"] || $results[1] !== ['PASS'] || array_map(trim(...), $checks[0]) !== $passed) {
            $this->fail(self::INPUT, 'The qualification is not one complete and passed run of verify:release for this version and commit.');
        }
        // The output of verify:release and its log name both too, and are no acceptance.
        $acceptance = array_diff(array_map(trim(...), explode("\n", $acceptance)), array_map(trim(...), explode("\n", $qualification)));
        $acceptance = implode("\n", array_filter($acceptance, static fn(string $line): bool => !str_contains($line, 'Release artifact of ')));
        if (preg_match('/(?<![0-9A-Za-z.+-])v?' . preg_quote($target, '/') . '(?![0-9A-Za-z+-]|\.[0-9A-Za-z])/', $acceptance) !== 1 || !str_contains($acceptance, $sha)) {
            $this->fail(self::INPUT, 'The acceptance of the Lead does not name this version and the full commit SHA.');
        }

        $clone = $work->clone($this->repository, $sha);
        if ($clone === null) {
            $this->fail(self::INPUT, 'The local clone does not have the commit, or is not a full clone.');

            return null;
        }
        $files = array_map(static fn(array $entry): string => $entry[1], ReleaseArtifactVerifier::shipped($work->tree($clone, $sha)));
        preg_match_all('/\b([0-9a-f]{64})  (git|composer) (\S+)\s*$/m', $qualification, $lines, PREG_SET_ORDER);
        $hashes = [];
        foreach ($lines as [, $hash, $archive, $file]) {
            $hashes["{$archive} {$file}"][] = $hash;
        }
        foreach (['git', 'composer'] as $archive) {
            if (count($hashes["{$archive} archive"] ?? []) !== 1) {
                $this->fail(self::INPUT, "The qualification has no single hash of the {$archive} archive.");
            }
            foreach (ReleaseArtifactVerifier::REQUIRED_FILES as $file) {
                if (($hashes["{$archive} {$file}"] ?? []) !== [hash('sha256', Workspace::read("{$clone}/{$file}"))]) {
                    $this->fail(self::INPUT, "The qualification has no matching hash of {$file} in the {$archive} archive.");
                }
            }
        }

        return $this->failures === [] ? $files : null;
    }

    /** @param array<string, string> $expected */
    private function verifyPublication(string $target, string $sha, array $expected, Workspace $work): void
    {
        // Nothing else can be judged before the tag is correct.
        $cause = $this->verifyTag($target, $sha, $work) ?? self::CHANNEL;

        $root = $work->path . '/consumer';
        mkdir($root);
        file_put_contents($root . '/composer.json', json_encode([
            'require' => [ReleaseArtifactVerifier::PACKAGE => $target],
            'repositories' => $this->channel,
            // A policy, such as a waiting time for new versions, says nothing about the published files.
            'config' => ['preferred-install' => 'dist', 'source-fallback' => false, 'policy' => false, 'allow-plugins' => false],
        ], JSON_THROW_ON_ERROR));
        $this->evidence['Composer'] = trim($work->run(['composer', '--version', '--no-ansi', '--no-interaction'], $root));
        preg_match_all('/^\[(preferred-install|source-fallback|policy|allow-plugins)\] (.+)$/m', $work->run(['composer', 'config', '--list', '--no-ansi', '--no-interaction'], $root), $settings);
        foreach ($settings[1] as $index => $name) {
            $this->evidence["Composer {$name}"] = $settings[2][$index];
        }
        $this->evidence['channel'] = $this->channel === [] ? 'https://repo.packagist.org' : json_encode($this->channel, JSON_THROW_ON_ERROR);

        try {
            $work->run(['composer', 'update', '--no-interaction', '--no-ansi', '--no-audit', '--no-progress'], $root);
        } catch (RuntimeException $exception) {
            $this->fail(self::UNDETERMINED, $exception->getMessage());

            return;
        }

        $package = $this->installedPackage($root);
        $source = is_array($package['source'] ?? null) ? $package['source'] : [];
        $dist = is_array($package['dist'] ?? null) ? $package['dist'] : [];
        $facts = [
            'installed version' => $package['version'] ?? null,
            'installation mode' => $package['installation-source'] ?? null,
            'dist type' => $dist['type'] ?? null,
            'dist URL' => $dist['url'] ?? null,
            'dist reference' => $dist['reference'] ?? null,
            'source URL' => $source['url'] ?? null,
            'source reference' => $source['reference'] ?? null,
        ];
        $facts = array_map(static fn(mixed $fact): string => is_string($fact) && $fact !== '' ? $fact : 'none', $facts);
        $this->evidence = [...$this->evidence, ...$facts];

        if (preg_replace('/^v/', '', $facts['installed version']) !== $target) {
            $this->fail($cause, "Composer installed {$facts['installed version']}.");
        }
        if ($dist === []) {
            $this->fail($cause, 'The channel offers no dist archive, and no decision allows a source-only release.');
        }
        if ($facts['installation mode'] !== 'dist') {
            $this->fail($cause, "Composer installed from {$facts['installation mode']} instead of dist.");
        }
        if ($source !== [] && self::repositoryName($facts['source URL']) !== self::repositoryName($this->origin)) {
            $this->fail($cause, "The source is {$facts['source URL']} instead of {$this->origin}.");
        }

        foreach (['dist' => $dist, 'source' => $source] as $name => $offer) {
            if ($offer !== [] && $facts["{$name} reference"] !== $sha) {
                $this->fail($cause, "The {$name} reference is {$facts["{$name} reference"]} instead of the qualified commit.");
            }
        }

        $path = $package['install-path'] ?? null;
        $path = is_string($path) ? "{$root}/vendor/composer/{$path}" : '';
        if (!is_dir($path) || is_link($path)) {
            $this->fail($cause, 'Composer copied no files of the package.');

            return;
        }
        $this->evidence['installed path'] = 'vendor/' . ReleaseArtifactVerifier::PACKAGE;
        $this->verifyFiles((string) realpath($path), $expected, $cause);
    }

    /** @return string|null the cause of every other problem, or null when the tag is correct */
    private function verifyTag(string $target, string $sha, Workspace $work): ?string
    {
        try {
            $output = $work->run(['git', 'ls-remote', '--tags', '--', $this->origin, ...array_map(static fn(string $tag): string => "refs/tags/{$tag}", [$target, "{$target}^{}", "v{$target}", "v{$target}^{}"])], $work->path);
        } catch (RuntimeException $exception) {
            $this->fail(self::UNDETERMINED, $exception->getMessage());

            return self::UNDETERMINED;
        }

        preg_match_all('~^([0-9a-f]+)\trefs/tags/(\S+?)(\^\{\})?$~m', $output, $lines, PREG_SET_ORDER);
        $tags = [];
        foreach ($lines as $line) {
            // The commit of an annotated tag follows the tag itself.
            $tags[$line[2]] = $line[1];
        }
        if ($tags === []) {
            $this->fail(self::UNDETERMINED, "{$this->origin} has no tag for {$target}.");

            return self::UNDETERMINED;
        }
        foreach ($tags as $tag => $commit) {
            $this->evidence["tag {$tag}"] = $commit;
        }
        if (array_unique(array_values($tags)) !== [$sha]) {
            $this->fail(self::CONTENT, "The tag of {$target} is not at the qualified commit.");

            return self::CONTENT;
        }

        return null;
    }

    /** @return array<mixed> */
    private function installedPackage(string $root): array
    {
        $installed = json_decode(Workspace::read($root . '/vendor/composer/installed.json'), true);
        $packages = is_array($installed) && is_array($installed['packages'] ?? null) ? $installed['packages'] : [];
        foreach ($packages as $package) {
            if (is_array($package) && ($package['name'] ?? null) === ReleaseArtifactVerifier::PACKAGE) {
                return $package;
            }
        }

        throw new RuntimeException('Composer did not record the installed package.');
    }

    /** @param array<string, string> $expected */
    private function verifyFiles(string $root, array $expected, string $cause): void
    {
        $files = Workspace::files($root);
        $this->evidence['installed files'] = (string) count($files);
        foreach (array_diff(array_keys($expected), $files) as $path) {
            $this->fail($cause, "The installed package lacks {$path}.");
        }
        foreach ($files as $path) {
            if (!isset($expected[$path])) {
                $this->fail($cause, "The installed package must not contain {$path}.");
                continue;
            }
            $content = is_link("{$root}/{$path}") ? null : Workspace::read("{$root}/{$path}");
            if ($content === null || Workspace::blob($content) !== $expected[$path]) {
                $this->fail($cause, "{$path} differs from the qualified commit.");
            }
            if ($content !== null && in_array($path, ReleaseArtifactVerifier::REQUIRED_FILES, true)) {
                $this->evidence["SHA-256 of {$path}"] = hash('sha256', $content);
            }
        }
    }

    private static function repositoryName(string $url): string
    {
        return strtolower((string) preg_replace('~(?:\.git)?/*$~D', '', $url));
    }

    private function fail(string $cause, string $problem): void
    {
        $this->failures[] = [$cause, $problem];
    }
}
