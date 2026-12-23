<?php

require_once __DIR__ . '/../RuleInterface.php';
require_once __DIR__ . '/../RuleResult.php';
require_once __DIR__ . '/../Severity.php';
require_once __DIR__ . '/../Trigger.php';

/**
 * RULE_MAP.md: pcie.lane_budget (E). Ports the math from
 * PcieLaneBudgetValidator (359 lines, full — the newer/authoritative model),
 * NOT ServerBuilder::trackPCIeLaneAvailability (the older, divergent model
 * — read only to enumerate its divergences below, never ported):
 *   - trackPCIeLaneAvailability sums lanes per-CPU differently and does not
 *     share PcieLaneBudgetValidator::extractLaneCount()'s parsing, so its
 *     "used" figure can disagree with the authoritative model on the same
 *     configuration; this is exactly the kind of drift RULE_MAP's "single
 *     model" instruction exists to end. No expected_diffs entry is needed
 *     for this divergence specifically since ONLY the authoritative model's
 *     legacy behavior (warn-default, never blocking) is what the shadow
 *     hook actually compares against (A-9 below).
 *
 * Uses TargetState::poolBalance('pcie_lane') (U-V.2), which is
 * ResourceCatalog-driven and already mirrors PcieLaneBudgetValidator's own
 * budget (CPU pcie_lanes) and consumption (nic/hbacard/pciecard +
 * non-M.2 NVMe storage, via ResourceCatalog::consumesPcieLanes()/consumesStorage())
 * — see core/models/config/ResourceCatalog.php's class docblock (U-L.4/U-L.5).
 *
 * INV-7: no env read here. Since P9 there is no flag to read anyway — this rule
 * is the only add-time lane authority.
 */
final class PcieLaneBudgetRule implements RuleInterface
{
    public function id(): string
    {
        return 'pcie.lane_budget';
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
        $balance = $state->poolBalance('pcie_lane');

        if ($balance < 0) {
            $capacity = 0;
            foreach ($state->byResource('pcie_lane') as $row) {
                $capacity += (int)$row['capacity'];
            }
            $used = $capacity - $balance;

            // A zero budget is almost never "the cards are too big" — it is a missing
            // or lane-less CPU, since the CPU is the only provider of pcie_lane
            // (ResourceCatalog::providesCpu(); motherboard chipset lanes are absent
            // from every ims-data spec). Saying "0 total" alone sends people hunting
            // for a slot problem that isn't there.
            $cause = null;
            if ($capacity === 0) {
                $cause = empty($state->byType('cpu'))
                    ? 'no CPU in this configuration — the CPU provides the PCIe lanes, so add one before adding lane-consuming cards'
                    : 'the installed CPU spec declares no PCIe lanes';
            }

            $message = "PCIe lane budget exceeded: $capacity total, $used allocated"
                . ($cause !== null ? " — $cause" : '');

            return new RuleResult($this->id(), $this->severity(), false, $message,
                ['budget' => $capacity, 'used' => $used, 'over_by' => -$balance, 'cause' => $cause]);
        }

        // Most NVMe entries give no lane width, and those cost nothing above. Counted at the
        // usual x4 they may not fit. A warning only: a switched backplane shares lanes.
        $unstated = $this->nvmeWithoutWidth($state);
        if ($unstated > 0 && !empty($state->byType('cpu')) && $balance < $unstated * 4) {
            return new RuleResult($this->id(), Severity::WARNING, false,
                "PCIe lanes may run short: $unstated NVMe drive(s) have no lane width in the catalogue, and at x4 each they need "
                . ($unstated * 4) . " lanes where $balance are left",
                ['balance' => $balance, 'drives_without_width' => $unstated,
                    'recommendation' => 'Fine when the drives share lanes through a switched backplane; otherwise add a CPU or use fewer cards.']);
        }

        return new RuleResult($this->id(), $this->severity(), true, "PCIe lane budget OK (balance $balance)"
            . ($unstated > 0 ? ", not counting $unstated NVMe drive(s) with no lane width in the catalogue" : ''));
    }

    /** NVMe drives outside M.2 whose entry states no lanes, so ResourceCatalog charges none. */
    private function nvmeWithoutWidth(TargetState $state): int
    {
        require_once __DIR__ . '/../../shared/DataExtractionUtilities.php';
        static $dataUtils = null;
        $dataUtils = $dataUtils ?? new DataExtractionUtilities();
        $count = 0;
        foreach ($state->byType('storage') as $drive) {
            $spec = $dataUtils->getStorageByUUID($drive['spec_uuid']);
            $interface = is_array($spec) ? (string)($spec['interface'] ?? '') : '';
            if (stripos($interface, 'nvme') === false && stripos($interface, 'pcie') === false) {
                continue;
            }
            $formFactor = strtolower((string)($spec['form_factor'] ?? ''));
            if (strpos($formFactor, 'm.2') !== false || strpos($formFactor, 'm2') !== false
                || preg_match('/x\d+/i', $interface) || is_numeric($spec['pcie_lanes'] ?? null)) {
                continue;
            }
            $count++;
        }
        return $count;
    }
}
