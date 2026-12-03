<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Support\ReleaseVerification;

use RuntimeException;

/**
 * Read-only access to immutable Git objects.
 *
 * Release qualification is for an exact Git candidate commit/tree. Everything that can be
 * proven from Git objects is read through this class instead of from the mutable worktree.
 */
final class GitRepository
{
    public function __construct(public readonly string $path) {}

    /**
     * @param list<string> $args
     * @return array{code: int, output: string}
     */
    public function run(array $args, ?string $stdoutFile = null): array
    {
        return ProcessRunner::run(['git', '-C', $this->path, ...$args], null, $this->controlledEnv(), $stdoutFile);
    }

    /**
     * @return array<string, string>
     */
    private function controlledEnv(): array
    {
        /** @var array<string, string> $env */
        $env = array_filter(getenv(), 'is_string');
        foreach ([
            'GIT_DIR',
            'GIT_WORK_TREE',
            'GIT_COMMON_DIR',
            'GIT_INDEX_FILE',
            'GIT_OBJECT_DIRECTORY',
            'GIT_ALTERNATE_OBJECT_DIRECTORIES',
            'GIT_NAMESPACE',
            'GIT_REPLACE_REF_BASE',
            'GIT_CONFIG_GLOBAL',
            'GIT_CONFIG_SYSTEM',
            'GIT_CONFIG_PARAMETERS',
            'GIT_CONFIG_COUNT',
            'XDG_CONFIG_HOME',
            'XDG_CONFIG_DIRS',
        ] as $gitOverride) {
            unset($env[$gitOverride]);
        }
        $env['HOME'] = sys_get_temp_dir() . '/maatify-git-isolated-home';
        $env['LC_ALL'] = 'C';
        $env['GIT_TERMINAL_PROMPT'] = '0';
        $env['GIT_NO_REPLACE_OBJECTS'] = '1';
        $env['GIT_ATTR_NOSYSTEM'] = '1';
        $env['GIT_CONFIG_NOSYSTEM'] = '1';

        return $env;
    }

    public function isWorkTree(): bool
    {
        $r = $this->run(['rev-parse', '--is-inside-work-tree']);

        return $r['code'] === 0 && trim($r['output']) === 'true';
    }

    public function objectType(string $rev): ?string
    {
        if ($rev === '' || str_starts_with($rev, '-')) {
            return null;
        }
        $r = $this->run(['cat-file', '-t', $rev]);

        return $r['code'] === 0 ? trim($r['output']) : null;
    }

    public function resolve(string $rev): ?string
    {
        if ($rev === '' || str_starts_with($rev, '-')) {
            return null;
        }
        $r = $this->run(['rev-parse', '--verify', '--quiet', $rev]);
        $sha = trim($r['output']);

        return $r['code'] === 0 && ReleaseContract::isSha($sha) ? strtolower($sha) : null;
    }

    public function isAncestor(string $ancestor, string $descendant): bool
    {
        return $this->run(['merge-base', '--is-ancestor', $ancestor, $descendant])['code'] === 0;
    }

    /**
     * Blob object id of a path at an immutable revision, or null when absent / not a blob.
     */
    public function blobOid(string $rev, string $path): ?string
    {
        $oid = $this->resolve($rev . ':' . $path);
        if ($oid === null || $this->objectType($oid) !== 'blob') {
            return null;
        }

        return $oid;
    }

    /**
     * Content of a blob at an immutable revision, or null when absent.
     */
    public function showBlob(string $rev, string $path): ?string
    {
        $oid = $this->blobOid($rev, $path);
        if ($oid === null) {
            return null;
        }
        $r = $this->run(['cat-file', 'blob', $oid]);

        return $r['code'] === 0 ? $r['output'] : null;
    }

    /**
     * Lists regular-file blob paths of a revision's immutable Git tree.
     *
     * @return list<string>
     */
    public function listFiles(string $rev): array
    {
        $blobs = $this->listTreeBlobs($rev)['blobs'];
        $files = array_keys($blobs);
        sort($files);

        return $files;
    }

    /**
     * @return array{blobs: array<string, string>, unsupported: list<string>}
     */
    private function listTreeBlobs(string $rev): array
    {
        $ls = $this->run(['ls-tree', '-r', '-z', '--full-tree', $rev]);
        if ($ls['code'] !== 0) {
            throw new RuntimeException('Unable to list tree for ' . $rev);
        }

        /** @var array<string, string> $blobs path => oid */
        $blobs = [];
        $unsupported = [];
        foreach (explode("\0", $ls['output']) as $entry) {
            if ($entry === '') {
                continue;
            }
            $parts = explode("\t", $entry, 2);
            $meta = explode(' ', $parts[0]);
            $entryPath = $parts[1] ?? '';
            if (count($meta) !== 3 || $entryPath === '') {
                throw new RuntimeException('Malformed ls-tree entry.');
            }
            if ($meta[0] === '120000' || $meta[1] !== 'blob') {
                $unsupported[] = $entryPath;
                continue;
            }
            $blobs[$entryPath] = $meta[2];
        }

        return ['blobs' => $blobs, 'unsupported' => $unsupported];
    }

    /**
     * Writes every regular-file blob of the revision's tree to $dir (raw object content;
     * no attributes, filters, export-ignore or eol conversion).
     *
     * @return array{files: list<string>, unsupported: list<string>}
     */
    public function exportTree(string $rev, string $dir): array
    {
        ['blobs' => $blobs, 'unsupported' => $unsupported] = $this->listTreeBlobs($rev);

        $pipes = [];
        $process = proc_open(
            ['git', '-C', $this->path, 'cat-file', '--batch'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $this->controlledEnv(),
        );
        $stdin = ProcessRunner::pipe($pipes, 0);
        $stdout = ProcessRunner::pipe($pipes, 1);
        if (! is_resource($process) || ! is_resource($stdin) || ! is_resource($stdout)) {
            throw new RuntimeException('Unable to start git cat-file.');
        }

        try {
            foreach ($blobs as $entryPath => $oid) {
                fwrite($stdin, $oid . "\n");
                fflush($stdin);
                $header = fgets($stdout);
                if (! is_string($header) || ! (bool) preg_match('/^[0-9a-f]{40} blob (\d+)$/', rtrim($header), $m)) {
                    throw new RuntimeException('Unexpected git cat-file response for ' . $entryPath);
                }
                $remaining = (int) $m[1];
                $content = '';
                while ($remaining > 0) {
                    $chunk = fread($stdout, min($remaining, 65536));
                    if ($chunk === false || $chunk === '') {
                        throw new RuntimeException('Truncated git object ' . $oid);
                    }
                    $content .= $chunk;
                    $remaining -= strlen($chunk);
                }
                fgets($stdout);

                $target = $dir . '/' . $entryPath;
                $targetDir = dirname($target);
                if (! is_dir($targetDir) && ! @mkdir($targetDir, 0777, true) && ! is_dir($targetDir)) {
                    throw new RuntimeException('Unable to create ' . $targetDir);
                }
                $written = @file_put_contents($target, $content);
                if ($written === false || $written !== strlen($content) || ! is_file($target)) {
                    throw new RuntimeException('Unable to write snapshot file ' . $entryPath);
                }
            }
        } finally {
            fclose($stdin);
            fclose($stdout);
            $exitCode = proc_close($process);
        }
        if ($exitCode !== 0) {
            throw new RuntimeException('git cat-file exited with status ' . $exitCode);
        }

        $files = array_keys($blobs);
        sort($files);

        return ['files' => $files, 'unsupported' => $unsupported];
    }

    /**
     * Evaluates Git `export-ignore` attributes for $paths at $rev using `git check-attr`.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function findExportIgnoredPaths(string $rev, array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $cmd = array_merge(['check-attr', '--source=' . $rev, 'export-ignore', '-z', '--'], $paths);
        $res = $this->run($cmd);
        if ($res['code'] === 0) {
            return self::parseCheckAttrExportIgnored($res['output']);
        }

        // Fallback for older Git (< 2.40) without `--source`: index exact raw `.gitattributes` blobs without clean filters.
        $attrBlobs = [];
        foreach ($this->listFiles($rev) as $tracked) {
            if (basename($tracked) === '.gitattributes') {
                $show = $this->run(['show', $rev . ':' . $tracked]);
                if ($show['code'] !== 0) {
                    throw new RuntimeException('Unable to read ' . $tracked . ' at ' . $rev . ': ' . $show['output']);
                }
                $attrBlobs[$tracked] = $show['output'];
            }
        }
        if ($attrBlobs === []) {
            return [];
        }

        return self::checkAttrViaRawBlobs($attrBlobs, $paths);
    }

    /**
     * Evaluates Git `export-ignore` attributes for $paths against `.gitattributes` files in $dir
     * using raw immutable blobs without Git clean/working-tree-encoding conversions.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function findExportIgnoredPathsInDirectory(string $dir, array $paths): array
    {
        if ($paths === [] || ! is_dir($dir)) {
            return [];
        }

        $attrBlobs = [];
        foreach (ReleaseContract::listFiles($dir) as $file) {
            if (basename($file) === '.gitattributes') {
                $raw = @file_get_contents($dir . '/' . $file);
                if (! is_string($raw)) {
                    throw new RuntimeException('Unable to read ' . $file . ' in ' . $dir);
                }
                $attrBlobs[$file] = $raw;
            }
        }
        if ($attrBlobs === []) {
            return [];
        }

        return self::checkAttrViaRawBlobs($attrBlobs, $paths);
    }

    /**
     * @param non-empty-array<string, string> $attrBlobs Relative `.gitattributes` path => raw bytes
     * @param list<string> $paths
     * @return list<string>
     */
    private static function checkAttrViaRawBlobs(array $attrBlobs, array $paths): array
    {
        $tmpDir = sys_get_temp_dir() . '/maatify-gitattr-' . bin2hex(random_bytes(6));
        if (! @mkdir($tmpDir, 0700, true) && ! is_dir($tmpDir)) {
            throw new RuntimeException('Unable to create temporary gitattributes directory ' . $tmpDir);
        }

        try {
            $git = new self($tmpDir);
            $init = $git->run(['init', '-q']);
            if ($init['code'] !== 0) {
                throw new RuntimeException('Unable to initialize temporary gitattributes repo: ' . $init['output']);
            }

            $idx = 0;
            foreach ($attrBlobs as $attrPath => $rawBytes) {
                $rawFile = $tmpDir . '/.raw-attr-' . $idx++;
                $written = @file_put_contents($rawFile, $rawBytes);
                if ($written === false || $written !== strlen($rawBytes)) {
                    throw new RuntimeException('Unable to materialize raw attribute bytes for ' . $attrPath);
                }
                $hash = $git->run(['hash-object', '-w', '--no-filters', '--', $rawFile]);
                $oid = trim($hash['output']);
                if ($hash['code'] !== 0 || preg_match('/^[0-9a-f]{40,64}$/', $oid) !== 1) {
                    throw new RuntimeException('Unable to hash raw .gitattributes blob for ' . $attrPath . ': ' . $hash['output']);
                }
                $update = $git->run(['update-index', '--add', '--cacheinfo', '100644,' . $oid . ',' . $attrPath]);
                if ($update['code'] !== 0) {
                    throw new RuntimeException('Unable to index raw .gitattributes blob for ' . $attrPath . ': ' . $update['output']);
                }
            }

            $check = $git->run(array_merge(['check-attr', '--cached', 'export-ignore', '-z', '--'], $paths));
            if ($check['code'] !== 0) {
                throw new RuntimeException('git check-attr failed: ' . $check['output']);
            }

            return self::parseCheckAttrExportIgnored($check['output']);
        } finally {
            ReleaseContract::removeTree($tmpDir);
        }
    }

    /**
     * @return list<string>
     */
    private static function parseCheckAttrExportIgnored(string $stdout): array
    {
        $tokens = explode("\0", $stdout);
        $ignored = [];
        $count = count($tokens);
        for ($i = 0; $i + 2 < $count; $i += 3) {
            $path = $tokens[$i];
            $info = $tokens[$i + 2];
            if ($path !== '' && $info === 'set') {
                $ignored[] = $path;
            }
        }

        return $ignored;
    }
}
