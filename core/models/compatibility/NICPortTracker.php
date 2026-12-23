<?php
/**
 * NIC Port Tracker
 *
 * Stateless calculator for tracking NIC port assignments and SFP compatibility.
 *
 * Data Source: config_components rows, read through ServerState / ConfigReadRouter
 *              (U-D.3b; was server_configurations.sfp_configuration + nic_config)
 * Purpose: Track which SFPs are assigned to which NIC ports
 */

require_once(__DIR__ . '/../components/ComponentDataService.php');
require_once(__DIR__ . '/ServerState.php');

class NICPortTracker {
    private $pdo;
    private $componentDataService;

    /**
     * A controller card whose outside ports are SFP cages (a Fibre Channel HBA), read as
     * the port fields a network card has. Null for every other controller: SAS cards
     * with outside ports use SFF connectors, which take no module.
     */
    public static function controllerPorts($hbaSpec): ?array
    {
        if (!is_array($hbaSpec) || (int)($hbaSpec['external_ports'] ?? 0) < 1
            || !preg_match('/^\s*(Q?SFP(?:\+|28|56)?)(?![A-Z0-9])/i', (string)($hbaSpec['connector_type'] ?? ''), $m)) {
            return null;
        }
        $spec = ['ports' => (int)$hbaSpec['external_ports'], 'port_type' => strtoupper($m[1])];
        if (stripos((string)($hbaSpec['protocol'] ?? ''), 'fibre channel') !== false) {
            $spec['protocols'] = ['fc'];
        }
        return $spec;
    }

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->componentDataService = ComponentDataService::getInstance();
    }

    /**
     * Check if an SFP type is compatible with a NIC port type
     *
     * Compatibility Matrix:
     * - SFP+ port: Accepts SFP+ only
     * - SFP28 port: Accepts SFP28 and SFP+ (backward compatible)
     * - QSFP+ port: Accepts QSFP+ only
     * - QSFP28 port: Accepts QSFP28 and QSFP+ (backward compatible)
     * - QSFP56 port: Accepts QSFP56, QSFP28, QSFP+ (backward compatible)
     * - RJ45 port: No SFP compatibility
     *
     * @param string $nicPortType NIC port type (e.g., "SFP+", "SFP28")
     * @param string $sfpType SFP module type (e.g., "SFP+", "SFP28")
     * @return bool True if compatible
     */
    public static function isCompatible($nicPortType, $sfpType) {
        // Normalize to uppercase for comparison
        $nicPortType = strtoupper(trim($nicPortType));
        $sfpType = strtoupper(trim($sfpType));

        // RJ45 ports don't accept SFPs. Substring test, not an exact one: cage
        // strings arrive as "RJ45", "RJ-45", "4x RJ45" and similar.
        if (strpos($nicPortType, 'RJ45') !== false || strpos($nicPortType, 'RJ-45') !== false) {
            return false;
        }

        // Exact match is always compatible, including cage types the matrix
        // below does not enumerate.
        if ($nicPortType === $sfpType) {
            return true;
        }

        return in_array($sfpType, self::compatibilityMatrix()[$nicPortType] ?? [], true);
    }

    /**
     * THE cage -> accepted module matrix. Single authority for all three
     * directions: isCompatible(), getCompatibleSfpTypes() and the inverted
     * getCompatiblePortTypesForSFP().
     *
     * Unified 2026-09-13. isCompatible() used to carry its own hand-written
     * chain of if-statements, which had already drifted from this map: it
     * omitted QSFP+ from the OSFP row, so the listing offered a QSFP+ module
     * for an OSFP cage and the add then refused it.
     *
     * OPEN HARDWARE QUESTION on the OSFP row: an OSFP cage takes a QSFP-family
     * module only through a physical adapter, and we hold no adapter record to
     * check against. The permissive row below is preserved as-is so this
     * unification changes no verdict; tightening it is a policy decision.
     *
     * @return array<string,string[]>
     */
    private static function compatibilityMatrix() {
        // SFP+/SFP28 cages accept 1G SFP. [H5]
        return [
            'SFP+' => ['SFP+', 'SFP+ DAC', 'SFP', 'SFP DAC', '1G SFP'],
            'SFP28' => ['SFP28', 'SFP+', 'SFP+ DAC', 'SFP', 'SFP DAC', '1G SFP'],
            'QSFP+' => ['QSFP+'],
            'QSFP28' => ['QSFP28', 'QSFP+'],
            'QSFP56' => ['QSFP56', 'QSFP28', 'QSFP+'],
            'OSFP' => ['OSFP', 'QSFP56', 'QSFP28', 'QSFP+'],
            'RJ45' => [],
            'RJ-45' => []
        ];
    }

    /**
     * Get all compatible SFP types for a given NIC port type
     *
     * @param string $nicPortType NIC port type
     * @return array List of compatible SFP types
     */
    public static function getCompatibleSfpTypes($nicPortType) {
        $nicPortType = strtoupper(trim($nicPortType));

        return self::compatibilityMatrix()[$nicPortType] ?? [];
    }

    /**
     * Cage type of every physical port on a NIC, keyed by 1-based port index.
     *
     * A spec has one `port_type` for the whole card, which cannot describe an
     * rNDC with 2x SFP+ and 2x RJ45. The optional `port_groups` field can:
     * [{"type":"SFP+","count":2},{"type":"RJ45","count":2}], in physical port
     * order. Without it every port takes the card's `port_type` (else
     * `connector`, which is where onboard NICs keep it), so a spec that has not
     * been given `port_groups` gets exactly the answer it always did.
     *
     * Fails closed: groups whose counts do not add up to `ports` are logged and
     * every port is left typeless, so no port is offered to an SFP.
     *
     * @param array $spec NIC specification (`ports`, `port_type`, `port_groups`)
     * @return array<int,string> port index => upper-cased cage type ('' if unknown)
     */
    public static function portLayout(array $spec) {
        $ports = is_numeric($spec['ports'] ?? null) ? (int)$spec['ports'] : 0;
        if ($ports < 1) {
            return [];
        }

        $groups = $spec['port_groups'] ?? null;
        if (is_array($groups) && !empty($groups)) {
            $layout = [];
            foreach ($groups as $group) {
                $type = strtoupper(trim((string)($group['type'] ?? '')));
                $count = is_numeric($group['count'] ?? null) ? (int)$group['count'] : 0;
                for ($i = 0; $i < $count; $i++) {
                    $layout[] = $type;
                }
            }
            if (count($layout) === $ports) {
                return array_combine(range(1, $ports), $layout);
            }
            error_log("NICPortTracker::portLayout: port_groups total " . count($layout) . " != ports $ports; treating every port as non-SFP");
            return array_fill_keys(range(1, $ports), '');
        }

        $cage = strtoupper(trim((string)($spec['port_type'] ?? $spec['connector'] ?? '')));
        return array_fill_keys(range(1, $ports), $cage);
    }

    /**
     * Port indexes of a NIC that can hold an SFP module (an RJ45 or KR port
     * cannot).
     *
     * @param array $spec NIC specification
     * @return int[]
     */
    public static function sfpPortIndexes(array $spec) {
        $indexes = [];
        foreach (self::portLayout($spec) as $index => $cage) {
            if (!empty(self::getCompatibleSfpTypes($cage))) {
                $indexes[] = $index;
            }
        }
        return $indexes;
    }

    /**
     * Reverse of getCompatibleSfpTypes(): for a given SFP module type, the NIC
     * port (cage) types that physically accept it.
     *
     * Derived by INVERTING the one canonical forward matrix above, so the two
     * directions can never drift. This is the single SFP-matrix authority for
     * the reverse direction; SFPCompatibilityResolver delegates here instead of
     * keeping its own literal copy. Folding the reverse map into this one source
     * automatically carries the H5 fix (SFP+/SFP28 cages accept 1G SFP), which a
     * standalone reverse copy had silently omitted.
     *
     * @param string $sfpType SFP module type (e.g. "SFP+", "SFP28", "SFP")
     * @return array List of NIC port types that accept this SFP, in cage order
     */
    public static function getCompatiblePortTypesForSFP($sfpType) {
        $sfpType = strtoupper(trim($sfpType));

        // Real cage types only (RJ45 accepts no SFP, so it can never appear).
        $portTypes = ['SFP+', 'SFP28', 'QSFP+', 'QSFP28', 'QSFP56', 'OSFP'];

        $accepting = [];
        foreach ($portTypes as $port) {
            $accepted = array_map(
                static function ($t) { return strtoupper(trim($t)); },
                self::getCompatibleSfpTypes($port)
            );
            if (in_array($sfpType, $accepted, true)) {
                $accepting[] = $port;
            }
        }

        return $accepting;
    }

    /**
     * Validate speed compatibility between NIC and SFP
     * SFP speed must be <= NIC max speed (allows downshift, blocks upshift)
     *
     * @param string $nicMaxSpeed NIC maximum speed (e.g., "25GbE", "10Gbps")
     * @param string $sfpSpeed SFP speed (e.g., "10Gbps", "25GbE")
     * @return bool True if compatible (SFP speed <= NIC speed)
     */
    public static function validateSpeedCompatibility($nicMaxSpeed, $sfpSpeed) {
        $nicSpeedValue = self::extractSpeedValue($nicMaxSpeed);
        $sfpSpeedValue = self::extractSpeedValue($sfpSpeed);

        // Allow downshift: 25G NIC can accept 10G SFP
        // Block upshift: 10G NIC cannot accept 25G SFP
        return $sfpSpeedValue <= $nicSpeedValue;
    }

    /**
     * Extract numeric speed value from speed string, in Gbps.
     *
     * Returns a float so sub-Gbps speeds survive: previously the (int) cast mapped
     * 100Mbps (0.1 Gbps) to 0 and mis-ranked anything below 1 Gbps. [Fixes H5]
     *
     * @param string $speedStr Speed string (e.g., "10GbE", "25Gbps", "100Mbps")
     * @return float Speed value in Gbps
     */
    public static function extractSpeedValue($speedStr) {
        $speedStr = strtoupper(trim($speedStr));

        // Extract numeric value
        if (preg_match('/(\d+(?:\.\d+)?)/', $speedStr, $matches)) {
            $value = floatval($matches[1]);

            // Handle Mbps (convert to Gbps). Guard against matching the 'M' in any
            // other token by only treating it as Mbps when "MB" / "MBPS" appears.
            if (strpos($speedStr, 'MBPS') !== false || strpos($speedStr, 'MB/S') !== false || strpos($speedStr, 'MB') !== false) {
                $value = $value / 1000;
            }

            return $value;
        }

        return 0.0;
    }

    /**
     * Resolve port count and type for onboard NICs by querying nicinventory + parent motherboard.
     * Used as fallback when ComponentDataService cannot find specs for synthetic onboard UUIDs
     * like "onboard-4f8e6c3d-1" which are generated at runtime and not present in NIC JSON files.
     *
     * @param string $nicUuid Onboard NIC UUID (e.g., "onboard-4f8e6c3d-1")
     * @return array|null ['ports' => int, 'port_type' => string] or null on failure
     */
    private function resolveOnboardNicSpecs($nicUuid) {
        try {
            // Step 1: Query nicinventory for onboard NIC record
            $stmt = $this->pdo->prepare(
                "SELECT SourceType, ParentComponentUUID, OnboardNICIndex FROM nicinventory WHERE UUID = ? LIMIT 1"
            );
            $stmt->execute([$nicUuid]);
            $nicRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$nicRow) {
                // No nicinventory record: a Compatibility Bench build's onboard port,
                // which is a config row only. Its cage comes straight off the board spec.
                require_once __DIR__ . '/../config/ResourceCatalog.php';
                $virtualSpec = method_exists('ResourceCatalog', 'virtualOnboardNicSpec')
                    ? ResourceCatalog::virtualOnboardNicSpec((string)$nicUuid)
                    : null;
                if (is_array($virtualSpec) && isset($virtualSpec['ports'])) {
                    return [
                        'ports'     => (int)$virtualSpec['ports'],
                        'port_type' => $virtualSpec['connector'] ?? $virtualSpec['port_type'] ?? 'SFP+',
                    ];
                }

                error_log("NICPortTracker::resolveOnboardNicSpecs: No nicinventory record found for $nicUuid");
                return null;
            }

            if ($nicRow['SourceType'] !== 'onboard') {
                error_log("NICPortTracker::resolveOnboardNicSpecs: NIC $nicUuid is not onboard type (SourceType: {$nicRow['SourceType']})");
                return null;
            }

            if (empty($nicRow['ParentComponentUUID'])) {
                error_log("NICPortTracker::resolveOnboardNicSpecs: No ParentComponentUUID for $nicUuid");
                return null;
            }

            // Step 2: Get motherboard specs from JSON
            $mbUuid = $nicRow['ParentComponentUUID'];
            $mbSpecs = $this->componentDataService->findComponentByUuid('motherboard', $mbUuid);

            if (!$mbSpecs) {
                error_log("NICPortTracker::resolveOnboardNicSpecs: Motherboard specs not found for UUID $mbUuid");
                return null;
            }

            // Step 3: Get onboard NIC specs from motherboard
            $onboardIndex = (int)($nicRow['OnboardNICIndex'] ?? 1);

            // Try multiple possible paths in the motherboard spec
            $onboardNics = $mbSpecs['networking']['onboard_nics'] ??
                          $mbSpecs['onboard_nics'] ??
                          [];

            if (empty($onboardNics)) {
                error_log("NICPortTracker::resolveOnboardNicSpecs: No onboard_nics found in motherboard spec for $mbUuid");
                return null;
            }

            $nicSpec = $onboardNics[$onboardIndex - 1] ?? null;

            if (!$nicSpec) {
                error_log("NICPortTracker::resolveOnboardNicSpecs: OnboardNICIndex $onboardIndex not found in motherboard spec (available: " . count($onboardNics) . ")");
                return null;
            }

            if (!isset($nicSpec['ports'])) {
                error_log("NICPortTracker::resolveOnboardNicSpecs: 'ports' field not found in onboard NIC spec at index $onboardIndex");
                return null;
            }

            $portType = $nicSpec['connector'] ?? $nicSpec['port_type'] ?? 'SFP+';

            return [
                'ports'     => (int)$nicSpec['ports'],
                'port_type' => $portType,
            ];

        } catch (Exception $e) {
            error_log("NICPortTracker::resolveOnboardNicSpecs exception for $nicUuid: " . $e->getMessage() . " (Code: " . $e->getCode() . ")");
            return null;
        }
    }

}
