<?php
/**
 * check_json_default.php - self-test for the preselection of json fields
 * (Dataset::jsonDefault())
 *
 *     php Core/cron/check_json_default.php
 *
 * The lines of the default value are the options of a json field (checkbox, multiselect,
 * sortable). Creates a test area in the first instance and removes it again:
 *
 *  1. New record: only the first line is preselected.
 *  2. An empty first line means: nothing is preselected.
 *  3. Saving without a value for the field stores the same default (creating without
 *     a mask), not the text of all options.
 *
 * Exit code 1 on deviations.
 */
use Camindo\Core\Cms;
use Camindo\Core\Database;
use Camindo\Core\Session;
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

$cms    = $app->get(Cms::class);
$db     = $app->get(Database::class);
$area   = $app->get(Area::class);
$field  = $app->get(Field::class);
$record = $app->get(Record::class);

$db->query("SELECT `admin_id` FROM `admin` WHERE `deleted` = 0 AND `group_id` = 1 ORDER BY `admin_id` LIMIT 1");
$adminId = (int)($db->fetchNum()[0] ?? 0);
$db->query("SELECT `instance_id` FROM `instance` ORDER BY `instance_id` LIMIT 1");
$instanceId = (int)($db->fetchNum()[0] ?? 0);
if ($adminId < 1 || $instanceId < 1) exit("no superuser / instance\n");
$app->get(Session::class)->setCliAdmin($adminId);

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

$newField = function (int $areaId, string $name, string $type, string $display, array $extra = []) use ($field, $fail): int {
    $data = ['area_id' => $areaId, 'name' => $name, 'label' => $name, 'type' => $type,
             'display_type' => $display, 'visibility_input' => 1] + $extra;
    if (!$id = (int)$field->save([], $data)) $fail("field $name");
    return $id;
};

$areaId = 0;
try {
    $name = 'check_json_' . bin2hex(random_bytes(3));
    $data = ['instance_id' => $instanceId, 'type' => 'record', 'name' => $name, 'label' => $name,
             'icon' => '', 'details' => '', 'note' => ''];
    if (!$areaId = (int)$area->save([], $data)) $fail('area');
    $newField($areaId, 'title', 'chars', 'text');

    // name => [display type, default value, expected preselection]
    $cases = [
        'json_multi'    => ['multiselect', "Åland\r\nÖsterreich\r\nWales", ['Åland']],
        'json_blank'    => ['multiselect', "\r\nÅland\r\nÖsterreich", []],
        'json_checkbox' => ['checkbox', "one\ntwo", ['one']],
        'json_sortable' => ['sortable', "one\ntwo", ['one']],
        'json_none'     => ['multiselect', '', []],
    ];
    foreach ($cases as $fieldName => [$display, $default]) {
        $newField($areaId, $fieldName, 'json', $display, ['default' => $default]);
    }

    // 1. + 2. new record
    // --------------------
    $rec = $record->tmpInit(['area_id' => $areaId]);
    if (!$rec) $fail('tmpInit');
    foreach ($cases as $fieldName => [, , $expected]) {
        $check("$fieldName: preselection of a new record", $rec[$fieldName] ?? null, $expected);
    }

    // 3. saving without a value
    // --------------------
    foreach (array_keys($cases) as $fieldName) unset($rec[$fieldName]);
    $rec['title'] = 'one';
    if (!$id = (int)$record->save(['title'], $rec)) $fail('record');
    foreach ($cases as $fieldName => [, , $expected]) {
        $db->query("SELECT DISTINCT `d`.`data` FROM `data_jsn` `d` JOIN `field` `f` ON `f`.`field_id` = `d`.`field_id`"
            . " WHERE `d`.`record_id` = ? AND `f`.`area_id` = ? AND `f`.`name` = ?", 'iis', [$id, $areaId, $fieldName]);
        $stored = array_map(fn($v) => json_decode((string)$v, true), $db->fetchColumn());
        $check("$fieldName: stored without input", $stored, [$expected]);
    }
}
catch (\Throwable $e) {
    $failures++;
    echo "FAIL exception: " . $e->getMessage() . "\n";
}
finally {
    if ($areaId > 0) $area->purge($areaId);
}

echo $failures === 0 ? "all ok\n" : "$failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
