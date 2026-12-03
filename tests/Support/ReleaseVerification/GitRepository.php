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

        // Fallback for older Git (< 2.40) without `--source`: materialize only `.gitattributes` into a temp repo.
        $tmpDir = sys_get_temp_dir() . '/maatify-gitattr-' . bin2hex(random_bytes(6));
        if (! @mkdir($tmpDir, 0700, true) && ! is_dir($tmpDir)) {
            throw new RuntimeException('Unable to create temporary gitattributes directory ' . $tmpDir);
        }

        try {
            $attrFiles = [];
            foreach ($this->listFiles($rev) as $tracked) {
                if (basename($tracked) === '.gitattributes') {
                    $attrFiles[] = $tracked;
                }
            }
            if ($attrFiles === []) {
                return [];
            }
            foreach ($attrFiles as $attrFile) {
                $show = $this->run(['show', $rev . ':' . $attrFile]);
                if ($show['code'] !== 0) {
                    continue;
                }
                $content = $show['output'];
                $target = $tmpDir . '/' . $attrFile;
                $targetDir = dirname($target);
                if (! is_dir($targetDir) && ! @mkdir($targetDir, 0700, true) && ! is_dir($targetDir)) {
                    throw new RuntimeException('Unable to create ' . $targetDir);
                }
                file_put_contents($target, $content);
            }

            return self::checkAttrInTempGit($tmpDir, $attrFiles, $paths);
        } finally {
            ReleaseContract::removeTree($tmpDir);
        }
    }

    /**
     * Evaluates Git `export-ignore` attributes for $paths against `.gitattributes` files in $dir.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function findExportIgnoredPathsInDirectory(string $dir, array $paths): array
    {
        if ($paths === [] || ! is_dir($dir)) {
            return [];
        }

        $attrFiles = [];
        foreach (ReleaseContract::listFiles($dir) as $file) {
            if (basename($file) === '.gitattributes') {
                $attrFiles[] = $file;
            }
        }
        if ($attrFiles === []) {
            return [];
        }

        $tmpDir = sys_get_temp_dir() . '/maatify-gitattr-' . bin2hex(random_bytes(6));
        if (! @mkdir($tmpDir, 0700, true) && ! is_dir($tmpDir)) {
            throw new RuntimeException('Unable to create temporary gitattributes directory ' . $tmpDir);
        }

        try {
            foreach ($attrFiles as $attrFile) {
                $src = $dir . '/' . $attrFile;
                $dst = $tmpDir . '/' . $attrFile;
                $dstDir = dirname($dst);
                if (! is_dir($dstDir) && ! @mkdir($dstDir, 0700, true) && ! is_dir($dstDir)) {
                    throw new RuntimeException('Unable to create ' . $dstDir);
                }
                copy($src, $dst);
            }

            return self::checkAttrInTempGit($tmpDir, $attrFiles, $paths);
        } finally {
            ReleaseContract::removeTree($tmpDir);
        }
    }

    /**
     * @param list<string> $attrFiles
     * @param list<string> $paths
     * @return list<string>
     */
    private static function checkAttrInTempGit(string $tmpDir, array $attrFiles, array $paths): array
    {
        $git = new self($tmpDir);
        $init = $git->run(['init', '-q']);
        if ($init['code'] !== 0) {
            throw new RuntimeException('Unable to initialize temporary gitattributes repo: ' . $init['output']);
        }
        $add = $git->run(array_merge(['add', '-f', '--'], $attrFiles));
        if ($add['code'] !== 0) {
            throw new RuntimeException('Unable to stage .gitattributes: ' . $add['output']);
        }
        $check = $git->run(array_merge(['check-attr', '--cached', 'export-ignore', '-z', '--'], $paths));
        if ($check['code'] !== 0) {
            throw new RuntimeException('git check-attr failed: ' . $check['output']);
        }

        return self::parseCheckAttrExportIgnored($check['output']);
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
