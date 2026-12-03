<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

/**
 * Aggregate storage contract composing four core capability interfaces for a single
 * adapter object: budget seeding, bounded correlation snapshot/rotation, circuit-breaker
 * probe leasing, and punishment lifecycle management.
 *
 * Individual capability interfaces remain authoritative; this aggregate does NOT include
 * separate opt-in or cross-cutting capabilities such as `E1KeyspaceStoreInterface`,
 * `CircuitBreakerStateCasStoreInterface`, `ScoreReplaceStoreInterface`,
 * `BoundedCorrelationSnapshotFenceStoreInterface`, `OperationalReadOnlyStoreInterface`,
 * `RequestAtomicStoreInterface`, or the admission reservation/permit interfaces, which
 * are checked independently by builder preflight and runtime composition.
 */
interface FullCapabilityStoreInterface extends
    BudgetSeedStoreInterface,
    BoundedCorrelationSnapshotRotationStoreInterface,
    CircuitBreakerProbeStoreInterface,
    PunishmentLifecycleStoreInterface {}
