<?php

require_once __DIR__ . '/BaseCommand.php';
require_once __DIR__ . '/../config/ConfigComponentRepository.php';
require_once __DIR__ . '/../validation/SlotPlanner.php';
require_once __DIR__ . '/../validation/Trigger.php';
require_once __DIR__ . '/../server/ServerBuilder.php';
require_once __DIR__ . '/../shared/DataExtractionUtilities.php';
require_once __DIR__ . '/../location/LocationResolver.php';

/**
 * ReplaceComponentCommand — a NEW capability (RULE_MAP.md: no legacy
 * counterpart, so shadow parity is zero-diffs by construction; this unit
 * ships the command + tests only, reachable from no API action yet — U-A.2
 * exposes it). Composes AddComponentCommand's/RemoveComponentCommand's own
 * apply() helpers (same library calls) rather than duplicating them.
 *
 * buildTarget() produces ONE resulting TargetState — old absent, new present,
 * children re-anchored — in a single pass, so RP-1's "intermediate state a
 * rule could observe" never exists (matches the pack's "single tx, single
 * verdict" requirement) and the SAME state both evaluate() and apply() work
 * from:
 *   1. remove old (cascade=false -- a replace is not a cascade-remove)
 *   2. add new (slot inheritance: reuse old's own slot_ref when SlotPlanner
 *      confirms the new spec's width still fits that exact slot -- it just
 *      became free in step 1's TargetState, so this is a plain width check,
 *      not new planner logic; otherwise fall back to a fresh SlotPlanner::plan())
 *   3. re-anchor: any row whose parent_id pointed at old's row id is
 *      rewritten to new's (synthetic, pre-apply) row id -- e.g. a NIC's SFPs
 *      survive a NIC A->B replace instead of becoming dependency.blocked_removal
 *      dependents.
 *
 * A board A->B replace that is itself incompatible blocks with the OLD board
 * still in place (evaluate() runs against the single post-replace state
 * before apply() ever touches the DB) -- the audit's "stranding" scenario
 * (remove-then-blocked-add leaving a config boardless) is structurally
 * impossible here, since remove+add is one state, one verdict, one commit.
 */
final class ReplaceComponentCommand extends BaseCommand
{
    /** @var string */
    private $componentType;
    /** @var string */
    private $oldComponentUuid;
    /** @var string|null */
    private $oldSerialNumber;
    /** @var int|null the exact inventory row coming out, when the caller knows it */
    private $oldInventoryId;
    /** @var string */
    private $newComponentUuid;
    /** @var array */
    private $options;

    /** @var array|null resolved by buildTarget() */
    private $oldRow;
    /** @var array|null resolved by buildTarget() */
    private $newInventoryRow;
    /** @var int|string|null the synthetic id buildTarget() assigned the new row */
    private $newRowId;
    /** @var string|null */
    private $newSlotRef;
    /** @var int|string|null the parent row buildReplacedTarget() validated, e.g. the card an SFP sits in */
    private $newParentId;
    /** @var string[] cards in the old riser, card row id => their slot in the new one, without its row id */
    private $movedCards = [];
    /** @var bool the config is a sandbox/what-if build that must reserve no stock */
    private $isVirtual = false;
    /**
     * @var bool refuse, rather than take the first match, when neither an old
     * inventory id nor an old serial is given and more than one installed unit
     * of the model matches. Set by Request actions (decided 2026-12-18).
     */
    private $refuseAmbiguous;

    public function __construct(PDO $pdo, string $configUuid, string $componentType, string $oldComponentUuid, ?string $oldSerialNumber, string $newComponentUuid, array $options = [], $actor = 0, ?int $expectedRevision = null, ?int $oldInventoryId = null, bool $refuseAmbiguous = false)
    {
        parent::__construct($pdo, $configUuid, $actor, $expectedRevision);
        $this->componentType = $componentType;
        $this->oldComponentUuid = $oldComponentUuid;
        $this->oldSerialNumber = $oldSerialNumber;
        $this->newComponentUuid = $newComponentUuid;
        $this->options = $options;
        $this->oldInventoryId = $oldInventoryId;
        $this->refuseAmbiguous = $refuseAmbiguous;
    }

    protected function trigger(): string
    {
        return Trigger::REPLACE;
    }

    protected function buildTarget(TargetState $current, array $lockedRow): TargetState
    {
        $candidates = $current->byType($this->componentType);

        // WHICH unit is coming out. spec_uuid names a MODEL, so on a build with
        // four identical DIMMs and no serial numbers it names all four equally,
        // and the first match wins arbitrarily. inventory_id is the only thing
        // that separates them, so it is preferred where the caller supplied it
        // AND the state actually carries ids.
        //
        // THAT SECOND CONDITION IS NOT DEFENSIVE PADDING. TargetStateBuilder's
        // JSON-fallback path sets inventory_id to NULL on every row (the legacy
        // columns have nowhere to keep it), so a config still being read from
        // JSON would match nothing and a replace that works today would start
        // failing 404. Falling back to the model+serial match there keeps that
        // case byte-identical to its previous behaviour; the id only ever makes
        // the choice MORE precise, never less possible.
        $byId = null;
        if ($this->oldInventoryId !== null) {
            $stateHasIds = false;
            foreach ($candidates as $row) {
                if (($row['inventory_id'] ?? null) !== null) {
                    $stateHasIds = true;
                    break;
                }
            }
            if ($stateHasIds) {
                $byId = $this->oldInventoryId;
            }
        }

        $this->oldRow = null;
        $platformOwned = false;
        $matches = 0;
        foreach ($candidates as $row) {
            // The model is checked in BOTH modes. An inventory_id paired with the
            // wrong old_component_uuid is a malformed request, and honouring the
            // id alone would quietly remove a part nobody named.
            if ($row['spec_uuid'] !== $this->oldComponentUuid) {
                continue;
            }
            if ($byId !== null) {
                if ((int)($row['inventory_id'] ?? 0) !== $byId) {
                    continue;
                }
            } elseif ($this->oldSerialNumber !== null && !$this->rowHasSerial($row, $this->oldSerialNumber)) {
                continue;
            }
            // Part of the compute platform box, not a unit of its own. Its inventory_id is a
            // serverplatforminventory ID; released as this type's it would free whatever
            // unrelated unit has the same number. RemoveComponentCommand skips it as well.
            if (($row['inventory_table'] ?? null) === 'serverplatforminventory') {
                $platformOwned = true;
                continue;
            }
            $matches++;
            if ($this->oldRow === null) {
                $this->oldRow = $row;
            }
            if (!$this->refuseAmbiguous) {
                break;
            }
        }
        if ($this->refuseAmbiguous && $matches > 1 && $byId === null && $this->oldSerialNumber === null) {
            throw new CommandFailed(
                'ambiguous_unit',
                "This server has $matches installed {$this->componentType} units of this model and the request "
                . "does not say which one to take out. Pick the exact unit; a request already raised without one has to be rejected and raised again.",
                409
            );
        }
        if ($this->oldRow === null && $platformOwned) {
            throw new CommandFailed(
                'platform_owned',
                "This {$this->componentType} is part of the server's compute platform and cannot be replaced on its own. "
                . 'Change the compute platform instead.',
                409
            );
        }
        if ($this->oldRow === null) {
            if ($byId !== null) {
                $which = " (inventory row #{$byId})";
            } else {
                $which = $this->oldSerialNumber ? " with SerialNumber '{$this->oldSerialNumber}'" : '';
            }
            throw new CommandFailed('component_not_found', "Component to replace not found in configuration$which", 404);
        }

        // A virtual (sandbox) config reserves nothing, so there is no unit to claim
        // for the incoming part and none to release for the outgoing one. Same guard,
        // and the same reason, as AddComponentCommand::resolveVirtualComponent():
        // without it a what-if swap claims real stock and, because uq_inventory_once
        // is keyed on the physical unit, MOVES the incoming part out of whatever real
        // server was holding it.
        $this->isVirtual = !empty($lockedRow['is_virtual']);
        if ($this->isVirtual) {
            require_once __DIR__ . '/../components/ComponentDataService.php';
            if (!ComponentDataService::getInstance()->validateComponentUuid($this->componentType, $this->newComponentUuid)) {
                throw new CommandFailed(
                    'component_not_found',
                    "Component {$this->newComponentUuid} is not a known {$this->componentType} specification",
                    404
                );
            }
            $this->newInventoryRow = null;
            return $this->buildReplacedTarget($current);
        }

        $this->newInventoryRow = $this->lockAndCheckComponent();
        if ($this->newInventoryRow === null) {
            // 'inventory_component_not_found' — the REPLACEMENT has no unit in
            // stock, which a request can fix by raising an
            // inventory.component.add prerequisite. The miss above (the part
            // being taken OUT is not in this configuration) keeps
            // 'component_not_found': no amount of stock makes that true.
            throw new CommandFailed('inventory_component_not_found', "Replacement component {$this->newComponentUuid} not found in inventory", 404);
        }
        // Finding A (verify record 2026-07-12): legacy's post-lock availability
        // gate, ported into BaseCommand. The U-A.2
        // quantity>1 add loop inherits this via AddComponentCommand.
        $this->assertInventoryAvailability($this->newInventoryRow['data'], $lockedRow);
        $this->assertIncomingNotAlreadyPlaced();
        // The part going IN has to be here. The one coming out is leaving, and is
        // physically in this server whatever its row says. [F-07]
        $this->assertUnitAtServerLocation(
            (string)$this->newInventoryRow['table'],
            (int)$this->newInventoryRow['data']['ID'],
            $lockedRow
        );

        return $this->buildReplacedTarget($current);
    }

    /**
     * The post-swap TargetState. Split out of buildTarget() so the virtual path,
     * which locks no inventory row, reaches exactly the same state construction —
     * the only difference being that $this->newInventoryRow is null, so the new row
     * carries inventory_table/inventory_id NULL.
     */
    private function buildReplacedTarget(TargetState $current): TargetState
    {
        // The ports are part of the board. A swap would leave the old board's behind and
        // attach none for the new one; removing and adding handle them.
        foreach ($this->componentType === 'motherboard' ? $current->byType('nic') : [] as $nic) {
            if (strpos((string)$nic['spec_uuid'], 'onboard-') === 0) {
                throw new CommandFailed(
                    'board_has_ports',
                    'This system board has built-in network ports, so it cannot be swapped in one step. '
                    . 'Remove it, then add the new board.',
                    409
                );
            }
        }

        $withoutOld = TargetStateBuilder::withRemove($current, $this->oldRow['id'], false);

        // risercard added 2026-09-01: it was missing here and in
        // AddComponentCommand, so every riser was persisted with slot_ref NULL and a
        // board with one riser bay accepted unlimited risers.
        $this->newSlotRef = null;
        if ($this->componentType === 'sfp') {
            $portIndex = isset($this->options['port_index']) ? (int)$this->options['port_index'] : 0;
            $this->newSlotRef = $portIndex > 0
                ? 'port_' . $portIndex
                : ($this->oldRow['slot_ref'] ?? null);
        } elseif (in_array($this->componentType, ['nic', 'pciecard', 'hbacard', 'risercard'], true)
            && strpos($this->newComponentUuid, 'onboard-') !== 0
        ) {
            $this->newSlotRef = $this->planSlot($withoutOld);
        }

        $parentId = null;
        if ($this->componentType === 'sfp' && !empty($this->options['parent_nic_uuid'])) {
            foreach (array_merge($withoutOld->byType('nic'), $withoutOld->byType('hbacard')) as $nic) {
                if ($nic['spec_uuid'] !== $this->options['parent_nic_uuid']) {
                    continue;
                }
                // Two cards of this model: stay in the one the old module was in.
                if ($parentId === null || $nic['id'] === $this->oldRow['parent_id']) {
                    $parentId = $nic['id'];
                }
            }
        } elseif ($this->oldRow['parent_id'] !== null) {
            // preserve the old row's own parent link by default (e.g. replacing
            // an sfp itself keeps it under the same nic) unless the caller gave
            // an explicit new parent above.
            $parentId = $withoutOld->find($this->oldRow['parent_id']) !== null ? $this->oldRow['parent_id'] : null;
        }
        $this->newParentId = $parentId;

        $newRow = [
            'component_type' => $this->componentType,
            'spec_uuid' => $this->newComponentUuid,
            'inventory_table' => $this->newInventoryRow['table'] ?? null,
            'inventory_id' => isset($this->newInventoryRow['data']['ID'])
                ? (int)$this->newInventoryRow['data']['ID']
                : null,
            'serial_number' => $this->newInventoryRow['data']['SerialNumber'] ?? null,
            'parent_id' => $parentId,
            'slot_ref' => $this->newSlotRef,
        ];
        $replaced = TargetStateBuilder::withAdd($withoutOld, $newRow);

        $replacedComponents = $replaced->components();
        $addedRow = end($replacedComponents);
        $this->newRowId = $addedRow['id'];

        // Re-anchor: any live row whose parent_id pointed at the OLD row now
        // points at the NEW row instead of going dangling (which would
        // otherwise trip dependency.blocked_removal, U-R.8, for every replace
        // that has children -- exactly the case this unit exists to handle).
        $reanchored = array_map(function ($c) {
            if ($c['parent_id'] === $this->oldRow['id']) {
                $c['parent_id'] = $this->newRowId;
            }
            return $c;
        }, $replaced->components());

        if ($this->componentType === 'risercard') {
            $reanchored = $this->moveCards($withoutOld, $reanchored);
        }

        // Naming the new part lets rules warn, not refuse, about other parts. Only faults the
        // build already had earn that: one the swap causes (a card with fewer ports, a
        // controller that cannot reach the drives) still refuses it.
        $target = new TargetState($reanchored);
        $added = array_diff_key(self::faults($target), self::faults($current));
        return $added ? $target : new TargetState($reanchored, null, $this->newRowId);
    }

    /** What refuses a swap in this state, keyed so that two states can be compared. */
    private static function faults(TargetState $state): array
    {
        $faults = [];
        foreach ((new ValidationEngine())->evaluate($state, Trigger::REPLACE)->failures() as $r) {
            if ($r->severity() === Severity::ERROR) {
                $faults[$r->ruleId() . '|' . $r->message() . '|' . json_encode($r->details())] = true;
            }
        }
        return $faults;
    }

    /**
     * Cards seated in the riser being replaced go to the same slot of the new one. Slot names
     * carry the riser's row id, so without this they would sit in a slot nothing provides.
     *
     * @param array[] $components the state's rows, old riser out and new one in
     * @return array[] the same rows, with the cards re-seated
     * @throws CommandFailed when the new riser has no such slot, or one too narrow for the card
     */
    private function moveCards(TargetState $withoutOld, array $components): array
    {
        $number = function ($slotRef) { return preg_match('/_pcie_(\d+)_/', (string)$slotRef, $m) ? (int)$m[1] : 0; };
        $oldSlots = array_flip(array_filter(array_column($withoutOld->removedProvision(), 'slot_ref')));
        $cards = [];
        foreach ($components as $i => $c) {
            if ($c['slot_ref'] !== null && isset($oldSlots[$c['slot_ref']])) {
                $cards[$i] = $number($c['slot_ref']);
                $components[$i]['slot_ref'] = null;
            }
        }
        $this->movedCards = [];
        if (!$cards) {
            return $components;
        }

        $state = new TargetState($components);
        $newSlots = [];
        foreach ($state->byResource('pcie_slot') as $slot) {
            if ($slot['owner_component_id'] === $this->newRowId) {
                $newSlots[$number($slot['slot_ref'])] = $slot['slot_ref'];
            }
        }
        foreach ($cards as $i => $position) {
            $spec = self::cardSpec($components[$i]['component_type'], $components[$i]['spec_uuid']);
            $width = is_array($spec) ? SlotPlanner::extractCardWidth($spec) : null;
            $slotRef = $newSlots[$position] ?? null;
            if ($slotRef === null
                || ($width !== null && !SlotPlanner::plan($state, 'pcie_slot', $width, $slotRef)['ok'])) {
                throw new CommandFailed(
                    'riser_slot_mismatch',
                    "The card in slot $position of this riser" . (is_array($spec) && !empty($spec['model']) ? " ({$spec['model']})" : '')
                    . ' does not fit slot ' . $position . ' of the new riser. Remove the card first, then replace the riser.',
                    409
                );
            }
            $components[$i]['slot_ref'] = $slotRef;
            $this->movedCards[$components[$i]['id']] = strstr($slotRef, '_pcie_');
        }
        return $components;
    }

    protected function apply(PDO $pdo, TargetState $target): void
    {
        $repo = new ConfigComponentRepository($pdo);
        $sb = new ServerBuilder($pdo);

        $oldSerial = $this->oldRow['serial_number'];
        // NULL on a virtual config: nothing was locked because nothing is reserved.
        $newInventoryData = $this->newInventoryRow['data'] ?? null;
        $newInventoryId = isset($newInventoryData['ID']) ? (int)$newInventoryData['ID'] : null;
        $newSerial = $this->isVirtual ? null : ($newInventoryData['SerialNumber'] ?? null);

        if (is_int($this->oldRow['id']) && $this->oldRow['id'] > 0) {
            $repo->tombstone($this->oldRow['id'], $this->actor);
        } else {
            $repo->bumpRevision($this->configUuid, 'remove', ['component_type' => $this->componentType], $this->actor);
        }

        $newRowId = $repo->insert($this->configUuid, [
            'component_type' => $this->componentType,
            'inventory_table' => $this->newInventoryRow['table'] ?? null,
            'inventory_id' => $newInventoryId,
            'spec_uuid' => $this->newComponentUuid,
            'serial_number' => $newSerial,
            'parent_id' => is_int($this->newParentId) && $this->newParentId > 0 ? $this->newParentId : null,
            'slot_ref' => $this->newSlotRef,
        ], $this->actor);
        recordServerPart($pdo, $this->actor, 'Component removed', $this->configUuid, $this->oldRow,
            rtrim('Replaced. ' . ServerBuilder::releaseNote(!empty($this->options['old_failed']), (string)($this->options['old_reason'] ?? '')), '. '));
        recordServerPart($pdo, $this->actor, 'Component added', $this->configUuid, [
            'component_type' => $this->componentType, 'spec_uuid' => $this->newComponentUuid,
            'inventory_table' => $this->newInventoryRow['table'] ?? null, 'inventory_id' => $newInventoryId,
            'slot_ref' => $this->newSlotRef,
        ], 'As the replacement');

        // Re-anchor children in config_components: any live row whose
        // parent_id was the OLD row's id now points at the NEW row's real id.
        if (is_int($this->oldRow['id']) && $this->oldRow['id'] > 0) {
            $stmt = $pdo->prepare('UPDATE config_components SET parent_id = ? WHERE parent_id = ? AND removed_at IS NULL');
            $stmt->execute([$newRowId, $this->oldRow['id']]);
        }
        $stmt = $pdo->prepare('UPDATE config_components SET slot_ref = ? WHERE id = ? AND removed_at IS NULL');
        foreach ($this->movedCards as $cardId => $slot) {
            $stmt->execute(["riser_{$newRowId}{$slot}", $cardId]);
        }

        // Both sides are identified by inventory row ID -- the outgoing unit from its
        // config_components row, the incoming one from the row this command locked.
        // Serial alone cannot address serial-less stock (SerialNumber NULL). The JSON
        // writes below need the same identity for the same reason: without it they
        // match on the model UUID and can hit the wrong unit's entry.
        $oldUnitId = isset($this->oldRow['inventory_id']) && $this->oldRow['inventory_id'] !== null
            ? (int)$this->oldRow['inventory_id']
            : null;

        // Only stamps server_configurations.motherboard_uuid / chassis_uuid; it reads
        // no options. Correct for a virtual config too — that is the config's own row.
        $sb->updateServerConfigurationTable($this->configUuid, $this->componentType, $this->oldComponentUuid, 1, 'remove', $oldSerial);
        $sb->updateServerConfigurationTable($this->configUuid, $this->componentType, $this->newComponentUuid, 1, 'add', $newSerial);

        // A virtual config holds no physical unit on either side of the swap, so
        // there is nothing to release, nothing to claim and no address to re-derive.
        // Same guard, same reason, as AddComponentCommand::apply(). The config-level
        // work below (form-factor lock, rack height) still runs: those are properties
        // of the CONFIGURATION, not of any unit.
        if (!$this->isVirtual) {
            // Both returns are checked. [M-08] A swap that silently fails to
            // release the outgoing unit leaves it claimed by a config that no
            // longer lists it — undeletable and unclaimable — and one that fails
            // to claim the incoming unit leaves it advertised as available while
            // this config already holds it. Either half failing means the setter
            // could not tell which unit it meant; the whole swap rolls back.
            $released = $sb->updateComponentStatusAndServerUuid($this->componentType, $this->oldComponentUuid, !empty($this->options['old_failed']) ? 0 : 1, null, 'Replaced via command layer (U-C.4)', null, null, $oldSerial, $oldUnitId, $this->configUuid);
            if (!$released) {
                throw new CommandFailed(
                    'unit_release_failed',
                    "Could not identify which physical {$this->componentType} unit to release from this server. "
                    . 'Nothing was replaced.',
                    409
                );
            }
            $claimed = $sb->updateComponentStatusAndServerUuid($this->componentType, $this->newComponentUuid, 2, $this->configUuid, 'Replaced via command layer (U-C.4)', null, null, $newSerial, $newInventoryId);
            if (!$claimed) {
                throw new CommandFailed(
                    'unit_claim_failed',
                    "Could not identify which physical {$this->componentType} unit to install in this server. "
                    . 'Nothing was replaced.',
                    409
                );
            }

            // ROOT-CAUSE FIX (2026-08-26): both calls above pass null, null for
            // $serverLocation / $serverRackPosition, which the setter writes
            // unconditionally onto the unit going IN -- erasing its address rather
            // than stamping it, and never writing location_uuid. syncConfig()
            // re-derives the whole config's address from its real placement, in this
            // command's open transaction. The unit coming OUT keeps its Location and
            // loses its RackPosition, which is already correct for loose stock.
            LocationResolver::syncConfig($this->pdo, $this->configUuid);
        }

        $sb->recalculateFormFactorLock($this->configUuid);

        // Swapping to a taller chassis has to grow the rack placement (or refuse) —
        // same rule the legacy add path applies.
        if ($this->componentType === 'chassis') {
            require_once __DIR__ . '/../rack/RackPlacement.php';
            $placementSync = RackPlacement::syncHeightFromChassis($pdo, $this->configUuid);
            if (!$placementSync['success']) {
                throw new CommandFailed('rack_placement_conflict', $placementSync['message'], 409);
            }
        }
    }

    /** Own copy of the inventory lock helper (matches AddComponentCommand's own, per-unit — commands must not share state via ServerBuilder). */
    private function lockAndCheckComponent(): ?array
    {
        $sb = new ServerBuilder($this->pdo);
        if (!$sb->isValidComponentType($this->componentType)) {
            throw new CommandFailed('invalid_component_type', "Invalid component type: {$this->componentType}", 400);
        }
        $table = $sb->getComponentInventoryTable($this->componentType);

        // BUGFIX (A-L1, matching ServerBuilder::lockAndCheckComponent()): `ORDER BY
        // Status ASC` put FAILED units (Status=0) first, so a replacement picked a
        // defective unit ahead of an available one. LIMIT 1 bounds the lock scope.
        // LOCATION PREFERENCE (2026-08-26): see AddComponentCommand's own copy.
        // Null when the location columns or the server's location are unknown,
        // and the SQL is then byte-identical to what it was.
        // WHEN THE CALLER NAMES THE UNIT, USE THAT UNIT. [M-11]
        //
        // Add has always honoured an explicit serial; Replace ignored one and
        // picked by model, so a technician who said "put THIS card in" got
        // whichever unit of that model sorted first. On a replacement that is
        // worse than on an add: the person is standing at the machine with a
        // specific part in their hand, and the row that ends up bound to the
        // server is a record of which physical object is in it.
        $explicitUnitId = isset($this->options['new_inventory_id']) && $this->options['new_inventory_id'] !== null
            ? (int)$this->options['new_inventory_id']
            : null;
        $explicitSerial = isset($this->options['serial_number']) && $this->options['serial_number'] !== ''
            ? (string)$this->options['serial_number']
            : null;

        if ($explicitUnitId !== null) {
            $stmt = $this->pdo->prepare("
                SELECT ID, UUID, SerialNumber, Status, ServerUUID, Location, RackPosition
                FROM `$table` WHERE ID = ? AND UUID = ? FOR UPDATE
            ");
            $stmt->execute([$explicitUnitId, $this->newComponentUuid]);
        } elseif ($explicitSerial !== null) {
            $stmt = $this->pdo->prepare("
                SELECT ID, UUID, SerialNumber, Status, ServerUUID, Location, RackPosition
                FROM `$table` WHERE UUID = ? AND SerialNumber = ? FOR UPDATE
            ");
            $stmt->execute([$this->newComponentUuid, $explicitSerial]);
        } else {
            $preferLocation = LocationResolver::preferredUnitLocation($this->pdo, $table, $this->configUuid);
            $locationOrder  = $preferLocation !== null ? '(location_uuid = ?) DESC, ' : '';
            $params         = $preferLocation !== null
                ? [$this->newComponentUuid, $preferLocation]
                : [$this->newComponentUuid];

            $stmt = $this->pdo->prepare("
                SELECT ID, UUID, SerialNumber, Status, ServerUUID, Location, RackPosition
                FROM `$table` WHERE UUID = ?
                ORDER BY (Status = 1) DESC, (Status = 2) DESC, {$locationOrder}ID ASC
                LIMIT 1 FOR UPDATE
            ");
            $stmt->execute($params);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['table' => $table, 'data' => $row] : null;
    }

    /**
     * Refuse to swap IN a unit that is already live in some configuration. [M-11]
     *
     * AddComponentCommand::assertNotAlreadyPlaced() has guarded this since
     * 2026-09-01, after a model with one unit in stock accepted three consecutive
     * adds and produced one row. Replace had no equivalent, and reaches the same
     * end by the same route: assertInventoryAvailability() exempts a Status=2 unit
     * whose ServerUUID is THIS config, the picker falls back to an in-use unit
     * when the model has nothing free, and the repository's ON DUPLICATE KEY
     * branch then quietly updates the row that already existed.
     *
     * The live config_components row is the authority, not {type}inventory.Status
     * — Status and ServerUUID drift, a live row does not. A tombstoned row is not
     * live, so removing a unit and swapping it back in still works. The
     * component_type is part of the lookup because one serverplatform unit
     * legitimately backs both a motherboard row and a chassis row.
     *
     * The unit coming OUT is exempt by construction: it is live in THIS config,
     * which is the whole point of replacing it.
     */
    private function assertIncomingNotAlreadyPlaced(): void
    {
        $table = $this->newInventoryRow['table'] ?? null;
        $unitId = isset($this->newInventoryRow['data']['ID'])
            ? (int)$this->newInventoryRow['data']['ID']
            : null;
        if ($table === null || $unitId === null) {
            return; // virtual placement: no physical unit to double-book
        }

        $outgoingId = $this->oldInventoryId;
        if ($outgoingId === null && isset($this->oldRow['inventory_id']) && $this->oldRow['inventory_id'] !== null) {
            $outgoingId = (int)$this->oldRow['inventory_id'];
        }
        if ($outgoingId !== null && $outgoingId === $unitId) {
            return; // swapping a unit for itself is a no-op, not a double-booking
        }

        $stmt = $this->pdo->prepare(
            'SELECT config_uuid FROM config_components
              WHERE inventory_table = ? AND inventory_id = ? AND component_type = ?
                AND removed_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([$table, $unitId, $this->componentType]);
        $holder = $stmt->fetchColumn();
        if ($holder === false) {
            return;
        }

        throw new CommandFailed(
            'component_unavailable',
            "That physical {$this->componentType} unit is already installed in configuration {$holder}. "
            . 'Remove it from that server first.',
            409
        );
    }

    private static function cardSpec(string $type, string $uuid)
    {
        $dataUtils = new DataExtractionUtilities();
        switch ($type) {
            case 'nic':
                return $dataUtils->getNICByUUID($uuid);
            case 'hbacard':
                return $dataUtils->getHBACardByUUID($uuid);
            case 'pciecard':
                return $dataUtils->getPCIeCardByUUID($uuid);
            case 'risercard':
                return $dataUtils->getRiserCardByUUID($uuid);
        }
        return null;
    }

    private function planSlot(TargetState $withoutOld): ?string
    {
        $spec = self::cardSpec($this->componentType, $this->newComponentUuid);
        if (!is_array($spec)) {
            return null;
        }

        // Dedicated-connector card (rNDC, FlexibleLOM, OCP 3.0, PERC Mini): no PCIe
        // slot to inherit or plan. Its one-per-connector cap is card.dedicated_slot.
        if (SlotPlanner::dedicatedSlotKind($spec) !== null) {
            return null;
        }

        // Type is the riser test since the 2026-08-14 split; the subtype test stays
        // as a fallback for any pciecard row still labelled 'Riser Card'.
        $isRiser = $this->componentType === 'risercard'
            || ($spec['component_subtype'] ?? null) === 'Riser Card';
        $resource = $isRiser ? 'riser_slot' : 'pcie_slot';
        $width = SlotPlanner::extractCardWidth($spec);

        // Slot inheritance: the old row's slot_ref is free again in $withoutOld
        // (old was already removed) -- prefer it if the new card's width still
        // fits that exact slot, matching the pack's "new component takes old's
        // slot_ref when SlotPlanner validates width" instruction.
        if ($this->oldRow['slot_ref'] !== null) {
            $plan = SlotPlanner::plan($withoutOld, $resource, $width, $this->oldRow['slot_ref']);
            if ($plan['ok']) {
                return $plan['slot_ref'];
            }
        }

        $plan = SlotPlanner::plan($withoutOld, $resource, $width, null);
        return $plan['ok'] ? $plan['slot_ref'] : null;
    }
}
