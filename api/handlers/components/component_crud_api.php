<?php
/**
 * Component CRUD handler — list/get/add/update/delete for all TWELVE inventory
 * component types: cpu, ram, storage, motherboard, nic, caddy, chassis,
 * pciecard, risercard, hbacard, sfp, serverplatform.
 *
 * L.2 (audit §4.5): this said "all 10" and then listed 11, omitting
 * serverplatform, which became the 12th type on 2026-08-25 and is served by
 * this handler (serverplatform-list answers 200). The canonical list is
 * VALID_COMPONENT_TYPES — see core/helpers/BaseFunctions.php — and this comment
 * should never be the place anyone counts from.
 *
 * Included by api/api.php, which has already verified the ACL permission for
 * the operation via the central permission map (api/permission_map.php).
 * The data-layer functions (addComponent, updateComponent, ...) live in
 * core/helpers/BaseFunctions.php.
 */

/** Undo a single add that failed, and give its key back so the form can be resent. */
function undoKeyedAdd($pdo, $userId, $module, $key, $claimState) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($claimState !== 'none') {
        try {
            releaseOperationKey($pdo, $userId, $module, $key);
        } catch (Throwable $e) {
            error_log('component add: could not release the key: ' . $e->getMessage());
        }
    }
}

function handleComponentOperations($module, $operation, $user) {
    global $pdo;

    // networkdevice (2026_09_29_001) and cable (2026_09_30_001) arrive with a
    // hand-run seeder while their code deploys ~20s after save. Say so, rather
    // than the bare 500 a missing table would produce. Only for these types:
    // every other table has always existed.
    $seederTypes = ['networkdevice' => 'Network devices', 'cable' => 'Cables'];
    if (isset($seederTypes[$module]) && !SchemaHelper::hasTable($pdo, $module . 'inventory')) {
        send_json_response(0, 1, 503,
            $seederTypes[$module] . " are not available yet — the database migration for this feature has not been applied.");
    }

    switch ($operation) {
        case 'list':
            // Pagination is CAPPED BY DEFAULT (audit JSON-004, 2026-09-16).
            //
            // This used to be opt-in: no limit param meant no LIMIT clause, and the
            // comment here named "server builder, scripts" as the callers relying on
            // that. Neither does any more -- getComponentsByType() has exactly one
            // caller in the backend (this line), and the one frontend caller
            // (dashboard.js loadComponentList) has always sent limit/offset. So the
            // return-everything path was serving nobody but was still one forgotten
            // param away from a fatal: ram-list measured 625 KB for 463 rows, which is
            // ~135 MB at 100K DIMMs -- over memory_limit during json_encode, before the
            // response reaches the wire.
            //
            // A caller that genuinely wants the whole table must now say so with all=1,
            // which is greppable; forgetting a param now costs you 100 rows, not the
            // table. The 500 ceiling on an explicit limit is unchanged.
            $limitParam = $_GET['limit'] ?? $_POST['limit'] ?? null;
            $wantAll = ($_GET['all'] ?? $_POST['all'] ?? '') === '1';
            if ($limitParam !== null && $limitParam !== '') {
                $limit = max(1, min((int)$limitParam, 500));
            } elseif ($wantAll) {
                $limit = null; // explicit, deliberate, unbounded
            } else {
                $limit = 100;
            }
            $offset = max(0, (int)($_GET['offset'] ?? $_POST['offset'] ?? 0));
            $search = trim($_GET['search'] ?? $_POST['search'] ?? '');
            // Optional site filter — "show me everything at Jaipur". Ignored
            // (not rejected) while seeder 2026_08_26_003 has not been applied.
            $locationUuid = trim($_GET['location_uuid'] ?? $_POST['location_uuid'] ?? '');
            // Optional inventory-status filter (0 failed, 1 available, 2 in_use).
            // Server-side like search and location_uuid: the dashboard applied it
            // in the browser over the loaded page only, so it both missed matching
            // rows on every other page and reported a filtered count against an
            // unfiltered total. An out-of-range value is ignored, not rejected.
            $status = trim($_GET['status'] ?? $_POST['status'] ?? '');
            $status = in_array($status, ['0', '1', '2'], true) ? $status : null;
            // Optional spec + inventory filters, JSON {key: [values]} -- see
            // core/helpers/InventoryFilters.php. Malformed input is ignored.
            $filters = $_GET['filters'] ?? $_POST['filters'] ?? '';
            $filters = is_string($filters) ? $filters : '';

            $components = getComponentsByType($pdo, $module, $limit, $offset, $search, $locationUuid !== '' ? $locationUuid : null, $status, $filters);

            // Resolve ModelName from JSON specs via UUID
            $componentService = null;
            try {
                require_once __DIR__ . '/../../../core/models/components/ComponentDataService.php';
                $componentService = ComponentDataService::getInstance();
            } catch (Exception $e) {
                error_log("[ModelName] ComponentDataService load failed: " . $e->getMessage());
            }

            // Name derivation now lives in ComponentNamer (audit JSON-007). This copy of
            // the chain did not know about onboard NICs, which is why 69 of 78 nic-list
            // rows came back with "ModelName": null.
            //
            // is_readable, not a bare require: a new file reaches production AFTER the file
            // that references it, so a hard require here would fatal the whole API for the
            // gap between the two uploads. Absent namer == exactly yesterday's output.
            $namer = __DIR__ . '/../../../core/helpers/ComponentNamer.php';
            $haveNamer = is_readable($namer);
            if ($haveNamer) {
                require_once $namer;
            }

            $onboardUtils = null;
            foreach ($components as &$comp) {
                $comp['ModelName'] = null;
                if ($haveNamer && !empty($comp['UUID'])) {
                    try {
                        if ($module === 'nic' && ComponentNamer::isOnboardNicUuid($comp['UUID'])) {
                            // Onboard NICs are synthesized rows whose UUID resolves to
                            // nothing in the catalogue; the name comes from the parent
                            // board's spec. Utils built once for the whole page, not per row.
                            if ($onboardUtils === null) {
                                $utilsPath = __DIR__ . '/../../../core/models/shared/DataExtractionUtilities.php';
                                if (is_readable($utilsPath)) {
                                    require_once $utilsPath;
                                    $onboardUtils = new DataExtractionUtilities();
                                } else {
                                    $onboardUtils = false;
                                }
                            }
                            $comp['ModelName'] = ComponentNamer::onboardNicName(
                                $pdo, $onboardUtils ?: null, $comp['UUID']
                            );
                        } elseif ($componentService !== null) {
                            $spec = $componentService->findComponentByUuid($module, $comp['UUID']);
                            $comp['ModelName'] = ComponentNamer::fromSpec($module, $spec);
                        }
                    } catch (Throwable $e) {
                        // Silent fail per component -- a name is decoration, never a 500.
                    }
                }
                // F.5 (2026-09-21 audit): the Notes-regex fallback (JSON-018) that stood here
                // parsed "Brand: X, Model: Y" out of free text for rows the namer could not
                // resolve. Confirmed 2026-09-22 that it fired for nothing: all 1,030 rows came
                // back named, the namer resolves all 118 stocked non-onboard models itself, and
                // none of the 75 onboard NIC rows carries Brand/Model notes. A row the namer
                // cannot name now shows no model rather than a guess from free text.
            }
            unset($comp);

            // Resolve VendorName from VendorID.
            //
            // H.6 (audit §7.6): this was one `SELECT name FROM vendors WHERE id = ?`
            // per DISTINCT vendor, cached per request. Cheap, but it is a query in a
            // loop, and the loop is on the list path. One IN() over the distinct ids
            // answers the whole page instead — the same collapse PERF-N1 and A-P2
            // already applied to handleListConfigurations and getCompatibleComponents.
            $vendorIds = [];
            foreach ($components as $comp) {
                if (!empty($comp['VendorID'])) {
                    $vendorIds[(int)$comp['VendorID']] = true;
                }
            }

            $vendorNames = [];
            if (!empty($vendorIds)) {
                $ids = array_keys($vendorIds);
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $vstmt = $pdo->prepare("SELECT id, name FROM vendors WHERE id IN ($ph)");
                $vstmt->execute($ids);
                foreach ($vstmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
                    $vendorNames[(int)$v['id']] = $v['name'];
                }
            }

            foreach ($components as &$comp) {
                $comp['VendorName'] = !empty($comp['VendorID'])
                    ? ($vendorNames[(int)$comp['VendorID']] ?? null)
                    : null;
            }
            unset($comp);

            // Where each of these physically is: location, floor, rack and U for
            // an installed part, location and shelf for free stock. The rack is
            // the piece the inventory row cannot hold on its own -- it belongs to
            // the server the part is installed in -- so one grouped query adds it
            // for the whole page.
            try {
                require_once __DIR__ . '/../../../core/models/location/LocationResolver.php';
                LocationResolver::enrichComponentRows($pdo, $components, $module);
            } catch (Throwable $locError) {
                // Decoration only. An inventory page must still render.
                error_log("[location] component list enrichment failed: " . $locError->getMessage());
            }

            // total_count = all matching rows (not page size) so the dashboard's
            // pagination UI (built from total_count) reflects the real total
            $totalCount = ($limit !== null)
                ? getComponentCountByType($pdo, $module, $search, $locationUuid !== '' ? $locationUuid : null, $status, $filters)
                : count($components);

            $responseData = [
                'components' => $components,
                'total_count' => $totalCount
            ];
            if ($limit !== null) {
                $responseData['limit'] = $limit;
                $responseData['offset'] = $offset;
            }

            send_json_response(1, 1, 200, ucfirst($module) . " components retrieved", $responseData);
            break;

        case 'filter-options':
            // The list page's filter panel: each filter's values with unit counts
            // over what search, site and status currently select. The filters
            // themselves are not applied, so picking one value never hides its
            // siblings. See core/helpers/InventoryFilters.php.
            require_once __DIR__ . '/../../../core/helpers/InventoryFilters.php';

            $search = trim((string)($_GET['search'] ?? $_POST['search'] ?? ''));
            $locationUuid = trim((string)($_GET['location_uuid'] ?? $_POST['location_uuid'] ?? ''));
            $status = trim((string)($_GET['status'] ?? $_POST['status'] ?? ''));
            $status = in_array($status, ['0', '1', '2'], true) ? $status : null;

            $tableName = getComponentTableName($module);
            $params = [];
            $where = buildComponentSearchWhere($search, $params, $locationUuid !== '' ? $locationUuid : null, $pdo, $tableName, $status);

            send_json_response(1, 1, 200, ucfirst($module) . " filter options retrieved", [
                'filters' => InventoryFilters::options($pdo, $module, $tableName, $where, $params)
            ]);
            break;

        case 'models':
            // Every catalogue model of this type, for the Excel import's sample
            // file and for resolving the Model column back to a UUID (2026-10-07).
            //
            // `name` is what the inventory list shows (ComponentNamer, same call as
            // 'list' above). Those names are not unique -- several RAM kits share
            // "Samsung DDR4 32GB DIMM" -- so `label` is the name with the part
            // number, or failing that the start of the UUID, appended only where
            // two models would otherwise read the same. The import matches on
            // label or UUID, never on a name that could mean two parts.
            require_once __DIR__ . '/../../../core/models/components/SpecProjector.php';
            require_once __DIR__ . '/../../../core/models/components/ComponentSpecPaths.php';
            require_once __DIR__ . '/../../../core/models/components/ComponentDataService.php';
            $namerFile = __DIR__ . '/../../../core/helpers/ComponentNamer.php';
            if (is_readable($namerFile)) {
                require_once $namerFile;
            }

            try {
                $records = SpecProjector::projectType($module, ComponentSpecPaths::getPath($module));
            } catch (Throwable $e) {
                // No catalogue file for this type (cable), or it is unreadable.
                $records = [];
            }

            $service = ComponentDataService::getInstance();
            $models = [];
            foreach ($records as $record) {
                $name = null;
                if (class_exists('ComponentNamer', false)) {
                    try {
                        $name = ComponentNamer::fromSpec($module, $service->findComponentByUuid($module, $record['spec_uuid']));
                    } catch (Throwable $e) {
                        $name = null;
                    }
                }
                $details = [];
                if (!empty($record['memory_type'])) $details[] = $record['memory_type'];
                if (!empty($record['capacity_gb'])) {
                    $gb = (int)$record['capacity_gb'];
                    $details[] = $gb >= 1000 ? rtrim(rtrim(number_format($gb / 1000, 2, '.', ''), '0'), '.') . ' TB' : $gb . ' GB';
                }
                foreach (['socket', 'form_factor', 'interface'] as $field) {
                    if (!empty($record[$field])) $details[] = $record[$field];
                }
                if (!empty($record['ports'])) $details[] = $record['ports'] . ($record['ports'] == 1 ? ' port' : ' ports');

                $models[] = [
                    'uuid' => $record['spec_uuid'],
                    'name' => $name ?: $record['display_name'],
                    'brand' => $record['brand'],
                    'part_number' => $record['part_number'],
                    'details' => implode(', ', array_unique($details)),
                ];
            }

            // Unique labels: first by part number, then by UUID prefix.
            $byName = [];
            foreach ($models as $i => $m) {
                $byName[mb_strtolower($m['name'])][] = $i;
            }
            foreach ($models as $i => &$m) {
                $m['label'] = $m['name'];
                if (count($byName[mb_strtolower($m['name'])]) > 1) {
                    $m['label'] .= ' (' . (!empty($m['part_number']) ? $m['part_number'] : substr($m['uuid'], 0, 8)) . ')';
                }
            }
            unset($m);
            $byLabel = [];
            foreach ($models as $i => $m) {
                $byLabel[mb_strtolower($m['label'])][] = $i;
            }
            foreach ($models as $i => &$m) {
                if (count($byLabel[mb_strtolower($m['label'])]) > 1) {
                    $m['label'] .= ' [' . substr($m['uuid'], 0, 8) . ']';
                }
            }
            unset($m);
            usort($models, static function ($a, $b) {
                return strnatcasecmp($a['label'], $b['label']);
            });

            send_json_response(1, 1, 200, ucfirst($module) . " models retrieved", ['models' => $models]);
            break;

        case 'get':
            $componentId = $_GET['id'] ?? $_POST['id'] ?? '';

            if (empty($componentId)) {
                send_json_response(0, 1, 400, "Component ID is required");
            }

            $component = getComponentById($pdo, $module, $componentId);

            if ($component) {
                // Same address the list view shows, so opening one unit answers
                // "where is this?" without going back to the list to read it.
                try {
                    require_once __DIR__ . '/../../../core/models/location/LocationResolver.php';
                    $one = [$component];
                    LocationResolver::enrichComponentRows($pdo, $one, $module);
                    $component = $one[0];
                } catch (Throwable $locError) {
                    error_log("[location] component get enrichment failed: " . $locError->getMessage());
                }

                send_json_response(1, 1, 200, "Component retrieved successfully", ['component' => $component]);
            } else {
                send_json_response(0, 1, 404, "Component not found");
            }
            break;

        case 'add':
            // SECURITY: mass-assignment defense lives in addComponent()
            // (BaseFunctions.php): INFORMATION_SCHEMA column whitelist,
            // blocked system columns, and UUID-vs-JSON-spec validation.
            // Do not re-implement that here.
            $componentData = $_POST;
            $addKey = trim((string)($componentData['idempotency_key'] ?? ''));
            unset($componentData['action'], $componentData['idempotency_key']);

            if (empty($componentData)) {
                send_json_response(0, 1, 400, "Component data is required");
            }

            // One click, one unit: a repeat under the same key gets the first answer. The
            // key is optional, so callers that send none work as before.
            if (strlen($addKey) > 100) {
                send_json_response(0, 1, 400, "idempotency_key must be 100 characters or fewer");
            }
            $addClaim = claimOperationKey($pdo, $user['id'], $module, 'add', $addKey, $componentData);
            if ($addClaim['state'] === 'done') {
                send_json_response(1, 1, 200, ucfirst($module) . " component was already added", $addClaim['response']);
            }
            if ($addClaim['state'] === 'changed') {
                $savedTag = $addClaim['response']['asset_tag'] ?? null;
                send_json_response(0, 1, 409, "This form was already sent with other values"
                    . ($savedTag ? " and saved as $savedTag. Edit that unit, or open a new form to add another." : ". Open a new form to add another unit."));
            }
            if ($addClaim['state'] === 'busy') {
                send_json_response(0, 1, 409, "This unit is already being added. Look for it in the list before adding it again.");
            }

            try {
                // The unit and the key's answer commit together, so there is no moment
                // when a unit exists and its key does not say so.
                $pdo->beginTransaction();
                $result = addComponent($pdo, $module, $componentData, $user['id']);

                if ($result) {
                    $added = [
                        'component_id' => $result['id'],
                        'uuid' => $result['uuid'],
                        // The tag a technician writes on the physical unit — the
                        // caller needs it back, especially when no serial was given.
                        'asset_tag' => $result['asset_tag']
                    ];
                    if ($addClaim['state'] !== 'none') {
                        finishOperationKey($pdo, $user['id'], $module, $addKey, $componentData, 201, $added);
                    }
                    $pdo->commit();
                    send_json_response(1, 1, 201, ucfirst($module) . " component added successfully", $added);
                }
                throw new RuntimeException('addComponent returned nothing');
            } catch (InvalidArgumentException $e) {
                undoKeyedAdd($pdo, $user['id'], $module, $addKey, $addClaim['state']);
                // Column whitelist / UUID validation rejection — show the
                // specific reason (it's already our own text, not PDO output).
                error_log("Validation error adding $module component: " . $e->getMessage());
                send_json_response(0, 1, 400, $e->getMessage());
            } catch (Exception $e) {
                undoKeyedAdd($pdo, $user['id'], $module, $addKey, $addClaim['state']);
                error_log("Error adding $module component: " . $e->getMessage());
                send_json_response(0, 1, 500, "Failed to add component");
            }
            break;

        case 'update':
            $componentId = $_POST['id'] ?? '';
            $updateData = $_POST;
            unset($updateData['action'], $updateData['id']);

            if (empty($componentId) || empty($updateData)) {
                send_json_response(0, 1, 400, "Component ID and update data are required");
            }

            try {
                $success = updateComponent($pdo, $module, $componentId, $updateData, $user['id']);

                if ($success) {
                    send_json_response(1, 1, 200, ucfirst($module) . " component updated successfully");
                } else {
                    send_json_response(0, 1, 400, "Failed to update " . $module . " component");
                }
            } catch (InvalidArgumentException $e) {
                error_log("Validation error updating $module component: " . $e->getMessage());
                send_json_response(0, 1, 400, $e->getMessage());
            } catch (Exception $e) {
                error_log("Error updating $module component: " . $e->getMessage());
                send_json_response(0, 1, 500, "Failed to update component");
            }
            break;

        case 'delete':
            $componentId = $_POST['id'] ?? '';

            if (empty($componentId)) {
                send_json_response(0, 1, 400, "Component ID is required");
            }

            try {
                $success = deleteComponent($pdo, $module, $componentId, $user['id']);

                if ($success) {
                    send_json_response(1, 1, 200, ucfirst($module) . " component deleted successfully");
                } else {
                    send_json_response(0, 1, 400, "Failed to delete " . $module . " component");
                }
            } catch (ComponentInUseException $e) {
                // A configuration still claims this unit. Not an error condition
                // to hide behind a 500 — the operator needs the config UUID to
                // act on it, so the guard's own message is the response.
                send_json_response(0, 1, 409, $e->getMessage());
            } catch (Exception $e) {
                error_log("Error deleting $module component: " . $e->getMessage());
                send_json_response(0, 1, 500, "Failed to delete component");
            }
            break;

        case 'bulk-add':
            // Same mass-assignment defenses as single 'add': each item goes
            // through addComponent() (column whitelist, blocked columns,
            // UUID-vs-JSON-spec validation). Partial-success semantics: items
            // are processed independently; nothing is rolled back.
            $componentsJson = $_POST['components'] ?? '';
            $items = json_decode($componentsJson, true);

            if (!is_array($items) || empty($items)) {
                send_json_response(0, 1, 400, "A non-empty JSON array of components is required in 'components'");
            }
            if (count($items) > 100) {
                send_json_response(0, 1, 400, "Bulk add is limited to 100 components per request");
            }

            // Dry run, for the Excel import (2026-10-07): every item goes through
            // the same validation a real add applies (prepareComponentInsert) plus
            // the serial-already-registered lookup the INSERT would otherwise be
            // the first to notice -- and nothing is written. No idempotency claim,
            // no transaction, no auto-increment consumed, so no asset tag skipped.
            // A serial repeated within this request is reported too; repeats
            // across requests are the caller's to catch.
            if (($_POST['dry_run'] ?? '') === '1') {
                $results = [];
                $valid = 0;
                $seenSerials = [];
                foreach (array_values($items) as $i => $itemData) {
                    $entry = ['index' => $i, 'valid' => false];
                    if (!is_array($itemData) || empty($itemData)) {
                        $entry['error'] = "Item must be a non-empty object";
                        $results[] = $entry;
                        continue;
                    }
                    unset($itemData['action']);
                    try {
                        $prepared = prepareComponentInsert($pdo, $module, $itemData);
                        assertComponentSerialFree($pdo, $prepared['table'], $module, $prepared['data']);
                        $serial = trim((string)($prepared['data']['SerialNumber'] ?? ''));
                        // The UNIQUE index's collation is case-insensitive.
                        $serialKey = strtolower($serial);
                        if ($serial !== '' && isset($seenSerials[$serialKey])) {
                            throw new InvalidArgumentException("Serial number '$serial' appears more than once in this import.");
                        }
                        if ($serial !== '') {
                            $seenSerials[$serialKey] = true;
                        }
                        $entry['valid'] = true;
                        $valid++;
                    } catch (InvalidArgumentException $e) {
                        $entry['error'] = $e->getMessage();
                    } catch (Exception $e) {
                        error_log("Error dry-running $module bulk add (index $i): " . $e->getMessage());
                        $entry['error'] = "This row could not be checked";
                    }
                    $results[] = $entry;
                }
                $total = count($results);
                send_json_response(1, 1, 200, ucfirst($module) . " bulk add dry run: $valid of $total valid", [
                    'dry_run' => true,
                    'total' => $total,
                    'valid' => $valid,
                    'invalid' => $total - $valid,
                    'results' => $results
                ]);
            }

            // I.4 (audit §9.5): each item commits in its own transaction with no
            // rollback, so a retry after a timeout creates a SECOND set of rows —
            // and nothing can tell, because every unit gets its own auto-increment
            // AssetTag and serial-less units are normal here. Only a duplicate
            // SerialNumber would be caught. That hazard has been managed by
            // remembering not to retry ("192 rows loaded 2026-09-06 … nothing
            // dedupes"); this replaces remembering with a claim.
            //
            // The claim is an atomic INSERT IGNORE, not a SELECT-then-INSERT, so
            // two concurrent retries cannot both win it.
            //
            // Sending NO key preserves today's behaviour exactly, and so does a
            // database where seeder 2026_09_21_004 has not been applied yet —
            // code reaches production before a hand-run seeder does, so the table's
            // absence must mean "as before", never a 500.
            $idempotencyKey = trim((string)($_POST['idempotency_key'] ?? ''));
            if (strlen($idempotencyKey) > 100) {
                send_json_response(0, 1, 400, "idempotency_key must be 100 characters or fewer");
            }
            // Scoped per user and module: two clients can pick the same string, and the
            // second must not be sent the first one's units.
            $claim = claimOperationKey($pdo, $user['id'], $module, 'bulk-add', $idempotencyKey, $items);
            if ($claim['state'] === 'done') {
                // success follows the stored outcome: replaying an all-refused batch
                // (400) must not read as success.
                send_json_response($claim['http_code'] < 400 ? 1 : 0, 1, $claim['http_code'],
                    ucfirst($module) . " bulk add: replayed, this request was already processed", $claim['response']);
            }
            if ($claim['state'] === 'changed') {
                send_json_response(0, 1, 409, "This idempotency_key was already used for other units");
            }
            if ($claim['state'] === 'busy') {
                send_json_response(0, 1, 409, "A bulk add with this idempotency_key is already in progress. "
                    . "If it stopped, send it again after " . OPERATION_KEY_STALE_MINUTES . " minutes: units already added are not added twice.");
            }
            $keyClaimed = $claim['state'] !== 'none';

            // After a stop half way, the items already answered keep their answer.
            $results = array_values($claim['results'] ?? []);
            $succeeded = count(array_filter($results, static function ($r) { return !empty($r['success']); }));
            foreach (array_slice(array_values($items), count($results), null, true) as $i => $itemData) {
                $entry = ['index' => $i, 'success' => false];
                if (!is_array($itemData) || empty($itemData)) {
                    $entry['error'] = "Item must be a non-empty object";
                    $results[] = $entry;
                    continue;
                }
                unset($itemData['action']);
                try {
                    // The unit and the note that it is done commit together.
                    $pdo->beginTransaction();
                    $result = addComponent($pdo, $module, $itemData, $user['id']);
                    if ($result) {
                        $entry['success'] = true;
                        $entry['component_id'] = $result['id'];
                        $entry['uuid'] = $result['uuid'];
                        $entry['asset_tag'] = $result['asset_tag'];
                        if ($keyClaimed) {
                            noteOperationProgress($pdo, $user['id'], $module, $idempotencyKey, $items, array_merge($results, [$entry]));
                        }
                        $pdo->commit();
                        $succeeded++;
                    } else {
                        $pdo->rollBack();
                        $entry['error'] = "Failed to add component";
                    }
                } catch (InvalidArgumentException $e) {
                    if ($pdo->inTransaction()) { $pdo->rollBack(); }
                    $entry = ['index' => $i, 'success' => false, 'error' => $e->getMessage()];
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) { $pdo->rollBack(); }
                    $entry = ['index' => $i, 'success' => false];
                    error_log("Error bulk-adding $module component (index $i): " . $e->getMessage());
                    $entry['error'] = "Failed to add component";
                }
                $results[] = $entry;
            }

            $total = count($results);
            $failed = $total - $succeeded;
            $code = $failed === 0 ? 201 : ($succeeded > 0 ? 200 : 400);
            $payload = [
                'total' => $total,
                'succeeded' => $succeeded,
                'failed' => $failed,
                'results' => $results
            ];

            // I.4: record the outcome against the claim, so a retry replays this
            // answer instead of adding the rows again. Best-effort — the rows are
            // already committed, and failing to write the receipt must not turn a
            // successful bulk add into an error. The progress note still names them.
            if ($keyClaimed) {
                try {
                    finishOperationKey($pdo, $user['id'], $module, $idempotencyKey, $items, $code, $payload);
                } catch (Throwable $e) {
                    error_log("bulk-add: could not record idempotency result: " . $e->getMessage());
                }
            }

            send_json_response($succeeded > 0 ? 1 : 0, 1, $code,
                ucfirst($module) . " bulk add: $succeeded of $total added", $payload);
            break;

        case 'bulk-delete':
            // Partial-success semantics, mirroring bulk-add. Accepts 'ids' as
            // a JSON array or a comma-separated string.
            $idsParam = $_POST['ids'] ?? '';
            $ids = json_decode($idsParam, true);
            if (!is_array($ids)) {
                $ids = array_filter(array_map('trim', explode(',', $idsParam)), 'strlen');
            }

            if (empty($ids)) {
                send_json_response(0, 1, 400, "A non-empty list of component IDs is required in 'ids'");
            }
            if (count($ids) > 100) {
                send_json_response(0, 1, 400, "Bulk delete is limited to 100 components per request");
            }

            $results = [];
            $succeeded = 0;
            foreach (array_values($ids) as $id) {
                // Digits only: (int)"12abc" is 12, which deleted a unit the
                // caller never named.
                $isDigits = is_int($id) || (is_string($id) && ctype_digit(trim($id)));
                $componentId = $isDigits ? (int)$id : 0;
                $entry = ['id' => $isDigits ? $componentId : $id, 'success' => false];
                if ($componentId <= 0) {
                    $entry['error'] = "Invalid component ID";
                    $results[] = $entry;
                    continue;
                }
                try {
                    if (deleteComponent($pdo, $module, $componentId, $user['id'])) {
                        $entry['success'] = true;
                        $succeeded++;
                    } else {
                        $entry['error'] = "Failed to delete component";
                    }
                } catch (ComponentInUseException $e) {
                    // Per-item refusal, not a failure of the batch — partial-success
                    // semantics mean the other 99 still delete.
                    $entry['error'] = $e->getMessage();
                } catch (Exception $e) {
                    error_log("Error bulk-deleting $module component ID $componentId: " . $e->getMessage());
                    $entry['error'] = "Failed to delete component";
                }
                $results[] = $entry;
            }

            $total = count($results);
            $failed = $total - $succeeded;
            $code = $failed === 0 ? 200 : ($succeeded > 0 ? 200 : 400);
            send_json_response($succeeded > 0 ? 1 : 0, 1, $code,
                ucfirst($module) . " bulk delete: $succeeded of $total deleted", [
                    'total' => $total,
                    'succeeded' => $succeeded,
                    'failed' => $failed,
                    'results' => $results
                ]);
            break;

        case 'bulk-update':
            // The list page's Bulk Update: status, site, flag on up to 100 units.
            // Each unit goes through updateComponent(), so every rule a single
            // edit obeys (column whitelist, status pair, in-use and racked
            // guards, active site) applies per row; one refusal does not stop
            // the rest. 'ids' as a JSON array or a comma-separated string.
            $idsParam = $_POST['ids'] ?? '';
            $ids = is_array($idsParam) ? $idsParam : json_decode((string)$idsParam, true);
            if (!is_array($ids)) {
                $ids = array_filter(array_map('trim', explode(',', (string)$idsParam)), 'strlen');
            }
            if (empty($ids)) {
                send_json_response(0, 1, 400, "A non-empty list of component IDs is required in 'ids'");
            }
            if (count($ids) > 100) {
                send_json_response(0, 1, 400, "Bulk update is limited to 100 components per request");
            }

            $updates = [];
            foreach (['Status', 'Location', 'location_uuid', 'Flag'] as $field) {
                if (isset($_POST[$field]) && trim((string)$_POST[$field]) !== '') {
                    $updates[$field] = trim((string)$_POST[$field]);
                }
            }
            if (empty($updates)) {
                send_json_response(0, 1, 400, "Choose at least one field to update");
            }

            $results = [];
            $succeeded = 0;
            foreach (array_values($ids) as $id) {
                $isDigits = is_int($id) || (is_string($id) && ctype_digit(trim($id)));
                $componentId = $isDigits ? (int)$id : 0;
                $entry = ['id' => $isDigits ? $componentId : $id, 'success' => false];
                if ($componentId <= 0) {
                    $entry['error'] = "Invalid component ID";
                    $results[] = $entry;
                    continue;
                }
                try {
                    if (updateComponent($pdo, $module, $componentId, $updates, $user['id'])) {
                        $entry['success'] = true;
                        $succeeded++;
                    } else {
                        $entry['error'] = "Failed to update component";
                    }
                } catch (InvalidArgumentException $e) {
                    $entry['error'] = $e->getMessage();
                } catch (Exception $e) {
                    error_log("Error bulk-updating $module component ID $componentId: " . $e->getMessage());
                    $entry['error'] = "Failed to update component";
                }
                $results[] = $entry;
            }

            $total = count($results);
            $failed = $total - $succeeded;
            send_json_response($succeeded > 0 ? 1 : 0, 1, $succeeded > 0 ? 200 : 400,
                ucfirst($module) . " bulk update: $succeeded of $total updated", [
                    'total' => $total,
                    'updated' => $succeeded,
                    'succeeded' => $succeeded,
                    'failed' => $failed,
                    'results' => $results
                ]);
            break;

        default:
            send_json_response(0, 1, 400, "Invalid $module operation: $operation");
    }
}
