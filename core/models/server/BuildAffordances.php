<?php
/**
 * BuildAffordances — which component types a server build can currently accept.
 *
 * The builder UI used to offer all 11 component types unconditionally, so it
 * would invite an SFP module onto a copper-only build, or a PCIe card onto a
 * board with no PCIe slots, and only find out at add time when the engine said
 * no. This class answers that question up front.
 *
 * It holds NO hardware knowledge of its own. Every rule delegates to the
 * authority that already owns it:
 *
 *   PCIe slots (board + riser-provided, minus socket-gated)  ServerBuilder::getSlotTracking()
 *   Riser bays                                               ServerBuilder::getSlotTracking()
 *   Special connectors (rNDC, OCP 3.0, PERC Mini...)         ServerBuilder::getSlotTracking()
 *   Which NIC cages accept an SFP                            NICPortTracker
 *   Storage form factors                                     DataExtractionUtilities
 *
 * The slot/network structures are passed IN rather than recomputed: the only
 * caller (handleGetConfiguration) already has them, and this runs on every
 * server-get-config.
 *
 * TWO INDEPENDENT FACTS PER TYPE — collapsing them gets the UI wrong either way:
 *
 *   available : this build has capacity of that kind AT ALL   -> render the row
 *   can_add   : that capacity has a FREE unit right now       -> render the add button
 *
 * A board with three PCIe slots, all occupied, is available && !can_add: the row
 * stays with all three cards listed and removable, and only the add button is
 * withheld. A board with zero PCIe slots is !available: no row at all, until a
 * riser card provides some.
 */

require_once __DIR__ . '/../compatibility/NICPortTracker.php';
require_once __DIR__ . '/../shared/DataExtractionUtilities.php';

class BuildAffordances {

    /**
     * Types always offered, regardless of build state. These are the parts a
     * server is built OUT OF rather than parts that plug INTO something else,
     * so nothing can gate them.
     */
    const BASE_TYPES = ['cpu', 'motherboard', 'ram', 'chassis', 'storage'];

    /** Types that consume a PCIe slot (board-provided or riser-provided). */
    const PCIE_CONSUMERS = ['pciecard', 'nic', 'hbacard'];

    /** Drive form factors that need a caddy to reach a bay. */
    const CADDY_FORM_FACTORS = ['2.5', '3.5'];

    private $pdo;
    private $dataUtils;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->dataUtils = new DataExtractionUtilities($pdo);
    }

    /**
     * @param string     $configUuid
     * @param array      $components      $details['components'], keyed by type
     * @param array      $slotTracking    ServerBuilder::getSlotTracking() output
     * @param array      $networkConfig   ServerBuilder::getNetworkConfiguration() output
     * @param array|null $motherboardSpec ServerBuilder::getMotherboardSpecForConfig()
     * @return array<string, array{available:bool, can_add:bool, gate:string,
     *                             capacity:?array, reason:?string}>
     */
    public function forConfiguration($configUuid, array $components, array $slotTracking, array $networkConfig, $motherboardSpec = null) {
        $options = [];

        foreach (self::BASE_TYPES as $type) {
            $options[$type] = $this->option(true, true, 'base');
        }

        $hasMotherboard = !empty($components['motherboard']);

        // RAM and CPU are base parts, but they are also the two whose capacity the
        // board states outright. Overriding here rather than dropping them from
        // BASE_TYPES keeps that list meaning what it says -- and keeps the fallback
        // an unconditional base option, so a build with no board or no readable spec
        // behaves exactly as it did before these gates existed.
        $options['ram'] = $this->boardCapacityOption(
            $options['ram'], $motherboardSpec, ['memory', 'slots'],
            $this->installedUnits($components, 'ram'), 'dimm_slot', 'DIMM slot'
        );
        $options['cpu'] = $this->boardCapacityOption(
            $options['cpu'], $motherboardSpec, ['socket', 'count'],
            $this->installedUnits($components, 'cpu'), 'cpu_socket', 'CPU socket'
        );

        $options['risercard'] = $this->slotOption(
            $slotTracking['riser'] ?? [],
            $hasMotherboard,
            'riser_slot',
            'riser bay'
        );

        $pcieOption = $this->slotOption(
            $slotTracking['pcie'] ?? [],
            $hasMotherboard,
            'pcie_slot',
            'PCIe slot'
        );
        foreach (self::PCIE_CONSUMERS as $type) {
            $options[$type] = $this->withConnectors($pcieOption, $type, $slotTracking['dedicated'] ?? []);
        }

        $options['sfp'] = $this->sfpOption($networkConfig, $components);
        $options['caddy'] = $this->caddyOption($components);

        $this->stampRequired($options);

        return $options;
    }

    /**
     * Stamp each option with whether finalize actually demands that type.
     *
     * The builder used to carry its own `required` literal in
     * build-state.js's COMPONENT_CATALOG, and the two lists had drifted: the
     * client marked `storage` and `nic` optional while SystemRequiredSetRule
     * demands both. The visible consequence was a build the builder called
     * complete and compatible that server-finalize-config then refused.
     *
     * The list is read from the rule itself rather than copied, so there is one
     * owner. Loaded defensively and omitted entirely if the rule class cannot be
     * reached: an absent `required` key means "no opinion", and BuildState then
     * falls back to its own catalog exactly as it does for a backend that
     * predates this field. Never guess here — a wrong `true` blocks a finalize
     * the engine would have allowed.
     */
    private function stampRequired(array &$options) {
        if (!class_exists('SystemRequiredSetRule')) {
            $rulePath = __DIR__ . '/../validation/rules/SystemRequiredSetRule.php';
            if (is_readable($rulePath)) {
                require_once $rulePath;
            }
        }

        if (!class_exists('SystemRequiredSetRule')) {
            return;
        }

        $required = SystemRequiredSetRule::REQUIRED_TYPES;
        foreach ($options as $type => $option) {
            $options[$type]['required'] = in_array($type, $required, true);
        }
    }

    /**
     * A tracker failure with a board present is a real fault (specs unreadable,
     * exception) -> FAIL OPEN. The type stays offered and add-time validation
     * remains the real gate, because a builder that silently loses half its
     * options is a worse failure than an add that comes back with a clear message.
     * With no board there is nothing to plug into, so the option is hidden.
     *
     * A board with no slots is not a failure: it arrives as success with
     * total_count 0 and is hidden below. PCIe used to need a special case here,
     * matching the tracker's "No PCIe slots defined" text, because that tracker
     * reported riser-only boards as a failure. PCIe now comes from the engine's
     * ledger (ServerBuilder::slotLedger()), which reports that board's
     * zero direct slots plus whatever its risers provide.
     */
    private function slotOption(array $slotBlock, $hasMotherboard, $gate, $slotNoun) {
        $succeeded = !empty($slotBlock['success']);

        if (!$succeeded) {
            if ($hasMotherboard) {
                return $this->option(true, true, $gate, null, null, 'unknown');
            }
            return $this->option(false, false, $gate,
                ['total' => 0, 'used' => 0, 'available' => 0]);
        }

        $total = (int)($slotBlock['total_count'] ?? 0);
        $used = (int)($slotBlock['used_count'] ?? 0);
        $free = (int)($slotBlock['available_count'] ?? 0);

        $capacity = ['total' => $total, 'used' => $used, 'available' => $free];

        if ($total <= 0) {
            return $this->option(false, false, $gate, $capacity);
        }
        if ($free <= 0) {
            return $this->option(true, false, $gate, $capacity,
                sprintf('%d/%d %ss in use', $used, $total, $slotNoun));
        }

        return $this->option(true, true, $gate, $capacity);
    }

    /**
     * A network card or controller can also sit in a special connector of the board,
     * so full (or no) PCIe slots do not close the type while one of those is free.
     */
    private function withConnectors(array $option, $type, array $connectors) {
        $own = array_filter($connectors, static function ($connector) use ($type) {
            return $connector['component_type'] === $type;
        });
        if (!$own || $option['can_add']) {
            return $option;
        }
        $free = array_filter($own, static function ($connector) {
            return $connector['unit'] === null;
        });
        if ($free) {
            return $this->option(true, true, 'dedicated_slot', $option['capacity']);
        }
        return $this->option(true, false, $option['gate'], $option['capacity'],
            $option['reason'] ?? implode(', ', array_column($own, 'label')) . ' in use');
    }

    /**
     * SFP modules need a NIC with an optical cage. NICPortTracker owns the cage
     * matrix, and returns an empty list for RJ45 — so "does any installed NIC
     * accept an SFP at all" is exactly "is that list non-empty for some NIC".
     *
     * Delegating rather than pattern-matching the connector string keeps this
     * gate consistent with what the engine will actually allow at add time. It
     * inherits the matrix's exact-match behaviour, which is the point: the UI must
     * never be more permissive than the engine.
     *
     * A card with mixed ports (an rNDC with 2x SFP+ and 2x RJ45) states them in
     * `port_groups`, and NICPortTracker::portLayout() resolves the cage of each
     * port, so only the SFP ports count here. A combo string like "SFP28 / RJ45"
     * with no `port_groups` is still not a cage, and offers nothing.
     *
     * Onboard NICs carry the cage in `connector` (sourced from the motherboard
     * spec); add-in NICs carry it in `port_type`.
     */
    private function sfpOption(array $networkConfig, array $components = []) {
        $nics = $networkConfig['nics'] ?? [];

        $cageCount = 0;
        $freePorts = 0;
        $totalPorts = 0;

        foreach ($nics as $nic) {
            $specs = $nic['specifications'] ?? [];
            $sfpPorts = NICPortTracker::sfpPortIndexes($specs);

            if (empty($sfpPorts)) {
                continue;
            }

            $cageCount++;
            $totalPorts += count($sfpPorts);

            // port_mapping is added by getNetworkConfiguration(); absent means
            // nothing is assigned yet, so every port is free.
            $mapping = $nic['port_mapping'] ?? [];
            $occupied = 0;
            foreach ($mapping as $index => $port) {
                if (($port['status'] ?? '') === 'occupied' && in_array((int)$index, $sfpPorts, true)) {
                    $occupied++;
                }
            }
            $freePorts += max(0, count($sfpPorts) - $occupied);
        }

        // Fibre Channel controllers have SFP ports too.
        foreach ($components['hbacard'] ?? [] as $hba) {
            $ports = NICPortTracker::controllerPorts(
                ComponentDataService::getInstance()->getComponentSpecifications('hbacard', (string)($hba['uuid'] ?? $hba['component_uuid'] ?? ''))
            );
            if ($ports === null) {
                continue;
            }
            $cageCount++;
            $totalPorts += $ports['ports'];
            $rowId = (int)($hba['config_component_id'] ?? 0);
            $occupied = count(array_filter($components['sfp'] ?? [], static function ($sfp) use ($rowId) {
                return $rowId > 0 && (int)($sfp['parent_component_id'] ?? 0) === $rowId;
            }));
            $freePorts += max(0, $ports['ports'] - $occupied);
        }

        if ($cageCount === 0) {
            return $this->option(false, false, 'nic_cage');
        }

        $capacity = [
            'total' => $totalPorts,
            'used' => $totalPorts - $freePorts,
            'available' => $freePorts
        ];

        if ($freePorts <= 0) {
            return $this->option(true, false, 'nic_cage', $capacity,
                sprintf('%d/%d SFP ports in use', $capacity['used'], $totalPorts));
        }

        return $this->option(true, true, 'nic_cage', $capacity);
    }

    /**
     * Caddies carry a drive into a bay, so the option appears once a drive that
     * needs carrying is installed. M.2 / add-in-card storage never needs one.
     *
     * Always addable once visible: caddy count versus drive count is a warning
     * (StorageCaddyPairingRule, via the ValidationEngine rule registry -- the
     * getConfigurationWarnings() this used to cite was deleted with P9), not a
     * hard capacity, so it must not masquerade as one by disabling the button.
     */
    private function caddyOption(array $components) {
        $bayDrives = 0;

        foreach ($components['storage'] ?? [] as $storage) {
            $uuid = $storage['uuid'] ?? null;
            if (!$uuid) {
                continue;
            }

            $specs = $this->dataUtils->getStorageByUUID($uuid);
            if (!$specs) {
                continue;
            }

            $formFactor = strtolower($specs['form_factor'] ?? '');
            foreach (self::CADDY_FORM_FACTORS as $needle) {
                if (strpos($formFactor, $needle) !== false) {
                    $bayDrives++;
                    break;
                }
            }
        }

        if ($bayDrives === 0) {
            return $this->option(false, false, 'storage_form_factor');
        }

        $installed = count($components['caddy'] ?? []);

        return $this->option(true, true, 'storage_form_factor', [
            'total' => $bayDrives,
            'used' => $installed,
            'available' => max(0, $bayDrives - $installed)
        ]);
    }

    /**
     * Gate a base type on a capacity the motherboard spec states directly
     * (memory.slots, socket.count).
     *
     * FAILS OPEN, deliberately, and returns $base untouched whenever the board
     * cannot answer: no board yet, no readable spec, or a spec whose figure is
     * absent or non-numeric. RAM and CPU are required parts -- a builder that
     * refused to add them because a spec file was unreadable would be a far worse
     * failure than an add that comes back with the engine's own message. Add-time
     * validation (the ValidationEngine rule registry -- see RULE_MAP.md) remains
     * the real gate; this only decides whether the button is offered.
     * (ServerBuilder::validateComponentQuantity(), named here historically, was
     * deleted with addComponent(); it is not what gates adds today.)
     *
     * `available` stays true throughout: these rows always render. Only `can_add`
     * closes, which is the same available/can_add split slotOption() applies.
     *
     * @param array      $base   the unconditional option to fall back to
     * @param array|null $spec   resolved motherboard spec
     * @param array      $path   where the total lives in the spec, e.g. ['memory','slots']
     * @param int        $used   units already installed
     */
    private function boardCapacityOption(array $base, $spec, array $path, $used, $gate, $slotNoun) {
        if (!is_array($spec)) {
            return $base;
        }

        $total = $spec;
        foreach ($path as $key) {
            if (!is_array($total) || !isset($total[$key])) {
                return $base;
            }
            $total = $total[$key];
        }

        if (!is_numeric($total) || (int)$total <= 0) {
            return $base;
        }

        $total = (int)$total;
        $capacity = [
            'total' => $total,
            'used' => $used,
            'available' => max(0, $total - $used)
        ];

        if ($used >= $total) {
            return $this->option(true, false, $gate, $capacity,
                sprintf('%d/%d %ss in use', $used, $total, $slotNoun));
        }

        return $this->option(true, true, $gate, $capacity);
    }

    /**
     * Units of a type installed, summing each entry's own quantity rather than
     * counting entries -- one entry of quantity 4 occupies four slots. Mirrors
     * ServerBuilder::sumEntryQuantities(), which the add-time check budgets with.
     */
    private function installedUnits(array $components, $type) {
        $used = 0;
        foreach ($components[$type] ?? [] as $entry) {
            $quantity = $entry['quantity'] ?? 1;
            $used += is_numeric($quantity) ? max(1, (int)$quantity) : 1;
        }
        return $used;
    }

    private function option($available, $canAdd, $gate, $capacity = null, $reason = null, $state = null) {
        return [
            'available' => (bool)$available,
            'can_add' => (bool)$canAdd,
            'gate' => $gate,
            'capacity' => $capacity,
            'reason' => $reason,
            'state' => $state // 'unknown' when a tracker failed and we failed open
        ];
    }
}
