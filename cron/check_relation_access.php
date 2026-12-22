<?php
/**
 * check_relation_access.php - self-test: filter and sorting by fields of LINKED records
 * only see records the request may read (Cms::relationTargetSql())
 *
 *     php Core/cron/check_relation_access.php
 *
 * Creates two areas in the first instance (articles with a relation and a pointer1 to
 * contacts), and removes them again (Area::purge()). Each query runs without restriction
 * and as for a user group that may only read the articles (Cms::setAreaAccess()):
 *
 *  1. filter[rel.field], filter[pointer.field], filter[….meta field]: hits resp. none
 *  2. sorting by a field of the target: no order by a value that may not be read
 *  3. target in the trash: no hit, also without restriction
 *  4. filter by the id of the target stays possible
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

$cms     = $app->get(Cms::class);
$db      = $app->get(Database::class);
$area    = $app->get(Area::class);
$field   = $app->get(Field::class);
$record  = $app->get(Record::class);

// Saving needs an admin (changed_by): the first superuser
$db->query("SELECT `admin_id` FROM `admin` WHERE `deleted` = 0 AND `group_id` = 1 ORDER BY `admin_id` LIMIT 1");
$adminId = (int)($db->fetchNum()[0] ?? 0);
$db->query("SELECT `instance_id` FROM `instance` ORDER BY `instance_id` LIMIT 1");
$instanceId = (int)($db->fetchNum()[0] ?? 0);
if ($adminId < 1 || $instanceId < 1) exit("no admin / instance\n");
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

$areaIds = [];
try {
    foreach (['check_rel_contacts', 'check_rel_articles'] as $name) {
        $data = ['instance_id' => $instanceId, 'type' => 'record', 'name' => $name, 'label' => $name,
                 'icon' => '', 'details' => '', 'note' => ''];
        if (!$areaIds[$name] = (int)$area->save([], $data)) $fail("area $name");
    }
    [$contacts, $articles] = array_values($areaIds);
    $position = 0;
    $fieldIds = [];
    foreach ([[$contacts, 'chkname', 'chars', 'text', ['default_field' => 1]],
              [$articles, 'chktitle', 'chars', 'text', ['default_field' => 1]],
              [$articles, 'rel_chkcontact', 'relation', 'lookup', ['rel_area_id' => $contacts]],
              [$articles, 'ptr1_chkcontact', 'pointer1', 'lookup', ['rel_area_ids' => [$contacts]]]] as [$areaId, $name, $type, $display, $more]) {
        $data = $more + ['area_id' => $areaId, 'name' => $name, 'label' => $name, 'type' => $type,
            'display_type' => $display, 'meta' => 0, 'position' => ++$position];
        if (!$fieldIds[$name] = (int)$field->save([], $data)) $fail("field $name");
    }
    $cms->clearFieldCaches();

    // links are written directly (data_rel, one direction is enough for filter and sorting)
    $save = function (int $areaId, array $values, int $contact = 0) use ($record, $fail, $db, $cms, &$fieldIds): int {
        $data = $record->tmpInit(['area_id' => $areaId]) ?: $fail('tmpInit');
        foreach ($values as $name => $value) $data[$name] = $value;
        $id = (int)$record->save(array_keys($values), $data) ?: $fail('save');
        foreach ($contact > 0 ? ['rel_chkcontact', 'ptr1_chkcontact'] : [] as $name) {
            $db->query("INSERT INTO `data_rel` (`field_id`, `fieldname_id`, `src_id`, `dest_id`, `position`) VALUES (?, ?, ?, ?, 0)",
                'iiii', [$fieldIds[$name], (int)$cms->resolveVirtualField($name)['fieldname_id'], $id, $contact]);
        }
        return $id;
    };
    $anna = $save($contacts, ['chkname' => 'Anna']);
    $zora = $save($contacts, ['chkname' => 'Zora']);
    // article 1 -> Zora, article 2 -> Anna: sorted by name = 2, 1
    $first = $save($articles, ['chktitle' => 'Article 1'], $zora);
    $second = $save($articles, ['chktitle' => 'Article 2'], $anna);

    $ids = function (array $filter, string $sort = 'record_id', string $order = 'ASC') use ($cms, $db, $articles): array {
        $cms->errorsReset();
        $cms->clearFieldCaches();
        $cms->select(['filter' => ['area_id' => $articles] + $filter, 'sort' => $sort, 'order' => $order,
                      'limit' => 50, 'published' => 'all']);
        $list = [];
        while ($row = $cms->fetch()) $list[] = (int)$row['record_id'];
        return $list;
    };

    $queries = [
        'relation, start of the value'   => ['rel_chkcontact.chkname' => 'A*'],
        'pointer1, start of the value'   => ['ptr1_chkcontact.chkname' => 'A*'],
        'relation, meta field'           => ['rel_chkcontact.area_id' => (string)$contacts],
        'pointer1, meta field'           => ['ptr1_chkcontact.area_id' => (string)$contacts],
        'pointer1, default field'        => ['ptr1_chkcontact._default' => 'Ann*'],
    ];
    $expected = ['relation, meta field' => [$first, $second], 'pointer1, meta field' => [$first, $second]];

    echo "-- without restriction\n";
    foreach ($queries as $label => $filter) $check($label, $ids($filter), $expected[$label] ?? [$second]);
    $check('sorted by the contact ASC', $ids([], 'ptr1_chkcontact.chkname', 'ASC'), [$second, $first]);
    $check('sorted by the contact DESC', $ids([], 'ptr1_chkcontact.chkname', 'DESC'), [$first, $second]);

    echo "-- contacts not readable\n";
    $cms->setAreaAccess([$articles]);
    foreach ($queries as $label => $filter) $check($label, $ids($filter), []);
    $check('sorting shows no order of the contacts',
        $ids([], 'ptr1_chkcontact.chkname', 'ASC') === $ids([], 'ptr1_chkcontact.chkname', 'DESC'), true);
    $check('articles themselves still found', $ids(['chktitle' => 'Art*']), [$first, $second]);
    $cms->setAreaAccess(null);

    echo "-- contact in the trash\n";
    if (!$record->delete($anna)) $fail('delete');
    foreach (['relation, start of the value', 'pointer1, start of the value'] as $label) $check($label, $ids($queries[$label]), []);
    $check('filter by the id of the other contact', $ids(['rel_chkcontact' => (string)$zora]), [$first]);
}
catch (\Throwable $e) {
    $failures++;
    echo "FAIL ", $e->getMessage(), "\n";
}
finally {
    $cms->setAreaAccess(null);
    foreach (array_reverse($areaIds) as $areaId) if ($areaId) $area->purge($areaId);
}

echo $failures ? "\n$failures failure(s)\n" : "\nall ok\n";
exit($failures ? 1 : 0);
