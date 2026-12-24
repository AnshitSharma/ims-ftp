<?php
/**
 * Infrastructure Management System - Unified Slot Tracker
 * File: includes/models/UnifiedSlotTracker.php
 *
 * Unified tracker for both PCIe and Riser slot availability and assignments
 * Replaces: PCIeSlotTracker.php and ExpansionSlotTracker.php
 * Calculates slot usage on-demand from server configuration JSON columns
 */

require_once __DIR__ . '/../shared/DataExtractionUtilities.php';
require_once __DIR__ . '/../components/ComponentDataService.php';
require_once __DIR__ . '/../config/ResourceCatalog.php';
require_once __DIR__ . '/../server/ServerConfiguration.php';

class UnifiedSlotTracker {
    private $pdo;
    private $dataExtractor;
    private $componentDataService;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->dataExtractor = new DataExtractionUtilities();
        $this->componentDataService = ComponentDataService::getInstance();
    }

    /**
     * ---------------------------------------------------------------------
     * Slot-ID namespaces (audit D)
     * ---------------------------------------------------------------------
     * Three distinct namespaces exist, and two of them share a `riser_`
     * prefix. Testing them with bare strpos() conflated the last two, which
     * is the whole of finding D:
     *
     *   1. Motherboard PCIe slot   pcie_x16_slot_1
     *   2. Motherboard riser BAY   riser_x16_slot_1                 (a riser plugs in here)
     *   3. Riser-PROVIDED PCIe     riser_{riserUuid}_pcie_x16_slot_1 (a card plugs into the riser)
     *
     * Namespace 2 can never be mistaken for namespace 3: it carries `_slot_`
     * where the riser-provided pattern requires `_pcie_`, and UUIDs are
     * hex+hyphen so they contain no underscore. The discriminator is total.
     *
     * Every slot-namespace test in this class routes through these
     * helpers so the classification can never drift apart again.
     */

    /** Namespace 3 — a PCIe slot physically provided by an installed riser. */
    private static function isRiserProvidedPcieSlot($slotId) {
        return (bool)preg_match('/^riser_[a-z0-9-]+_pcie_/i', (string)$slotId);
    }

    /** Namespace 2 — a motherboard riser bay, which only a riser card occupies. */
    private static function isRiserBaySlot($slotId) {
        return strpos((string)$slotId, 'riser_') === 0
            && !self::isRiserProvidedPcieSlot($slotId);
    }

    /**
     * Get comprehensive Riser slot availability for a server configuration
     *
     * @param string $configUuid Server configuration UUID
     * @return array Riser slot availability details
     */
    public function getRiserSlotAvailability($configUuid) {
        try {
            // Step 1: Get motherboard from configuration
            $motherboard = $this->getMotherboardFromConfig($configUuid);

            if (!$motherboard) {
                return [
                    'success' => false,
                    'error' => 'No motherboard found in configuration',
                    'total_slots' => [],
                    'used_slots' => [],
                    'available_slots' => []
                ];
            }

            // Step 2: Load motherboard riser slots from JSON
            $totalRiserSlots = $this->loadMotherboardRiserSlots($motherboard['component_uuid']);

            if (!$totalRiserSlots['success']) {
                return [
                    'success' => false,
                    'error' => $totalRiserSlots['error'],
                    'no_slots' => !empty($totalRiserSlots['no_slots']),
                    'total_slots' => [],
                    'used_slots' => [],
                    'available_slots' => []
                ];
            }

            // Step 3: Get used riser slots from database
            $usedRiserSlots = $this->getUsedRiserSlots($configUuid);

            // Step 4: Calculate available riser slots
            $availableRiserSlots = $this->calculateAvailableSlots($totalRiserSlots['slots'], $usedRiserSlots);

            return [
                'success' => true,
                'total_slots' => $totalRiserSlots['slots'],
                'used_slots' => $usedRiserSlots,
                'available_slots' => $availableRiserSlots,
                'motherboard_uuid' => $motherboard['component_uuid']
            ];

        } catch (Exception $e) {
            error_log("UnifiedSlotTracker::getRiserSlotAvailability error: " . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Failed to get riser slot availability',
                'total_slots' => [],
                'used_slots' => [],
                'available_slots' => []
            ];
        }
    }

    /**
     * Get comprehensive M.2 slot availability for a server configuration
     * Includes M.2 slots from motherboard and expansion cards
     *
     * @param string $configUuid Server configuration UUID
     * @return array M.2 slot availability details
     */
    public function getM2SlotAvailability($configUuid) {
        try {
            // Step 1: Get motherboard from configuration
            $motherboard = $this->getMotherboardFromConfig($configUuid);

            if (!$motherboard) {
                return [
                    'success' => false,
                    'error' => 'No motherboard found in configuration',
                    'motherboard_slots' => [
                        'total' => 0,
                        'used' => 0,
                        'available' => 0
                    ],
                    'expansion_card_slots' => [
                        'total' => 0,
                        'used' => 0,
                        'available' => 0,
                        'providers' => []
                    ]
                ];
            }

            // Step 2: Load motherboard M.2 slots from JSON
            $mbM2Slots = $this->loadMotherboardM2Slots($motherboard['component_uuid']);

            // Step 3: Get M.2 storage currently in configuration
            $usedM2Slots = $this->getUsedM2Slots($configUuid);

            // Step 4: Calculate available motherboard M.2 slots
            $availableMotherboardSlots = max(0, $mbM2Slots['total'] - count($usedM2Slots['motherboard']));

            // Step 5: Get expansion cards providing M.2 slots
            $expansionCardProviders = $this->getM2SlotProvidingCards($configUuid);

            // Calculate total expansion slots
            $totalExpansionSlots = 0;
            $usedExpansionSlots = 0;
            foreach ($expansionCardProviders as $provider) {
                $totalExpansionSlots += $provider['m2_slots_provided'];
                $usedExpansionSlots += count($provider['used_slots']);
            }

            return [
                'success' => true,
                'motherboard_slots' => [
                    'total' => $mbM2Slots['total'],
                    'used' => count($usedM2Slots['motherboard']),
                    'available' => $availableMotherboardSlots,
                    'assignments' => $usedM2Slots['motherboard']
                ],
                'expansion_card_slots' => [
                    'total' => $totalExpansionSlots,
                    'used' => $usedExpansionSlots,
                    'available' => max(0, $totalExpansionSlots - $usedExpansionSlots),
                    'providers' => $expansionCardProviders
                ],
                'motherboard_uuid' => $motherboard['component_uuid']
            ];

        } catch (Exception $e) {
            error_log("UnifiedSlotTracker::getM2SlotAvailability error: " . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Failed to get M.2 slot availability',
                'motherboard_slots' => [
                    'total' => 0,
                    'used' => 0,
                    'available' => 0
                ],
                'expansion_card_slots' => [
                    'total' => 0,
                    'used' => 0,
                    'available' => 0,
                    'providers' => []
                ]
            ];
        }
    }

    /**
     * Get motherboard component from server configuration
     *
     * @param string $configUuid Server configuration UUID
     * @return array|null Motherboard component data
     */
    private function getMotherboardFromConfig($configUuid, $preloadedConfig = null) {
        try {
            // $preloadedConfig lets a caller that already holds the row reuse it
            // instead of re-issuing the SELECT (see getSlotAvailability).
            $config = $preloadedConfig ?: ServerConfiguration::loadByUuid($this->pdo, $configUuid);

            if (!$config) {
                error_log("UnifiedSlotTracker: Configuration $configUuid not found");
                return null;
            }

            // Get motherboard UUID from JSON column
            $motherboardUuid = $config->get('motherboard_uuid');

            if (empty($motherboardUuid)) {
                return null;
            }

            return [
                'component_uuid' => $motherboardUuid
            ];

        } catch (Exception $e) {
            error_log("Error getting motherboard: " . $e->getMessage());
            return null;
        }
    }

    /**
     * U-D.3b: config_components rows for one or more component types, re-presented in
     * the flat entry shape ('uuid', 'slot_position', 'quantity', 'serial_number') that
     * each caller below already indexes by.
     *
     * Shaped rather than typed on purpose: every call site used to decode one JSON
     * column and read those key names off its entries, so this keeps the loop bodies
     * unchanged and confines the migration to the line that produces the list.
     *
     * WHY SOME CALLERS PASS TWO TYPES. The retired pciecard_configurations column held
     * riser cards as well as plain PCIe cards -- ServerBuilder's writer put both there
     * -- and the 2026-08-14 split gave risers their own component_type. A reader after
     * riser BAYS (getUsedRiserSlots, getRiserCardsInConfig) must therefore ask for
     * ['risercard', 'pciecard'], or it stops seeing the very thing it is looking for.
     *
     * @param array    $configData server_configurations row
     * @param string[] $types      component types to include
     * @return array[] entries in the flat shape
     */
    private function routedTypes($configData, array $types) {
        if (!is_array($configData) || empty($configData['config_uuid']) || !$types) {
            return [];
        }

        require_once __DIR__ . '/../config/ConfigReadRouter.php';
        require_once __DIR__ . '/../server/ServerBuilder.php';
        $all = ConfigReadRouter::components(new ServerBuilder($this->pdo), $this->pdo, $configData);

        $entries = [];
        foreach ($all as $c) {
            if (!in_array($c['component_type'] ?? null, $types, true)) {
                continue;
            }
            $entry = [
                'uuid'          => $c['component_uuid'] ?? null,
                'quantity'      => $c['quantity'] ?? 1,
                'slot_position' => $c['slot_position'] ?? null,
                // Row identity, needed to scope a riser's provided PCIe slot ids to that
                // riser rather than to its model — see loadRiserCardProvidedPCIeSlots().
                'config_component_id' => $c['config_component_id'] ?? null,
            ];
            if (isset($c['serial_number'])) {
                $entry['serial_number'] = $c['serial_number'];
            }
            if (($c['component_type'] ?? null) === 'nic') {
                $entry['source_type'] = $c['source_type'] ?? 'component';
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * Load riser slots from motherboard JSON specifications
     *
     * @param string $motherboardUuid Motherboard UUID
     * @return array Total riser slots configuration
     */
    private function loadMotherboardRiserSlots($motherboardUuid) {
        try {
            $mbSpecs = $this->componentDataService->getComponentSpecifications('motherboard', $motherboardUuid);

            if (!$mbSpecs) {
                return [
                    'success' => false,
                    'error' => 'Motherboard specifications not found in JSON',
                    'slots' => []
                ];
            }

            // Check for riser_slots in expansion_slots
            $riserSlots = $mbSpecs['expansion_slots']['riser_slots'] ?? null;

            // If no riser_slots defined, check legacy riser_compatibility.max_risers
            if ($riserSlots === null) {
                $maxRisers = $mbSpecs['expansion_slots']['riser_compatibility']['max_risers'] ?? 0;

                if ($maxRisers > 0) {
                    // Generate riser slots from max_risers count (assume x16 for legacy).
                    // LEDGER NAMESPACE -- mirrors ResourceCatalog::motherboardRiserSlotRows().
                    $slots = ['x16' => []];
                    for ($i = 1; $i <= $maxRisers; $i++) {
                        $slots['x16'][] = "riser_{$i}_x16";
                    }

                    return [
                        'success' => true,
                        'slots' => $slots
                    ];
                }

                return [
                    'success' => false,
                    'error' => 'No riser slots defined in motherboard specifications',
                    // A board without riser bays, not a fault. Callers that only want
                    // capacity (the builder) read this; the rest keep success=false.
                    'no_slots' => true,
                    'slots' => []
                ];
            }

            // Process riser_slots array with size information.
            //
            // LEDGER NAMESPACE (2026-09-01): "riser_{index}_{size}", indexed across ALL
            // entries. This is ResourceCatalog::motherboardRiserSlotRows() reproduced
            // exactly -- the two MUST agree, so any change to one is a change to both.
            // It used to mint "riser_{size}_slot_{n}", numbered per width, which no
            // ledger provider row could ever match.
            $slots = [];
            $index = 1;

            foreach ($riserSlots as $slotConfig) {
                $count = $slotConfig['count'] ?? 1;
                $slotType = $slotConfig['type'] ?? 'PCIe x16 Riser';

                // Extract slot size from type
                $slotSize = 'x16'; // Default
                if (preg_match('/x(\d+)/i', $slotType, $matches)) {
                    $slotSize = 'x' . $matches[1];
                }

                // Initialize array for this slot size if not exists
                if (!isset($slots[$slotSize])) {
                    $slots[$slotSize] = [];
                }

                // Generate slot IDs for this type
                for ($i = 0; $i < $count; $i++) {
                    $slots[$slotSize][] = "riser_{$index}_{$slotSize}";
                    $index++;
                }
            }

            if (empty($slots)) {
                return [
                    'success' => false,
                    'error' => 'No riser slots defined in motherboard specifications',
                    'no_slots' => true,
                    'slots' => []
                ];
            }

            return [
                'success' => true,
                'slots' => $slots
            ];

        } catch (Exception $e) {
            error_log("Error loading motherboard riser slots: " . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Failed to load motherboard riser slots',
                'slots' => []
            ];
        }
    }

    /**
     * Get used riser slots from database
     *
     * @param string $configUuid Server configuration UUID
     * @return array Mapping of slot_id => component_uuid
     */
    private function getUsedRiserSlots($configUuid) {
        try {
            // Load configuration using ServerConfiguration class (JSON-based storage)
            $config = ServerConfiguration::loadByUuid($this->pdo, $configUuid);

            if (!$config) {
                error_log("UnifiedSlotTracker: Configuration $configUuid not found");
                return [];
            }

            $configData = $config->getData();
            $usedSlots = [];

            // Riser BAYS only (namespace 2). Audit D: this used to test the bare
            // `riser_` prefix, which also matched riser-PROVIDED PCIe slots
            // (namespace 3) -- so an ordinary card seated in a riser was counted
            // as consuming a motherboard riser bay it does not occupy, inflating
            // riser usage while that same card stayed invisible to
            // getUsedPCIeSlots(). One card, miscounted in both directions.
            {
                $pcieConfigs = $this->routedTypes($configData, ['risercard', 'pciecard']);
                {
                    foreach ($pcieConfigs as $pcie) {
                        if (!empty($pcie['slot_position']) &&
                            self::isRiserBaySlot($pcie['slot_position'])) {
                            $usedSlots[$pcie['slot_position']] = $pcie['uuid'];
                        }
                    }
                }
            }

            return $usedSlots;

        } catch (Exception $e) {
            error_log("Error getting used riser slots: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Calculate available slots by removing used slots from total
     *
     * @param array $totalSlots Total slots by size
     * @param array $usedSlots Used slot IDs
     * @return array Available slots by size
     */
    private function calculateAvailableSlots($totalSlots, $usedSlots) {
        $availableSlots = [];

        foreach ($totalSlots as $slotSize => $slotIds) {
            $availableSlots[$slotSize] = array_values(
                array_diff($slotIds, array_keys($usedSlots))
            );
        }

        return $availableSlots;
    }

    /**
     * Load M.2 slots from motherboard JSON specifications
     *
     * @param string $motherboardUuid Motherboard UUID
     * @return array M.2 slots information
     */
    private function loadMotherboardM2Slots($motherboardUuid) {
        try {
            $mbSpecs = $this->componentDataService->getComponentSpecifications('motherboard', $motherboardUuid);

            if (!$mbSpecs) {
                return [
                    'total' => 0,
                    'details' => []
                ];
            }

            // Extract M.2 slots from storage.nvme.m2_slots
            $m2Total = 0;
            $m2Details = [];

            if (isset($mbSpecs['storage']['nvme']['m2_slots']) && is_array($mbSpecs['storage']['nvme']['m2_slots'])) {
                foreach ($mbSpecs['storage']['nvme']['m2_slots'] as $slotConfig) {
                    $count = $slotConfig['count'] ?? 0;
                    $m2Total += $count;
                    $m2Details[] = [
                        'count' => $count,
                        'type' => $slotConfig['type'] ?? 'M.2 (NVMe)',
                        'form_factor' => $slotConfig['form_factor'] ?? '2280'
                    ];
                }
            }

            return [
                'total' => $m2Total,
                'details' => $m2Details
            ];

        } catch (Exception $e) {
            error_log("Error loading motherboard M.2 slots: " . $e->getMessage());
            return [
                'total' => 0,
                'details' => []
            ];
        }
    }

    /**
     * Get M.2 storage currently used in configuration
     *
     * @param string $configUuid Server configuration UUID
     * @return array M.2 assignments grouped by source (motherboard/expansion_card)
     */
    private function getUsedM2Slots($configUuid) {
        try {
            $config = ServerConfiguration::loadByUuid($this->pdo, $configUuid);

            if (!$config) {
                return [
                    'motherboard' => [],
                    'expansion_cards' => []
                ];
            }

            $configData = $config->getData();
            $usedM2 = [
                'motherboard' => [],
                'expansion_cards' => []
            ];

            // Get storage components from configuration
            {
                $storageConfigs = $this->routedTypes($configData, ['storage']);
                {
                    foreach ($storageConfigs as $storage) {
                        $storageUuid = $storage['uuid'] ?? null;
                        $slotPosition = $storage['slot_position'] ?? '';

                        if ($storageUuid) {
                            // Check if this is M.2 storage
                            $storageSpecs = $this->componentDataService->getComponentSpecifications('storage', $storageUuid);
                            if ($storageSpecs) {
                                $formFactor = strtolower($storageSpecs['form_factor'] ?? '');
                                if (strpos($formFactor, 'm.2') !== false || strpos($formFactor, 'm2') !== false) {
                                    // Determine source based on slot_position
                                    if (strpos($slotPosition, 'expansion') !== false ||
                                        strpos($slotPosition, 'pcie') !== false ||
                                        strpos($slotPosition, 'adapter') !== false ||
                                        strpos($slotPosition, 'card') !== false) {
                                        $usedM2['expansion_cards'][] = [
                                            'uuid' => $storageUuid,
                                            'model' => $storageSpecs['model'] ?? 'Unknown',
                                            'slot_position' => $slotPosition
                                        ];
                                    } else {
                                        $usedM2['motherboard'][] = [
                                            'uuid' => $storageUuid,
                                            'model' => $storageSpecs['model'] ?? 'Unknown',
                                            'slot_position' => $slotPosition
                                        ];
                                    }
                                }
                            }
                        }
                    }
                }
            }

            return $usedM2;

        } catch (Exception $e) {
            error_log("Error getting used M.2 slots: " . $e->getMessage());
            return [
                'motherboard' => [],
                'expansion_cards' => []
            ];
        }
    }

    /**
     * Get expansion cards that provide M.2 slots
     *
     * @param string $configUuid Server configuration UUID
     * @return array Array of M.2-capable expansion cards with slot info
     */
    private function getM2SlotProvidingCards($configUuid) {
        try {
            $config = ServerConfiguration::loadByUuid($this->pdo, $configUuid);

            if (!$config) {
                return [];
            }

            $configData = $config->getData();
            $m2Cards = [];

            // Check PCIe cards for M.2 provision capability
            {
                $pcieConfigs = $this->routedTypes($configData, ['risercard', 'pciecard']);
                {
                    foreach ($pcieConfigs as $pcie) {
                        $pcieUuid = $pcie['uuid'] ?? null;
                        if ($pcieUuid) {
                            $pcieSpecs = $this->componentDataService->getComponentSpecifications('pciecard', $pcieUuid);
                            if ($pcieSpecs && isset($pcieSpecs['m2_slots']) && $pcieSpecs['m2_slots'] > 0) {
                                // This card provides M.2 slots - count how many are used
                                $usedM2 = $this->countM2SlotsOnCard($pcieUuid, $configData);
                                $m2Cards[] = [
                                    'card_uuid' => $pcieUuid,
                                    'model' => $pcieSpecs['model'] ?? 'Unknown',
                                    'm2_slots_provided' => $pcieSpecs['m2_slots'],
                                    'used_slots' => array_fill(0, $usedM2, true), // Array with n elements
                                    'form_factors' => $pcieSpecs['m2_form_factors'] ?? [],
                                    'slot_position' => $pcie['slot_position'] ?? 'N/A'
                                ];
                            }
                        }
                    }
                }
            }

            return $m2Cards;

        } catch (Exception $e) {
            error_log("Error getting M.2 slot providing cards: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Count how many M.2 slots are used on a specific card
     *
     * @param string $cardUuid PCIe card UUID
     * @param array $configData Configuration data
     * @return int Number of used M.2 slots
     */
    private function countM2SlotsOnCard($cardUuid, $configData) {
        $count = 0;

        {
            $storageConfigs = $this->routedTypes($configData, ['storage']);
            {
                foreach ($storageConfigs as $storage) {
                    $storageUuid = $storage['uuid'] ?? null;
                    $slotPosition = $storage['slot_position'] ?? '';

                    if ($storageUuid && strpos($slotPosition, $cardUuid) !== false) {
                        // Check if this is M.2 storage
                        $storageSpecs = $this->componentDataService->getComponentSpecifications('storage', $storageUuid);
                        if ($storageSpecs) {
                            $formFactor = strtolower($storageSpecs['form_factor'] ?? '');
                            if (strpos($formFactor, 'm.2') !== false || strpos($formFactor, 'm2') !== false) {
                                $count++;
                            }
                        }
                    }
                }
            }
        }

        return $count;
    }

    /**
     * UNIFIED METHOD: Count M.2 slots currently used by existing storage
     *
     * @param string $configUuid Server configuration UUID
     * @return int Number of M.2 slots in use
     */
    public function countUsedM2Slots($configUuid) {
        try {
            $availability = $this->getM2SlotAvailability($configUuid);
            if (!$availability['success']) {
                return 0;
            }
            return $availability['motherboard_slots']['used'] + $availability['expansion_card_slots']['used'];
        } catch (Exception $e) {
            error_log("Error counting used M.2 slots: " . $e->getMessage());
            return 0;
        }
    }
}
?>
