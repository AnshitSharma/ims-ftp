<?php

require_once __DIR__ . '/../RuleInterface.php';
require_once __DIR__ . '/../RuleResult.php';
require_once __DIR__ . '/../Severity.php';
require_once __DIR__ . '/../Trigger.php';
require_once __DIR__ . '/../SlotPlanner.php';

/**
 * RULE_MAP.md: dependency.blocked_removal (E). Legacy audit: ONLY nic->sfp
 * dependents were ever enforced on removal (the old ServerBuilder::removeComponent,
 * deleted 2026-12-24 — a hard-coded "detach orphaned SFPs" special case). This rule is
 * every DEPENDS_ON edge from the target-design's dependency map (quoted in
 * the pack, no other source needed):
 *   cpu->motherboard; ram->motherboard; riser->motherboard;
 *   sfp->nic; pciecard|hbacard|nic->motherboard|riser; caddy->chassis;
 *   storage->hbacard|backplane|motherboard(m2,u2); motherboard->chassis.
 *
 * Fires on REMOVE and REPLACE(outgoing side): TargetStateBuilder::withRemove()
 * (called by the ADD/REMOVE/REPLACE hook, U-V.3 style) already produced the
 * post-removal TargetState this rule evaluates against — RuleInterface only
 * ever sees ONE state, never a before/after diff. Two mechanisms detect a
 * "removal broke a dependent" condition purely from that single state:
 *
 *   1. DANGLING PARENT: a live row whose parent_id is set but does not
 *      resolve via TargetState::find() -- its parent was the row just
 *      removed. parent_id is populated for sfp->nic AND for every
 *      board-hosted type -> motherboard (cpu/ram/pciecard/hbacard/nic; see
 *      ConfigComponentWriter::BOARD_HOSTED_TYPES and seeder 2026_07_21_002
 *      which aligned pre-existing rows). Anchors (motherboard, chassis) and
 *      types with no structural parent in this schema (storage, caddy) stay
 *      NULL and are covered only by mechanism 2.
 *   2. STRUCTURAL ORPHAN: a live row whose component_type is a
 *      DEPENDS_ON key, where NONE of its allowed provider types exist
 *      anywhere in the (post-removal) state at all. Since motherboard and
 *      chassis are enforced singletons (system.singleton, U-R.7), "no
 *      provider type left" unambiguously means "the one that existed was
 *      just removed" for those two anchor types.
 *   3. STRANDED BY CAPACITY (QA-09, 2026-10-10): the removed row provided M.2
 *      slots or PCIe/riser slots that remaining rows still need -- see
 *      strandedByRemoval(). withRemove() now hands the removed rows over, so
 *      this one does look at what changed.
 *
 * DOCUMENTED SIMPLIFICATION (flagged, not hidden): mechanism 2 is type-level
 * presence, not per-row attachment. storage->hbacard|backplane|motherboard
 * is satisfied by ANY hbacard/chassis/motherboard existing in the config,
 * not specifically the one a given drive was physically wired to (no
 * parent_id or slot_ref linkage exists for storage->hbacard in this schema
 * today — the same class of gap as storage.interface_path's SAS-backplane
 * simplification, U-R.5). A config that keeps a chassis but removes its
 * only HBA will NOT block storage removal under mechanism 2 alone if that
 * chassis also satisfies "backplane". Flagged for a human decision on
 * whether per-attachment tracking belongs in a follow-up unit once
 * slot_ref/parent_id coverage extends to storage (mirrors U-R.5's own
 * flagged gap).
 *
 * With cascade=true, TargetStateBuilder::withRemove() already removed the
 * whole parent_id subtree before this rule ever runs, so mechanism 1 finds
 * nothing (matches the pack: "rule passes, the CASCADED state is what all
 * other rules evaluate"). Mechanism 2 can still fire under cascade=true if
 * a structurally-required type-level provider (e.g. the only motherboard)
 * was itself the row removed while OTHER, non-descendant rows of a
 * dependent type remain — this is correct: cascade only removes the
 * parent_id subtree, not every type-level dependent in the config.
 */
final class DependencyBlockedRemovalRule implements RuleInterface
{
    /** dependent component_type -> list of provider types that satisfy it (OR semantics). */
    const DEPENDS_ON = [
        'cpu' => ['motherboard'],
        'ram' => ['motherboard'],
        'risercard' => ['motherboard'],
        'pciecard' => ['motherboard', 'risercard'],
        'hbacard' => ['motherboard', 'risercard'],
        'nic' => ['motherboard', 'risercard'],
        'caddy' => ['chassis'],
        'storage' => ['hbacard', 'chassis', 'motherboard'], // chassis stands in for "backplane"; motherboard for onboard m2/u2
        'motherboard' => ['chassis'],
    ];

    public function id(): string
    {
        return 'dependency.blocked_removal';
    }

    public function severity(): string
    {
        return Severity::ERROR;
    }

    public function triggers(): array
    {
        return [Trigger::REMOVE, Trigger::REPLACE];
    }

    public function scope(): string
    {
        return self::SCOPE_CONFIG;
    }

    public function evaluate(TargetState $state): RuleResult
    {
        $dependents = [];

        // Mechanism 1: dangling parent_id (parent was just removed).
        foreach ($state->components() as $c) {
            if ($c['parent_id'] !== null && $state->find($c['parent_id']) === null) {
                $dependents[] = $c;
            }
        }

        $children = count($dependents);

        // Mechanism 2: structural orphan (no provider type left at all).
        foreach (self::DEPENDS_ON as $dependentType => $providerTypes) {
            $rows = $dependentType === 'risercard' ? $this->riserRows($state) : $state->byType($dependentType);
            if (empty($rows)) {
                continue;
            }
            $anyProviderPresent = false;
            foreach ($providerTypes as $providerType) {
                if ($this->providerTypePresent($state, $providerType)) {
                    $anyProviderPresent = true;
                    break;
                }
            }
            if (!$anyProviderPresent) {
                foreach ($rows as $row) {
                    $dependents[] = $row;
                }
            }
        }

        // Mechanism 3: capacity the removed row provided that something still uses.
        foreach ($this->strandedByRemoval($state) as $row) {
            $dependents[] = $row;
        }

        // Mechanism 4: what a CPU removal switches off (IMS-02 / IMS-09).
        $cpuProblems = $this->cpuRemovalProblems($state);
        if ($cpuProblems) {
            $message = 'Removal blocked: ' . implode(' ', $cpuProblems['messages']);
            if (!empty($dependents)) {
                $message .= ' Other parts also depend on it.';
            }
            return new RuleResult($this->id(), $this->severity(), false, $message,
                ['dependents' => array_map(function ($d) {
                    return ['id' => $d['id'], 'component_type' => $d['component_type'], 'spec_uuid' => $d['spec_uuid']];
                }, array_merge($cpuProblems['rows'], $dependents)),
                    'recommendation' => 'In a Request, list these removals before the CPU removal: actions run in the order they are listed.']);
        }

        if (!empty($dependents)) {
            // de-duplicate (a row could match both mechanisms in principle)
            $byId = [];
            foreach ($dependents as $d) {
                $byId[$d['id']] = $d;
            }
            $dependentsList = array_values(array_map(function ($d) {
                return ['id' => $d['id'], 'component_type' => $d['component_type'], 'spec_uuid' => $d['spec_uuid']];
            }, $byId));

            $summary = implode(', ', array_map(function ($d) {
                return "{$d['component_type']}#{$d['id']}";
            }, $dependentsList));
            return new RuleResult($this->id(), $this->severity(), false,
                "Removal blocked: component(s) still depend on the removed component: $summary",
                // A cascade takes only parts attached to the removed one (an SFP in its card).
                ['dependents' => $dependentsList, 'cascade_helps' => count($dependentsList) === $children]);
        }

        return new RuleResult($this->id(), $this->severity(), true, 'No dependents block this removal');
    }

    /**
     * Mechanism 3 (QA-09, 2026-10-10): rows left without the capacity the removal took.
     *
     * Mechanism 2 asks only whether ANY provider TYPE survives, so removing a four-slot
     * M.2 adapter passed while four M.2 drives stayed behind (a motherboard was still
     * present), and removing a riser passed while a NIC sat in the slot it provided.
     * Keyed on what the removed row itself provided (TargetState::removedProvision()),
     * so a build that is short of capacity for some other reason never blocks the
     * removal of an unrelated part -- or of the drives that would fix it.
     *
     * @return array[] the stranded rows
     */
    private function strandedByRemoval(TargetState $state): array
    {
        $takenM2 = 0;
        $takenSlots = [];
        foreach ($state->removedProvision() as $p) {
            if ($p['resource'] === 'm2_slot') {
                $takenM2 += (int)$p['capacity'];
            } elseif (in_array($p['resource'], ['pcie_slot', 'riser_slot'], true) && $p['slot_ref'] !== null) {
                $takenSlots[$p['slot_ref']] = true;
            }
        }

        $stranded = [];
        if ($takenSlots) {
            foreach ($state->byResource('pcie_slot') as $row) {
                unset($takenSlots[$row['slot_ref']]); // still provided by something that stays
            }
            foreach ($state->byResource('riser_slot') as $row) {
                unset($takenSlots[$row['slot_ref']]);
            }
            foreach ($state->components() as $c) {
                if ($c['slot_ref'] !== null && isset($takenSlots[$c['slot_ref']])
                    && in_array($c['component_type'], ['nic', 'pciecard', 'hbacard', 'risercard'], true)) {
                    $stranded[] = $c;
                }
            }
        }

        if ($takenM2 > 0) {
            $m2Drives = [];
            foreach ($state->byType('storage') as $storage) {
                $spec = self::dataUtils()->getStorageByUUID($storage['spec_uuid']);
                $formFactor = strtolower((string)(is_array($spec) ? ($spec['form_factor'] ?? '') : ''));
                if (strpos($formFactor, 'm.2') !== false || strpos($formFactor, 'm2') !== false) {
                    $m2Drives[] = $storage;
                }
            }
            $capacity = 0;
            foreach ($state->byResource('m2_slot') as $row) {
                $capacity += (int)$row['capacity'];
            }
            if (count($m2Drives) > $capacity) {
                foreach ($m2Drives as $drive) {
                    $stranded[] = $drive;
                }
            }
        }

        return $stranded;
    }

    /**
     * Mechanism 4 (IMS-02 / IMS-09, 2026-12-19): a CPU removal that switches off
     * hardware still installed.
     *
     * On a multi-socket board each DIMM bank and some PCIe slots hang off one CPU.
     * Removing a CPU used to pass whatever was left wired to it: the release went
     * through, and the build only failed later at finalize (16 DIMMs where one CPU
     * drives 12), or a card sat in a slot with no CPU behind it. Judged only when a
     * CPU was removed and at least one remains -- taking out the last CPU is a
     * teardown, and the DIMM rule already exempts a build with none.
     *
     * Live sweep before shipping (105 builds): 22 drafts/building builds hold more
     * DIMMs than one of their two CPUs drives, so a CPU removal on them now asks for
     * the memory to come out first; none has a card in a slot wired to CPU 2.
     *
     * @return array{rows: array[], messages: string[]}|array{} empty when nothing is switched off
     */
    private function cpuRemovalProblems(TargetState $state): array
    {
        $removedCpu = false;
        foreach ($state->removed() as $r) {
            if ($r['component_type'] === 'cpu') {
                $removedCpu = true;
                break;
            }
        }
        $cpus = count($state->byType('cpu'));
        if (!$removedCpu || $cpus < 1) {
            return [];
        }

        $rows = [];
        $messages = [];

        foreach ($state->byResource('pcie_slot') as $slot) {
            $absent = SlotPlanner::absentCpuFor($slot, $cpus);
            if ($absent === null) {
                continue;
            }
            foreach ($state->components() as $c) {
                if ($c['slot_ref'] === $slot['slot_ref']
                    && in_array($c['component_type'], ['nic', 'pciecard', 'hbacard', 'risercard'], true)) {
                    $rows[] = $c;
                    $messages[] = "the {$c['component_type']} in {$slot['slot_ref']} needs CPU $absent; move or remove it first.";
                }
            }
        }

        $dimmSlots = 0;
        foreach ($state->byResource('dimm_slot') as $row) {
            $dimmSlots += (int)$row['capacity'];
        }
        $sockets = 0;
        foreach ($state->byResource('cpu_socket') as $row) {
            $sockets += (int)$row['capacity'];
        }
        $dimms = $state->byType('ram');
        if ($sockets > 0 && $cpus < $sockets) {
            $usable = intdiv($dimmSlots * $cpus, $sockets);
            if (count($dimms) > $usable) {
                $excess = count($dimms) - $usable;
                $rows = array_merge($rows, $dimms);
                $messages[] = "with $cpus of $sockets CPUs left, only $usable of the board's $dimmSlots DIMM slots work and "
                    . count($dimms) . " DIMMs are installed; remove $excess DIMM" . ($excess === 1 ? '' : 's') . ' first.';
            }
        }

        return $messages ? ['rows' => $rows, 'messages' => $messages] : [];
    }

    private static function dataUtils(): DataExtractionUtilities
    {
        require_once __DIR__ . '/../../shared/DataExtractionUtilities.php';
        static $dataUtils = null;
        return $dataUtils = $dataUtils ?? new DataExtractionUtilities();
    }

    /**
     * Provider presence. 'risercard' became a real, populated component_type in
     * the 2026-08-14 split, so it is now an ordinary byType() check like every
     * other provider — riserRows() only exists to also catch legacy rows still
     * typed 'pciecard' with spec-level component_subtype 'Riser Card', which
     * remain possible until the row store is fully migrated.
     */
    private function providerTypePresent(TargetState $state, string $providerType): bool
    {
        if ($providerType !== 'risercard') {
            return !empty($state->byType($providerType));
        }
        return !empty($this->riserRows($state));
    }

    /**
     * @return array[] live riser rows: every 'risercard' row, plus any legacy
     *                 'pciecard' row whose spec still says it is a riser.
     */
    private function riserRows(TargetState $state): array
    {
        require_once __DIR__ . '/../../shared/DataExtractionUtilities.php';
        static $dataUtils = null;
        $dataUtils = $dataUtils ?? new DataExtractionUtilities();

        $risers = $state->byType('risercard');
        foreach ($state->byType('pciecard') as $card) {
            $spec = $dataUtils->getPCIeCardByUUID($card['spec_uuid']);
            if (is_array($spec) && ($spec['component_subtype'] ?? '') === 'Riser Card') {
                $risers[] = $card;
            }
        }
        return $risers;
    }
}
