<?php

require_once __DIR__ . '/../RuleInterface.php';
require_once __DIR__ . '/../RuleResult.php';
require_once __DIR__ . '/../Severity.php';
require_once __DIR__ . '/../Trigger.php';
require_once __DIR__ . '/../../shared/DataExtractionUtilities.php';
require_once __DIR__ . '/../../compatibility/NICPortTracker.php';

/**
 * RULE_MAP.md: net.sfp_port (E). Legacy: ServerBuilder::validateSFPAddition
 * (was lines 4460-4569) + NICPortTracker::isCompatible() (port-type matching
 * table, core/models/compatibility/NICPortTracker.php:206-256).
 *
 * Calls NICPortTracker::isCompatible() directly (a static, PDO-free method)
 * rather than re-porting its matching table into a local const: the table
 * already had one drift bug fixed in it (H5: SFP+/SFP28 cages missing
 * backward-compat with 1G SFP) and duplicating it here would reopen exactly
 * that risk class. Requiring the file does not construct NICPortTracker (its
 * constructor takes PDO; isCompatible() is called statically), so this rule
 * stays PDO-free.
 *
 * Legacy DISTINGUISHES two different "no parent" situations (RULE_MAP lists
 * no intentional diff here — this rule preserves that distinction exactly):
 *   - no parent_id at all -> legacy's TP-4A staged/unassigned workflow,
 *     explicitly ALLOWED (an SFP added before its NIC, auto-mapped later).
 *   - a parent_id reference that does not resolve to a NIC actually present
 *     in the state -> legacy hard-blocks ("Parent NIC ... not found in
 *     configuration"), ported here as the actual blocking case.
 */
final class NetSfpPortRule implements RuleInterface
{
    /** @var DataExtractionUtilities */
    private $dataUtils;

    public function __construct(?DataExtractionUtilities $dataUtils = null)
    {
        $this->dataUtils = $dataUtils ?? new DataExtractionUtilities();
    }

    public function id(): string
    {
        return 'net.sfp_port';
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
        return self::SCOPE_PAIR;
    }

    public function evaluate(TargetState $state): RuleResult
    {
        $portsSeenPerParent = [];
        $protocolWarning = null;
        $loose = [];

        foreach ($state->byType('sfp') as $sfp) {
            if ($sfp['parent_id'] === null) {
                $loose[] = $sfp['id']; // staged/unassigned -- allowed (TP-4A), told below
                continue;
            }

            $parentNic = $state->find($sfp['parent_id']);
            $isController = $parentNic !== null && $parentNic['component_type'] === 'hbacard';
            $controllerPorts = $isController
                ? NICPortTracker::controllerPorts($this->dataUtils->getHBACardByUUID($parentNic['spec_uuid'])) : null;
            $card = $isController ? 'controller card' : 'NIC';
            if ($isController && $controllerPorts === null) {
                return new RuleResult($this->id(), $this->severity(), false,
                    "SFP module {$sfp['id']} is recorded in a controller card that has no SFP ports",
                    ['sfp_id' => $sfp['id'], 'hba_id' => $parentNic['id']]);
            }
            if ($parentNic === null || (!$isController && $parentNic['component_type'] !== 'nic')) {
                return new RuleResult($this->id(), $this->severity(), false,
                    "Parent NIC not found in configuration for SFP {$sfp['id']}",
                    ['sfp_id' => $sfp['id']]);
            }

            if ($sfp['slot_ref'] !== null) {
                $key = $parentNic['id'] . '|' . $sfp['slot_ref'];
                if (isset($portsSeenPerParent[$key])) {
                    return new RuleResult($this->id(), $this->severity(), false,
                        "Port {$sfp['slot_ref']} on $card {$parentNic['id']} is already occupied",
                        ['sfp_id' => $sfp['id'], 'nic_id' => $parentNic['id'], 'port' => $sfp['slot_ref']]);
                }
                $portsSeenPerParent[$key] = true;
            }

            // An onboard port has no NIC catalog entry: its "onboard-…" uuid always
            // missed getNICByUUID(), so every check below was skipped and an optical
            // module passed on a copper LOM (QA-05). Its ports and connector come from
            // the board in this state instead, the same source providesOnboardNic() uses.
            $isOnboard = strpos((string)$parentNic['spec_uuid'], 'onboard-') === 0;
            if ($isController) {
                $nicSpec = $controllerPorts;
            } elseif ($isOnboard) {
                $nicSpec = $this->onboardNicSpec($state, (string)$parentNic['spec_uuid']);
            } else {
                $nicSpec = $this->dataUtils->getNICByUUID($parentNic['spec_uuid']);
            }
            $sfpSpec = $this->dataUtils->getSFPByUUID($sfp['spec_uuid']);
            // Onboard ports are judged at the rule's ERROR: swept across all 80 live
            // builds on 2026-10-10 first, none holds a module an onboard port refuses.
            $failSeverity = $this->severity();

            // The port INDEX must exist on this NIC. Occupancy alone never checked
            // that: replacing an 8-port NIC with a 4-port one left the modules on
            // ports 5-8 parented to a NIC that has no such ports, and every one of
            // them validated clean. Port count is the same `ports` field
            // ResourceCatalog::providesNic() expands into port_1..port_N.
            if ($sfp['slot_ref'] !== null && is_array($nicSpec) && isset($nicSpec['ports'])
                && is_numeric($nicSpec['ports'])) {
                $portCount = (int)$nicSpec['ports'];
                if (preg_match('/^(?:port_)?(\d+)$/i', (string)$sfp['slot_ref'], $m)) {
                    $portIndex = (int)$m[1];
                    if ($portIndex < 1 || $portIndex > $portCount) {
                        return new RuleResult($this->id(), $failSeverity, false,
                            "Port {$sfp['slot_ref']} does not exist on $card {$parentNic['id']}, which has $portCount port(s)",
                            ['sfp_id' => $sfp['id'], 'nic_id' => $parentNic['id'],
                                'port' => $sfp['slot_ref'], 'nic_port_count' => $portCount]);
                    }
                }
            }

            // The module must speak the NIC's protocol (IMS-07, 2026-12-19). A 16G Fibre
            // Channel optic fits an SFP+ cage, so the cage check below passed it in an
            // Ethernet NIC, where it never links. A module with no `protocols` recorded
            // is not judged. No SFP sat in any live build when this shipped, but it
            // still blocks only the operation on that module, so a build carrying one
            // can be corrected instead of frozen.
            $mismatch = $this->protocolMismatch($sfpSpec, $nicSpec);
            if ($mismatch !== null) {
                $subject = $state->subject();
                $severity = ($subject !== null && $subject['id'] !== $sfp['id']) ? Severity::WARNING : $failSeverity;
                $result = new RuleResult($this->id(), $severity, false,
                    "SFP module {$sfp['id']} is a {$mismatch['sfp']} optic and $card {$parentNic['id']} is {$mismatch['nic']}, so the link will not come up",
                    ['sfp_id' => $sfp['id'], 'nic_id' => $parentNic['id'], 'sfp_protocols' => $mismatch['sfp_list'],
                        'nic_protocols' => $mismatch['nic_list'],
                        'recommendation' => 'Use an optic made for ' . $mismatch['nic'] . ', or keep this one for a ' . $mismatch['sfp'] . ' adapter.']);
                if ($severity !== Severity::WARNING) {
                    return $result;
                }
                $protocolWarning = $protocolWarning ?? $result;
            }

            $nicPortType = is_array($nicSpec) ? ($nicSpec['port_type'] ?? null) : null;
            $sfpType = is_array($sfpSpec) ? ($sfpSpec['type'] ?? null) : null;

            if ($nicPortType === null || $sfpType === null) {
                continue; // spec incomplete -- not this rule's concern, matches legacy's fail-open-to-error-elsewhere posture
            }

            // A NIC that states `port_groups` (rNDC: 2x SFP+, 2x RJ45) has a cage per
            // port, so the port the module sits in decides. With no port named, any
            // SFP-capable port that accepts the module will do (the staged case).
            if (!empty($nicSpec['port_groups'])) {
                $layout = NICPortTracker::portLayout($nicSpec);
                $slotIndex = ($sfp['slot_ref'] !== null && preg_match('/^(?:port_)?(\d+)$/i', (string)$sfp['slot_ref'], $m))
                    ? (int)$m[1] : null;
                $cages = ($slotIndex !== null && isset($layout[$slotIndex]))
                    ? [$layout[$slotIndex]]
                    : array_values(array_unique($layout));

                $accepted = false;
                foreach ($cages as $cage) {
                    if (NICPortTracker::isCompatible($cage, $sfpType)) {
                        $accepted = true;
                        break;
                    }
                }
                if (!$accepted) {
                    $where = $slotIndex !== null && isset($layout[$slotIndex])
                        ? "port $slotIndex ({$layout[$slotIndex]}) on $card {$parentNic['id']}"
                        : "any port on $card {$parentNic['id']}";
                    return new RuleResult($this->id(), $this->severity(), false,
                        "SFP module type '$sfpType' is incompatible with $where",
                        ['sfp_id' => $sfp['id'], 'nic_id' => $parentNic['id'], 'sfp_type' => $sfpType,
                            'port' => $sfp['slot_ref'], 'nic_port_layout' => array_values($layout)]);
                }
                continue;
            }

            // A combo connector ("SFP28 / RJ45", "KR / SFP+") names the cages the port
            // may be built with; the module fits if any of them takes it. Passed whole,
            // isCompatible() refused every combo because the string contains "RJ45".
            $accepted = false;
            foreach (explode('/', (string)$nicPortType) as $cage) {
                if (trim($cage) !== '' && NICPortTracker::isCompatible($cage, $sfpType)) {
                    $accepted = true;
                    break;
                }
            }
            if (!$accepted) {
                return new RuleResult($this->id(), $failSeverity, false,
                    "SFP module type '$sfpType' is incompatible with "
                    . ($isOnboard ? 'onboard ' : '') . "$card port type '$nicPortType'",
                    ['sfp_id' => $sfp['id'], 'nic_id' => $parentNic['id'], 'sfp_type' => $sfpType, 'nic_port_type' => $nicPortType,
                        'recommendation' => 'Move the module to a NIC with an SFP cage that accepts ' . $sfpType . '.']);
            }
        }

        if ($protocolWarning !== null) {
            return $protocolWarning;
        }
        // Allowed while a build is put together, but a whole-build check has to say it.
        if ($loose && $state->subject() === null) {
            $n = count($loose);
            return new RuleResult($this->id(), Severity::WARNING, false,
                $n === 1 ? '1 SFP module is not in any port' : "$n SFP modules are not in any port",
                ['sfp_ids' => $loose,
                    'recommendation' => 'Remove the module and add it again into the port it sits in.']);
        }
        return new RuleResult($this->id(), $this->severity(), true, 'All SFP ports valid');
    }

    const PROTOCOL_NAMES = ['ethernet' => 'Ethernet', 'fc' => 'Fibre Channel', 'infiniband' => 'InfiniBand'];

    /**
     * The module's `protocols` against the NIC's (IMS-07). Every NIC in the catalogue is
     * an Ethernet adapter -- FCoE cards included, which carry Fibre Channel over Ethernet
     * optics -- so a NIC spec without `protocols` counts as Ethernet. A module without
     * `protocols` is unknown and never judged.
     *
     * @return array|null null when they share a protocol (or the module's is unknown)
     */
    private function protocolMismatch($sfpSpec, $nicSpec): ?array
    {
        $sfpList = is_array($sfpSpec) && is_array($sfpSpec['protocols'] ?? null)
            ? array_map('strtolower', $sfpSpec['protocols']) : [];
        if (!$sfpList) {
            return null;
        }
        $nicList = is_array($nicSpec) && is_array($nicSpec['protocols'] ?? null)
            ? array_map('strtolower', $nicSpec['protocols']) : ['ethernet'];
        if (array_intersect($sfpList, $nicList)) {
            return null;
        }
        $name = function (array $list) {
            return implode(' / ', array_map(function ($p) {
                return self::PROTOCOL_NAMES[$p] ?? $p;
            }, $list));
        };
        return ['sfp' => $name($sfpList), 'nic' => $name($nicList), 'sfp_list' => $sfpList, 'nic_list' => $nicList];
    }

    /**
     * {ports, port_type} for an onboard port, from networking.onboard_nics[n-1] of the
     * board in this state whose spec uuid the onboard uuid names. Null when it cannot
     * be resolved, which leaves the module unjudged exactly as before.
     */
    private function onboardNicSpec(TargetState $state, string $onboardUuid): ?array
    {
        require_once __DIR__ . '/../../config/ResourceCatalog.php';
        $parsed = ResourceCatalog::parseOnboardNicUuid($onboardUuid);
        if ($parsed === null) {
            return null;
        }
        foreach ($state->byType('motherboard') as $board) {
            if (stripos((string)$board['spec_uuid'], (string)$parsed['board_prefix']) !== 0) {
                continue;
            }
            $spec = $this->dataUtils->getMotherboardByUUID($board['spec_uuid']);
            $entry = is_array($spec) ? ($spec['networking']['onboard_nics'][$parsed['index'] - 1] ?? null) : null;
            if (!is_array($entry)) {
                return null;
            }
            return [
                'ports' => $entry['ports'] ?? null,
                'port_type' => $entry['port_type'] ?? $entry['connector'] ?? null,
            ];
        }
        return null;
    }
}
