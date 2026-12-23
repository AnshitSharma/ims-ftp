<?php

require_once __DIR__ . '/../RuleInterface.php';
require_once __DIR__ . '/../RuleResult.php';
require_once __DIR__ . '/../Severity.php';
require_once __DIR__ . '/../Trigger.php';

/**
 * RULE_MAP.md: system.psu_capacity (E). Legacy's checkPowerCompatibilityDetailed()
 * (was ~5706) budgets estimated draw against the chassis PSU's nameplate
 * wattage at an 85% continuous ceiling but only ever feeds a compatibility
 * SCORE, never a block (audit V-4: "scoring only"). RULE_MAP: scoring -> E.
 * (That score -- calculateHardwareCompatibilityScore() -- was removed on
 * 2026-08-23 by owner decision; this rule is now the only consumer of the
 * 85% budget, and the threshold formula below is its surviving record.)
 *
 * DOCUMENTED DEVIATION (see ResourceCatalog's class docblock, "cpu/storage/
 * nic/hbacard/pciecard CONSUME psu_watt" note, for the full reasoning): this
 * rule's wattage sum comes from ResourceCatalog::consumes(), which reads each
 * component's OWN structured ims-data power field. Legacy's estimate instead
 * regexes the free-text `Notes` column on each PHYSICAL UNIT (2.5W/core cpu,
 * 1W/4GB ram, flat 8W/12W SSD/HDD) — data TargetState/ResourceCatalog cannot
 * see (spec_uuid-only design, INV-1). This rule is therefore NOT expected to
 * numerically match legacy's estimate on the same fixture; it reuses the same
 * 85%-continuous-ceiling threshold formula on a catalog-native number instead.
 * Flagged for human review in the U-R.7 handoff, same posture as
 * storage.interface_path's SAS-backplane gap and net.nic_requirements' SR-IOV
 * gap from the prior session.
 */
final class SystemPsuCapacityRule implements RuleInterface
{
    /** Matches checkPowerCompatibilityDetailed()'s 85% continuous-ceiling budget. */
    const USABLE_FRACTION = 0.85;

    /** Usual draw of a part whose catalogue entry has no figure. Only ever warns. */
    const TYPICAL_WATTS = ['ram' => 5, 'storage' => 8, 'nic' => 12, 'hbacard' => 12, 'pciecard' => 12];

    public function id(): string
    {
        return 'system.psu_capacity';
    }

    public function severity(): string
    {
        return Severity::ERROR;
    }

    public function triggers(): array
    {
        return [Trigger::VALIDATE, Trigger::FINALIZE];
    }

    public function scope(): string
    {
        return self::SCOPE_RESOURCE;
    }

    public function evaluate(TargetState $state): RuleResult
    {
        $psuRows = $state->byResource('psu_watt');
        if (empty($psuRows)) {
            return $this->unknownBudget($state);
        }

        $capacity = 0;
        foreach ($psuRows as $row) {
            $capacity += (int)$row['capacity'];
        }
        $usable = (int)round($capacity * self::USABLE_FRACTION);
        // TargetState::poolBalance() = capacity - consumed, so consumed = capacity - balance.
        $consumed = $capacity - $state->poolBalance('psu_watt');

        if ($consumed > $usable) {
            return new RuleResult($this->id(), $this->severity(), false,
                "Estimated power draw ({$consumed}W) exceeds the chassis PSU usable capacity ({$usable}W of {$capacity}W rated, 85% continuous ceiling)",
                ['rated_watts' => $capacity, 'usable_watts' => $usable, 'consumed_watts' => $consumed, 'over_by' => $consumed - $usable]);
        }

        [$missing, $allowance] = self::withoutFigure($state);
        $details = ['rated_watts' => $capacity, 'usable_watts' => $usable, 'consumed_watts' => $consumed,
            'parts_without_figure' => $missing, 'typical_watts_for_those' => $allowance];
        if ($missing > 0 && ($consumed === 0 || $consumed + $allowance > $usable)) {
            return new RuleResult($this->id(), Severity::WARNING, false,
                "Power draw is not fully known: {$consumed}W counted, and $missing part(s) have no power figure (about {$allowance}W more). "
                . "The chassis can supply {$usable}W",
                $details + ['recommendation' => 'Check the real power draw before this server goes live.']);
        }

        return new RuleResult($this->id(), $this->severity(), true,
            "PSU capacity OK ({$consumed}W of {$usable}W usable, {$capacity}W rated)"
            . ($missing > 0 ? "; $missing part(s) have no power figure, about {$allowance}W more" : ''),
            $details);
    }

    /**
     * What the known figures add up to, for showing beside a build.
     *
     * @return array{total_watts:int, parts_without_figure:int, typical_watts_for_those:int}
     */
    public static function draw(TargetState $state): array
    {
        $capacity = 0;
        foreach ($state->byResource('psu_watt') as $row) {
            $capacity += (int)$row['capacity'];
        }
        [$missing, $allowance] = self::withoutFigure($state);
        return [
            'total_watts' => $capacity - $state->poolBalance('psu_watt'),
            'parts_without_figure' => $missing,
            'typical_watts_for_those' => $allowance,
        ];
    }

    /** @return int[] [parts counted as 0 W above, their usual draw together] */
    private static function withoutFigure(TargetState $state): array
    {
        require_once __DIR__ . '/../../config/ResourceCatalog.php';
        static $catalog = null;
        $catalog = $catalog ?? new ResourceCatalog();
        $missing = 0;
        $watts = 0;
        foreach (self::TYPICAL_WATTS as $type => $typical) {
            foreach ($state->byType($type) as $part) {
                if (strpos((string)$part['spec_uuid'], 'onboard-') === 0) {
                    continue; // part of the board
                }
                try {
                    $figures = array_filter($catalog->consumes($type, $part['spec_uuid']), static function ($row) {
                        return $row['resource'] === 'psu_watt' && $row['amount'] > 0;
                    });
                } catch (\Throwable $e) {
                    $figures = [];
                }
                if (!$figures) {
                    $missing++;
                    $watts += $typical;
                }
            }
        }
        return [$missing, $watts];
    }

    /**
     * No PSU wattage to budget against (IMS-11, 2026-12-19).
     *
     * This used to pass in silence, so a build on a chassis the catalogue gives no PSU
     * figure for read as "power OK". Now it says the budget is unknown, as a WARNING:
     * a catalogue gap is never a reason to refuse a build. A blade or modular node
     * (FC630 in its FX2 enclosure) has no PSU of its own -- the enclosure powers it --
     * so for those the pass stays, with the reason. Live sweep before shipping: 24
     * builds have no figure, 16 of them FC630 nodes; the other 8 now show the warning.
     */
    private function unknownBudget(TargetState $state): RuleResult
    {
        $chassisRows = $state->byType('chassis');
        if (empty($chassisRows)) {
            return new RuleResult($this->id(), $this->severity(), true, 'No chassis PSU wattage to budget against');
        }

        require_once __DIR__ . '/../../shared/DataExtractionUtilities.php';
        static $dataUtils = null;
        $dataUtils = $dataUtils ?? new DataExtractionUtilities();
        $spec = $dataUtils->getChassisSpecifications($chassisRows[0]['spec_uuid']);
        $kind = is_array($spec)
            ? strtolower(($spec['type'] ?? '') . ' ' . ($spec['chassis_type'] ?? '') . ' ' . ($spec['form_factor'] ?? ''))
            : '';
        if (preg_match('/blade|modular|node|sled/', $kind)) {
            return new RuleResult($this->id(), $this->severity(), true,
                'Powered by its enclosure: a blade or modular node has no PSU of its own to budget');
        }

        $name = is_array($spec) ? trim(($spec['brand'] ?? '') . ' ' . ($spec['model'] ?? '')) : '';
        return new RuleResult($this->id(), Severity::WARNING, false,
            'Power budget unknown: the catalogue has no PSU wattage for ' . ($name !== '' ? "the $name chassis" : 'this chassis'),
            ['recommendation' => 'Add the PSU wattage to the chassis spec so the power draw can be checked.']);
    }
}
