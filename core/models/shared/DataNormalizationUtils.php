<?php
/**
 * Infrastructure Management System - Data Normalization Utilities
 * File: includes/models/DataNormalizationUtils.php
 *
 * Static utility methods for normalizing and standardizing component data
 * Extracted from ComponentCompatibility.php for better maintainability
 */

class DataNormalizationUtils {
    /**
     * Normalize memory type to base DDR type (DDR5, DDR4, etc.) without speed suffix
     * Examples: "DDR5-4800" → "DDR5", "ddr4" → "DDR4"
     *
     * @param string|null $memoryType The memory type to normalize
     * @return string|null Normalized memory type or null if empty
     */
    public static function normalizeMemoryType($memoryType) {
        if (!$memoryType) {
            return null;
        }

        // Remove speed suffix (e.g., "-4800", "-3200")
        $normalized = preg_replace('/-\d+$/', '', trim($memoryType));

        // Uppercase for consistency (DDR5, DDR4, etc.)
        $normalized = strtoupper($normalized);

        // Remove ECC/non-ECC suffixes (e.g., "DDR4 ECC" → "DDR4")
        // ECC is a feature flag, not a memory generation identifier
        $normalized = preg_replace('/\s+(ECC|NON-ECC|NONECC|REGISTERED|UNBUFFERED)$/i', '', $normalized);

        return $normalized;
    }

    /**
     * Normalize RAM form factor (DIMM, SO-DIMM, etc.)
     * Handles variations like "DIMM (288-pin)" → "DIMM"
     *
     * @param string $formFactor The form factor to normalize
     * @return string Normalized form factor
     */
    public static function normalizeFormFactor($formFactor) {
        $formFactor = strtoupper(trim($formFactor));

        // Handle common variations
        if (strpos($formFactor, 'SO-DIMM') !== false || strpos($formFactor, 'SODIMM') !== false) {
            return 'SO-DIMM';
        }

        if (strpos($formFactor, 'DIMM') !== false) {
            return 'DIMM';
        }

        return $formFactor;
    }
    /**
     * Normalize CPU/motherboard socket type for comparison
     * Handles: FC prefix (FCLGA2011-3 → lga2011-3), internal spaces (LGA 4189 → lga4189), case
     *
     * @param string|null $socketType The socket type to normalize
     * @return string Normalized socket type (lowercase, no spaces, no FC prefix), or '' if empty
     */
    public static function normalizeSocketType($socketType) {
        if (!$socketType) {
            return '';
        }
        $normalized = strtolower(trim($socketType));
        // Strip Intel "FC" (Flip-Chip) prefix: FCLGA2011-3 → lga2011-3
        $normalized = preg_replace('/^fc/', '', $normalized);
        // Remove internal spaces: "lga 4189" → "lga4189"
        $normalized = str_replace(' ', '', $normalized);
        return $normalized;
    }
}
?>
