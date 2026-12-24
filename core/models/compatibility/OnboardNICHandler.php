<?php

/**
 * OnboardNICHandler - Manages onboard NICs from motherboards
 *
 * Handles automatic creation, tracking, and removal of onboard NICs
 * that are integrated into motherboards vs separate component NICs.
 */
class OnboardNICHandler {
    private $pdo;
    private $componentDataService;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        require_once __DIR__ . '/../components/ComponentDataService.php';
        $this->componentDataService = ComponentDataService::getInstance();
    }

    /**
     * Extract and attach onboard NICs when a motherboard is added to a config
     *
     * An onboard NIC is a permanent physical feature of ONE physical board, so
     * its identity is keyed on that board's inventory row id -- NOT on the
     * motherboard spec/model uuid. Keying on the model made every physical
     * board of the same model compete for a single identity
     * ("ONBOARD-{mb8}-{index}"), and since nicinventory.SerialNumber is UNIQUE,
     * the 2nd+ board's INSERT died on a duplicate key that was swallowed here,
     * leaving that server silently without onboard NICs.
     *
     * The parent physical unit is usually a motherboardinventory row, but for a build
     * that came from a server compute platform it is the serverplatforminventory row --
     * the board is inside that box and has no inventory row of its own. Either way the
     * identity is "the ports on THIS physical thing", which is what an onboard NIC is.
     *
     * @param string   $configUuid             Server configuration UUID
     * @param string   $motherboardUuid        Board SPEC uuid (ims-data JSON; for a
     *                                         platform build, the platform-owned board)
     * @param int|null $motherboardInventoryId Row id of the physical unit the board is
     *                                         part of -- motherboardinventory.ID, or
     *                                         serverplatforminventory.ID for a platform
     * @return array Result with count and NIC details
     */
    public function autoAddOnboardNICs($configUuid, $motherboardUuid, $motherboardInventoryId = null) {
        // Load motherboard specifications from JSON (no DB ops, safe before transaction)
        $mbSpecs = $this->getMotherboardSpecs($motherboardUuid);

        if (!$mbSpecs) {
            return ['count' => 0, 'nics' => [], 'message' => 'Motherboard specs not found'];
        }

        if (!isset($mbSpecs['networking']['onboard_nics']) || empty($mbSpecs['networking']['onboard_nics'])) {
            return ['count' => 0, 'nics' => [], 'message' => 'No onboard NICs in motherboard'];
        }

        // Without the physical board's inventory id there is no unit-scoped
        // identity to mint. Virtual/test configs legitimately have no inventory
        // row (ServerBuilder skips locking for them) and must not materialize
        // real nicinventory rows -- they are reported as skipped, not failed.
        if ($motherboardInventoryId === null) {
            return [
                'count' => 0,
                'nics' => [],
                'message' => 'Skipped: no physical motherboard inventory row (virtual config)'
            ];
        }
        $motherboardInventoryId = (int)$motherboardInventoryId;

        $onboardNICs = $mbSpecs['networking']['onboard_nics'];
        $addedNICs = [];

        $ownTransaction = !$this->pdo->inTransaction();
        try {
            if ($ownTransaction) {
                $this->pdo->beginTransaction();
            }

            // Rows for THIS physical board, whatever config (if any) it was last
            // in -- an onboard NIC travels with the board between servers.
            //
            // Keyed on the board spec UUID AS WELL AS the row id (2026-08-25). The parent
            // unit is no longer always a motherboardinventory row: a board that comes
            // inside a server compute platform has its parent in serverplatforminventory,
            // and the two tables have independent auto-increments, so id alone could match
            // a different physical unit in the other table and "re-attach" its ports here.
            // Board spec UUIDs are unique per model and platform-owned boards carry their
            // own, so the pair is unique across both tables. A strict tightening: for a
            // motherboard parent the same rows match as before.
            $checkExistingStmt = $this->pdo->prepare("
                SELECT ID, UUID, SerialNumber, OnboardNICIndex, ServerUUID, Status, Flag FROM nicinventory
                WHERE ParentInventoryID = ?
                AND ParentComponentUUID = ?
                AND SourceType = 'onboard'
            ");
            $checkExistingStmt->execute([$motherboardInventoryId, $motherboardUuid]);

            $existingByIndex = [];
            foreach ($checkExistingStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existingByIndex[(int)$row['OnboardNICIndex']] = $row;
            }

            $mbShort = substr($motherboardUuid, 0, 8);

            foreach ($onboardNICs as $index => $nicSpec) {
                $nicIndex = $index + 1;

                // Identity is per PHYSICAL board: onboard-{mb8}-{inventoryId}-{n}
                $syntheticUuid = "onboard-{$mbShort}-{$motherboardInventoryId}-{$nicIndex}";
                $serialNumber = "ONBOARD-{$mbShort}-{$motherboardInventoryId}-{$nicIndex}";

                // Create descriptive notes
                $notes = sprintf(
                    "Onboard: %s %d-port %s %s",
                    $nicSpec['controller'] ?? 'Unknown Controller',
                    $nicSpec['ports'] ?? 0,
                    $nicSpec['speed'] ?? 'Unknown Speed',
                    $nicSpec['connector'] ?? 'Unknown Connector'
                );

                if (isset($existingByIndex[$nicIndex])) {
                    $existingNIC = $existingByIndex[$nicIndex];

                    // A NIC deliberately disabled by replaceOnboardNIC() (TP-4C:
                    // Status=0, Flag='replaced') stays disabled -- re-adding the
                    // board must not silently resurrect a port the user replaced.
                    if ($existingNIC['Flag'] === 'replaced') {
                        continue;
                    }

                    // Re-attach this board's existing NIC row to the current config
                    if ($existingNIC['ServerUUID'] !== $configUuid || $existingNIC['Status'] != 2) {
                        // F-14 (2026-07-27): status_v2 rides along in the SAME
                        // UPDATE as legacy Status -- the sanctioned pattern for a
                        // caller that already has its own UPDATE (see
                        // StateMachine::applyInventoryTransition's docblock). It was
                        // previously left untouched here, so a re-attached board's
                        // NIC kept a stale status_v2 and inventory_report flagged
                        // "status_v2='available' expects Status=1 but found 2".
                        // 'installed' maps to legacy 2 in StatusMap.
                        $fixNICStmt = $this->pdo->prepare("
                            UPDATE nicinventory
                            SET ServerUUID = ?, Status = 2, status_v2 = 'installed', UpdatedAt = NOW()
                            WHERE UUID = ?
                        ");
                        $fixNICStmt->execute([$configUuid, $existingNIC['UUID']]);
                    }

                    $addedNICs[] = [
                        'uuid' => $existingNIC['UUID'],
                        'source_type' => 'onboard',
                        'parent_motherboard_uuid' => $motherboardUuid,
                        'parent_inventory_id' => $motherboardInventoryId,
                        'onboard_index' => $nicIndex,
                        // F-13: the dual-write mirror needs the physical unit's
                        // identity, not just the synthetic spec uuid.
                        'inventory_table' => 'nicinventory',
                        'inventory_id' => (int)$existingNIC['ID'],
                        'serial_number' => $existingNIC['SerialNumber'],
                        'action' => 're-attached'
                    ];
                    continue;
                }

                // Insert into nicinventory with onboard tracking. No pre-INSERT
                // cleanup DELETE: identity is stable per board now, so there are
                // no orphans of a different shape to clear.
                // F-14: status_v2 is set in the same INSERT as legacy Status=2.
                // Omitting it left freshly-minted onboard rows with status_v2 NULL
                // (nicinventory ID 258 is one such row, minted before this fix).
                $stmt = $this->pdo->prepare("
                    INSERT INTO nicinventory
                    (UUID, SourceType, ParentComponentUUID, ParentInventoryID, OnboardNICIndex, Status, status_v2, ServerUUID, Notes, SerialNumber, Flag, CreatedAt, UpdatedAt)
                    VALUES (?, 'onboard', ?, ?, ?, 2, 'installed', ?, ?, ?, 'Onboard', NOW(), NOW())
                ");

                $stmt->execute([
                    $syntheticUuid,
                    $motherboardUuid,
                    $motherboardInventoryId,
                    $nicIndex,
                    $configUuid,
                    $notes,
                    $serialNumber
                ]);

                $addedNICs[] = array_merge($nicSpec, [
                    'uuid' => $syntheticUuid,
                    'source_type' => 'onboard',
                    'parent_motherboard_uuid' => $motherboardUuid,
                    'parent_inventory_id' => $motherboardInventoryId,
                    'onboard_index' => $nicIndex,
                    // F-13: identity for the dual-write mirror (see re-attach branch).
                    'inventory_table' => 'nicinventory',
                    'inventory_id' => (int)$this->pdo->lastInsertId(),
                    'serial_number' => $serialNumber,
                    'action' => 'created'
                ]);
            }

            // U-D.3a: the nic_config rebuild that stood here is gone with the column.
            // The onboard ports are recorded by the config_components rows the caller
            // writes (AddComponentCommand's onboard loop / server_api's platform
            // install), and ConfigReadRouter answers every read from those.

            if ($ownTransaction) {
                $this->pdo->commit();
            }
            return [
                'count' => count($addedNICs),
                'nics' => $addedNICs,
                'message' => count($addedNICs) . ' onboard NIC(s) attached to configuration'
            ];

        } catch (Exception $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Never swallow silently: a failure here is why onboard NICs went
            // missing unnoticed for months. Callers surface this to the client.
            error_log("Error in autoAddOnboardNICs (config $configUuid, board inventory id $motherboardInventoryId): " . $e->getMessage());
            return [
                'count' => 0,
                'nics' => [],
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Get motherboard specifications from JSON
     *
     * @param string $motherboardUuid
     * @return array|null Motherboard specs or null if not found
     */
    private function getMotherboardSpecs($motherboardUuid) {
        try {
            $mbSpecs = $this->componentDataService->findComponentByUuid('motherboard', $motherboardUuid);
            return $mbSpecs;
        } catch (Exception $e) {
            error_log("Error loading motherboard specs: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Resolve one NIC's frontend-facing specification block by its spec uuid, onboard
     * or not.
     *
     * U-D.3b: extracted from updateNICConfigJSON(), which did exactly this inline while
     * rebuilding the nic_config blob. With that blob retired, the same resolution has to
     * be available to whoever is rendering a NIC -- ServerBuilder::getNetworkConfiguration()
     * -- because config_components stores identity, not specs.
     *
     * Not a new derivation: same source (nicinventory's ParentComponentUUID +
     * OnboardNICIndex, then the board's networking.onboard_nics[]), same
     * filterNICSpecs() key set, so the shape the builder UI reads is unchanged.
     *
     * @param string $nicUuid NIC spec uuid ("onboard-..." for an onboard port)
     * @return array filtered specs; [] when they cannot be resolved
     */
    public function resolveNICSpecs($nicUuid) {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT SourceType, ParentComponentUUID, OnboardNICIndex
                   FROM nicinventory WHERE UUID = ? LIMIT 1"
            );
            $stmt->execute([$nicUuid]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $isOnboard = $row
                ? ($row['SourceType'] ?? null) === 'onboard'
                : strpos((string)$nicUuid, 'onboard-') === 0;

            if ($isOnboard && $row && !empty($row['ParentComponentUUID'])) {
                $specs = $this->getOnboardNICSpecs($row['ParentComponentUUID'], (int)($row['OnboardNICIndex'] ?? 1));
            } elseif ($isOnboard && !$row) {
                // No nicinventory row: a Compatibility Bench build's port, which is a
                // config row only. The board spec is the whole source.
                $specs = $this->getVirtualOnboardNICSpecs($nicUuid);
            } else {
                $specs = $this->getComponentNICSpecs($nicUuid);
            }

            $filtered = $this->filterNICSpecs($specs);
            return (is_array($filtered) && !isset($filtered['error'])) ? $filtered : [];
        } catch (Exception $e) {
            error_log("OnboardNICHandler::resolveNICSpecs($nicUuid): " . $e->getMessage());
            return [];
        }
    }

    /**
     * Specs for an onboard port that has no nicinventory row -- the unit-less
     * "onboard-{mb8}-0-{n}" a Compatibility Bench build records for its board.
     *
     * @param string $nicUuid
     * @return array NIC specifications, or ['error' => ...]
     */
    private function getVirtualOnboardNICSpecs($nicUuid) {
        require_once __DIR__ . '/../config/ResourceCatalog.php';
        if (!method_exists('ResourceCatalog', 'virtualOnboardNicSpec')) {
            return ['error' => 'Onboard NIC specs not found'];
        }

        $spec = ResourceCatalog::virtualOnboardNicSpec((string)$nicUuid);
        return $spec ?? ['error' => 'Onboard NIC specs not found'];
    }

    /**
     * Get onboard NIC specifications from motherboard JSON
     *
     * @param string $motherboardUuid
     * @param int $nicIndex
     * @return array NIC specifications
     */
    private function getOnboardNICSpecs($motherboardUuid, $nicIndex) {
        $mbSpecs = $this->getMotherboardSpecs($motherboardUuid);

        if (!$mbSpecs || !isset($mbSpecs['networking']['onboard_nics'])) {
            return ['error' => 'Motherboard specs not found'];
        }

        $onboardNICs = $mbSpecs['networking']['onboard_nics'];
        $index = $nicIndex - 1; // Convert to 0-based index

        if (!isset($onboardNICs[$index])) {
            return ['error' => 'Onboard NIC index out of range'];
        }

        return $onboardNICs[$index];
    }

    /**
     * Get component NIC specifications from JSON
     *
     * @param string $nicUuid
     * @return array NIC specifications
     */
    private function getComponentNICSpecs($nicUuid) {
        try {
            $nicSpecs = $this->componentDataService->findComponentByUuid('nic', $nicUuid);

            if (!$nicSpecs) {
                return ['error' => 'NIC specs not found in JSON'];
            }

            return $nicSpecs;

        } catch (Exception $e) {
            error_log("Error loading component NIC specs: " . $e->getMessage());
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Filter NIC specs to only include fields needed by the frontend
     */
    private function filterNICSpecs($specs) {
        if (!is_array($specs) || isset($specs['error'])) {
            return $specs;
        }
        $allowedKeys = ['controller', 'model', 'ports', 'port_type', 'speed', 'speeds', 'connector', 'port_groups'];
        return array_intersect_key($specs, array_flip($allowedKeys));
    }

    /**
     * Detach onboard NICs when a motherboard is removed from a configuration
     *
     * An onboard NIC cannot be unplugged from its board, so removing the board
     * from a server does NOT destroy the NIC -- the row is detached
     * (ServerUUID=NULL, Status=available) and re-attaches when that same
     * physical board goes into another server. Deleting the row used to lose
     * the board linkage and any replaced/disabled state along with it, which is
     * the recreate-from-scratch cycle the TP-4C note in replaceOnboardNIC()
     * describes.
     *
     * @param string $motherboardUuid Motherboard SPEC uuid
     * @param string $configUuid
     * @return array Result with count of detached NICs
     */
    public function removeOnboardNICs($motherboardUuid, $configUuid) {
        try {
            // Get the onboard rows before detaching. ID/SerialNumber are needed by
            // the caller's dual-write mirror (F-13); UUID alone cannot identify the
            // physical unit's config_components row.
            $stmt = $this->pdo->prepare("
                SELECT ID, UUID, SerialNumber FROM nicinventory
                WHERE ParentComponentUUID = ? AND SourceType = 'onboard' AND ServerUUID = ?
            ");
            $stmt->execute([$motherboardUuid, $configUuid]);
            $detachedRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $onboardNICs = array_column($detachedRows, 'UUID');

            // Detach from this config. A row disabled by replaceOnboardNIC()
            // (Flag='replaced') keeps its Status=0 -- it leaves the server, but
            // it does not become an available port again.
            // F-14: status_v2 mirrors the legacy Status CASE exactly, in the same
            // UPDATE. Without it a detached NIC kept status_v2='installed' while
            // Status went to 1, which is what inventory_report flagged on
            // nicinventory IDs 233 and 257.
            $stmt = $this->pdo->prepare("
                UPDATE nicinventory
                SET ServerUUID = NULL,
                    Status = CASE WHEN Flag = 'replaced' THEN Status ELSE 1 END,
                    status_v2 = CASE WHEN Flag = 'replaced' THEN status_v2 ELSE 'available' END,
                    UpdatedAt = NOW()
                WHERE ParentComponentUUID = ? AND SourceType = 'onboard' AND ServerUUID = ?
            ");
            $stmt->execute([$motherboardUuid, $configUuid]);
            $detachedCount = $stmt->rowCount();

            // U-D.3a: nothing to rebuild -- the detach is recorded by tombstoning the
            // rows, which RemoveComponentCommand does around this call.

            return [
                'success' => true,
                'detached_count' => $detachedCount,
                'detached_uuids' => $onboardNICs,
                // F-13: per-unit identity for the caller's dual-write mirror.
                'detached_rows' => $detachedRows,
                'message' => $detachedCount . ' onboard NIC(s) detached from configuration'
            ];

        } catch (Exception $e) {
            error_log("Error in removeOnboardNICs: " . $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
}
