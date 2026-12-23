<?php

require_once __DIR__ . '/BaseCommand.php';
require_once __DIR__ . '/../config/ConfigComponentRepository.php';
require_once __DIR__ . '/../validation/Trigger.php';
require_once __DIR__ . '/../server/ServerBuilder.php';

/**
 * RemoveComponentCommand — the command-layer strangler over
 * ServerBuilder::removeComponent() (was 986-1094+), with genuine cascade
 * support DependencyBlockedRemovalRule (U-R.8) now enforces uniformly
 * instead of legacy's one hard-coded nic->sfp special case.
 *
 * buildTarget() finds the live row (by type+spec_uuid, narrowed by serial
 * when given) and calls TargetStateBuilder::withRemove($current, $id, $cascade).
 * Without cascade, dependency.blocked_removal (U-R.8) blocks via its
 * dangling-parent_id / structural-orphan mechanisms exactly as documented in
 * that rule's own docblock. With cascade, the builder already removed the
 * parent_id subtree before evaluate() runs, so the rule passes for that
 * mechanism (by design) and every OTHER rule evaluates the post-cascade
 * state, per the pack: "the CASCADED state is what all other rules evaluate."
 *
 * apply() tombstones the target row (+ its full parent_id/resource closure
 * when cascade=true, computed via TargetStateBuilder::dependentsOf() against
 * the PRE-removal state so the closure sees the rows that are about to
 * disappear), mirrors each removed row to the legacy JSON columns via
 * ServerBuilder::updateServerConfigurationTable('remove') as a library call,
 * transitions each removed unit's inventory installed(2)->available(1) via
 * updateComponentStatusAndServerUuid(), then recalculates the chassis/storage
 * form-factor lock once for the whole operation.
 *
 * Unit release is FAIL-CLOSED (port of legacy removeComponent()'s 2026-07-21
 * hardening): when a row carries no serial (motherboard/chassis/hbacard live
 * in scalar UUID columns that never stored one), the serial is resolved from
 * the inventory row whose ServerUUID binds it to this config — the
 * authoritative record of which physical unit is installed here. Zero bound
 * units is a stale config entry (F-1 class): nothing to release, the removal
 * is exactly the cleanup needed, so it proceeds. A release that still fails
 * (updateComponentStatusAndServerUuid() returns false, e.g. its ambiguity
 * refusal) throws CommandFailed so the whole command rolls back — leaving the
 * component in the config is recoverable, silently leaking a physical unit
 * (tombstoned config row, inventory still Status=2 with a stale ServerUUID)
 * is not. That leak was observed live 2026-07-21 (motherboardinventory #45)
 * on the legacy path; this keeps the command layer from reintroducing it.
 *
 * Storage-path recompute: NONE needed here (per the pack) -- storage
 * connection paths are derived post-U-R.5 from resource/consumer data, not
 * stored state this command would need to invalidate.
 */
final class RemoveComponentCommand extends BaseCommand
{
    /** @var string */
    private $componentType;
    /** @var string */
    private $componentUuid;
    /** @var string|null */
    private $serialNumber;
    /** @var bool */
    private $cascade;
    /**
     * @var int|null names the exact inventory unit to remove. A serial cannot pick
     * between several serial-less units of one model -- with no serial the loop in
     * buildTarget() takes the FIRST row of the model, which may be a serialised unit
     * the caller never meant to touch.
     */
    private $inventoryId;
    /** @var array|null the live row being removed, resolved by buildTarget() */
    private $targetRow;
    /** @var array[] pre-removal dependents (cascade subtree), resolved by buildTarget() */
    private $cascadeRows = [];
    /**
     * @var bool refuse, rather than take the first match, when neither an
     * inventory id nor a serial is given and more than one installed unit of the
     * model matches. Set by Request actions (decided 2026-12-18): the person who
     * raised the request must say which unit, because freeing the wrong one
     * leaves inventory saying a unit is on the shelf while it is in the server.
     */
    private $refuseAmbiguous;
    /** @var bool the named unit goes to Failed instead of back to stock; cascaded parts always go back to stock */
    private $failed;
    /** @var string why it was removed, for the log */
    private $why;

    public function __construct(PDO $pdo, string $configUuid, string $componentType, string $componentUuid, ?string $serialNumber = null, bool $cascade = false, $actor = 0, ?int $expectedRevision = null, ?int $inventoryId = null, bool $refuseAmbiguous = false, bool $failed = false, string $why = '')
    {
        parent::__construct($pdo, $configUuid, $actor, $expectedRevision);
        $this->componentType = $componentType;
        $this->componentUuid = $componentUuid;
        $this->serialNumber = $serialNumber;
        $this->cascade = $cascade;
        $this->inventoryId = $inventoryId;
        $this->refuseAmbiguous = $refuseAmbiguous;
        $this->failed = $failed;
        $this->why = $why;
    }

    protected function trigger(): string
    {
        return Trigger::REMOVE;
    }

    /**
     * Rows removed BECAUSE of the cascade (the parent_id/resource closure),
     * excluding the target row itself. Valid after execute()/dryRun() has run
     * buildTarget(); empty when cascade=false. Lets the API adapter tell the
     * caller what else the cascade took — the target alone is otherwise the
     * only thing the response names.
     *
     * @return array[] each ['component_type'=>…, 'spec_uuid'=>…, 'serial_number'=>…]
     */
    public function cascadeRemovedRows(): array
    {
        return array_map(function ($row) {
            return [
                'component_type' => $row['component_type'],
                'spec_uuid' => $row['spec_uuid'],
                'serial_number' => $row['serial_number'],
            ];
        }, $this->cascadeRows);
    }

    /** The stock unit execute() took out, or null for a build that holds no units. */
    public function removedUnit(): ?array
    {
        return empty($this->targetRow['inventory_id']) ? null : [
            'inventory_id' => (int)$this->targetRow['inventory_id'],
            'serial_number' => $this->targetRow['serial_number'],
        ];
    }

    protected function buildTarget(TargetState $current, array $lockedRow): TargetState
    {
        $this->targetRow = null;
        $matches = 0;
        $platformOwned = false;
        foreach ($current->byType($this->componentType) as $row) {
            if ($row['spec_uuid'] !== $this->componentUuid) {
                continue;
            }
            if ($this->inventoryId === null && $this->serialNumber !== null && !$this->rowHasSerial($row, $this->serialNumber)) {
                continue;
            }
            if ($this->inventoryId !== null
                && (!isset($row['inventory_id']) || (int)$row['inventory_id'] !== $this->inventoryId)) {
                continue;
            }
            // A row backed by serverplatforminventory is not a unit that was added to
            // this build -- it is part of the compute platform box (its board, its
            // chassis, an embedded controller), removable only by removing the platform,
            // which the API guard already refuses. It matters here because a build may
            // hold BOTH the box's embedded card and a separately stocked one of the same
            // model: a serial-less removal must resolve to the stocked one. Releasing
            // the other could not work anyway -- the release looks the unit up in
            // {type}inventory, where the platform box has no row.
            if (($row['inventory_table'] ?? null) === 'serverplatforminventory') {
                $platformOwned = true;
                continue;
            }
            $matches++;
            if ($this->targetRow === null) {
                $this->targetRow = $row;
            }
            if (!$this->refuseAmbiguous) {
                break;
            }
        }
        if ($this->refuseAmbiguous && $matches > 1
            && $this->inventoryId === null && $this->serialNumber === null) {
            throw new CommandFailed(
                'ambiguous_unit',
                "This server has $matches installed {$this->componentType} units of this model and the request "
                . "does not say which one to remove. Pick the exact unit; a request already raised without one has to be rejected and raised again.",
                409
            );
        }
        if ($this->targetRow === null && $platformOwned) {
            throw new CommandFailed(
                'platform_owned',
                "This {$this->componentType} is part of the server's compute platform and cannot be removed on its own. "
                . 'Remove the compute platform instead.',
                409
            );
        }
        if ($this->targetRow === null) {
            $serialInfo = $this->serialNumber ? " with SerialNumber '{$this->serialNumber}'" : '';
            if ($this->inventoryId !== null) {
                $serialInfo .= " with inventory ID {$this->inventoryId}";
            }
            throw new CommandFailed('component_not_found', "Component not found in configuration$serialInfo", 404);
        }

        $this->cascadeRows = $this->cascade
            ? TargetStateBuilder::dependentsOf($current, $this->targetRow['id'])
            : [];

        $target = TargetStateBuilder::withRemove($current, $this->targetRow['id'], $this->cascade);

        // An onboard port is not a separable dependent, -- it IS the board. apply()
        // below hands the whole set to OnboardNICHandler::removeOnboardNICs(), so by
        // the time this removal lands those rows are gone too; leaving them in the
        // target state would only make dependency.blocked_removal (U-R.8) refuse the
        // board on account of the very ports the removal takes with it. They are
        // deliberately NOT recorded as cascadeRows: nothing extra was removed to
        // report, and apply()'s detach already owns their tombstones.
        //
        // Matched by the synthetic "onboard-" spec_uuid prefix rather than by
        // parent_id, because rows written before parentage was resolvable carry a
        // NULL parent and would otherwise survive into mechanism 2 as structural
        // orphans. A config holds at most one motherboard (system.singleton), so
        // every live onboard port in it belongs to the board being removed.
        if ($this->targetRow['component_type'] === 'motherboard') {
            foreach ($current->byType('nic') as $nicRow) {
                if (strpos((string)$nicRow['spec_uuid'], 'onboard-') === 0) {
                    $target = TargetStateBuilder::withRemove($target, $nicRow['id'], false);
                }
            }
        }

        return $target;
    }

    protected function apply(PDO $pdo, TargetState $target): void
    {
        $repo = new ConfigComponentRepository($pdo);
        $sb = new ServerBuilder($pdo);

        $rowsToRemove = array_merge([$this->targetRow], $this->cascadeRows);
        foreach ($rowsToRemove as $i => $row) {
            recordServerPart($pdo, $this->actor, 'Component removed', $this->configUuid, $row,
                $i > 0 ? 'Removed with the part it was attached to' : ServerBuilder::releaseNote($this->failed, $this->why));

            if (is_int($row['id']) && $row['id'] > 0) {
                // only rows-path rows (positive real ids) have a config_components
                // row to tombstone -- json-fallback rows use negative synthetic ids
                // (TargetStateBuilder's own convention) and exist only in the
                // legacy JSON columns, which the library call below still updates.
                // tombstone() bumps revision+event internally (INV-6).
                $repo->tombstone($row['id'], $this->actor);
            } else {
                // No rows-path row to tombstone (pre-backfill / json-fallback-only
                // config) -- still bump revision+event ourselves so this mutation
                // is never invisible to INV-6's mechanical check.
                $repo->bumpRevision($this->configUuid, 'remove', [
                    'component_type' => $row['component_type'],
                ], $this->actor);
            }

            // Address the JSON entry by the PHYSICAL unit, not the model: the row
            // being tombstoned already names it, and without it
            // removeOneComponentEntry() matches on the model UUID alone (the same gap
            // the add side had). Entries written before the add-side fix carry no
            // inventory_id, and componentEntryMatches() only compares it when BOTH
            // sides have one -- so those still fall back to serial/model and stay
            // removable.
            $sb->updateServerConfigurationTable(
                $this->configUuid, $row['component_type'], $row['spec_uuid'], 1, 'remove', $row['serial_number'],
                ['inventory_id' => isset($row['inventory_id']) && $row['inventory_id'] !== null
                    ? (int)$row['inventory_id']
                    : null]
            );

            if ($row['inventory_table'] !== null) {
                $serial = $row['serial_number'];
                $releasable = true;
                // config_components is keyed on the physical unit, so when it carries an
                // inventory_id that is the exact row to release -- no serial needed, which
                // is what makes serial-less stock (SerialNumber NULL) releasable at all.
                $unitId = isset($row['inventory_id']) && $row['inventory_id'] !== null
                    ? (int)$row['inventory_id']
                    : null;
                if ($serial === null && $unitId === null) {
                    // Serial-less row (scalar-column types): resolve the physical
                    // unit from its ServerUUID binding — see class docblock.
                    $unitStmt = $pdo->prepare(
                        "SELECT ID, SerialNumber FROM `{$row['inventory_table']}` WHERE UUID = ? AND ServerUUID = ?"
                    );
                    $unitStmt->execute([$row['spec_uuid'], $this->configUuid]);
                    $boundUnits = $unitStmt->fetchAll(PDO::FETCH_ASSOC);
                    if (count($boundUnits) === 1) {
                        $serial = $boundUnits[0]['SerialNumber'];
                        $unitId = (int)$boundUnits[0]['ID'];
                    } elseif (count($boundUnits) === 0) {
                        // Stale config entry — no unit bound, nothing to release.
                        $releasable = false;
                        error_log(
                            "Removed {$row['component_type']} {$row['spec_uuid']} from config {$this->configUuid} "
                            . "with no inventory row bound to it (stale config entry — nothing to release)"
                        );
                    }
                    // >1 bound units with no serial: leave $serial null so the
                    // release below hits the ambiguity refusal and this command
                    // fails closed instead of guessing a unit.
                } elseif ($unitId !== null) {
                    // A row whose unit was deleted by hand has nothing to give back. Without
                    // this it could never be taken out of the build.
                    $unitStmt = $pdo->prepare("SELECT 1 FROM `{$row['inventory_table']}` WHERE ID = ?");
                    $unitStmt->execute([$unitId]);
                    if ($unitStmt->fetchColumn() === false) {
                        $releasable = false;
                        error_log("Removed {$row['component_type']} from config {$this->configUuid}: "
                            . "stock record {$row['inventory_table']}#$unitId does not exist, nothing to release");
                    }
                }

                if ($releasable) {
                    $released = $sb->updateComponentStatusAndServerUuid(
                        $row['component_type'], $row['spec_uuid'], $this->failed && $i === 0 ? 0 : 1, null, 'Removed via command layer (U-C.3)', null, null, $serial, $unitId, $this->configUuid
                    );
                    if (!$released) {
                        throw new CommandFailed(
                            'unit_release_failed',
                            "Could not identify which physical {$row['component_type']} unit to release from this server. "
                            . 'Nothing was removed.',
                            409
                        );
                    }
                }
            }
        }

        // Removing a motherboard must take its onboard NICs with it.
        //
        // The legacy path has always done this (ServerBuilder::removeComponent(), the
        // A-E6 hardening); the command layer never did, and production runs
        // COMMAND_LAYER_ENABLED=enforce. The rows-side cascade alone was not enough:
        // an onboard port lives in the nic_config JSON blob as a synthetic
        // "onboard-<board>-<unit>-<n>" entry, and nothing here rewrote that blob. The
        // entry outlived its board with a dangling parent_motherboard_uuid, and
        // server-delete-config counted it forever -- refusing to delete a server whose
        // network view correctly reported zero NICs, with no way back.
        //
        // Fail-closed like the legacy path: a failed detach aborts the command rather
        // than logging and carrying on, because leaving the board removed and its ports
        // stranded is the exact state this repairs.
        if (($this->targetRow['component_type'] ?? null) === 'motherboard') {
            require_once __DIR__ . '/../compatibility/OnboardNICHandler.php';
            require_once __DIR__ . '/../config/ConfigComponentWriter.php';

            $detach = (new OnboardNICHandler($pdo))
                ->removeOnboardNICs($this->targetRow['spec_uuid'], $this->configUuid);

            if (empty($detach['success'])) {
                throw new CommandFailed(
                    'onboard_nic_detach_failed',
                    "Could not detach this motherboard's onboard NICs. Nothing was removed.",
                    500
                );
            }

            // Keep the rows store in step with the JSON the handler just rewrote (F-13
            // does the same thing on the legacy path's add side).
            foreach ($detach['detached_rows'] ?? [] as $detached) {
                ConfigComponentWriter::afterLegacyRemove(
                    $pdo,
                    $this->configUuid,
                    'nic',
                    $detached['UUID'],
                    $detached['SerialNumber'] ?? null,
                    $this->actor
                );
            }

            // A bench build's board carries its onboard ports as rows with NO inventory
            // identity (ConfigComponentWriter::attachVirtualOnboardNics), so the detach
            // above -- which walks nicinventory -- never saw them and they would outlive
            // the board. inventory_id NULL is what tells them apart: every port of a real
            // board is backed by a nicinventory row and carries its id.
            foreach ($repo->liveRows($this->configUuid) as $live) {
                if (($live['component_type'] ?? null) === 'nic'
                    && ($live['inventory_id'] ?? null) === null
                    && strpos((string)($live['spec_uuid'] ?? ''), 'onboard-') === 0
                ) {
                    $repo->tombstone((int)$live['id'], $this->actor);
                }
            }
        }

        $sb->recalculateFormFactorLock($this->configUuid);

        // Chassis gone -> a racked server falls back to the 1U default. Shrinking
        // never collides, so there is nothing to refuse here.
        if (($row['component_type'] ?? null) === 'chassis') {
            require_once __DIR__ . '/../rack/RackPlacement.php';
            RackPlacement::syncHeightFromChassis($pdo, $this->configUuid);
        }
    }
}
