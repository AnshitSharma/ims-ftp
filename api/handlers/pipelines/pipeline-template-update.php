<?php
/**
 * pipeline-template-update.php
 * Action: pipeline-template-update
 * Permission: pipeline.template_manage | pipeline.manage
 *
 * Body params:
 * - template_id (required)
 * - name, description, is_active (optional)
 * - asks_for_server, asks_for_components (optional): which questions this type's
 *   create form asks. Only applies to a type that performs no action -- one that
 *   does asks whatever its action needs. Ignored before seeder 2026_08_25_009.
 * - stages (optional): JSON array — when supplied, fully REPLACES the stage set.
 *   Running pipelines are unaffected (they snapshot their stages).
 */

require_once(__DIR__ . '/../../../core/models/pipelines/PipelineTemplateManager.php');
require_once(__DIR__ . '/../../../core/helpers/RequestHelper.php');

try {
    $_POST = RequestHelper::parseRequestData();

    RequestHelper::requirePipelinePermission($acl, $user_id, ['pipeline.template_manage'], "Permission denied: pipeline.template_manage required");

    // A positive integer, as template-get/delete require: is_numeric let "23.5" and "2.3e1"
    // through and the cast below turned them into a different, real type.
    $templateId = RequestHelper::requireNumeric('template_id', "template_id is required and must be numeric");

    $data = [];
    // updated_at of the copy being edited (optional): a save made from an old copy is refused.
    $baseUpdatedAt = trim((string)($_POST['base_updated_at'] ?? ''));
    if (array_key_exists('name', $_POST)) {
        $data['name'] = $_POST['name'];
    }
    if (array_key_exists('description', $_POST)) {
        $data['description'] = $_POST['description'];
    }
    if (array_key_exists('is_active', $_POST)) {
        $data['is_active'] = $_POST['is_active'];
    }
    if (array_key_exists('asks_for_server', $_POST)) {
        $data['asks_for_server'] = $_POST['asks_for_server'];
    }
    if (array_key_exists('asks_for_components', $_POST)) {
        $data['asks_for_components'] = $_POST['asks_for_components'];
    }
    if (array_key_exists('stages', $_POST)) {
        $stagesRaw = $_POST['stages'];
        $stages = is_array($stagesRaw) ? $stagesRaw : json_decode($stagesRaw, true);
        if (!is_array($stages)) {
            send_json_response(false, true, 400, "stages must be a JSON array", null);
            exit;
        }
        $data['stages'] = $stages;
    }

    if (empty($data)) {
        send_json_response(false, true, 400, "No updates provided", null);
        exit;
    }

    $mgr = new PipelineTemplateManager($pdo);
    $result = $mgr->updateTemplate((int)$templateId, $data, $user_id, $baseUpdatedAt !== '' ? $baseUpdatedAt : null);

    if (!$result['success']) {
        send_json_response(false, true, !empty($result['stale']) ? 409 : 400, "Failed to update pipeline type", ['errors' => $result['errors']]);
        exit;
    }

    $template = $mgr->getTemplate((int)$templateId);
    send_json_response(true, true, 200, "Pipeline type updated successfully", ['template' => $template]);
} catch (Exception $e) {
    error_log("pipeline-template-update error: " . $e->getMessage());
    send_json_response(false, true, 500, "Failed to update pipeline type");
}
