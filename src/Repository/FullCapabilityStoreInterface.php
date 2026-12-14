<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository;

/**
 * Aggregate storage contract composing four advanced store capabilities:
 * `BudgetSeedStoreInterface`, `BoundedCorrelationSnapshotRotationStoreInterface`,
 * `CircuitBreakerProbeStoreInterface`, and `PunishmentLifecycleStoreInterface`
 * (which transitively includes `HardBlockCycleStoreInterface`).
 *
 * The individual capability interfaces remain authoritative; this interface only
 * composes those four for a single adapter object and adds no storage operations.
 * Implementing this aggregate alone does not satisfy the complete Production
 * Default composition graph: `RateLimiterBuilder::build()` and
 * `buildOperationalReader()` also check separate additive capabilities outside
 * this aggregate (such as `E1KeyspaceStoreInterface`,
 * `SnapshotFencedScoreStoreInterface`, `CircuitBreakerStateCasStoreInterface`,
 * `ScoreReplaceStoreInterface`, `OperationalReadOnlyStoreInterface`, and—for
 * opted admission policies—`AdmissionReservationStoreInterface`,
 * `AtomicAdmissionPermitStoreInterface`, and conditionally
 * `SharedAdmissionConfigStoreInterface`).
 */
interface FullCapabilityStoreInterface extends
    BudgetSeedStoreInterface,
    BoundedCorrelationSnapshotRotationStoreInterface,
    CircuitBreakerProbeStoreInterface,
    PunishmentLifecycleStoreInterface {}
