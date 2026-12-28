<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use Maatify\EventLogging\Tests\ReleaseArtifact\PublishedArtifactVerifier;
use Maatify\EventLogging\Tests\ReleaseArtifact\ReleaseArtifactVerifier;
use Maatify\EventLogging\Tests\ReleaseArtifact\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Publishes a small package in a channel of its own, without the network and without the release files of this one. */
final class PublishedArtifactVerifierTest extends TestCase
{
    private const string TARGET = '1.0.0-rc.1';

    private Workspace $work;

    /** Git repository of the package. */
    private string $origin;

    private string $sha;

    /** @var array<string, mixed> What the channel offers for the version. */
    private array $offer;

    protected function setUp(): void
    {
        $this->work = new Workspace();
        $this->origin = $this->work->path . '/origin';
        mkdir($this->origin . '/docs/guides', recursive: true);
        mkdir($this->origin . '/src');
        mkdir($this->work->path . '/temp');
        $this->git('init', '--quiet');
        $this->sha = $this->commit([
            ...array_fill_keys(ReleaseArtifactVerifier::REQUIRED_FILES, "Text\n"),
            'composer.json' => json_encode(['name' => ReleaseArtifactVerifier::PACKAGE], JSON_THROW_ON_ERROR),
            '.gitattributes' => "/.gitattributes export-ignore\n/AGENTS.md export-ignore\n",
            'AGENTS.md' => "Rules\n",
            'src/A.php' => "<?php\n",
        ]);
        $this->git('tag', 'v' . self::TARGET);
        $this->offer = [
            'name' => ReleaseArtifactVerifier::PACKAGE,
            'version' => 'v' . self::TARGET,
            'source' => ['type' => 'git', 'url' => $this->origin, 'reference' => $this->sha],
            'dist' => ['type' => 'zip', 'url' => $this->archive($this->sha), 'reference' => $this->sha],
        ];
    }

    protected function tearDown(): void
    {
        $this->work->remove();
    }

    public function testTheQualifiedArchivePassesAndTheEvidenceIsReported(): void
    {
        $result = $this->verify();

        $this->assertSame([], $result['failures']);
        $this->assertSame([], glob($this->work->path . '/temp/*'));
        $evidence = $result['evidence'];
        $this->assertMatchesRegularExpression('/^Composer version \d/', $evidence['Composer']);
        foreach ([
            'qualification SHA-256' => hash('sha256', $this->qualification()),
            'acceptance SHA-256' => hash('sha256', $this->acceptance()),
            'tag v1.0.0-rc.1' => $this->sha,
            'preferred install' => 'dist',
            'installed version' => 'v1.0.0-rc.1',
            'installation mode' => 'dist',
            'dist type' => 'zip',
            'dist URL' => $this->work->path . "/{$this->sha}.zip",
            'dist reference' => $this->sha,
            'source URL' => $this->origin,
            'source reference' => $this->sha,
            'installed path' => 'vendor/maatify/php-event-logging',
            'installed files' => '11',
        ] as $name => $fact) {
            $this->assertSame($fact, $evidence[$name] ?? null, $name);
        }
        foreach (ReleaseArtifactVerifier::REQUIRED_FILES as $file) {
            $this->assertSame(hash_file('sha256', "{$this->origin}/{$file}"), $evidence["SHA-256 of {$file}"] ?? null);
        }
    }

    public function testAnAnnotatedTagAndAChannelWithoutASourcePass(): void
    {
        $this->git('tag', '--annotate', '--force', '--message=Release', 'v' . self::TARGET);
        $this->git('tag', '--annotate', '--message=Release', self::TARGET);
        unset($this->offer['source']);

        $result = $this->verify();

        $this->assertSame([], $result['failures']);
        $this->assertSame([$this->sha, $this->sha], [$result['evidence']['tag 1.0.0-rc.1'], $result['evidence']['tag v1.0.0-rc.1']]);
        $this->assertSame('none', $result['evidence']['source URL']);
    }

    public function testTheAddressOfTheSourceCanBeWrittenInAnotherWay(): void
    {
        $this->offer['source'] = ['type' => 'git', 'url' => strtoupper($this->origin) . '.git', 'reference' => $this->sha];

        $this->assertSame([], $this->verify()['failures']);
    }

    /** Settings of the user could choose another source, another mode or a cached archive. */
    public function testSettingsOfTheUserChangeNothing(): void
    {
        $home = $this->work->path . '/user';
        mkdir($home);
        file_put_contents($home . '/config.json', '{"config": {"preferred-install": "source", "vendor-dir": "other"}}');
        $settings = ['COMPOSER_HOME' => $home, 'COMPOSER_VENDOR_DIR' => 'other', 'COMPOSER_PREFER_LOWEST' => '1', 'GIT_DIR' => $home, 'https_proxy' => 'http://127.0.0.1:9', 'XDG_CONFIG_HOME' => $home, 'SSH_AUTH_SOCK' => $home];
        foreach ($settings as $name => $value) {
            putenv("{$name}={$value}");
        }
        try {
            $result = $this->verify();
            $environment = $this->work->run(['env'], $this->work->path);
        } finally {
            foreach (array_keys($settings) as $name) {
                putenv($name);
            }
        }

        $this->assertSame([], $result['failures']);
        $this->assertStringNotContainsString($home, $environment);
        $this->assertStringNotContainsStringIgnoringCase('_proxy=', $environment);
    }

    /** @param array<string, string> $replace */
    #[DataProvider('unusableInput')]
    public function testUnusableInputInstallsNothing(array $replace, string $problem, string $target = self::TARGET, ?string $sha = null): void
    {
        $qualification = $this->qualification();
        $acceptance = $this->acceptance();
        foreach ($replace as $search => $new) {
            $this->assertMatchesRegularExpression($search, $qualification . $acceptance);
            $qualification = (string) preg_replace($search, $new, $qualification);
            $acceptance = (string) preg_replace($search, $new, $acceptance);
        }

        $result = $this->verifier()->verify($target, $sha ?? $this->sha, $qualification, $acceptance);

        $this->assertContains([PublishedArtifactVerifier::INPUT, $problem], $result['failures']);
        $this->assertSame([PublishedArtifactVerifier::INPUT], array_values(array_unique(array_column($result['failures'], 0))));
        $this->assertArrayNotHasKey('Composer', $result['evidence']);
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string, 2?: string, 3?: string}> */
    public static function unusableInput(): iterable
    {
        $other = 'The qualification is not one passed run of verify:release for this version and commit.';
        $unaccepted = 'The acceptance of the Lead does not name this version and the full commit SHA.';

        yield 'range' => [[], "'^1.0.0' is not an exact SemVer version such as 1.0.0-rc.1.", '^1.0.0'];
        yield 'short commit' => [[], "'abc1234' is not a full commit SHA.", self::TARGET, 'abc1234'];
        yield 'failed qualification' => [['/result: PASS/' => 'result: FAIL'], $other];
        yield 'no result' => [['/Mechanical result.*/' => ''], $other];
        yield 'two runs' => [['/(Release artifact of .*)/' => "$1\n$1"], $other];
        yield 'another version' => [['/(logging) 1\.0\.0-rc\.1 at/' => '$1 1.0.0-rc.2 at'], $other];
        yield 'another commit' => [['/ at [0-9a-f]{40}/' => ' at ' . str_repeat('0', 40)], $other];
        yield 'another package' => [['~maatify/php-event-logging~' => 'maatify/event-logging'], $other];
        yield 'no hash of an archive' => [['/.*composer archive\n/' => ''], 'The qualification has no single hash of the composer archive.'];
        yield 'no hash of a file' => [['/.*git LICENSE\n/' => ''], 'The qualification has no matching hash of LICENSE in the git archive.'];
        yield 'other hash of a file' => [['/[0-9a-f]{64}(  composer README.md)/' => str_repeat('0', 64) . '$1'], 'The qualification has no matching hash of README.md in the composer archive.'];
        yield 'two hashes of a file' => [['/(.*git LICENSE\n)/' => '$1$1'], 'The qualification has no matching hash of LICENSE in the git archive.'];
        yield 'two hashes of an archive' => [['/(.*git archive\n)/' => '$1$1'], 'The qualification has no single hash of the git archive.'];
        yield 'accepted version with another start' => [['/Accepted: v/' => 'Accepted: 2.'], $unaccepted];
        yield 'accepted longer version' => [['/Accepted: (\S+)/' => 'Accepted: $1.2'], $unaccepted];
        yield 'accepted other commit' => [['/commit [0-9a-f]{40}/' => 'commit ' . str_repeat('0', 40)], $unaccepted];
        yield 'no acceptance' => [['/Accepted.*/' => ''], $unaccepted];
    }

    /** The source is available, and another Composer version could use it. */
    public function testADistArchiveThatCannotBeDownloadedNeverPasses(): void
    {
        $this->offer['dist'] = ['type' => 'zip', 'url' => $this->work->path . '/missing.zip', 'reference' => $this->sha];

        $result = $this->verify();

        $this->assertCount(1, $result['failures']);
        $this->assertSame(PublishedArtifactVerifier::UNDETERMINED, $result['failures'][0][0]);
        $this->assertStringContainsString('missing.zip', $result['failures'][0][1]);
    }

    public function testAChannelWithoutADistArchiveFails(): void
    {
        unset($this->offer['dist']);

        $this->assertProblem(PublishedArtifactVerifier::CHANNEL, 'The channel offers no dist archive, and no decision allows a source-only release.');
        $this->assertProblem(PublishedArtifactVerifier::CHANNEL, 'Composer installed from source instead of dist.');
    }

    public function testAnotherSourceOrVersionTextFails(): void
    {
        $this->offer['source'] = ['type' => 'git', 'url' => 'https://example.com/fork.git', 'reference' => $this->sha];
        $this->offer['version'] = '1.0.0-RC1';

        $this->assertSame([
            [PublishedArtifactVerifier::CHANNEL, 'Composer installed 1.0.0-RC1.'],
            [PublishedArtifactVerifier::CHANNEL, "The source is https://example.com/fork.git instead of {$this->origin}."],
        ], $this->verify()['failures']);
    }

    /** The channel delivers another commit or no reference, although the tag is correct. */
    public function testAnotherReferenceIsAFaultOfTheChannelWhileTheTagIsCorrect(): void
    {
        $other = $this->commit(['src/A.php' => "<?php // new\n"]);
        $this->offer['dist'] = ['type' => 'zip', 'url' => $this->archive($other), 'reference' => $other];
        $this->offer['source'] = ['type' => 'git', 'url' => $this->origin, 'reference' => $this->sha];

        $this->assertSame([
            [PublishedArtifactVerifier::CHANNEL, "The dist reference is {$other} instead of the qualified commit."],
            [PublishedArtifactVerifier::CHANNEL, 'src/A.php differs from the qualified commit.'],
        ], $this->verify()['failures']);

        $this->offer['dist'] = ['type' => 'zip', 'url' => $this->archive($this->sha)];
        $this->assertProblem(PublishedArtifactVerifier::CHANNEL, 'The dist reference is none instead of the qualified commit.');
    }

    public function testATagAtAnotherCommitIsAFaultOfThePublishedContent(): void
    {
        $other = $this->commit(['src/A.php' => "<?php // new\n"]);
        $this->git('tag', '--force', 'v' . self::TARGET);
        $this->offer['dist'] = ['type' => 'zip', 'url' => $this->archive($other), 'reference' => $other];
        $this->offer['source'] = ['type' => 'git', 'url' => $this->origin, 'reference' => $other];

        $this->assertSame([
            [PublishedArtifactVerifier::CONTENT, 'The tag of 1.0.0-rc.1 is not at the qualified commit.'],
            [PublishedArtifactVerifier::CONTENT, "The dist reference is {$other} instead of the qualified commit."],
            [PublishedArtifactVerifier::CONTENT, "The source reference is {$other} instead of the qualified commit."],
            [PublishedArtifactVerifier::CONTENT, 'src/A.php differs from the qualified commit.'],
        ], $this->verify()['failures']);
    }

    /** Packagist can take either tag, so both must be at the commit. */
    public function testTwoTagsAtDifferentCommitsFail(): void
    {
        $this->commit(['src/A.php' => "<?php // new\n"]);
        $this->git('tag', self::TARGET);

        $this->assertProblem(PublishedArtifactVerifier::CONTENT, 'The tag of 1.0.0-rc.1 is not at the qualified commit.');
    }

    public function testChangedMissingAndAdditionalFilesOfTheArchiveAreFound(): void
    {
        unlink($this->origin . '/LICENSE');
        // A link is no file of the package, even when it leads to the same text.
        unlink($this->origin . '/SECURITY.md');
        symlink('CHANGELOG.md', $this->origin . '/SECURITY.md');
        $changed = $this->commit(['README.md' => "Other\n", '.gitattributes' => "/.gitattributes export-ignore\n"]);
        $this->offer['dist'] = ['type' => 'zip', 'url' => $this->archive($changed), 'reference' => $this->sha];

        $this->assertSame([
            [PublishedArtifactVerifier::CHANNEL, 'The installed package lacks LICENSE.'],
            [PublishedArtifactVerifier::CHANNEL, 'The installed package must not contain AGENTS.md.'],
            [PublishedArtifactVerifier::CHANNEL, 'README.md differs from the qualified commit.'],
            [PublishedArtifactVerifier::CHANNEL, 'SECURITY.md differs from the qualified commit.'],
        ], $this->verify()['failures']);
    }

    public function testAPackageThatIsOnlyLinkedOrHasNoFilesFails(): void
    {
        $this->offer['dist'] = ['type' => 'path', 'url' => $this->origin, 'reference' => $this->sha];

        $this->assertProblem(PublishedArtifactVerifier::CHANNEL, 'Composer copied no files of the package.');

        $this->offer['type'] = 'metapackage';
        $this->assertProblem(PublishedArtifactVerifier::CHANNEL, 'Composer copied no files of the package.');
    }

    public function testAVersionThatCannotBeInstalledHasNoKnownCause(): void
    {
        $this->offer['version'] = '1.0.0-rc.2';

        $failures = $this->verify()['failures'];

        $this->assertSame([PublishedArtifactVerifier::UNDETERMINED], array_column($failures, 0));
        $this->assertStringStartsWith('"composer update" failed: ', $failures[0][1]);
    }

    public function testATagThatCannotBeReadHasNoKnownCause(): void
    {
        $this->git('tag', '--delete', 'v' . self::TARGET);
        $this->git('tag', 'v1.0.0-rc.10');
        $this->assertSame([[PublishedArtifactVerifier::UNDETERMINED, "{$this->origin} has no tag for 1.0.0-rc.1."]], $this->verify()['failures']);

        $missing = $this->work->path . '/missing';
        unset($this->offer['source']);
        $failures = $this->verifier($missing)->verify(self::TARGET, $this->sha, $this->qualification(), $this->acceptance())['failures'];
        $this->assertSame([PublishedArtifactVerifier::UNDETERMINED], array_column($failures, 0));
        $this->assertStringStartsWith('"git ls-remote" failed: ', $failures[0][1]);
    }

    private function assertProblem(string $cause, string $problem): void
    {
        $this->assertContains([$cause, $problem], $this->verify()['failures']);
    }

    private function verifier(?string $origin = null): PublishedArtifactVerifier
    {
        return new PublishedArtifactVerifier($this->origin, [['type' => 'package', 'package' => $this->offer], ['packagist.org' => false]], $origin ?? $this->origin, $this->work->path . '/temp');
    }

    /** @return array{failures: list<array{string, string}>, evidence: array<string, string>} */
    private function verify(): array
    {
        return $this->verifier()->verify(self::TARGET, $this->sha, $this->qualification(), $this->acceptance());
    }

    private function acceptance(): string
    {
        return 'Accepted: v' . self::TARGET . " at commit {$this->sha}\n";
    }

    /** What `composer verify:release` prints for the qualified commit. */
    private function qualification(): string
    {
        $hashes = [];
        foreach (['git', 'composer'] as $archive) {
            $hashes["{$archive} archive"] = hash('sha256', $archive);
            foreach (ReleaseArtifactVerifier::REQUIRED_FILES as $file) {
                $hashes["{$archive} {$file}"] = hash('sha256', $this->git('show', "{$this->sha}:{$file}"));
            }
        }

        return ReleaseArtifactVerifier::report(self::TARGET, $this->sha, ['failures' => [], 'hashes' => $hashes]);
    }

    /** @param array<string, string> $files */
    private function commit(array $files): string
    {
        foreach ($files as $path => $content) {
            file_put_contents("{$this->origin}/{$path}", $content);
        }
        $this->git('add', '--all', '--force');
        $this->git('commit', '--quiet', '--no-verify', '--message=Fixture');

        return trim($this->git('rev-parse', 'HEAD'));
    }

    /** Builds the archive as GitHub does, with one directory around all files. */
    private function archive(string $sha): string
    {
        $file = $this->work->path . "/{$sha}.zip";
        $this->git('archive', '--format=zip', '--prefix=package/', "--output={$file}", $sha);

        return $file;
    }

    private function git(string ...$arguments): string
    {
        return $this->work->run(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', ...array_values($arguments)], $this->origin);
    }
}
