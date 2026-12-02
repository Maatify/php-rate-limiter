<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Support\ReleaseVerification;

/**
 * Test-only builders of schema-valid RAV qualification evidence.
 */
final class EvidenceFixtures
{
    /**
     * @return array<string, mixed>
     */
    public static function validDist(string $target = '1.0.0-rc.3', ?string $sha = null): array
    {
        $sha ??= str_repeat('a', 40);
        $manifest = [];
        foreach (ReleaseContract::REQUIRED_PATHS as $path) {
            $manifest[$path] = hash('sha256', $path);
        }
        ksort($manifest);

        $rpObligations = [];
        $mechanicalChecks = [];
        foreach (ReleaseContract::MANDATORY_MECHANICAL_CHECKS as $checkKey) {
            $mechanicalChecks[$checkKey] = [
                'status' => 'PASS',
                'message' => 'Verified ' . $checkKey . '.',
            ];
        }
        foreach (ReleaseContract::RP_OBLIGATION_SPEC as $id => $spec) {
            $rpObligations[$id] = [
                'scope' => $spec['scope'],
                'minimum_components' => $spec['minimum_components'],
                'status' => 'PASS',
                'mechanical_checks' => $spec['mechanical_checks'],
                'semantic_claims' => $spec['semantic_claims'],
            ];
        }

        $gitArchiveSha256 = hash('sha256', 'git-archive:' . $target . ':' . $sha);
        $composerArchiveSha256 = hash('sha256', 'composer-archive:' . $target . ':' . $sha);
        $treeSha = str_repeat('b', 40);

        $archiveProof = static fn(string $format, string $cmd, string $archiveSha256) => [
            'command' => $cmd,
            'exit_code' => 0,
            'archive_format' => $format,
            'archive_sha256' => $archiveSha256,
            'archive_verified' => true,
            'archive_entry_count' => 12,
            'unsupported_entry_types' => [],
            'required_files_in_archive' => 11,
            'required_files_missing' => [],
            'unexpected_entries' => [],
            'archive_content_matches_tree' => true,
            'forbidden_entries' => [],
            'release_facing_hashes' => $manifest,
        ];

        $collectionSha256 = hash('sha256', 'collection:' . $target . ':' . $sha);

        return [
            'schema_version' => ReleaseContract::EVIDENCE_SCHEMA_VERSION,
            'status' => 'PASS',
            'package_name' => ReleaseContract::PACKAGE_NAME,
            'target_version' => $target,
            'candidate_sha' => $sha,
            'candidate_tree_sha' => $treeSha,
            'qualification_started_at' => '2026-10-06T20:00:00Z',
            'qualified_at' => '2026-10-06T20:05:00Z',
            'delivery_policy' => 'dist',
            'approved_distribution_channel' => ReleaseContract::DEFAULT_DISTRIBUTION_CHANNEL,
            'semantic_review' => [
                'schema_version' => '1.0.0',
                'package_name' => ReleaseContract::PACKAGE_NAME,
                'target' => $target,
                'candidate_sha' => $sha,
                'candidate_tree_sha' => $treeSha,
                'reviewer' => 'Lead Reviewer',
                'reviewed_at' => '2026-10-06T19:00:00Z',
                'work_record_ref' => 'https://github.com/Maatify/php-rate-limiter/issues/334#issuecomment-fixture',
                'collection_sha256' => $collectionSha256,
                'disposition' => 'APPROVED',
                'reviewed_files' => $manifest,
                'reviewed_archives' => [
                    'git_archive_sha256' => $gitArchiveSha256,
                    'composer_archive_sha256' => $composerArchiveSha256,
                    'git_archive_hashes' => $manifest,
                    'composer_archive_hashes' => $manifest,
                ],
                'claims' => array_fill_keys(ReleaseContract::REQUIRED_SEMANTIC_CLAIMS, 'CONFIRMED'),
                'notes' => null,
            ],
            'content_manifest' => $manifest,
            'distribution_evidence' => [
                'git_archive' => $archiveProof('git-archive', 'git archive --format=tar ' . $sha, $gitArchiveSha256),
                'composer_archive' => $archiveProof('composer-archive', 'composer archive --format=tar --no-interaction', $composerArchiveSha256),
                'collection_sha256' => $collectionSha256,
                'gitattributes_export_ignore' => ['status' => 'NOT_APPLICABLE'],
                'composer_archive_exclude' => ['status' => 'NOT_APPLICABLE', 'patterns' => []],
            ],
            'rp_obligations' => $rpObligations,
            'mechanical_checks' => $mechanicalChecks,
            'source_only_decision' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function validSourceOnly(string $target = '1.0.0-rc.3', ?string $sha = null): array
    {
        $evidence = self::validDist($target, $sha);
        $evidence['delivery_policy'] = 'source-only';
        $evidence['approved_distribution_channel'] = ReleaseRepositoryFixture::CHANNEL;
        $evidence['source_only_decision'] = [
            'decision_id' => 'DEC-100',
            'decision_file' => 'docs/decisions/DEC-100_TEST.md',
            'decision_commit' => str_repeat('c', 40),
            'record_blob_sha' => str_repeat('d', 40),
            'index_file' => SourceOnlyDecisionVerifier::INDEX_PATH,
            'index_blob_sha_at_qualification' => str_repeat('e', 40),
            'status_at_qualification' => 'ACTIVE',
            'index_status_at_qualification' => 'ACTIVE',
            'owner_approval' => [
                'authority_statement' => 'Owner-approved package delivery decision.',
                'approving_authority' => 'Package Owner',
                'approval_date' => '2026-10-01',
                'effective_date' => '2026-10-01',
            ],
            'effective_at' => '2026-10-01T23:59:59Z',
            'package_name' => ReleaseContract::PACKAGE_NAME,
            'approved_distribution_channel' => ReleaseRepositoryFixture::CHANNEL,
            'version_scope' => '1.0.x',
            'scope_covers_target' => true,
            'delivery_mode' => 'source-only',
            'intentional_canonical_delivery' => true,
            'rationale' => 'No dist offered.',
            'maintenance_owner' => 'Maatify Maintainers',
            'qualification_target' => $target,
            'candidate_sha' => $evidence['candidate_sha'],
            'qualification_started_at' => $evidence['qualification_started_at'],
        ];

        return $evidence;
    }

    /**
     * @param array<string, mixed> $evidence
     * @param array<string, string> $manifest
     * @param array<string, string>|null $composerHashesOverride
     * @return array<string, mixed>
     */
    public static function withManifest(array $evidence, array $manifest, ?array $composerHashesOverride = null): array
    {
        $evidence['content_manifest'] = $manifest;
        $dist = is_array($evidence['distribution_evidence'] ?? null) ? $evidence['distribution_evidence'] : [];
        $git = is_array($dist['git_archive'] ?? null) ? $dist['git_archive'] : [];
        $composer = is_array($dist['composer_archive'] ?? null) ? $dist['composer_archive'] : [];
        $git['release_facing_hashes'] = $manifest;
        $composer['release_facing_hashes'] = $composerHashesOverride ?? $manifest;
        $dist['git_archive'] = $git;
        $dist['composer_archive'] = $composer;
        $evidence['distribution_evidence'] = $dist;

        $review = is_array($evidence['semantic_review'] ?? null) ? $evidence['semantic_review'] : [];
        $review['reviewed_files'] = $manifest;
        $reviewedArchives = is_array($review['reviewed_archives'] ?? null) ? $review['reviewed_archives'] : [];
        $reviewedArchives['git_archive_hashes'] = $manifest;
        $reviewedArchives['composer_archive_hashes'] = $composerHashesOverride ?? $manifest;
        $review['reviewed_archives'] = $reviewedArchives;
        $evidence['semantic_review'] = $review;

        return $evidence;
    }
}
