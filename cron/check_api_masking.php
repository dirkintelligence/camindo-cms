<?php
/**
 * check_api_masking.php - self-test for the masking of protected fields in the API
 *
 *     php Core/cron/check_api_masking.php
 *
 * What the assistant of the module Ai sends to an external language model comes from
 * the API with ApiContext::maskProtected(). The test creates two areas in the first
 * instance (people: name with "contains personal data", slug, email encrypted; orders:
 * title, link to people), searches every output for the real values and removes the
 * areas again (Area::purge()):
 *
 *  1. record.info and record.search of the person
 *  2. labels of linked records: record.info and the list column of a link field
 *  3. history: record.info (tab history) and audit.history - also for a multilingual
 *     field (key "{name}@{code}") and for a field in the trash; no IP address
 *  4. without masking the values are there (counter check)
 *
 * Exit code 1 on deviations.
 */
use Camindo\Core\Cms;
use Camindo\Core\Database;
use Camindo\Core\Session;
use Camindo\Core\Api\Api;
use Camindo\Core\Api\ApiContext;
use Camindo\Core\Api\ApiSession;
use Camindo\Core\Modules\Area\Area;
use Camindo\Core\Modules\Area\Field;
use Camindo\Core\Modules\Record\Record;

// Reachable only on the command line, not via the web server
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("cli only\n");
}

define('CAMINDO_STARTED', true);
define('CAMINDO_CLI', true);

// Load bootstrap
require_once dirname(__DIR__, 2) . '/load_camindo.php';

/** @var \Camindo\Core\Container $app */
$app = $GLOBALS['app'];

$cms     = $app->get(Cms::class);
$db      = $app->get(Database::class);
$area    = $app->get(Area::class);
$field   = $app->get(Field::class);
$record  = $app->get(Record::class);
$api     = $app->get(Api::class);
$context = $app->get(ApiContext::class);
$apiSession = $app->get(ApiSession::class);

// Saving needs an admin (changed_by), audit.history a superuser: the first one
$db->query("SELECT `admin_id` FROM `admin` WHERE `deleted` = 0 AND `group_id` = 1 ORDER BY `admin_id` LIMIT 1");
$adminId = (int)($db->fetchNum()[0] ?? 0);
$db->query("SELECT `instance_id` FROM `instance` ORDER BY `instance_id` LIMIT 1");
$instanceId = (int)($db->fetchNum()[0] ?? 0);
if ($adminId < 1 || $instanceId < 1) exit("no admin / instance\n");
$app->get(Session::class)->setCliAdmin($adminId, true);

$failures = 0;
$check = function (string $label, $actual, $expected) use (&$failures): void {
    $ok = ($actual === $expected);
    if (!$ok) $failures++;
    printf("%-4s %s%s\n", $ok ? 'ok' : 'FAIL', $label,
        $ok ? '' : '  expected ' . json_encode($expected) . ', got ' . json_encode($actual));
};
$fail = function (string $what) use ($cms): never {
    throw new \RuntimeException($what . ': ' . $cms->errorMsgLast());
};

// Real values - none of them may appear in a masked answer
const FIRST = 'Quendolin Zyprian';
const SECOND = 'Quendolin Ostrowsky';
const EMAIL = 'quendolin@example.org';
$secrets = ['Quendolin', 'quendolin', 'Zyprian', 'Ostrowsky', 'zyprian'];
/** Which of the real values an API answer contains ('' = none), 'error …' if the call failed */
$leak = function (string $method, array $params) use ($api, $secrets): string {
    $answer = $api->call($method, $params);
    if (empty($answer['ok'])) return 'error ' . ($answer['message'] ?? '');
    $json = (string)json_encode($answer['data'], JSON_UNESCAPED_UNICODE);
    return implode(', ', array_filter($secrets, fn($value) => str_contains($json, $value)));
};

$areaIds = [];
try {
    foreach (['check_mask_people', 'check_mask_orders'] as $name) {
        $data = ['instance_id' => $instanceId, 'type' => 'record', 'name' => $name, 'label' => $name,
                 'icon' => '', 'details' => '', 'note' => ''];
        if (!$areaIds[$name] = (int)$area->save([], $data)) $fail("area $name");
    }
    [$people, $orders] = array_values($areaIds);
    $fieldIds = [];
    $create = function (int $areaId, string $name, string $type, array $more = []) use ($field, $fail, &$fieldIds): void {
        $data = $more + ['area_id' => $areaId, 'name' => $name, 'label' => $name, 'type' => $type,
            'display_type' => 'text', 'meta' => 0, 'position' => count($fieldIds) + 1];
        if (!$fieldIds[$name] = (int)$field->save([], $data)) $fail("field $name");
    };
    $create($people, 'person', 'chars', ['default_field' => 1, 'multilingual' => 1, 'details' => ['personal' => 1]]);
    $create($people, 'nickname', 'chars', ['details' => ['personal' => 1]]);
    $create($people, 'slug', 'chars');
    $create($people, 'mail', 'encrypted');
    $create($orders, 'title', 'chars', ['default_field' => 1]);
    $create($orders, 'rel_person', 'relation', ['display_type' => 'lookup', 'rel_area_id' => $people, 'visibility_list' => 1]);
    $cms->clearFieldCaches();

    // person: created, then renamed (history with before/after)
    $save = function (int $areaId, array $values, int $id = 0) use ($record, $fail): int {
        $data = $id > 0 ? $record->load($id) : $record->tmpInit(['area_id' => $areaId]);
        if (!$data || ($id > 0 && !$record->checkOut($data))) $fail('check out');
        foreach ($values as $name => $value) $data[$name] = $value;
        return (int)$record->save(array_keys($values), $data) ?: $fail('save');
    };
    $personId = $save($people, ['person' => FIRST, 'nickname' => FIRST, 'mail' => EMAIL]);
    $save($people, ['person' => SECOND, 'nickname' => SECOND], $personId);
    $orderId = $save($orders, ['title' => 'Order 1']);

    $apiSession->runAs($adminId);
    $linked = $api->call('record.update', ['record_id' => $orderId, 'relations' => ['rel_person' => [$personId]]]);
    $check('order linked', !empty($linked['ok']) ? '' : json_encode($linked), '');

    $calls = [
        'record.info of the person'          => ['record.info', ['record_id' => $personId]],
        'record.info meta'                   => ['record.info', ['record_id' => $personId, 'tab' => 'meta']],
        'record.info history (multilingual)' => ['record.info', ['record_id' => $personId, 'tab' => 'history']],
        'audit.history (multilingual)'       => ['audit.history', ['object_id' => $personId]],
        'audit.search'                       => ['audit.search', ['object_type' => 'record', 'object_id' => $personId]],
        'record.search people'               => ['record.search', ['area_id' => $people]],
        'record.info of the order (link)'    => ['record.info', ['record_id' => $orderId]],
        'record.search orders (link column)' => ['record.search', ['area_id' => $orders]],
    ];

    // counter check: without masking the values are there
    $context->maskProtected(false);
    foreach ($calls as $label => [$method, $params]) {
        $found = $leak($method, $params);
        $check("unmasked, $label", $found !== '' && !str_starts_with($found, 'error'), true);
    }
    // masked: none of them
    $context->maskProtected(true);
    foreach ($calls as $label => [$method, $params]) $check("masked, $label", $leak($method, $params), '');

    $history = $api->call('audit.history', ['object_id' => $personId]);
    $check('masked, audit.history without IP address',
        array_filter((array)($history['data']['entries'] ?? []), fn($entry) => array_key_exists('ip', $entry)), []);

    // a protected field in the trash stays protected in the history
    if (!$field->delete($fieldIds['nickname'])) $fail('delete field');
    $cms->clearFieldCaches();
    $context->maskProtected(true);
    $check('masked, audit.history with a field in the trash', $leak('audit.history', ['object_id' => $personId]), '');
    $check('masked, record.info history with a field in the trash', $leak('record.info', ['record_id' => $personId, 'tab' => 'history']), '');
}
catch (\Throwable $e) {
    $failures++;
    echo "FAIL ", $e->getMessage(), "\n";
}
finally {
    $apiSession->logout();
    foreach (array_reverse($areaIds) as $areaId) if ($areaId) $area->purge($areaId);
}

echo $failures ? "\n$failures failure(s)\n" : "\nall ok\n";
exit($failures ? 1 : 0);
