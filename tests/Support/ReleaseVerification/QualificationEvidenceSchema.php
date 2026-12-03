<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Tests\Support\ReleaseVerification;

/**
 * The single canonical RAV qualification-evidence schema.
 *
 * RAV validates the evidence it emits against this schema, and PAV rejects anything
 * that does not satisfy it (before any network work). Shape (schema_version 3.0.0):
 *
 *   schema_version, status=PASS, package_name, target_version, candidate_sha,
 *   candidate_tree_sha, qualification_started_at, qualified_at, delivery_policy,
 *   approved_distribution_channel, rp_obligations{...}, mechanical_checks{...},
 *   semantic_review{...}, content_manifest{path: sha256},
 *   distribution_evidence{...}, source_only_decision (null for dist; complete object for source-only)
 */
final class QualificationEvidenceSchema
{
    /** @var list<string> */
    private const array TOP_LEVEL_KEYS = [
        'schema_version',
        'status',
        'package_name',
        'target_version',
        'candidate_sha',
        'candidate_tree_sha',
        'qualification_started_at',
        'qualified_at',
        'delivery_policy',
        'approved_distribution_channel',
        'semantic_review',
        'content_manifest',
        'distribution_evidence',
        'rp_obligations',
        'mechanical_checks',
        'source_only_decision',
    ];

    /** @var list<string> */
    private const array SOURCE_ONLY_KEYS = [
        'decision_id',
        'decision_file',
        'decision_commit',
        'record_blob_sha',
        'index_file',
        'index_blob_sha_at_qualification',
        'status_at_qualification',
        'index_status_at_qualification',
        'owner_approval',
        'effective_at',
        'package_name',
        'approved_distribution_channel',
        'version_scope',
        'scope_covers_target',
        'delivery_mode',
        'intentional_canonical_delivery',
        'rationale',
        'maintenance_owner',
        'qualification_target',
        'candidate_sha',
        'qualification_started_at',
    ];

    /**
     * @param array<mixed> $evidence
     * @return list<string> human-readable violations; empty means the evidence is complete and coherent
     */
    public static function validate(array $evidence): array
    {
        $errors = [];

        foreach (self::TOP_LEVEL_KEYS as $key) {
            if (! array_key_exists($key, $evidence)) {
                $errors[] = sprintf('missing field "%s"', $key);
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        $str = static fn(string $key): string => is_string($evidence[$key]) ? $evidence[$key] : '';

        if ($str('schema_version') !== ReleaseContract::EVIDENCE_SCHEMA_VERSION) {
            $errors[] = sprintf('unknown schema_version "%s" (expected "%s")', $str('schema_version'), ReleaseContract::EVIDENCE_SCHEMA_VERSION);
        }
        if ($str('status') !== 'PASS') {
            $errors[] = sprintf('status is "%s", expected "PASS"', $str('status'));
        }
        if ($str('package_name') !== ReleaseContract::PACKAGE_NAME) {
            $errors[] = sprintf('package_name "%s" is not "%s"', $str('package_name'), ReleaseContract::PACKAGE_NAME);
        }

        $target = $str('target_version');
        if (! ReleaseContract::isValidExactSemVer($target)) {
            $errors[] = sprintf('invalid target_version "%s"', $target);
        }
        $candidate = $str('candidate_sha');
        if (! ReleaseContract::isSha($candidate)) {
            $errors[] = 'invalid candidate_sha';
        }
        $treeSha = $str('candidate_tree_sha');
        if (! ReleaseContract::isSha($treeSha)) {
            $errors[] = 'invalid candidate_tree_sha';
        }

        $startedAt = ReleaseContract::parseTimestamp($str('qualification_started_at'));
        $qualifiedAt = ReleaseContract::parseTimestamp($str('qualified_at'));
        if ($startedAt === null || $qualifiedAt === null) {
            $errors[] = 'qualification_started_at/qualified_at must be YYYY-MM-DDTHH:MM:SSZ';
        } elseif ($qualifiedAt < $startedAt) {
            $errors[] = 'qualified_at precedes qualification_started_at';
        }

        $policy = $str('delivery_policy');
        if (! in_array($policy, ReleaseContract::DELIVERY_POLICIES, true)) {
            $errors[] = sprintf('unknown delivery_policy "%s"', $policy);
        }

        $channel = $str('approved_distribution_channel');
        if (! ReleaseContract::isValidChannel($channel)) {
            $errors[] = 'approved_distribution_channel is missing or not a valid credential-free HTTPS repository URL';
        } elseif ($policy === 'dist' && ReleaseContract::normalizeChannel($channel) !== ReleaseContract::normalizeChannel(ReleaseContract::DEFAULT_DISTRIBUTION_CHANNEL)) {
            $errors[] = 'approved_distribution_channel is not the package-approved channel for the dist delivery policy';
        }

        $contentManifest = is_array($evidence['content_manifest']) ? $evidence['content_manifest'] : [];
        $distEvidence = is_array($evidence['distribution_evidence']) ? $evidence['distribution_evidence'] : [];
        $review = is_array($evidence['semantic_review']) ? $evidence['semantic_review'] : [];
        $mechanicalChecks = is_array($evidence['mechanical_checks']) ? $evidence['mechanical_checks'] : [];

        array_push($errors, ...self::validateContentManifest($evidence['content_manifest']));
        array_push($errors, ...self::validateDistributionEvidence($evidence['distribution_evidence'], $contentManifest));
        array_push($errors, ...self::validateSemanticReview($evidence['semantic_review'], $target, $candidate, $treeSha, $startedAt, $contentManifest, $distEvidence));
        array_push($errors, ...self::validateRpObligations($evidence['rp_obligations'], $review, $mechanicalChecks));

        $decision = $evidence['source_only_decision'];
        if ($policy === 'dist') {
            if ($decision !== null) {
                $errors[] = 'source_only_decision must be null for the dist delivery policy';
            }
        } elseif ($policy === 'source-only') {
            if (! is_array($decision)) {
                $errors[] = 'source_only_decision is mandatory (complete immutable qualification-time evidence) for source-only';
            } else {
                /** @var array<string, mixed> $decision */
                array_push($errors, ...self::validateSourceOnly($decision, $target, $candidate, $channel, $str('qualification_started_at')));
            }
        }

        return $errors;
    }

    /**
     * @param array<mixed> $contentManifest
     * @param array<mixed> $distEvidence
     * @return list<string>
     */
    private static function validateSemanticReview(
        mixed $review,
        string $target,
        string $candidate,
        string $treeSha,
        ?int $startedAt,
        array $contentManifest,
        array $distEvidence,
    ): array {
        if (! is_array($review) || $review === []) {
            return ['semantic_review is absent or empty'];
        }
        $errors = [];
        $get = static fn(string $k): string => is_string($review[$k] ?? null) ? $review[$k] : '';

        if ($get('schema_version') !== ReleaseContract::SEMANTIC_REVIEW_SCHEMA_VERSION) {
            $errors[] = 'semantic_review has the wrong schema_version';
        }
        if ($get('package_name') !== ReleaseContract::PACKAGE_NAME) {
            $errors[] = 'semantic_review package_name does not match package_name';
        }
        if ($get('target') !== $target) {
            $errors[] = 'semantic_review target does not match target_version';
        }
        if (strtolower($get('candidate_sha')) !== strtolower($candidate)) {
            $errors[] = 'semantic_review candidate_sha does not match candidate_sha';
        }
        if (strtolower($get('candidate_tree_sha')) !== strtolower($treeSha)) {
            $errors[] = 'semantic_review candidate_tree_sha does not match candidate_tree_sha';
        }
        if ($get('disposition') !== 'APPROVED') {
            $errors[] = 'semantic_review disposition is not APPROVED';
        }
        if (trim($get('work_record_ref')) === '') {
            $errors[] = 'semantic_review lacks work_record_ref binding to an ordinary work record';
        }
        $reviewCollectionSha = $get('collection_sha256');
        $distCollectionSha = is_string($distEvidence['collection_sha256'] ?? null) ? $distEvidence['collection_sha256'] : '';
        if (! ReleaseContract::isSha256($reviewCollectionSha)) {
            $errors[] = 'semantic_review collection_sha256 is missing or invalid';
        } elseif (ReleaseContract::isSha256($distCollectionSha) && strtolower($reviewCollectionSha) !== strtolower($distCollectionSha)) {
            $errors[] = 'semantic_review collection_sha256 does not match distribution_evidence.collection_sha256';
        }
        $reviewedAt = ReleaseContract::parseTimestamp($get('reviewed_at'));
        if ($get('reviewer') === '' || $reviewedAt === null) {
            $errors[] = 'semantic_review lacks reviewer identity or a valid reviewed_at timestamp';
        } elseif ($startedAt === null || $reviewedAt > $startedAt) {
            $errors[] = 'semantic_review reviewed_at is later than qualification_started_at (the review must exist before RAV consumes it)';
        }
        $reviewedFiles = $review['reviewed_files'] ?? null;
        if (! is_array($reviewedFiles) || $reviewedFiles === [] || $reviewedFiles !== $contentManifest) {
            $errors[] = 'semantic_review reviewed_files does not match content_manifest';
        }
        $reviewedArchives = $review['reviewed_archives'] ?? null;
        if (! is_array($reviewedArchives)) {
            $errors[] = 'semantic_review reviewed_archives is missing';
        } else {
            $gitArch = is_array($distEvidence['git_archive'] ?? null) ? $distEvidence['git_archive'] : [];
            $compArch = is_array($distEvidence['composer_archive'] ?? null) ? $distEvidence['composer_archive'] : [];
            $gitSha = is_string($reviewedArchives['git_archive_sha256'] ?? null) ? $reviewedArchives['git_archive_sha256'] : '';
            $compSha = is_string($reviewedArchives['composer_archive_sha256'] ?? null) ? $reviewedArchives['composer_archive_sha256'] : '';
            if (! ReleaseContract::isSha256($gitSha) || $gitSha !== ($gitArch['archive_sha256'] ?? '')) {
                $errors[] = 'semantic_review reviewed_archives.git_archive_sha256 does not match distribution_evidence.git_archive.archive_sha256';
            }
            if (! ReleaseContract::isSha256($compSha) || $compSha !== ($compArch['archive_sha256'] ?? '')) {
                $errors[] = 'semantic_review reviewed_archives.composer_archive_sha256 does not match distribution_evidence.composer_archive.archive_sha256';
            }
            if (($reviewedArchives['git_archive_hashes'] ?? null) !== ($gitArch['release_facing_hashes'] ?? null)) {
                $errors[] = 'semantic_review reviewed_archives.git_archive_hashes does not match distribution_evidence.git_archive.release_facing_hashes';
            }
            if (($reviewedArchives['composer_archive_hashes'] ?? null) !== ($compArch['release_facing_hashes'] ?? null)) {
                $errors[] = 'semantic_review reviewed_archives.composer_archive_hashes does not match distribution_evidence.composer_archive.release_facing_hashes';
            }
        }
        $claims = $review['claims'] ?? null;
        if (! is_array($claims)) {
            $errors[] = 'semantic_review claims are missing';
        } else {
            foreach (ReleaseContract::REQUIRED_SEMANTIC_CLAIMS as $claim) {
                if (($claims[$claim] ?? null) !== 'CONFIRMED') {
                    $errors[] = sprintf('semantic_review claim "%s" is not CONFIRMED', $claim);
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private static function validateContentManifest(mixed $manifest): array
    {
        if (! is_array($manifest) || $manifest === []) {
            return ['content_manifest is absent or empty'];
        }
        $errors = [];
        foreach ($manifest as $path => $hash) {
            $path = (string) $path;
            if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, '//') || str_ends_with($path, '/') || in_array('..', explode('/', $path), true) || in_array('.', explode('/', $path), true)) {
                $errors[] = sprintf('content_manifest has a malformed/ambiguous path "%s"', $path);
            }
            if (! is_string($hash) || ! ReleaseContract::isSha256($hash)) {
                $errors[] = sprintf('content_manifest hash for "%s" is not a SHA-256 value', $path);
            }
        }
        $missing = array_diff(ReleaseContract::REQUIRED_PATHS, array_map('strval', array_keys($manifest)));
        if ($missing !== []) {
            $errors[] = 'content_manifest is incomplete; missing: ' . implode(', ', $missing);
        }
        $extra = array_diff(array_map('strval', array_keys($manifest)), ReleaseContract::REQUIRED_PATHS);
        if ($extra !== []) {
            $errors[] = 'content_manifest has unexpected entries: ' . implode(', ', $extra);
        }

        return $errors;
    }

    /**
     * @param array<mixed> $contentManifest
     * @return list<string>
     */
    private static function validateDistributionEvidence(mixed $dist, array $contentManifest): array
    {
        if (! is_array($dist) || $dist === []) {
            return ['distribution_evidence is absent or empty'];
        }
        $errors = [];
        foreach (['git_archive' => 'git-archive', 'composer_archive' => 'composer-archive'] as $key => $expectedFormat) {
            $archive = $dist[$key] ?? null;
            if (! is_array($archive)) {
                $errors[] = sprintf('distribution_evidence.%s is absent or invalid', $key);
                continue;
            }
            if (! is_string($archive['command'] ?? null) || trim($archive['command']) === '') {
                $errors[] = sprintf('distribution_evidence.%s.command is missing', $key);
            }
            if (($archive['exit_code'] ?? null) !== 0) {
                $errors[] = sprintf('distribution_evidence.%s.exit_code is not 0', $key);
            }
            if (($archive['archive_format'] ?? null) !== $expectedFormat || ($archive['archive_verified'] ?? null) !== true) {
                $errors[] = sprintf('distribution_evidence.%s does not prove a verified %s', $key, $expectedFormat);
            }
            $sha256 = is_string($archive['archive_sha256'] ?? null) ? $archive['archive_sha256'] : '';
            if (! ReleaseContract::isSha256($sha256)) {
                $errors[] = sprintf('distribution_evidence.%s.archive_sha256 is invalid', $key);
            }
            $entryCount = $archive['archive_entry_count'] ?? null;
            if (! is_int($entryCount) || $entryCount < 1) {
                $errors[] = sprintf('distribution_evidence.%s.archive_entry_count is missing', $key);
            }
            if (($archive['unsupported_entry_types'] ?? null) !== []) {
                $errors[] = sprintf('distribution_evidence.%s reports unsupported archive entry types', $key);
            }
            $count = $archive['required_files_in_archive'] ?? null;
            if (! is_int($count) || $count < 1) {
                $errors[] = sprintf('distribution_evidence.%s.required_files_in_archive is missing', $key);
            } elseif (is_int($entryCount) && $entryCount >= 1 && $count > $entryCount) {
                $errors[] = sprintf(
                    'distribution_evidence.%s.required_files_in_archive (%d) exceeds archive_entry_count (%d)',
                    $key,
                    $count,
                    $entryCount,
                );
            }
            if (($archive['required_files_missing'] ?? null) !== []) {
                $errors[] = sprintf('distribution_evidence.%s reports required files missing from the archive', $key);
            }
            if (($archive['unexpected_entries'] ?? null) !== []) {
                $errors[] = sprintf('distribution_evidence.%s reports unexpected archive entries', $key);
            }
            if (($archive['archive_content_matches_tree'] ?? null) !== true) {
                $errors[] = sprintf('distribution_evidence.%s does not prove archive content equals the candidate tree', $key);
            }
            if (($archive['forbidden_entries'] ?? null) !== []) {
                $errors[] = sprintf('distribution_evidence.%s reports forbidden archive entries', $key);
            }
            $hashes = $archive['release_facing_hashes'] ?? null;
            if (! is_array($hashes) || $hashes === []) {
                $errors[] = sprintf('distribution_evidence.%s.release_facing_hashes is absent or empty', $key);
            } else {
                foreach (self::validateContentManifest($hashes) as $hashError) {
                    $errors[] = sprintf('distribution_evidence.%s.%s', $key, $hashError);
                }
                if ($contentManifest !== [] && $hashes !== $contentManifest) {
                    $errors[] = sprintf('distribution_evidence.%s.release_facing_hashes contradicts content_manifest', $key);
                }
            }
        }
        $distCollectionSha = is_string($dist['collection_sha256'] ?? null) ? $dist['collection_sha256'] : '';
        if (! ReleaseContract::isSha256($distCollectionSha)) {
            $errors[] = 'distribution_evidence.collection_sha256 is missing or invalid';
        }
        foreach (['composer_archive_exclude', 'gitattributes_export_ignore'] as $key) {
            $status = is_array($dist[$key] ?? null) ? ($dist[$key]['status'] ?? null) : null;
            if (! in_array($status, ['NOT_APPLICABLE', 'APPLIED_NO_REQUIRED_IMPACT'], true)) {
                $errors[] = sprintf('distribution_evidence %s status is missing or reports required-content impact', $key);
            }
        }

        return $errors;
    }

    /**
     * @param array<mixed> $review
     * @param array<mixed> $mechanicalChecks
     * @return list<string>
     */
    private static function validateRpObligations(mixed $obligations, array $review, array $mechanicalChecks): array
    {
        if (! is_array($obligations) || $obligations === []) {
            return ['rp_obligations is absent or empty'];
        }
        if ($mechanicalChecks === []) {
            return ['mechanical_checks is absent or empty'];
        }
        $claims = is_array($review['claims'] ?? null) ? $review['claims'] : [];
        $errors = [];
        foreach (ReleaseContract::MANDATORY_MECHANICAL_CHECKS as $mandatoryKey) {
            $node = $mechanicalChecks[$mandatoryKey] ?? null;
            if (! is_array($node) || ($node['status'] ?? null) !== 'PASS' || ! is_string($node['message'] ?? null) || trim($node['message']) === '') {
                $errors[] = sprintf('mechanical_checks missing or non-PASS mandatory check "%s"', $mandatoryKey);
            }
        }
        foreach (ReleaseContract::RP_OBLIGATION_SPEC as $id => $spec) {
            $entry = $obligations[$id] ?? null;
            if (! is_array($entry)) {
                $errors[] = sprintf('rp_obligations missing "%s"', $id);
                continue;
            }
            if (($entry['scope'] ?? null) !== $spec['scope']) {
                $errors[] = sprintf('rp_obligations.%s scope must be %s', $id, $spec['scope']);
            }
            if (($entry['minimum_components'] ?? null) !== $spec['minimum_components']) {
                $errors[] = sprintf('rp_obligations.%s minimum_components must be "%s"', $id, $spec['minimum_components']);
            }
            if (($entry['mechanical_checks'] ?? null) !== $spec['mechanical_checks']) {
                $errors[] = sprintf('rp_obligations.%s mechanical_checks do not match authoritative mapping', $id);
            }
            if (($entry['semantic_claims'] ?? null) !== $spec['semantic_claims']) {
                $errors[] = sprintf('rp_obligations.%s semantic_claims do not match authoritative mapping', $id);
            }
            if (($entry['status'] ?? null) !== 'PASS') {
                $errors[] = sprintf('rp_obligations.%s status is not PASS', $id);
            }
            foreach ($spec['mechanical_checks'] as $checkKey) {
                $checkNode = $mechanicalChecks[$checkKey] ?? null;
                if (! is_array($checkNode) || ($checkNode['status'] ?? null) !== 'PASS' || ! is_string($checkNode['message'] ?? null) || trim($checkNode['message']) === '') {
                    $errors[] = sprintf('rp_obligations.%s references missing or non-PASS mechanical check "%s"', $id, $checkKey);
                }
            }
            foreach ($spec['semantic_claims'] as $claimKey) {
                if (($claims[$claimKey] ?? null) !== 'CONFIRMED') {
                    $errors[] = sprintf('rp_obligations.%s references unconfirmed semantic claim "%s"', $id, $claimKey);
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $d
     * @return list<string>
     */
    private static function validateSourceOnly(array $d, string $target, string $candidate, string $channel, string $startedAt): array
    {
        $errors = [];
        foreach (self::SOURCE_ONLY_KEYS as $key) {
            if (! array_key_exists($key, $d)) {
                $errors[] = sprintf('source_only_decision is missing "%s"', $key);
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        $str = static fn(string $k): string => is_string($d[$k]) ? $d[$k] : '';

        if (! (bool) preg_match('/^DEC-\d+$/D', $str('decision_id')) || ! (bool) preg_match('#^docs/decisions/DEC-\d+[A-Za-z0-9_\-]*\.md$#D', $str('decision_file'))) {
            $errors[] = 'source_only_decision has an invalid Decision ID or record path';
        }
        foreach (['decision_commit', 'record_blob_sha', 'index_blob_sha_at_qualification'] as $key) {
            if (! ReleaseContract::isSha($str($key))) {
                $errors[] = sprintf('source_only_decision "%s" is not a 40-hex object id', $key);
            }
        }
        if ($str('index_file') !== SourceOnlyDecisionVerifier::INDEX_PATH) {
            $errors[] = 'source_only_decision index_file is not the canonical Decision Index';
        }
        if ($str('status_at_qualification') !== 'ACTIVE' || $str('index_status_at_qualification') !== 'ACTIVE') {
            $errors[] = 'source_only_decision was not ACTIVE and indexed at qualification';
        }
        $owner = $d['owner_approval'];
        if (! is_array($owner) || ! ReleaseContract::isCanonicalOwnerAuthorityStatement(is_string($owner['authority_statement'] ?? null) ? $owner['authority_statement'] : '') || ! ReleaseContract::isCanonicalApprovingAuthority(is_string($owner['approving_authority'] ?? null) ? $owner['approving_authority'] : '') || ($owner['approval_date'] ?? '') === '') {
            $errors[] = 'source_only_decision lacks complete Owner approval evidence';
        }
        if (is_array($owner)) {
            $approvalInstant = ReleaseContract::parseEffectiveInstant(is_string($owner['approval_date'] ?? null) ? $owner['approval_date'] : '');
            $effectiveInstant = ReleaseContract::parseEffectiveInstant(is_string($owner['effective_date'] ?? null) ? $owner['effective_date'] : '');
            if ($approvalInstant === null || $effectiveInstant === null) {
                $errors[] = 'source_only_decision Owner approval/effective dates are not strictly valid calendar dates or UTC timestamps';
            } elseif (gmdate('Y-m-d\\TH:i:s\\Z', max($approvalInstant, $effectiveInstant)) !== $str('effective_at')) {
                $errors[] = 'source_only_decision effective_at does not equal the later of the Owner approval/effective instants';
            }
        }
        $effective = ReleaseContract::parseTimestamp($str('effective_at'));
        $started = ReleaseContract::parseTimestamp($startedAt);
        if ($effective === null || $started === null || $effective >= $started) {
            $errors[] = 'source_only_decision effective_at does not predate qualification_started_at';
        }
        if ($str('package_name') !== ReleaseContract::PACKAGE_NAME) {
            $errors[] = 'source_only_decision package_name mismatch';
        }
        if (ReleaseContract::normalizeChannel($str('approved_distribution_channel')) !== ReleaseContract::normalizeChannel($channel)) {
            $errors[] = 'source_only_decision channel differs from approved_distribution_channel';
        }
        if (ReleaseContract::versionInScope($target, $str('version_scope')) !== true || $d['scope_covers_target'] !== true) {
            $errors[] = 'source_only_decision version scope does not cover the target';
        }
        if ($str('delivery_mode') !== 'source-only' || $d['intentional_canonical_delivery'] !== true) {
            $errors[] = 'source_only_decision does not declare intentional source-only canonical delivery';
        }
        if ($str('rationale') === '') {
            $errors[] = 'source_only_decision rationale is empty';
        }
        if ($str('qualification_target') !== $target || strtolower($str('candidate_sha')) !== strtolower($candidate) || $str('qualification_started_at') !== $startedAt) {
            $errors[] = 'source_only_decision qualification target/candidate/start do not match the evidence';
        }

        return $errors;
    }
}
