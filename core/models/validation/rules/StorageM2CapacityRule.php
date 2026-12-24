<?php

require_once __DIR__ . '/../RuleInterface.php';
require_once __DIR__ . '/../RuleResult.php';
require_once __DIR__ . '/../Severity.php';
require_once __DIR__ . '/../Trigger.php';
require_once __DIR__ . '/../../shared/DataExtractionUtilities.php';

/**
 * RULE_MAP.md: storage.m2_capacity (E). Legacy has TWO M.2 paths and this rule
 * must mirror the one that BLOCKS:
 *
 *   1. ComponentValidator::validateMotherboardM2Storage() (~line 1043) -- the
 *      ADD-TIME gate that actually runs: `if ($m2Slots <= 0) compatible=false`.
 *      A board with ZERO M.2 slots rejects every M.2 drive.
 *   2. ServerBuilder::getConfigurationWarnings() M.2 section -- a READ-TIME
 *      warning guarded by ($m2TotalSlots > 0), which never blocks anything.
 *
 * F-25 (2026-07-28): this rule was ported from (2) and carried its `$capacity > 0`
 * guard across, so it FAILED OPEN exactly where legacy fails closed. Production
 * shadow row 2026-07-28T15:10:15Z, config 2fcea743, HP ProLiant DL360 Gen9
 * (storage.nvme.m2_slots: []): legacy blocked "No M.2 slots available", the engine
 * passed all 16 rules. Same wrong-source-of-truth class as F-20 (bay_capacity) and
 * F-24 (interface_path) -- ported from a warning/comment path rather than the
 * executing one. Sibling StorageBayCapacityRule already blocks at `$capacity === 0`;
 * this rule now agrees with it.
 *
 * Intentional diff (A-10) RETAINED: over-subscription ($m2Count > $capacity with
 * capacity > 0) is a blocking ERROR at ADD time where legacy only warned at read
 * time. That is the deliberate tightening. The zero-slot case below is NOT a
 * tightening -- it restores parity with the gate that runs today.
 *
 * Capacity from ResourceCatalog's motherboard m2_slot provider (U-L.1 -- sums ALL
 * m2_slots entries per the P3.1 lesson).
 */
final class StorageM2CapacityRule implements RuleInterface
{
    /** @var DataExtractionUtilities */
    private $dataUtils;

    public function __construct(?DataExtractionUtilities $dataUtils = null)
    {
        $this->dataUtils = $dataUtils ?? new DataExtractionUtilities();
    }

    public function id(): string
    {
        return 'storage.m2_capacity';
    }

    public function severity(): string
    {
        return Severity::ERROR;
    }

    public function triggers(): array
    {
        return [Trigger::ADD, Trigger::REPLACE, Trigger::VALIDATE];
    }

    public function scope(): string
    {
        return self::SCOPE_RESOURCE;
    }

    public function evaluate(TargetState $state): RuleResult
    {
        if (empty($state->byType('motherboard'))) {
            return new RuleResult($this->id(), $this->severity(), true, 'No motherboard -- M.2 capacity check does not apply');
        }

        $m2Count = 0;
        foreach ($state->byType('storage') as $storage) {
            $spec = $this->dataUtils->getStorageByUUID($storage['spec_uuid']);
            if (self::isM2(is_array($spec) ? $spec : [])) {
                $m2Count++;
            }
        }

        // No M.2 drive in play: a board without M.2 slots is not a problem until
        // something actually needs one. Keeps every non-M.2 build untouched.
        if ($m2Count === 0) {
            return new RuleResult($this->id(), $this->severity(), true, 'No M.2 storage in configuration');
        }

        $capacity = 0;
        foreach ($state->byResource('m2_slot') as $row) {
            $capacity += (int)$row['capacity'];
        }

        if ($m2Count > $capacity) {
            // The adaptor aside was dropped 2026-09-13 while only a motherboard could
            // provide m2_slot capacity. Restored 2026-10-05: ResourceCatalog now counts
            // an NVMe adapter card's m2_slots, so installing one does change the answer.
            $message = $capacity === 0
                ? 'No M.2 slots available (motherboard or NVMe adapter) for M.2 storage'
                : "M.2 slots exceeded: using $m2Count slots but only $capacity available";

            return new RuleResult($this->id(), $this->severity(), false, $message,
                ['count' => $m2Count, 'capacity' => $capacity]);
        }

        $split = $this->splitShortfall($state);
        if ($split['lost'] > 0 && $m2Count > $capacity - $split['lost']) {
            $usable = $capacity - $split['lost'];
            $a = $split['cannot'][0];
            $subject = $state->subject();
            $severity = ($subject === null || $subject['component_type'] === 'storage' || $subject['id'] === $a['row']['id'])
                ? $this->severity()
                : Severity::WARNING;
            return new RuleResult($this->id(), $severity, false,
                "The {$a['model']} in {$a['slot']} needs the slot split {$a['mode']}, which this board's slot cannot do, "
                . "so only 1 of its {$a['sockets']} M.2 sockets works: $m2Count M.2 drives, $usable usable",
                ['count' => $m2Count, 'capacity' => $usable, 'listed_capacity' => $capacity, 'adapter_id' => $a['row']['id'],
                    'slot_ref' => $a['slot'],
                    'recommendation' => 'Move the adapter to a slot that can split its lanes, or use an adapter with its own PCIe switch.']);
        }
        if ($split['unknownExtra'] > 0 && $m2Count > $capacity - $split['unknownExtra']) {
            $a = $split['unknown'][0];
            return new RuleResult($this->id(), Severity::WARNING, false,
                "Check that {$a['slot']} is set to {$a['mode']} in the BIOS: the {$a['model']} needs it for its "
                . "{$a['sockets']} M.2 sockets, and the catalogue does not record whether this slot can split",
                ['count' => $m2Count, 'capacity' => $capacity, 'adapter_id' => $a['row']['id'], 'slot_ref' => $a['slot'],
                    'recommendation' => 'Without the split only the first drive on the adapter is seen.']);
        }

        return new RuleResult($this->id(), $this->severity(), true, "M.2 count $m2Count within capacity $capacity");
    }

    public static function isM2(array $spec): bool
    {
        $formFactor = strtolower((string)($spec['form_factor'] ?? ''));
        return strpos($formFactor, 'm.2') !== false || strpos($formFactor, 'm2') !== false;
    }

    /** @return array<int|string,int> sockets that cannot work, by the adapter's row id; the build page shows the rest */
    public function socketsLostByCard(TargetState $state): array
    {
        $lost = [];
        foreach ($this->splitShortfall($state)['cannot'] as $adapter) {
            $lost[$adapter['row']['id']] = $adapter['sockets'] - 1;
        }
        return $lost;
    }

    /**
     * M.2 sockets lost to slots that cannot split their lanes (IMS-06, 2026-12-19).
     *
     * A passive multi-socket adapter gives each drive its own x4 link only when the slot
     * is bifurcated (x4x4x4x4); without it the host sees the first drive alone. The
     * catalogue counted every socket regardless. Judged only for a card whose spec says
     * `requires_bifurcation` (an adapter with its own PCIe switch needs none), placed in a
     * board slot. The slot's `bifurcation_support` decides: false loses all but one
     * socket; true keeps them; null or absent -- and every riser-provided slot, whose
     * risers record nothing -- is unknown, which only ever warns.
     *
     * Live sweep before shipping: the only false-slot cases were 13 DS220 / Thor02
     * drafts whose false had no source; those entries are null (unknown) as of the same
     * day, so they warn and nothing blocks.
     *
     * @return array{lost:int, unknownExtra:int, cannot:array[], unknown:array[]}
     */
    private function splitShortfall(TargetState $state): array
    {
        $out = ['lost' => 0, 'unknownExtra' => 0, 'cannot' => [], 'unknown' => []];
        $boards = $state->byType('motherboard');
        $board = $boards ? $this->dataUtils->getMotherboardByUUID($boards[0]['spec_uuid']) : null;
        $entries = [];
        if (is_array($board)) {
            // Same running index ResourceCatalog::motherboardPcieSlotRows() gives pcie_N_xW.
            $index = 1;
            foreach ((array)($board['expansion_slots']['pcie_slots'] ?? []) as $entry) {
                $count = is_numeric($entry['count'] ?? null) ? (int)$entry['count'] : 0;
                for ($i = 0; $i < $count; $i++) {
                    $entries[$index++] = $entry;
                }
            }
        }

        foreach ($state->byType('pciecard') as $card) {
            if ($card['slot_ref'] === null) {
                continue;
            }
            $spec = $this->dataUtils->getPCIeCardByUUID($card['spec_uuid']);
            $mode = is_array($spec) ? ($spec['requires_bifurcation'] ?? null) : null;
            $sockets = is_array($spec) && is_numeric($spec['m2_slots'] ?? null) ? (int)$spec['m2_slots'] : 0;
            if (!is_string($mode) || trim($mode) === '' || $sockets < 2) {
                continue;
            }
            $support = null;
            if (preg_match('/^pcie_(\d+)_x\d+$/', (string)$card['slot_ref'], $m) && isset($entries[(int)$m[1]])) {
                $support = $entries[(int)$m[1]]['bifurcation_support'] ?? null;
            }
            $info = ['row' => $card, 'model' => $spec['model'] ?? 'M.2 adapter', 'slot' => $card['slot_ref'],
                'mode' => $mode, 'sockets' => $sockets];
            if ($support === false) {
                $out['lost'] += $sockets - 1;
                $out['cannot'][] = $info;
            } elseif ($support !== true) {
                $out['unknownExtra'] += $sockets - 1;
                $out['unknown'][] = $info;
            }
        }
        return $out;
    }
}
