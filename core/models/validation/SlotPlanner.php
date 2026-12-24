<?php

/**
 * SlotPlanner — pure function over TargetState resources (no PDO). Ported
 * for U-R.3 (pcie.slot_placement) from:
 *   - UnifiedSlotTracker::assignSlot()/assignRiserSlotBySize() (was
 *     core/models/compatibility/UnifiedSlotTracker.php:255-345) — the
 *     "smallest compatible slot first" preference order (a card asking for
 *     x4 tries free x4 slots before x8, then x16).
 *   - ServerBuilder::extractPCIeSlotSize() (was lines 4788-4808) — the
 *     interface/slot_type/pcie_interface field probing, ported verbatim as
 *     extractCardWidth() (legacy keeps its own copy until U-D.2 dead-code
 *     cleanup; both must stay in sync until then).
 *
 * Two intentional diffs vs. legacy assignComponentSlot() (RULE_MAP.md):
 *   - A-7: a manual slot request is honored (validated exists+free+wide
 *     enough) — legacy's $manualSlotPosition parameter was accepted but
 *     never read anywhere in the method body (confirmed by reading the full
 *     method).
 *   - A-8: an unparseable card width is now an ERROR (pcie.unknown_width)
 *     instead of legacy's fail-open "added without slot assignment".
 */
final class SlotPlanner
{
    /** Ported verbatim from UnifiedSlotTracker::$slotCompatibility. */
    const SLOT_COMPATIBILITY = [
        'x1' => ['x1', 'x4', 'x8', 'x16'],
        // Two catalogue cards are "PCIe 3.0 x2"; with no entry they fell back
        // to x2-only slots, of which there are none, so they could never fit.
        'x2' => ['x2', 'x4', 'x8', 'x16'],
        'x4' => ['x4', 'x8', 'x16'],
        'x8' => ['x8', 'x16'],
        'x16' => ['x16'],
    ];

    /**
     * Ported verbatim from ServerBuilder::extractPCIeSlotSize().
     * @return string|null e.g. 'x16', or null if unparseable
     */
    public static function extractCardWidth(array $specs): ?string
    {
        foreach (['interface', 'slot_type', 'pcie_interface'] as $field) {
            $value = $specs[$field] ?? '';
            if (is_string($value) && preg_match('/x(\d+)/i', $value, $m)) {
                return 'x' . $m[1];
            }
        }
        return null;
    }

    /**
     * What a card takes: a riser bay for a riser, else a PCIe slot. The subtype test
     * covers a pciecard row still labelled 'Riser Card' from before the types split.
     */
    public static function resourceFor(string $componentType, array $spec): string
    {
        return $componentType === 'risercard' || ($spec['component_subtype'] ?? null) === 'Riser Card'
            ? 'riser_slot'
            : 'pcie_slot';
    }

    /**
     * The dedicated connector a card sits in instead of a PCIe slot, or null for a
     * standard PCIe card (dedicated-slot-cards, 2026-10-07).
     *
     * A Dell rNDC/bNDC, an HPE FlexibleLOM, an OCP 3.0 card or a PERC Mini has its
     * own connector on the board; charging it a pcie_slot is what left the R630s
     * unable to take their PERC once the rNDC held the one modelled slot. Read from
     * the explicit spec field `dedicated_slot`, never inferred from the free-text
     * form_factor, so a new standard card cannot be caught by accident. The cap of
     * one card per connector is card.dedicated_slot (DedicatedSlotRule).
     */
    public static function dedicatedSlotKind(array $spec): ?string
    {
        $kind = $spec['dedicated_slot'] ?? null;
        if (!is_string($kind) || trim($kind) === '') {
            return null;
        }
        return strtolower(trim($kind));
    }

    private static function widthOf(array $providerRow): ?string
    {
        if (preg_match('/_x(\d+)$/i', (string)$providerRow['slot_ref'], $m)) {
            return 'x' . $m[1];
        }
        return null;
    }

    /**
     * The CPU a board slot is wired to, when it is NOT installed (IMS-02, 2026-12-19).
     *
     * A board pcie_slot row carries cpu_socket only when the catalogue declares one
     * (SR645, R730, R750xs today); a slot wired to socket 2 is dead on a one-CPU build.
     * ServerBuilder::slotLedger() already hid such slots from the slot list while the planner
     * still saved cards into them. A build with no CPU yet counts as one: every build
     * ends with at least one, so the CPU 1 slots stay usable while a draft is assembled.
     *
     * @return int|null the absent socket number, or null when the slot is live
     */
    public static function absentCpuFor(array $providerRow, int $installedCpus): ?int
    {
        if (!isset($providerRow['cpu_socket']) || !is_numeric($providerRow['cpu_socket'])) {
            return null;
        }
        $socket = (int)$providerRow['cpu_socket'];
        return $socket > max(1, $installedCpus) ? $socket : null;
    }

    /** @param array[] $rows provider rows @return array[] rows whose CPU is installed */
    private static function withoutDeadSlots(TargetState $state, array $rows): array
    {
        $cpus = count($state->byType('cpu'));
        return array_values(array_filter($rows, function ($row) use ($cpus) {
            return self::absentCpuFor($row, $cpus) === null;
        }));
    }

    /**
     * @param string $resource 'pcie_slot' (regular cards/nic/hba) or
     *                         'riser_slot' (riser cards themselves)
     * @param string|null $cardWidth from extractCardWidth(), or null if unparseable
     * @param string|null $manualSlotRef a specific slot_ref the caller requests
     * @param string[] $excludeSlotRefs slot_refs a caller has ALREADY handed out in
     *        this same pass. TargetState::freeSlots() reflects what is PERSISTED, so
     *        without this a caller planning several unplaced cards against one
     *        unchanged state offers them all the same free slot — which is exactly
     *        what let PcieSlotPlacementRule pass N cards into a board with 1 slot.
     * @return array{ok:bool, slot_ref:?string, error:?string, error_code:?string}
     */
    public static function plan(TargetState $state, string $resource, ?string $cardWidth, ?string $manualSlotRef = null, array $excludeSlotRefs = []): array
    {
        if ($manualSlotRef !== null) {
            return self::planManual($state, $resource, $cardWidth, $manualSlotRef, $excludeSlotRefs);
        }

        if ($cardWidth === null) {
            return ['ok' => false, 'slot_ref' => null, 'error' => 'Could not determine PCIe slot width', 'error_code' => 'unknown_width'];
        }

        $compatibleWidths = self::SLOT_COMPATIBILITY[$cardWidth] ?? [$cardWidth];
        $free = self::withoutDeadSlots($state, self::withoutExcluded($state->freeSlots($resource), $excludeSlotRefs));

        foreach ($compatibleWidths as $width) {
            foreach ($free as $row) {
                if (self::widthOf($row) === $width) {
                    return ['ok' => true, 'slot_ref' => $row['slot_ref'], 'error' => null, 'error_code' => null];
                }
            }
        }

        return ['ok' => false, 'slot_ref' => null,
            'error' => "No free {$cardWidth}-compatible $resource available",
            'error_code' => 'no_slots_available'];
    }

    /** @param array[] $free provider rows @param string[] $exclude */
    private static function withoutExcluded(array $free, array $exclude): array
    {
        if (!$exclude) {
            return $free;
        }
        $excluded = array_flip($exclude);
        return array_values(array_filter($free, function ($row) use ($excluded) {
            return !isset($excluded[$row['slot_ref']]);
        }));
    }

    private static function planManual(TargetState $state, string $resource, ?string $cardWidth, string $manualSlotRef, array $excludeSlotRefs = []): array
    {
        $all = $state->byResource($resource);
        $target = null;
        foreach ($all as $row) {
            if ($row['slot_ref'] === $manualSlotRef) {
                $target = $row;
                break;
            }
        }
        if ($target === null) {
            return ['ok' => false, 'slot_ref' => null, 'error' => "Slot $manualSlotRef does not exist", 'error_code' => 'invalid_slot'];
        }

        $absentCpu = self::absentCpuFor($target, count($state->byType('cpu')));
        if ($absentCpu !== null) {
            return ['ok' => false, 'slot_ref' => null,
                'error' => "Slot $manualSlotRef is wired to CPU $absentCpu, which is not installed",
                'error_code' => 'slot_cpu_absent'];
        }

        $free = self::withoutExcluded($state->freeSlots($resource), $excludeSlotRefs);
        $isFree = false;
        foreach ($free as $row) {
            if ($row['slot_ref'] === $manualSlotRef) {
                $isFree = true;
                break;
            }
        }
        if (!$isFree) {
            return ['ok' => false, 'slot_ref' => null, 'error' => "Slot $manualSlotRef is already occupied", 'error_code' => 'slot_occupied'];
        }

        if ($cardWidth === null) {
            return ['ok' => false, 'slot_ref' => null, 'error' => 'Could not determine PCIe slot width', 'error_code' => 'unknown_width'];
        }

        $slotWidth = self::widthOf($target);
        $compatibleWidths = self::SLOT_COMPATIBILITY[$cardWidth] ?? [$cardWidth];
        if ($slotWidth === null || !in_array($slotWidth, $compatibleWidths, true)) {
            return ['ok' => false, 'slot_ref' => null,
                'error' => "Slot $manualSlotRef ($slotWidth) is not wide enough for a $cardWidth card",
                'error_code' => 'slot_too_narrow'];
        }

        return ['ok' => true, 'slot_ref' => $manualSlotRef, 'error' => null, 'error_code' => null];
    }
}
