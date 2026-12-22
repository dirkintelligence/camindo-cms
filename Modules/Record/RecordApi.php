<?php
/**
 * API of the module Record: search and read records.
 *
 *     record.search       result list like the record list of the backend - the same
 *                         columns (RecordPresenter), as text, for paging
 *     record.info         detail view: tabs content, meta, history, fulltext
 *     record.field_value  the full content of ONE field (the "more" of the detail view):
 *                         untruncated text, all links page by page, the
 *                         embedded contents of a 'link' field
 *
 *     record.update       change - check out, change, check in in one step
 *     record.create       create
 *     record.copy         copy (and change in the process)
 *     record.move         move to another area (field mapping)
 *     record.move_options the matching target fields per source field
 *     record.delete       to the trash
 *     record.restore      back from the trash
 *     record.message      internal message about the record
 *     record.preview_url  preview address (only in a backend session, attach)
 *     record.batch        batch processing: change, move, delete, full text
 *     record.export       export CSV, DOCX, XML (zip under var/export)
 *     record.export_fields  the selectable fields of an export
 *     record.exports      existing export files
 *
 * Large volumes run as a background process, as in the backend (thresholds
 * admin.mass_delete_threshold or admin.export_background_threshold, or
 * background = yes); the response then names its token - status via
 * system.process, the result comes as an internal message.
 *
 * WRITING
 * --------------------
 * The same path as the input mask (RecordService): rights of the group, foreign
 * lock (locked, can be bypassed with unlock as in the mask), own still open mask
 * (open_in_backend - the API does not discard it), validation according to the
 * field definitions, check-in in a transaction. Values in the neutral format
 * (ApiValues::input()), multilingual ones as [code => value] - only in languages with
 * write right; a single value applies to the primary language.
 *
 *     data       field => value
 *     relations  field => [id, …] (replaces) | {set|add|remove|order: [id, …]}
 *     files      field => {serverfile: path in var/upload} | {content: Base64, filename}
 *                | {tmpfile: path under var/tmp} | null (remove); multilingual
 *                {code: …}
 *
 * Rights as in the backend: Cms::select() only sees the instances and readable areas
 * of the group, record.info requires read right (RecordService::loadForAction()), only
 * readable languages, link fields only with a readable target area.
 *
 * Values in the neutral format (ApiValues), languages as codes. The language of the contents
 * without specification is that of the backend (preferred language version of the admin, otherwise the
 * primary language of the instance).
 *
 * @see Camindo\Core\Api\Api
 * @see Camindo\Core\Modules\Record\RecordService
 * @see Camindo\Core\Modules\Record\RecordPresenter
 */
namespace Camindo\Core\Modules\Record;

use Camindo\Core\Access;
use Camindo\Core\AuditDiff;
use Camindo\Core\AuditLog;
use Camindo\Core\Backend;
use Camindo\Core\Cms;
use Camindo\Core\Config;
use Camindo\Core\ContainerInterface;
use Camindo\Core\Processors\Magick\Magick;
use Camindo\Core\Crypt;
use Camindo\Core\Database;
use Camindo\Core\FrontendHandover;
use Camindo\Core\InstanceCache;
use Camindo\Core\System;
use Camindo\Core\Api\ApiContext;
use Camindo\Core\Api\ApiException;
use Camindo\Core\Api\ApiMethod;
use Camindo\Core\Api\ApiValues;
use Camindo\Core\Modules\Admin\Admin;
use Camindo\Core\Modules\Messaging\Message;
use Camindo\Core\Modules\Trash\Trash;

class RecordApi
{
    /** Links per field in record.info (more: record.field_value) */
    private const RELATED_MAX = 20;

    /** Entries in the history tab */
    private const HISTORY_MAX = 20;

    /** Field types whose values record.info truncates */
    private const TEXT_TYPES = ['text', 'chars', 'encrypted', 'fulltext'];

    public function __construct(
        private Config $config,
        private Cms $cms,
        private Database $db,
        private System $system,
        private Backend $backend,
        private InstanceCache $instanceCache,
        private Access $access,
        private AuditLog $auditLog,
        private AuditDiff $auditDiff,
        private Record $record,
        private RecordService $service,
        private RecordPresenter $presenter,
        private ApiContext $context,
        private ApiValues $values,
        private Crypt $crypt,
        private ContainerInterface $container,
    )
    {
    }

    // ====================
    // record.search

    /**
     * Search records. The parameters are those of Cms::select().
     *
     * @param int|array    $areaId      area or list of areas; 0 = all readable (global search)
     * @param array        $filter      field name => value or [value, …] (syntax as in CMS:SELECT: wildcard *, comparisons via filterop)
     * @param array        $filterop    comparison operators per field, index-aligned to filter ('=', '<', '>', '<=', '>=', '!=', 'like' …)
     * @param array        $filtermode  combination of same-named values per field: OR (default) or AND
     * @param string|array $sort        field name(s), optionally with direction ('title ASC'); without specification the sorting of the area
     * @param string|array $order       directions, index-aligned to sort
     * @param int          $skip        offset (paging)
     * @param int          $limit       hits per page (default as in the backend, at most api.max_limit)
     * @param string       $url         id, slug (with or without slug prefix) or URL of a record
     * @param string       $language    language code of the contents; empty = language of the backend
     * @param int          $srcId       with relation: the records to which the field relation of src_id points
     * @param int          $destId      with relation: the records that point to dest_id via relation
     * @param string       $relation    name of a link field, several comma-separated, or 'any'
     * @return array  area (for one area), language, columns (name => label, type), rows
     *                (record_id, area_id, values: name => text as in the backend list),
     *                filter_text, sort, paging (total, skip, limit, next_skip)
     */
    #[ApiMethod('record.search', '#record.api_search')]
    public function search(
        int|array $areaId = 0,
        array $filter = [],
        array $filterop = [],
        array $filtermode = [],
        string|array $sort = '',
        string|array $order = '',
        int $skip = 0,
        int $limit = 0,
        string $url = '',
        string $language = '',
        int $srcId = 0,
        int $destId = 0,
        string $relation = '',
    ): array
    {
        $this->context->require();
        $areaIds = $this->system->sanitizeIds((array)$areaId, true);

        // id, slug or URL (like the search field _url of the search mask)
        if (trim($url) !== '') {
            $urlFilter = $this->service->urlFilter($url);
            if (isset($urlFilter['area_id'])) {
                $areaIds = $areaIds ? (array_values(array_intersect($areaIds, $urlFilter['area_id'])) ?: [0]) : $urlFilter['area_id'];
                unset($urlFilter['area_id']);
            }
            $filter = array_replace($filter, $urlFilter);
        }

        // areas: each must be readable
        foreach ($areaIds as $id) {
            if ($id > 0 && !$this->access->areaRead($id)) {
                throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
            }
        }
        $single = count($areaIds) === 1 && $areaIds[0] > 0 ? $areaIds[0] : 0;
        $areaData = $single > 0 ? $this->backend->areaData($single) : null;
        if ($single > 0 && !$areaData) {
            throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('area.error_area_not_found'));
        }

        // area condition as SQL (not in the filter text, as in RecordBackendList)
        $sql = '';
        if ($areaIds) {
            $sql = '`record`.`area_id` IN (' . implode(',', array_map('intval', $areaIds)) . ')';
        }
        if ($single === 0) {
            $accessSql = $this->backend->areaAccessSql(false, '`record`.`area_id`');
            if ($accessSql !== '') {
                $accessSql = substr($accessSql, 5); // leading " AND "
                $sql = ($sql === '') ? $accessSql : $sql . ' AND ' . $accessSql;
            }
        }

        // schema: for an area with virtual fields
        if ($single > 0) {
            $schemaVirtual = $this->record->virtualSchema($single, false);
            $completedSchema = $this->record->virtualSchema($single, true);
        }
        else {
            $schemaVirtual = [];
            $completedSchema = $this->cms->schema;
        }
        $isTree = isset($schemaVirtual['parent_id']);

        // sorting: without specification that of the area (otherwise changed_at DESC); position in the tree = lft
        if ($sort === '' || $sort === []) {
            $sort = 'changed_at';
            $order = 'DESC';
            // (Backend::areaData(): field name or a column of `record` such as online_at)
            if ($areaData && ($areaData['sort_field_name'] ?? 'changed_at') !== 'changed_at') {
                $sort = (string)$areaData['sort_field_name'];
                $order = (string)($areaData['sort_order'] ?? 'DESC') ?: 'DESC';
            }
        }
        if ($sort === 'position' && $isTree) {
            $sort = 'lft';
            $order = 'ASC';
        }

        $maxLimit = max(1, (int)$this->config->get('api.max_limit'));
        $limit = $limit < 1 ? (int)$this->cms->list_rows : min($limit, $maxLimit);
        $skip = max(0, $skip);

        $param = [
            'filter' => $filter, 'filterop' => $filterop, 'filtermode' => $filtermode,
            'sort' => $sort, 'order' => $order,
            'skip' => $skip, 'limit' => $limit,
            'count' => 'true', 'filtertext' => 'true',
            'sql' => $sql,
        ];
        if (trim($relation) !== '') {
            if (!preg_match('/^(any|[a-z0-9_]+(,[a-z0-9_]+)*)$/', trim($relation))) {
                throw new ApiException(ApiException::INVALID_PARAM, 'invalid parameter "relation"');
            }
            $param['relation'] = trim($relation);
            if ($srcId > 0) $param['src_id'] = $srcId;
            if ($destId > 0) $param['dest_id'] = $destId;
        }

        $previousMap = $this->cms->languageMap;
        $languageCode = $this->applySearchLanguage($language);
        try {
            $f = $this->cms->select($param, null, $completedSchema);
            if ($this->cms->hasErrors) throw $this->context->exceptionFromCms(ApiException::INVALID_PARAM);
            $total = (int)$this->db->num_rows_unlimited;

            // columns
            $columns = [];
            if ($single > 0) {
                $visible = array_values(array_filter(
                    $this->presenter->listFields($schemaVirtual),
                    fn($name) => $this->record->relationTargetReadable($schemaVirtual[$name])
                ));
                foreach ($visible as $name) {
                    $columns[$name] = [
                        'label' => $this->context->plain($this->cms->textOrSnippet((string)($schemaVirtual[$name]['label'] ?? $name))),
                        'type'  => (string)($schemaVirtual[$name]['type'] ?? ''),
                    ];
                }
            }
            else {
                $columns['_default'] = ['label' => $this->cms->snippet('record.field_default'), 'type' => 'chars'];
            }

            // rows
            $rows = [];
            $count = (int)$this->db->num_rows;
            for ($i = 0; $i < $count; $i++) {
                $row = $this->cms->fetch();
                $this->db->pushResult();
                $values = [];
                if ($single > 0) {
                    foreach (array_keys($columns) as $name) {
                        $values[$name] = $this->listText($name, $row, $schemaVirtual);
                    }
                }
                else {
                    $defaultField = $this->backend->getDefaultField((int)$row['area_id']);
                    $defaultName = (string)($defaultField['name'] ?? 'record_id');
                    $values['_default'] = $this->maskedField($defaultField)
                        ? $this->maskedText($defaultField, $row[$defaultName] ?? '')
                        : $this->context->plain($this->backend->backendValue($row[$defaultName] ?? '', $defaultField, id: (int)$row['record_id']));
                }
                $entry = ['record_id' => (int)$row['record_id'], 'area_id' => (int)$row['area_id']];
                if ($isTree) $entry['depth'] = (int)($row['depth'] ?? 0);
                $entry['values'] = $values;
                $rows[] = $entry;
                $this->db->popResult();
            }
        }
        finally {
            $this->cms->languageMap = $previousMap;
        }

        return [
            'area'        => $areaData ? $this->areaRef($single) : null,
            'language'    => $languageCode,
            'columns'     => $columns,
            'rows'        => $rows,
            'filter_text' => $this->context->plain((string)($f['filter_text'] ?? '')),
            'sort'        => (string)($f['used_sort'] ?? ''),
            'paging'      => [
                'total'     => $total,
                'skip'      => $skip,
                'limit'     => $limit,
                'next_skip' => ($skip + $limit < $total) ? $skip + $limit : null,
            ],
        ];
    }

    /**
     * Value of a list column as text (RecordPresenter::listValue() without HTML);
     * the status with its label instead of the symbol - only with a status field -,
     * followed by "scheduled"/"expired" outside the publication window.
     */
    private function listText(string $name, array $row, array $schemaVirtual): string
    {
        if ($name === 'status_id') {
            $parts = [];
            if ($this->presenter->statusSources($schemaVirtual)['status_id']) {
                $parts[] = $this->plainTeaser('status', (int)($row['status_id'] ?? 0));
            }
            $timing = $this->backend->publicationTiming($row);
            if ($timing !== '') $parts[] = $this->cms->snippet('status.status_' . $timing);
            $text = implode(', ', $parts);
            if (!empty($row['needs_review'])) $text .= ' (' . $this->cms->snippet('user.status_unreviewed') . ')';
            return trim($text);
        }
        if ($name === 'needs_review') return !empty($row['needs_review']) ? '1' : '0';
        if ($this->maskedField($schemaVirtual[$name] ?? [])) return $this->maskedText($schemaVirtual[$name], $row[$name] ?? '');
        if ($this->context->masksProtected()) {
            // labels of other records: each masked by the area it lies in (recordLabel())
            $ids = $this->listedRecords($name, $row, $schemaVirtual);
            if ($ids !== null) return implode(', ', array_map(fn($id) => $this->recordLabel($id), $ids));
        }
        if ((string)($schemaVirtual[$name]['type'] ?? '') === 'file') {
            // the list shows a preview image - the file name as text
            $file = $this->values->file($row[$name] ?? null);
            if ($file === null) return '';
            return isset($file['filename']) ? (string)$file['filename'] : implode(', ', array_column($file, 'filename'));
        }
        $text = $this->context->plain($this->presenter->listValue($name, $row, $schemaVirtual));
        return $text === $this->context->plain($this->backend->emptyPlaceholder) ? '' : $text;
    }

    /**
     * The records a list column names by their label (link field, parent, previous record) -
     * null for every other column.
     */
    private function listedRecords(string $name, array $row, array $schemaVirtual): ?array
    {
        $recordId = (int)$row['record_id'];
        if ($name === 'parent_id') return array_filter([(int)($row['parent_id'] ?? 0)]);
        if ($name === 'position') {
            $this->db->pushResult();
            try {
                return array_filter([(int)$this->presenter->previousId($row, isset($schemaVirtual['parent_id']))]);
            }
            finally {
                $this->db->popResult();
            }
        }
        if (!in_array((string)($schemaVirtual[$name]['type'] ?? ''), $this->cms->relationTypes, true)) return null;
        return $this->backend->relatedPage($recordId, $schemaVirtual[$name], 0, 10)[0];
    }

    /**
     * Language of the search: the language with this code in every instance that maintains it
     * (Cms::$languageMap; the caller restores the previous one).
     *
     * @return string|null  code of the searched language, null = language of the backend
     */
    private function applySearchLanguage(string $language): ?string
    {
        if (trim($language) === '') return null;
        $found = false;
        foreach ((array)($this->instanceCache->all()['instance_ids'] ?? []) as $instanceId) {
            $languageId = $this->context->languageId($language, (int)$instanceId);
            if ($languageId === null) continue;
            if (!$this->access->languageRead($languageId)) {
                throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
            }
            $this->cms->languageMap[(int)$instanceId] = $languageId;
            $found = true;
        }
        if (!$found) throw new ApiException(ApiException::INVALID_PARAM, "unknown language \"{$language}\"");
        return $language;
    }

    // ====================
    // record.info

    /**
     * Detail view of a record.
     *
     * @param int    $recordId  record
     * @param string $tab       content (fields), meta (meta fields), history (the last 20 changes from the audit log, newest first; more: audit.history), fulltext (full-text fields)
     * @param string $language  language code, 'all' (all readable languages) or empty (language of the backend)
     * @param array  $fields    only these fields (names); empty = all
     * @param int    $truncate  truncate texts from this many characters (0 = never); truncated fields carry truncated = true, the full text is supplied by record.field_value
     * @return array  record (head: area, status, times, lock, open mask, rights, languages) and depending on the tab fields, meta or history
     */
    #[ApiMethod('record.info', '#record.api_info')]
    public function info(int $recordId, string $tab = 'content', string $language = '', array $fields = [], int $truncate = 500): array
    {
        $this->context->require();
        if (!in_array($tab, ['content', 'meta', 'history', 'fulltext'], true)) {
            throw new ApiException(ApiException::INVALID_PARAM, "invalid tab \"{$tab}\"");
        }
        $data = $this->loadReadable($recordId);
        $result = ['record' => $this->head($data)];

        if ($tab === 'meta') {
            $result['meta'] = $this->meta($data);
            return $result;
        }
        if ($tab === 'history') {
            $result['history'] = $this->history($recordId, $truncate, (int)$data['area_id']);
            return $result;
        }

        $areaId = (int)$data['area_id'];
        $languages = $this->contentLanguages((int)$data['instance_id'], $language);
        $caches = $this->caches($recordId, $languages);
        $schemaVirtual = $this->record->virtualSchema($areaId, false);
        $fields = array_values(array_filter($fields, 'is_string'));
        $entries = [];
        foreach ($schemaVirtual as $name => $colDef) {
            if ($fields && !in_array($name, $fields, true)) continue;
            $isFulltext = ((string)($colDef['type'] ?? '') === 'fulltext');
            if ($tab === 'fulltext' ? !$isFulltext : ($isFulltext || in_array($name, ['status_id', 'template_id'], true))) continue;
            $entry = $this->fieldEntry($data, $name, $colDef, $languages, $caches, $truncate);
            if ($entry !== null) $entries[$name] = $entry;
        }
        $result['language'] = count($languages) > 1 ? 'all' : (string)reset($languages);
        $result['fields'] = $entries;
        return $result;
    }

    // ====================
    // record.field_value

    /**
     * The full content of a field - the "more" of the detail view.
     *
     * @param int    $recordId  record
     * @param string $field     field name
     * @param string $language  language code, 'all' or empty (language of the backend)
     * @param int    $skip      links: offset
     * @param int    $limit     links: per page (at most api.max_limit)
     * @return array  field, label, type, value or, for links, items (record_id, label; for 'link' with the fields of the embedded contents) and paging
     */
    #[ApiMethod('record.field_value', '#record.api_field_value')]
    public function fieldValue(int $recordId, string $field, string $language = '', int $skip = 0, int $limit = 50): array
    {
        $this->context->require();
        $data = $this->loadReadable($recordId);
        $schemaVirtual = $this->record->virtualSchema((int)$data['area_id'], false);
        $colDef = $schemaVirtual[$field] ?? null;
        if ($colDef === null || !$this->record->relationTargetReadable($colDef)) {
            throw new ApiException(ApiException::INVALID_PARAM, "unknown field \"{$field}\"");
        }
        $type = (string)($colDef['type'] ?? '');
        $result = [
            'field'        => $field,
            'label'        => $this->label($colDef, $field),
            'type'         => $type,
            'multilingual' => $this->cms->isMultilingualField($colDef),
        ];

        if (in_array($type, $this->cms->relationTypes, true)) {
            $limit = min(max(1, $limit), max(1, (int)$this->config->get('api.max_limit')));
            $skip = max(0, $skip);
            [$ids, $total] = $this->backend->relatedPage($recordId, $colDef, $skip, $limit);
            $isLink = in_array($type, $this->cms->dependentTypes, true);
            $languages = $isLink ? $this->contentLanguages((int)$data['instance_id'], $language) : [];
            $items = [];
            foreach ($ids as $id) {
                $item = $this->recordRef($id);
                if ($isLink && ($embedded = $this->record->load($id))) {
                    $item['area_id'] = (int)$embedded['area_id'];
                    $item['fields'] = $this->embeddedFields($embedded, $languages);
                }
                $items[] = $item;
            }
            $this->cms->errorsReset();
            $result['items'] = $items;
            $result['paging'] = [
                'total' => $total, 'skip' => $skip, 'limit' => $limit,
                'next_skip' => ($skip + $limit < $total) ? $skip + $limit : null,
            ];
            return $result;
        }

        $languages = $this->contentLanguages((int)$data['instance_id'], $language);
        $entry = $this->fieldEntry($data, $field, $colDef, $languages, $this->caches($recordId, $languages), 0);
        return $result + ['value' => $entry['value'] ?? null] + array_intersect_key((array)$entry, ['fallback' => 1]);
    }


    // ====================
    // record.update / create / copy

    /**
     * Change a record - check out, change, check in in one step.
     *
     * @param int   $recordId    record
     * @param array $data        field => value in the neutral format; multilingual {code: value}
     * @param array $fields      write only these fields from data (empty = all keys of data)
     * @param array $relations   field => [id, …] replaces all | {"set": [...]} | {"add": [...]} | {"remove": [...]} | {"order": [...]}
     * @param array $files       field => {"serverfile": path in var/upload} | {"content": Base64, "filename": name} | {"tmpfile": path under var/tmp} | null (remove); multilingual {code: …}
     * @param int   $parentId    parent record (tree; 0 = top level, -1 = unchanged)
     * @param int   $previousId  preceding record (position; 0 = to the start, -1 = unchanged)
     * @param int   $ownerId     owner (only with the right "adjust owner"; 0 = unchanged)
     * @param bool  $unlock      bypass the edit lock of another admin (as in the mask)
     * @param bool  $simulate    only check, change nothing
     * @return array  record_id, simulated, record (head data as record.info)
     */
    #[ApiMethod('record.update', '#record.api_update', write: true, level: ApiMethod::LEVEL_CHANGE)]
    public function update(int $recordId, array $data = [], array $fields = [], array $relations = [], array $files = [],
        int $parentId = -1, int $previousId = -1, int $ownerId = 0, bool $unlock = false, bool $simulate = false): array
    {
        $this->context->require();
        $record = $this->requireAction($recordId, 'edit', $unlock);
        $input = $this->writeInput((int)$record['area_id'], (int)$record['instance_id'], $data, $fields, $relations, $files, $parentId, $previousId, $ownerId);
        try {
            $id = $this->service->updateOne($recordId, $input['fields'], $input['data'], $input['relations'], $input['files'],
                ['unlock' => $unlock, 'simulate' => $simulate, 'stored' => $input['stored']]);
        }
        finally {
            $this->removeDir($input['tmp_dir']);
        }
        if ($id === null) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return $this->writeResult($recordId, $simulate);
    }

    /**
     * Create a record.
     *
     * @param int   $areaId      area (not dependent - their contents only arise via a field of type link)
     * @param array $data        field => value (as record.update)
     * @param array $relations   as record.update
     * @param array $files       as record.update
     * @param int   $parentId    parent record (tree; 0 = top level)
     * @param int   $previousId  preceding record (position; 0 = to the start, -1 = default)
     * @param int   $ownerId     owner (only with the right "adjust owner"; 0 = the signed-in admin)
     * @param bool  $simulate    only check, create nothing
     * @return array  record_id (for simulation 0), simulated, record
     */
    #[ApiMethod('record.create', '#record.api_create', write: true)]
    public function create(int $areaId, array $data = [], array $relations = [], array $files = [],
        int $parentId = -1, int $previousId = -1, int $ownerId = 0, bool $simulate = false): array
    {
        $this->context->require();
        $areaData = $areaId > 0 ? $this->backend->areaData($areaId) : null;
        if (!$areaData || !\Camindo\Core\Modules\Area\Area::isContentType((string)$areaData['type'])) {
            throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('area.error_area_not_found'));
        }
        if (!$this->access->areaCreate($areaId) || (int)($areaData['dependent'] ?? 0) === 1) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        $input = $this->writeInput($areaId, (int)$areaData['instance_id'], $data, [], $relations, $files, $parentId, $previousId, $ownerId);
        try {
            $id = $this->service->createOne($areaId, $input['fields'], $input['data'], $input['relations'], $input['files'],
                ['simulate' => $simulate, 'stored' => $input['stored']]);
        }
        finally {
            $this->removeDir($input['tmp_dir']);
        }
        if ($id === null) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return $this->writeResult($id, $simulate);
    }

    /**
     * Copy a record and change it in the process (like "Copy" in the mask: including
     * files and embedded contents, directly behind the template, without children).
     *
     * @param int   $recordId   template
     * @param array $data       changes to the copy (as record.update)
     * @param array $relations  as record.update
     * @param array $files      as record.update
     * @param bool  $simulate   only check, create nothing
     * @return array  record_id of the copy (for simulation 0), simulated, record
     */
    #[ApiMethod('record.copy', '#record.api_copy', write: true)]
    public function copy(int $recordId, array $data = [], array $relations = [], array $files = [], bool $simulate = false): array
    {
        $this->context->require();
        $record = $this->requireAction($recordId, 'copy', checkLocks: false);
        $input = $this->writeInput((int)$record['area_id'], (int)$record['instance_id'], $data, [], $relations, $files, -1, -1, 0);
        try {
            $id = $this->service->copyOne($recordId, $input['fields'], $input['data'], $input['relations'], $input['files'],
                ['simulate' => $simulate, 'stored' => $input['stored']]);
        }
        finally {
            $this->removeDir($input['tmp_dir']);
        }
        if ($id === null) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return $this->writeResult($id, $simulate);
    }

    // ====================
    // record.move

    /**
     * The possible target fields per field of the record for a move - the
     * field mapping of the move mask.
     *
     * @param int $recordId      record
     * @param int $targetAreaId  target area
     * @return array  target_area, fields: list of name, label, type, has_value, default (preselected target field or null), targets [{name, label}]
     */
    #[ApiMethod('record.move_options', '#record.api_move_options')]
    public function moveOptions(int $recordId, int $targetAreaId): array
    {
        $this->context->require();
        $record = $this->requireAction($recordId, 'move', checkLocks: false);
        [$sourceFields, $targetFields] = $this->moveFieldSets((int)$record['area_id'], $targetAreaId);
        $defaults = $this->record->moveDefaultMapping($sourceFields, $targetFields);
        $list = [];
        foreach ($sourceFields as $name => $colDef) {
            $targets = [];
            foreach ($this->record->moveTargets($colDef, $targetFields) as $targetName => $targetDef) {
                $targets[] = ['name' => (string)$targetName, 'label' => $this->label($targetDef, (string)$targetName)];
            }
            $list[] = [
                'name'      => (string)$name,
                'label'     => $this->label($colDef, (string)$name),
                'type'      => (string)($colDef['type'] ?? ''),
                'has_value' => $this->hasValue($record, (string)$name, $colDef),
                'default'   => ($defaults[$name] ?? '') ?: null,
                'targets'   => $targets,
            ];
        }
        return ['target_area' => $this->areaRef($targetAreaId), 'fields' => $list];
    }

    /**
     * Move a record to another area.
     *
     * @param int   $recordId      record
     * @param int   $targetAreaId  target area
     * @param array $mapping       source field => target field ('' = discard the content)
     * @param bool  $autoMap       map source fields not named to the matching target field of the same name (otherwise discard)
     * @param bool  $unlock        bypass the edit lock of another admin
     * @param bool  $simulate      only check, move nothing
     * @return array  record_id, simulated, mapping (used), dropped (source fields with content that is discarded), record
     */
    #[ApiMethod('record.move', '#record.api_move', write: true, level: ApiMethod::LEVEL_MOVE)]
    public function move(int $recordId, int $targetAreaId, array $mapping = [], bool $autoMap = true, bool $unlock = false, bool $simulate = false): array
    {
        $this->context->require();
        $record = $this->requireAction($recordId, 'move', $unlock);
        [$sourceFields, $targetFields] = $this->moveFieldSets((int)$record['area_id'], $targetAreaId);
        $given = array_map(fn($v) => is_scalar($v) ? (string)$v : '', $mapping);
        $unknown = array_diff(array_keys($given), array_keys($sourceFields));
        if ($unknown) throw new ApiException(ApiException::INVALID_PARAM, 'unknown source field "' . implode('", "', $unknown) . '"');
        $mapping = $autoMap
            ? array_replace($this->record->moveDefaultMapping($sourceFields, $targetFields), $given)
            : array_replace(array_fill_keys(array_keys($sourceFields), ''), $given);

        $dropped = [];
        foreach ($sourceFields as $name => $colDef) {
            if (($mapping[$name] ?? '') === '' && $this->hasValue($record, (string)$name, $colDef)) $dropped[] = (string)$name;
        }

        $this->cms->errorsReset();
        if (!$this->record->moveToArea($recordId, $targetAreaId, $mapping, $simulate)) {
            throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        }
        $result = $this->writeResult($recordId, $simulate);
        return ['record_id' => $recordId, 'simulated' => $simulate, 'mapping' => $mapping, 'dropped' => $dropped]
            + ['record' => $result['record']];
    }

    // ====================
    // record.delete / restore

    /**
     * Put a record in the trash (soft delete). Large subtrees run
     * in the background.
     *
     * @param int  $recordId    record
     * @param bool $withChilds  also delete descendants (tree); otherwise they move up one level
     * @param bool $unlock      bypass the edit lock of another admin
     * @return array  record_id, status (deleted | background)
     */
    #[ApiMethod('record.delete', '#record.api_delete', write: true, level: ApiMethod::LEVEL_DELETE)]
    public function delete(int $recordId, bool $withChilds = false, bool $unlock = false): array
    {
        $this->context->require();
        $this->requireAction($recordId, 'delete', $unlock);
        $this->cms->errorsReset();
        $status = $this->service->delete($recordId, $withChilds);
        if ($status === null) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return ['record_id' => $recordId, 'status' => $status];
    }

    /**
     * Restore a record from the trash - together with the descendants deleted with it.
     * As in the module Trash: only what the admin sees there.
     *
     * @param int $recordId  deleted record
     * @return array  record_id, status (restored | background)
     */
    #[ApiMethod('record.restore', '#record.api_restore', write: true, level: ApiMethod::LEVEL_CHANGE)]
    public function restore(int $recordId): array
    {
        $this->context->require();
        $this->cms->errorsReset();
        $status = $this->container->get(Trash::class)->restore('record', $recordId);
        if ($status === 'denied') throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('error_record_not_found'));
        // values taken in the meantime (slug, unique fields): refused, the
        // conflicts are in the messages - change the records that hold them, or
        // restore in the input mask (module Trash)
        if (in_array($status, ['failed', 'edit', 'conflicts'], true)) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return ['record_id' => $recordId, 'status' => $status];
    }

    // ====================
    // record.message / record.preview_url

    /**
     * Send an internal message about a record to an administrator
     * (module Messages; the record is linked in the message).
     *
     * @param int        $recordId  record
     * @param int|string $to        recipient: admin_id or name
     * @param string     $subject   subject
     * @param string     $body      text
     * @return array  message_id
     */
    #[ApiMethod('record.message', '#record.api_message', write: true, level: ApiMethod::LEVEL_CHANGE)]
    public function message(int $recordId, int|string $to, string $subject, string $body): array
    {
        $this->context->require();
        $this->loadReadable($recordId);
        $toId = is_int($to) || ctype_digit($to) ? (int)$to : (int)($this->container->get(Admin::class)->load(trim($to), 'name')['admin_id'] ?? 0);
        $this->cms->errorsReset();
        if ($toId < 1) throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('error_record_not_found'));
        $message = $this->container->get(Message::class);
        $data = $message->init();
        $data = array_replace($data, ['to_admin_id' => $toId, 'subject' => $subject, 'body' => $body, 'record_id' => $recordId]);
        $id = $message->save(['to_admin_id', 'subject', 'body', 'record_id'], $data);
        if (!$id) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return ['message_id' => (int)$id];
    }

    /**
     * Address of the preview of a record - also unpublished. Only if the
     * API works in the backend session of a signed-in admin (attach, e.g.
     * in the LLM chat): the preview is tied to this session and ends with it.
     *
     * With $template the record is shown through another template - e.g. a new one
     * before it becomes the default. The frontend only allows that if the template is
     * released for the area (override, template.access), already chosen on the record, or
     * the default of the area; otherwise the call names this instead of returning an
     * address that answers 404.
     *
     * @param int        $recordId  record
     * @param string     $language  language code (empty = language of the backend)
     * @param int|string $template  template_id or "[template area.]name" ('' / 0 = the template that applies anyway)
     * @return array  url, language, template ("area.name" or null), valid_until (ISO; null if the address requires the backend sign-in in the browser)
     */
    #[ApiMethod('record.preview_url', '#record.api_preview_url')]
    public function previewUrl(int $recordId, string $language = '', int|string $template = ''): array
    {
        $this->context->require();
        if (!$this->context->attached()) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        $data = $this->loadReadable($recordId);
        $instanceId = (int)$data['instance_id'];
        $languages = $this->contentLanguages($instanceId, $language);
        $code = (string)reset($languages);
        $templateRef = $this->previewTemplate($data, $template);
        $request = (string)$recordId . ($templateRef !== '' ? ',' . $templateRef : '');
        $url = $this->container->get(FrontendHandover::class)->previewUrl($instanceId, $request, $code);
        $validUntil = null;
        if ($url !== '') {
            $validUntil = $this->context->isoTime(gmdate('Y-m-d H:i:s', time() + FrontendHandover::PREVIEW_SECONDS));
        }
        else {
            // backend under a domain of the instance: the preview runs with the
            // session cookie of the browser (public/backend/preview.php)
            $url = rtrim((string)$this->config->get('paths.backend'), '/') . '/preview.php?instance=' . $instanceId
                . '&request=' . rawurlencode($request) . ($code !== '' ? '&lang=' . rawurlencode($code) : '');
        }
        return ['url' => $url, 'language' => $code ?: null, 'template' => $templateRef ?: null, 'valid_until' => $validUntil];
    }

    /**
     * Template for the preview of a record as "area.name" ('' = none given) - with the
     * checks of the frontend (Page, PERMISSION FOR URL TEMPLATES): live, readable, of
     * the instance of the record, not time-controlled, and allowed for the record.
     *
     * @throws ApiException  INVALID_PARAM with the reason
     */
    private function previewTemplate(array $data, int|string $template): string
    {
        if ($template === '' || $template === 0 || $template === '0') return '';
        $this->db->pushResult();
        try {
            if (is_int($template) || ctype_digit($template)) {
                $this->db->query("SELECT `t`.`template_id`, `t`.`area_id`, `t`.`instance_id`, `t`.`type`, `t`.`name`, `a`.`name` AS `area_name`"
                    . " FROM `template` `t` JOIN `area` `a` ON `a`.`area_id` = `t`.`area_id` AND `a`.`deleted` = 0"
                    . " WHERE `t`.`template_id` = ? AND `t`.`deleted` = 0", 'i', [(int)$template]);
            }
            else {
                [$areaName, $name] = str_contains($template, '.') ? explode('.', $template, 2) : ['', $template];
                $this->db->query("SELECT `t`.`template_id`, `t`.`area_id`, `t`.`instance_id`, `t`.`type`, `t`.`name`, `a`.`name` AS `area_name`"
                    . " FROM `template` `t` JOIN `area` `a` ON `a`.`area_id` = `t`.`area_id` AND `a`.`deleted` = 0"
                    . " WHERE `t`.`name` = ? AND `t`.`deleted` = 0" . ($areaName !== '' ? " AND `a`.`name` = ?" : ''),
                    $areaName !== '' ? 'ss' : 's', $areaName !== '' ? [$name, $areaName] : [$name]);
            }
            $rows = $this->db->fetchAll();
            if (count($rows) > 1) throw new ApiException(ApiException::INVALID_PARAM, "template \"{$template}\" is ambiguous - give the template_id or \"area.name\"");
            $row = $rows[0] ?? null;
            if ($row === null || !$this->access->templateRead((int)$row['area_id'])) {
                throw new ApiException(ApiException::INVALID_PARAM, "unknown template \"{$template}\" (template.list)");
            }
            $templateId = (int)$row['template_id'];
            if ((int)$row['instance_id'] !== (int)$data['instance_id']) {
                throw new ApiException(ApiException::INVALID_PARAM, 'the template belongs to another instance than the record');
            }
            if ((string)$row['type'] === 'scheduler') {
                throw new ApiException(ApiException::INVALID_PARAM, 'a time-controlled template (type scheduler) is never called via an address');
            }
            // allowed as in Page: chosen on the record, released (override) for the area,
            // or the default of the area with no template chosen on the record
            $chosen = (int)($data['template_id'] ?? 0);
            $allowed = $chosen === $templateId;
            if (!$allowed) {
                $this->db->query("SELECT 1 FROM `rel_area_template` WHERE `template_id` = ? AND `area_id` = ? AND `override` = 1",
                    'ii', [$templateId, (int)$data['area_id']]);
                $allowed = $this->db->num_rows > 0;
            }
            if (!$allowed && $chosen === 0) {
                $this->db->query("SELECT `default_template_id` FROM `area` WHERE `area_id` = ? AND `deleted` = 0", 'i', [(int)$data['area_id']]);
                $allowed = (int)($this->db->fetchNum()[0] ?? 0) === $templateId;
            }
            if (!$allowed) {
                throw new ApiException(ApiException::INVALID_PARAM, 'the frontend does not allow this template for the record - release it for area '
                    . (int)$data['area_id'] . ' with template.access (override = true) first');
            }
            return $row['area_name'] . '.' . $row['name'];
        }
        finally {
            $this->db->popResult();
        }
    }


    // ====================
    // record.image

    /**
     * An image of an upload field to look at - e.g. for a language model that suggests
     * alt texts or checks the motif. Refused for protected fields (ApiContext::isMasked():
     * encrypted or details.personal) - the check sits here in the core, so that no
     * tool can bypass it. Never the original: a fitting thumbnail of the field (the
     * largest with at most $size pixels on the long edge and at least 3/4 of the wanted
     * size), otherwise a rendering of the original - always re-encoded without metadata (no EXIF/GPS) into paths.tmp_dir.
     * The caller deletes the file (otherwise the cleanup of var/tmp does).
     *
     * @param int    $recordId  record
     * @param string $field     upload field (or one of its thumbnail fields)
     * @param string $language  language code of a multilingual file (empty = backend language)
     * @param int    $size      longest edge in pixels (100-1568)
     * @return array  path (temporary file), media_type, width, height, source (thumbnail field or "original")
     */
    #[ApiMethod('record.image', '#record.api_image')]
    public function image(int $recordId, string $field, string $language = '', int $size = 1568): array
    {
        $this->context->require();
        $data = $this->loadReadable($recordId);
        $schemaVirtual = $this->record->virtualSchema((int)$data['area_id'], false);
        $colDef = $schemaVirtual[$field] ?? null;
        if ($colDef === null || (string)($colDef['type'] ?? '') !== 'file') {
            throw new ApiException(ApiException::INVALID_PARAM, "\"{$field}\" is not an upload field of this record");
        }
        if ($this->context->isMasked($colDef)) {
            throw new ApiException(ApiException::PERSONAL_DATA, "the field \"{$field}\" contains personal data - its images are not shown");
        }
        $size = max(100, min(self::IMAGE_MAX_EDGE, $size));
        $languageId = (int)array_key_first($this->contentLanguages((int)$data['instance_id'], $language));

        // the upload field and its thumbnails
        $upload = (int)($colDef['parent_field_id'] ?? 0) > 0
            ? (array_values(array_filter($schemaVirtual, fn($def) => (int)($def['field_id'] ?? 0) === (int)$colDef['parent_field_id']))[0] ?? $colDef)
            : $colDef;
        $candidates = [];
        foreach ($schemaVirtual as $name => $def) {
            if ((string)($def['type'] ?? '') !== 'file') continue;
            $isThumb = (int)($def['parent_field_id'] ?? 0) === (int)($upload['field_id'] ?? -1);
            if (!$isThumb && $name !== ($upload['name'] ?? '')) continue;
            $file = $this->imageFile($data[$name] ?? null, $languageId);
            if ($file === null) continue;
            $candidates[] = ['name' => (string)$name, 'field_id' => (int)$def['field_id'], 'thumb' => $isThumb] + $file;
        }
        if (!$candidates) throw new ApiException(ApiException::NOT_FOUND, "the record has no file in \"{$field}\"");

        // the largest thumbnail that fits and is not much smaller than wanted (at least
        // 3/4 of $size resp. of the original) - otherwise the original (rendered)
        $original = array_values(array_filter($candidates, fn($c) => !$c['thumb']))[0] ?? null;
        $wanted = $original !== null && max($original['width'], $original['height']) > 0
            ? min($size, max($original['width'], $original['height'])) : $size;
        $fitting = array_filter($candidates, fn($c) => $c['thumb'] && in_array($c['mime_type'], self::GD_TYPES, true)
            && max($c['width'], $c['height']) <= $size && max($c['width'], $c['height']) >= (int)floor($wanted * 0.75));
        usort($fitting, fn($a, $b) => max($b['width'], $b['height']) <=> max($a['width'], $a['height']));
        $source = $fitting[0] ?? (array_values(array_filter($candidates, fn($c) => !$c['thumb']))[0] ?? $candidates[0]);
        $srcFile = rtrim((string)$this->config->get('paths.media_dir'), '/') . '/'
            . $this->cms->mediaPath($source['field_id'], (int)$data['record_id'], $source['file_language_id'], $source['extension'], (int)$data['instance_id']);
        if (!is_file($srcFile)) throw new ApiException(ApiException::NOT_FOUND, 'the image file is missing on the server');

        $tmpDir = (string)$this->config->get('paths.tmp_dir');
        if (!is_dir($tmpDir)) @mkdir($tmpDir, 0770, true);
        $dest = $tmpDir . '/api-image-' . bin2hex(random_bytes(8)) . '.jpg';
        $ok = in_array($source['mime_type'], self::GD_TYPES, true)
            ? $this->gdPreview($srcFile, $dest, $size)
            : $this->container->get(\Camindo\Core\Processors\Magick\Magick::class)->renderPreview($srcFile, $source['mime_type'], $source['extension'], $dest, $size);
        $info = $ok ? @getimagesize($dest) : false;
        if (!$info) {
            @unlink($dest);
            throw new ApiException(ApiException::VALIDATION, 'this file cannot be shown as an image (' . $source['mime_type'] . ')');
        }
        @chmod($dest, 0600);
        return ['path' => $dest, 'media_type' => 'image/jpeg', 'width' => (int)$info[0], 'height' => (int)$info[1],
            'source' => $source['thumb'] ? $source['name'] : 'original'];
    }

    // ====================
    // record.image_edit / record.thumbnail_crop

    /**
     * Edit the image of an upload field - as "Image editing" on the info page
     * (ImageEditService, the same code): rotate, midtones, section with target size,
     * always calculated from the kept original; the thumbnails are generated anew.
     * Refused for protected fields (personal_data) - only images the caller may look at
     * (record.image) may be edited. The record is locked for the time of the call
     * (like the edit form) and released right after. The trial run renders a small
     * preview of the result into paths.tmp_dir (preview_path; the caller deletes it).
     *
     * @param int    $recordId  record
     * @param string $field     upload field
     * @param string $language  language code of a multilingual file (empty = backend language)
     * @param int    $rotate    0 | 90 | 180 | 270 clockwise
     * @param int    $gamma     midtones -100 (darker) … 100 (brighter), 0 = unchanged
     * @param array  $crop      section {x, y, w, h} as fractions (0-1) of the rotated image; empty = whole image
     * @param int    $width     target width of the section in pixels (0 = as it is)
     * @param int    $height    target height of the section in pixels (0 = as it is; with width: exactly this format)
     * @param bool   $unlock    override another user's edit lock
     * @param bool   $simulate  only calculate size and preview, change nothing
     * @return array  edit (normalized), before (width, height, edit), after (width, height), preview_path (simulate) resp. version, size
     */
    #[ApiMethod('record.image_edit', '#record.api_image_edit', write: true, level: ApiMethod::LEVEL_CHANGE)]
    public function imageEdit(int $recordId, string $field, string $language = '', int $rotate = 0, int $gamma = 0, array $crop = [],
        int $width = 0, int $height = 0, bool $unlock = false, bool $simulate = false): array
    {
        $this->context->require();
        $target = $this->imageTarget($recordId, $field, $language, 'edit');
        $edit = Magick::normalizeEdit(['rotate' => $rotate, 'gamma' => $gamma, 'crop' => $crop ?: null, 'width' => $width, 'height' => $height]);
        $service = $this->container->get(ImageEditService::class);
        $size = $service->sourceSize($target);
        if ($size === null) throw new ApiException(ApiException::VALIDATION, $this->cms->snippet('record.error_image_edit_failed'));
        [$afterW, $afterH] = $service->resultSize(['width' => $size[0], 'height' => $size[1]], $edit);
        $result = [
            'edit'   => $edit,
            'before' => ['width' => (int)($target['row']['width'] ?? 0), 'height' => (int)($target['row']['height'] ?? 0), 'edit' => $target['edit']],
            'after'  => ['width' => $afterW, 'height' => $afterH],
        ];
        if ($simulate) {
            $file = $this->tmpImagePath();
            $preview = $service->render($target, $edit, $file, self::EDIT_PREVIEW_MAX);
            if ($preview === null) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
            return $result + ['simulated' => true, 'preview_path' => $file];
        }
        $lockId = $this->imageLock($service, $target, $unlock);
        try {
            $this->cms->errorsReset();
            if (!$service->saveEdit($target, $edit)) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
            if ($service->watermarkWarning() !== '') {
                $this->context->warn($this->context->plain(str_replace('{label}', $this->label($target['colDef'], $field), $this->cms->snippet($service->watermarkWarning()))));
            }
        }
        finally {
            $service->releaseLock($lockId, $recordId);
        }
        $row = $this->record->fileRow($recordId, (int)$target['fieldId'], $target['lang']) ?? [];
        return $result + ['simulated' => false, 'version' => (int)($row['version'] ?? 0), 'size' => (int)($row['size'] ?? 0)];
    }

    /**
     * Choose the section of a thumbnail ("Define section" on the info page) - only for
     * thumbnails of an ImageMagick converter with a target size. The box takes the
     * aspect ratio of the target size; the thumbnail is generated anew. Empty crop =
     * automatic again. Refused for protected fields (personal_data).
     *
     * @param int    $recordId  record
     * @param string $field     thumbnail field
     * @param string $language  language code of a multilingual file (empty = backend language)
     * @param array  $crop      section {x, y, w, h} as fractions (0-1) of the source image; empty = automatic
     * @param bool   $unlock    override another user's edit lock
     * @param bool   $simulate  only check, change nothing (preview_path: the section of the source)
     * @return array  crop (normalized), before (crop), target (width, height of the converter), preview_path (simulate)
     */
    #[ApiMethod('record.thumbnail_crop', '#record.api_thumbnail_crop', write: true, level: ApiMethod::LEVEL_CHANGE)]
    public function thumbnailCrop(int $recordId, string $field, string $language = '', array $crop = [], bool $unlock = false, bool $simulate = false): array
    {
        $this->context->require();
        $target = $this->imageTarget($recordId, $field, $language, 'crop');
        $service = $this->container->get(ImageEditService::class);
        $normalized = $crop ? Magick::normalizeCrop($crop) : null;
        $result = [
            'crop'   => $normalized,
            'before' => ['crop' => $service->storedCrop($target)],
            'target' => ['width' => (int)$target['crop']['width'], 'height' => (int)$target['crop']['height']],
        ];
        if ($simulate) {
            $file = $this->tmpImagePath();
            $preview = $service->render($target, Magick::normalizeEdit(['crop' => $normalized]), $file, self::EDIT_PREVIEW_MAX);
            if ($preview === null) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
            return $result + ['simulated' => true, 'preview_path' => $file];
        }
        $lockId = $this->imageLock($service, $target, $unlock);
        try {
            $this->cms->errorsReset();
            if (!$service->saveCrop($target, $normalized)) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        }
        finally {
            $service->releaseLock($lockId, $recordId);
        }
        return $result + ['simulated' => false];
    }

    /** Longest side of the preview of record.image_edit / record.thumbnail_crop (simulate) */
    private const EDIT_PREVIEW_MAX = 480;

    /**
     * The file of an image editing (ImageEditService::load()) with the checks of the API:
     * upload resp. thumbnail field, not protected, editing possible in this mode.
     *
     * @param string $mode  edit | crop
     */
    private function imageTarget(int $recordId, string $field, string $language, string $mode): array
    {
        $data = $this->loadReadable($recordId);
        $schemaVirtual = $this->record->virtualSchema((int)$data['area_id'], false);
        $colDef = $schemaVirtual[$field] ?? null;
        $isThumb = (string)($colDef['display_type'] ?? '') === 'thumbnail';
        if ($colDef === null || (string)($colDef['type'] ?? '') !== 'file' || $isThumb !== ($mode === 'crop')) {
            throw new ApiException(ApiException::INVALID_PARAM, $mode === 'edit'
                ? "\"{$field}\" is not an upload field of this record (sections of thumbnails: record.thumbnail_crop)"
                : "\"{$field}\" is not a thumbnail field of this record (image editing: record.image_edit)");
        }
        if ($this->context->isMasked($colDef)) {
            throw new ApiException(ApiException::PERSONAL_DATA, "the field \"{$field}\" contains personal data - its images are not edited via the API");
        }
        $lang = null;
        if ($this->cms->isMultilingualField($colDef)) {
            $lang = (int)array_key_first($this->contentLanguages((int)$data['instance_id'], $language));
            $row = $this->record->fileRow($recordId, (int)$colDef['field_id'], $lang);
            if ($row && $row['file_language_id'] !== null) $lang = (int)$row['file_language_id'];
        }
        $this->cms->errorsReset();
        $target = $this->container->get(ImageEditService::class)->load($recordId, (int)$colDef['field_id'], $lang, true);
        if ($target === null) {
            $denied = false;
            foreach ($this->cms->errors as $error) {
                if (in_array((string)($error['text'] ?? ''), [$this->cms->snippet('error_access_denied'), $this->cms->snippet('error_status_denied')], true)) $denied = true;
            }
            throw $this->context->exceptionFromCms($denied ? ApiException::ACCESS_DENIED : ApiException::VALIDATION);
        }
        if ($target['mode'] !== $mode) throw new ApiException(ApiException::VALIDATION, $this->cms->snippet('record.error_image_edit_unsupported'));
        return $target;
    }

    /**
     * Lock the record for the image editing (ImageEditService::lock()): someone else's
     * lock - LOCKED (unless $unlock), an edit form of the admin still open - OPEN_IN_BACKEND.
     */
    private function imageLock(ImageEditService $service, array $target, bool $unlock): int
    {
        if (!$unlock && ($lock = $service->lockConflict($target))) {
            throw new ApiException(ApiException::LOCKED, strip_tags(strtr($this->cms->snippet('record.alert_record_locked'), [
                '{admin_name}' => $this->plainTeaser('admin', (int)$lock['admin_id']),
                '{changed_at}' => (string)$this->context->isoTime(substr((string)$lock['changed_at'], 0, 19)),
            ])));
        }
        if ($service->ownMaskOpen($target)) {
            throw new ApiException(ApiException::OPEN_IN_BACKEND, $this->cms->snippet('record.error_image_edit_locked'));
        }
        $lockId = $service->lock($target);
        if ($lockId < 1) throw $this->context->exceptionFromCms(ApiException::LOCKED);
        return $lockId;
    }

    /** Temporary image under paths.tmp_dir (api-image-*.jpg) */
    private function tmpImagePath(): string
    {
        $tmpDir = (string)$this->config->get('paths.tmp_dir');
        if (!is_dir($tmpDir)) @mkdir($tmpDir, 0770, true);
        return $tmpDir . '/api-image-' . bin2hex(random_bytes(8)) . '.jpg';
    }

    /** Image types GD reads (re-encoded with GD; everything else via Magick) */
    private const GD_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Longest edge of record.image */
    public const IMAGE_MAX_EDGE = 1568;

    /**
     * File of an upload field in a language: mime_type, extension, width, height,
     * file_language_id (null = single-language) - null if there is none.
     */
    private function imageFile(mixed $value, int $languageId): ?array
    {
        if (!is_array($value) || $value === []) return null;
        if (!isset($value['extension']) && !isset($value['filename'])) {
            // multilingual: language_id => file (the file of the language or the first one)
            $value = $value[$languageId] ?? reset($value);
            if (!is_array($value)) return null;
        }
        if (!empty($value['deleted']) || (int)($value['size'] ?? 0) < 1 || (string)($value['extension'] ?? '') === '') return null;
        $fileLanguageId = $value['file_language_id'] ?? null;
        return [
            'mime_type'        => strtolower((string)($value['mime_type'] ?? '')),
            'extension'        => (string)$value['extension'],
            'width'            => (int)($value['width'] ?? 0),
            'height'           => (int)($value['height'] ?? 0),
            'file_language_id' => ($fileLanguageId === null || $fileLanguageId === '') ? null : (int)$fileLanguageId,
        ];
    }

    /** Re-encode with GD: at most $size on the long edge, white background, JPEG without metadata */
    private function gdPreview(string $srcFile, string $dest, int $size): bool
    {
        $image = @imagecreatefromstring((string)file_get_contents($srcFile));
        if ($image === false) return false;
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $size / max($width, $height));
        $w = max(1, (int)round($width * $scale));
        $h = max(1, (int)round($height * $scale));
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        return imagejpeg($out, $dest, 85);
    }

    // ====================
    // record.batch

    /**
     * Batch processing: change, move, delete (trash) or regenerate the thumbnails of many records of an area at once -
     * per record the same path as individually (RecordBatch). Requires the additional right "batch processing". The full text
     * is rebuilt by the scheduler task fulltext (scheduler.create).
     *
     * @param int    $areaId        area
     * @param string $mode          edit | move | delete | thumbnails
     * @param array  $ids           these records (scope, alternative to filter or all)
     * @param array  $filter        filter as record.search (scope)
     * @param array  $filterop      operators for filter
     * @param array  $filtermode    OR | AND per field
     * @param bool   $all           all records of the area (scope)
     * @param array  $data          edit: field => value (as record.update; no passwords, no unique fields)
     * @param array  $relations     edit: as record.update
     * @param array  $files         edit: as record.update
     * @param int    $parentId      edit: new parent record (tree; 0 = top level, -1 = unchanged) -
     *                              the records are appended at the end, in their current order
     * @param int    $previousId    edit: predecessor (position; 0 = at the start, -1 = unchanged) -
     *                              the records follow it in their current order (RecordBatch, TREE FIELDS)
     * @param int    $targetAreaId  move: target area
     * @param array  $mapping       move: source field => target field ('' = discard)
     * @param bool   $autoMap       move: map fields not named to matching target fields of the same name
     * @param bool   $simulate      only check, change nothing
     * @param string $background    auto (from the threshold) | yes | no
     * @return array  total, done, failed, errors (list of record_id, messages) - or background (token, pid)
     */
    #[ApiMethod('record.batch', '#record.api_batch', write: true, level: ApiMethod::LEVEL_MASS)]
    public function batch(int $areaId, string $mode, array $ids = [], array $filter = [], array $filterop = [], array $filtermode = [],
        bool $all = false, array $data = [], array $relations = [], array $files = [], int $parentId = -1, int $previousId = -1,
        int $targetAreaId = 0, array $mapping = [], bool $autoMap = true, bool $simulate = false, string $background = 'auto'): array
    {
        $this->context->require();
        $batch = $this->container->get(RecordBatch::class);
        if (!in_array($mode, RecordBatch::MODES, true)) throw new ApiException(ApiException::INVALID_PARAM, "invalid mode \"{$mode}\"");
        if (!in_array($background, ['auto', 'yes', 'no'], true)) throw new ApiException(ApiException::INVALID_PARAM, 'background must be auto, yes or no');
        if (!$this->access->moduleRight('Record', 'batch')) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        $areaData = $this->readableArea($areaId);

        // scope: exactly one of ids, filter, all
        $filterParams = $batch->filterParams(['filter' => $filter, 'filterop' => $filterop, 'filtermode' => $filtermode]);
        $scopes = (int)!empty($ids) + (int)$batch->hasFilter($filterParams) + (int)$all;
        if ($scopes !== 1) throw new ApiException(ApiException::INVALID_PARAM, 'give exactly one of ids, filter or all');
        $recordIds = !empty($ids)
            ? $this->system->sanitizeIds($ids, true)
            : $batch->collectIds($areaId, $all ? [] : $filterParams);

        $job = ['mode' => $mode, 'area_id' => $areaId, 'simulate' => $simulate];
        if ($mode === 'edit') {
            $input = $this->writeInput($areaId, (int)$areaData['instance_id'], $data, [], $relations, $files, $parentId, $previousId, 0);
            $allowed = $batch->batchFields($this->record->virtualSchema($areaId, false));
            $fields = array_values(array_unique(array_merge($input['fields'], array_keys($input['relations']), array_keys($input['files']))));
            foreach ($fields as $name) {
                $type = (string)($allowed[$name]['type'] ?? '');
                if (!isset($allowed[$name]) || $type === 'password' || ($allowed[$name]['display_type'] ?? '') === 'password') {
                    $this->removeDir($input['tmp_dir']);
                    throw new ApiException(ApiException::INVALID_PARAM, "field \"{$name}\" cannot be changed in a batch");
                }
            }
            if (!$fields) throw new ApiException(ApiException::INVALID_PARAM, $this->cms->snippet('record.error_batch_no_fields'));
            $job += ['fields' => $fields, 'data' => $input['data'], 'stored' => $input['stored'], 'relations' => $input['relations'],
                'files' => $input['files'], 'files_dir' => $input['tmp_dir'], 'prehashed' => []];
        }
        elseif ($mode === 'thumbnails' && !$batch->hasThumbnailFields($areaId)) {
            throw new ApiException(ApiException::INVALID_PARAM, $this->cms->snippet('record.error_batch_no_thumbnails'));
        }
        elseif ($mode === 'move') {
            [$sourceFields, $targetFields] = $this->moveFieldSets($areaId, $targetAreaId);
            $given = array_map(fn($v) => is_scalar($v) ? (string)$v : '', $mapping);
            $mapping = $autoMap
                ? array_replace($this->record->moveDefaultMapping($sourceFields, $targetFields), $given)
                : array_replace(array_fill_keys(array_keys($sourceFields), ''), $given);
            $this->cms->errorsReset();
            if ($this->record->moveMapping($sourceFields, $targetFields, $mapping) === null) {
                throw $this->context->exceptionFromCms(ApiException::VALIDATION);
            }
            $job += ['target_area_id' => $targetAreaId, 'mapping' => $mapping];
        }
        $job['ids'] = $recordIds;

        if ($background === 'yes' || ($background === 'auto' && $batch->needsBackground(count($recordIds)))) {
            $error = '';
            $started = $batch->start($job, $error);
            if ($started === null) {
                $batch->cleanupJob($job);
                throw new ApiException(ApiException::INTERNAL, $this->cms->snippet('record.error_batch_start') . ' ' . $error);
            }
            return ['total' => count($recordIds), 'background' => ['token' => (string)$started['token'], 'pid' => (int)$started['pid']]];
        }
        $result = $batch->run($job);
        $errors = [];
        foreach ($result['errors'] as $id => $entry) {
            $errors[] = ['record_id' => (int)$id ?: null, 'messages' => array_map(fn($m) => $this->context->plain((string)$m), (array)$entry['messages'])];
        }
        return ['total' => $result['total'], 'done' => $result['done'], 'failed' => $result['failed'], 'simulated' => $simulate, 'errors' => $errors];
    }

    // ====================
    // record.export

    /**
     * The selectable fields of an export (as in the export mask).
     *
     * @param int    $areaId  area
     * @param string $type    csv | docx
     * @param string $mode    docx: translate (multilingual fields) | proofread (all text fields)
     * @return array  list of key (for fields of record.export), label, type, multilingual, checked (preselection), sub (subfields: key, label, checked)
     */
    #[ApiMethod('record.export_fields', '#record.api_export_fields')]
    public function exportFields(int $areaId, string $type = 'csv', string $mode = 'translate'): array
    {
        $this->context->require();
        $this->readableArea($areaId);
        if (!in_array($type, ['csv', 'docx'], true)) throw new ApiException(ApiException::INVALID_PARAM, 'type must be csv or docx');
        $export = $this->container->get(RecordExport::class);
        if (!in_array($mode, RecordExport::DOCX_MODES, true)) throw new ApiException(ApiException::INVALID_PARAM, 'mode must be translate or proofread');
        $entries = match (true) {
            $type === 'csv' => $export->csvFields($areaId),
            $mode === 'proofread' => $export->proofreadFields($areaId),
            default => $export->docxFields($areaId),
        };
        $list = [];
        foreach ($entries as $key => $entry) {
            $sub = [];
            foreach ((array)($entry['sub'] ?? []) as $subKey => $subEntry) {
                $sub[] = ['key' => $key . '.' . $subKey, 'label' => $this->context->plain($this->cms->textOrSnippet((string)($subEntry['label'] ?? $subKey))),
                    'checked' => !empty($subEntry['checked'])];
            }
            $list[] = [
                'key'          => (string)$key,
                'label'        => $this->context->plain($this->cms->textOrSnippet((string)($entry['label'] ?? $key))),
                'type'         => (string)($entry['type'] ?? ''),
                'multilingual' => $type === 'docx' ? $this->cms->isMultilingualField($entry) : !empty($entry['multilingual']),
                // DOCX translation: in the mask all fields are preselected
                'checked'      => ($type === 'docx' && $mode !== 'proofread') || !empty($entry['checked']),
                'sub'          => $sub,
            ];
        }
        return $list;
    }

    /**
     * Export records of an area - as a zip under var/export (as the export
     * mask). XML only for superusers, CSV and DOCX with the additional right.
     *
     * @param int    $areaId      area
     * @param string $type        csv | docx | xml
     * @param array  $ids         these records (scope, alternative to filter)
     * @param array  $filter      filter as record.search (scope); without ids and filter: all
     * @param array  $filterop    operators for filter
     * @param array  $filtermode  OR | AND per field
     * @param array  $fields      csv/docx: field keys from record.export_fields (empty = preselection)
     * @param array  $languages   csv: language codes (empty = language of the backend); docx translate: [from, to];
     *                            docx proofread: the languages whose texts are exported (empty = all)
     * @param array  $options     csv: header, bom (bool), separator, enclosure, eol ('\r\n' | '\n'); xml: files (bool);
     *                            docx: mode (translate | proofread), split (bool, one record per file), thumbnail (name of a
     *                            thumbnail field whose image identifies each record; empty = none)
     * @param string $background  auto (from admin.export_background_threshold) | yes | no
     * @return array  zip, path, size, records, files, valid_until - or background (token, pid)
     */
    #[ApiMethod('record.export', '#record.api_export')]
    public function export(int $areaId, string $type = 'csv', array $ids = [], array $filter = [], array $filterop = [], array $filtermode = [],
        array $fields = [], array $languages = [], array $options = [], string $background = 'auto'): array
    {
        $this->context->require();
        if (!in_array($type, $this->service->transferTypes('export'), true)) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        if (!in_array($background, ['auto', 'yes', 'no'], true)) throw new ApiException(ApiException::INVALID_PARAM, 'background must be auto, yes or no');
        $areaData = $this->readableArea($areaId);
        $instanceId = (int)$areaData['instance_id'];
        $export = $this->container->get(RecordExport::class);
        $batch = $this->container->get(RecordBatch::class);

        [$sort, $order] = $export->exportSort($areaId);
        $filterParams = $batch->filterParams(['filter' => $filter, 'filterop' => $filterop, 'filtermode' => $filtermode]);
        $recordIds = $batch->collectIds($areaId, $filterParams, $sort, $order);
        if ($ids) {
            $wanted = $this->system->sanitizeIds($ids, true);
            $recordIds = array_values(array_filter($recordIds, fn($id) => in_array($id, $wanted, true)));
        }

        // Sprachen: Codes -> language_ids
        $languageIds = [];
        foreach ($languages as $code) {
            $languageId = $this->context->languageId((string)$code, $instanceId);
            if ($languageId === null) throw new ApiException(ApiException::INVALID_PARAM, "unknown language \"{$code}\"");
            $languageIds[] = $languageId;
        }
        if ($type === 'csv' && !$languageIds) $languageIds = [array_key_first($this->contentLanguages($instanceId, ''))];
        $docxMode = (string)($options['mode'] ?? 'translate');
        if ($type === 'docx' && $docxMode === 'proofread' && !$languageIds) $languageIds = array_keys($this->contentLanguages($instanceId, 'all'));
        elseif ($type === 'docx' && count($languageIds) !== 2) throw new ApiException(ApiException::INVALID_PARAM, 'docx needs languages [from, to]');

        // fields: without specification the preselection of the mask
        if ($type !== 'xml' && !$fields) {
            foreach ($this->exportFields($areaId, $type, $type === 'docx' ? $docxMode : 'translate') as $entry) {
                if ($entry['checked']) $fields[] = $entry['key'];
                foreach ($entry['sub'] as $sub) if ($sub['checked']) $fields[] = $sub['key'];
            }
        }

        $this->cms->errorsReset();
        $job = $export->job($type, $areaId, $recordIds, [
            'files'     => !empty($options['files']),
            'header'    => (bool)($options['header'] ?? true),
            'bom'       => !empty($options['bom']),
            'separator' => (string)($options['separator'] ?? ';'),
            'enclosure' => (string)($options['enclosure'] ?? '"'),
            'eol'       => (string)($options['eol'] ?? '\r\n'),
            'languages' => $languageIds,
            'fields'    => $fields,
            'from'      => (int)($languageIds[0] ?? 0),
            'to'        => (int)($languageIds[1] ?? 0),
            'split'     => !empty($options['split']),
            'thumbnail' => (string)($options['thumbnail'] ?? ''),
            'mode'      => $docxMode,
        ]);
        if ($job === null) throw $this->context->exceptionFromCms(ApiException::VALIDATION);

        if ($background === 'yes' || ($background === 'auto' && $export->needsBackground(count($job['ids'])))) {
            $error = '';
            $started = $export->start($job, $error);
            if ($started === null) throw new ApiException(ApiException::INTERNAL, $this->cms->snippet('record.error_batch_start') . ' ' . $error);
            return ['records' => count($job['ids']), 'background' => ['token' => (string)$started['token'], 'pid' => (int)$started['pid']]];
        }
        $result = $export->run($job);
        if (!empty($result['error'])) throw new ApiException(ApiException::VALIDATION, $this->context->plain((string)$result['error']));
        return [
            'zip'         => (string)$result['zip'],
            'path'        => rtrim((string)$this->config->get('paths.var_dir'), '/') . '/export/' . $result['zip'],
            'size'        => (int)$result['size'],
            'records'     => (int)$result['records'],
            'files'       => (int)$result['files'],
            'valid_until' => $this->context->isoTime($export->validUntil()),
        ];
    }

    /**
     * The existing export files (var/export), newest first.
     *
     * @return array  list of zip, path, size, created_at, valid_until
     */
    #[ApiMethod('record.exports', '#record.api_exports')]
    public function exports(): array
    {
        $this->context->require();
        if (!$this->service->transferTypes('export')) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        $export = $this->container->get(RecordExport::class);
        $dir = rtrim((string)$this->config->get('paths.var_dir'), '/') . '/export/';
        $list = [];
        foreach ($export->zipFiles() as $zip => $info) {
            $list[] = [
                'zip'         => (string)$zip,
                'path'        => $dir . $zip,
                'size'        => (int)$info['size'],
                'created_at'  => $this->context->isoTime(gmdate('Y-m-d H:i:s', (int)$info['time'])),
                'valid_until' => $this->context->isoTime($export->validUntil((int)$info['time'])),
            ];
        }
        return $list;
    }

    /** Readable content area - otherwise not_found or access_denied */
    private function readableArea(int $areaId): array
    {
        $areaData = $areaId > 0 ? $this->backend->areaData($areaId) : null;
        if (!$areaData || !\Camindo\Core\Modules\Area\Area::isContentType((string)$areaData['type'])) {
            throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('area.error_area_not_found'));
        }
        if (!$this->access->areaRead($areaId)) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        return $areaData;
    }

    // ====================
    // Eingaben

    /**
     * Check the inputs of a write method and bring them into the form of RecordService
     * bringen: Felder, Werte im Datenbankformat ($stored), Sprachen als language_id
     * (only with write right), links, files (Base64 as a file under var/tmp).
     * Collect individual errors, then VALIDATION.
     *
     * @return array  fields, data, stored, relations, files, tmp_dir
     */
    private function writeInput(int $areaId, int $instanceId, array $data, array $fields, array $relations, array $files,
        int $parentId, int $previousId, int $ownerId): array
    {
        $this->cms->errorsReset();
        $schemaVirtual = $this->record->virtualSchema($areaId, false);
        $languages = $this->instanceCache->languages($instanceId);
        $primaryId = (int)array_key_first($languages);
        $fields = $fields ? array_values(array_filter($fields, 'is_string')) : array_map('strval', array_keys($data));

        $out = ['fields' => [], 'data' => [], 'stored' => [], 'relations' => [], 'files' => [], 'tmp_dir' => ''];
        foreach ($fields as $name) {
            if (!array_key_exists($name, $data)) {
                $this->cms->error($this->cms->snippet('error_value_mandatory'), $name);
                continue;
            }
            $colDef = $schemaVirtual[$name] ?? null;
            $type = (string)($colDef['type'] ?? '');
            if ($colDef === null || in_array($name, ['parent_id', 'position', 'previous_id'], true)
                || in_array($type, $this->cms->relationTypes, true) || $type === 'file') {
                // links, files and tree have their own parameters
                $this->cms->error(strtr($this->cms->snippet('error_field_unknown_type'), ['{name}' => $name]), $name);
                continue;
            }
            $label = $this->label($colDef, $name);
            $isMultilingual = $this->cms->isMultilingualField($colDef);
            if ($this->maskedField($colDef) && $this->onlyPlaceholder($data[$name])) {
                // the masked value sent back: stays as it is
                $placeholder = $this->context->placeholder($colDef);
                $this->context->warn("{$name}: \"{$placeholder}\" left unchanged - "
                    . ($placeholder === ApiContext::ENCRYPTED_PLACEHOLDER ? 'encrypted values' : 'personal data') . ' are hidden here');
                continue;
            }
            $values = $this->byLanguage($data[$name], $isMultilingual && !($type === 'json' && array_is_list((array)$data[$name])), $instanceId, $primaryId, $name, $label);
            if ($values === null) continue;
            $stored = false;
            $converted = [];
            foreach ($values as $languageId => $value) {
                $errName = $isMultilingual ? $name . '.' . $languageId : $name;
                try {
                    [$converted[$languageId], $isStored] = $this->values->input($value, $colDef);
                    $stored = $stored || $isStored;
                }
                catch (\InvalidArgumentException $e) {
                    $this->cms->error($e->getMessage(), $errName, $label);
                }
            }
            $out['fields'][] = $name;
            $out['data'][$name] = $isMultilingual ? $converted : reset($converted);
            if ($stored) $out['stored'][] = $name;
        }

        // tree and position
        if ($parentId >= 0) {
            if (!isset($schemaVirtual['parent_id'])) $this->cms->error(strtr($this->cms->snippet('error_field_unknown_type'), ['{name}' => 'parent_id']), 'parent_id');
            else { $out['fields'][] = 'parent_id'; $out['data']['parent_id'] = $parentId; }
        }
        if ($previousId >= 0) {
            if (!isset($schemaVirtual['position'])) $this->cms->error(strtr($this->cms->snippet('error_field_unknown_type'), ['{name}' => 'previous_id']), 'previous_id');
            else { $out['fields'][] = 'position'; $out['data']['previous_id'] = $previousId; }
        }
        if ($ownerId > 0) {
            if (!$this->access->areaSetOwner($areaId)) {
                throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
            }
            $out['fields'][] = 'owner_id';
            $out['data']['owner_id'] = $ownerId;
        }

        // links
        foreach ($relations as $name => $ops) {
            $colDef = $schemaVirtual[$name] ?? null;
            if ($colDef === null || !in_array((string)$colDef['type'], $this->cms->relationTypes, true) || !is_array($ops)
                || (!array_is_list($ops) && array_diff(array_keys($ops), ['set', 'add', 'remove', 'order']))) {
                $this->cms->error(strtr($this->cms->snippet('error_field_unknown_type'), ['{name}' => (string)$name]), (string)$name);
                continue;
            }
            $out['relations'][(string)$name] = $ops;
        }

        // files
        foreach ($files as $name => $spec) {
            $colDef = $schemaVirtual[$name] ?? null;
            if ($colDef === null || (string)$colDef['type'] !== 'file' || (int)($colDef['parent_field_id'] ?? 0) > 0) {
                $this->cms->error(strtr($this->cms->snippet('error_field_unknown_type'), ['{name}' => (string)$name]), (string)$name);
                continue;
            }
            $label = $this->label($colDef, (string)$name);
            $isMultilingual = $this->cms->isMultilingualField($colDef);
            $isSpec = $spec === null || (is_array($spec) && array_intersect(array_keys($spec), ['serverfile', 'content', 'tmpfile']));
            $specs = $this->byLanguage($isSpec ? [$spec] : $spec, $isMultilingual && !$isSpec, $instanceId, $primaryId, (string)$name, $label, singleIsList: $isSpec);
            if ($specs === null) continue;
            $entries = [];
            foreach ($specs as $languageId => $one) {
                $langKey = $isMultilingual ? (string)$languageId : '';
                $entries[$langKey] = $this->fileInput($one, (string)$name, $label, $out['tmp_dir']);
            }
            $out['files'][(string)$name] = $entries;
        }

        if ($this->cms->hasErrors) {
            $this->removeDir($out['tmp_dir']);
            throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        }
        return $out;
    }

    /**
     * Value per language: {code: value} for multilingual fields (a single value applies to
     * the primary language), otherwise the value itself - only languages with write right.
     *
     * @return array|null  language_id => value (single-language: [0 => value]); null on errors
     */
    private function byLanguage(mixed $value, bool $isMultilingual, int $instanceId, int $primaryId, string $name, string $label, bool $singleIsList = false): ?array
    {
        if (!$isMultilingual) return [0 => $singleIsList ? reset($value) : $value];
        if (!is_array($value) || array_is_list($value)) $value = [$primaryId => $singleIsList ? reset($value) : $value];
        $result = [];
        foreach ($value as $code => $one) {
            $languageId = $this->context->languageId((string)$code, $instanceId);
            if ($languageId === null) {
                $this->cms->error("unknown language \"{$code}\"", $name, $label);
                return null;
            }
            if (!$this->access->languageWrite($languageId)) {
                $this->cms->error($this->cms->snippet('error_access_denied'), $name . '.' . $languageId, $label);
                return null;
            }
            $result[$languageId] = $one;
        }
        return $result;
    }

    /**
     * A file specification for RecordService: serverfile stays, tmpfile becomes
     * importfile (only under paths.tmp_dir), content (Base64) ends up as a file in
     * its own directory under paths.tmp_dir; null = remove.
     */
    private function fileInput(mixed $spec, string $name, string $label, string &$tmpDir): ?array
    {
        if ($spec === null) return null;
        if (!is_array($spec)) {
            $this->cms->error($this->cms->snippet('error_invalid_format'), $name, $label);
            return null;
        }
        if (isset($spec['serverfile']) && is_string($spec['serverfile'])) {
            return ['serverfile' => $spec['serverfile']];
        }
        if (isset($spec['tmpfile']) && is_string($spec['tmpfile'])) {
            $filename = is_string($spec['filename'] ?? null) ? $spec['filename'] : basename($spec['tmpfile']);
            return ['importfile' => $spec['tmpfile'], 'filename' => $filename];
        }
        if (isset($spec['content']) && is_string($spec['content'])) {
            $max = (int)($this->config->get('api.base64_max_bytes') ?? 0);
            $content = base64_decode($spec['content'], true);
            if ($content === false || $content === '') {
                $this->cms->error($this->cms->snippet('error_invalid_format'), $name, $label);
                return null;
            }
            if ($max > 0 && strlen($content) > $max) {
                $this->cms->error($this->cms->snippet('error_file_upload'), $name, $label);
                return null;
            }
            $filename = basename(str_replace('\\', '/', (string)($spec['filename'] ?? '')));
            if ($filename === '' || $filename === '.' || $filename === '..') $filename = 'file';
            if ($tmpDir === '') {
                $base = (string)$this->config->get('paths.tmp_dir');
                $dirName = 'api-files-' . $this->crypt->randomKey(16);
                if (!$this->system->createDir($base, $dirName)) throw new \RuntimeException("cannot create {$base}/{$dirName}");
                $tmpDir = $base . '/' . $dirName;
            }
            $path = $tmpDir . '/' . count((array)glob($tmpDir . '/*')) . '-' . $filename;
            if (file_put_contents($path, $content) === false) throw new \RuntimeException("cannot write {$path}");
            return ['importfile' => $path, 'filename' => $filename];
        }
        $this->cms->error($this->cms->snippet('error_invalid_format'), $name, $label);
        return null;
    }

    /** Remove a directory under paths.tmp_dir including its contents */
    private function removeDir(string $dir): void
    {
        $base = realpath((string)$this->config->get('paths.tmp_dir'));
        $real = $dir !== '' ? realpath($dir) : false;
        if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) return;
        foreach (glob($real . '/*') ?: [] as $file) @unlink($file);
        @rmdir($real);
    }

    /**
     * Before a change: must be allowed to read, must be allowed the action, not locked by another
     * admin (except $unlock), not open in one's own mask.
     */
    private function requireAction(int $recordId, string $action, bool $unlock = false, bool $checkLocks = true): array
    {
        $data = $this->loadReadable($recordId);
        $this->cms->errorsReset();
        if (!$this->service->loadForAction($recordId, $action)) {
            throw $this->context->exceptionFromCms(ApiException::ACCESS_DENIED);
        }
        if ($checkLocks) {
            if (!$unlock && ($lock = $this->service->lockInfo($data))) {
                throw new ApiException(ApiException::LOCKED, $this->service->lockMessage($lock));
            }
            if ($open = $this->service->ownOpenCopy($recordId)) {
                throw new ApiException(ApiException::OPEN_IN_BACKEND, $this->service->openCopyMessage($open));
            }
        }
        return $data;
    }

    /** Response of a write method */
    private function writeResult(int $recordId, bool $simulate): array
    {
        $record = null;
        if ($recordId > 0 && ($data = $this->record->load($recordId))) $record = $this->head($data);
        $this->cms->errorsReset();
        return ['record_id' => $recordId, 'simulated' => $simulate, 'record' => $record];
    }

    /**
     * Fields for the move: [moveFields() source, moveFields() target] - the
     * target area must be a different, readable content area.
     */
    private function moveFieldSets(int $sourceAreaId, int $targetAreaId): array
    {
        $target = $targetAreaId > 0 ? $this->backend->areaData($targetAreaId) : null;
        if (!$target || !\Camindo\Core\Modules\Area\Area::isContentType((string)$target['type'])) {
            throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('area.error_area_not_found'));
        }
        if ($targetAreaId === $sourceAreaId) {
            throw new ApiException(ApiException::INVALID_PARAM, $this->cms->snippet('record.error_move_same_area'));
        }
        if (!$this->access->areaRead($targetAreaId)) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        return [
            $this->record->moveFields($this->record->virtualSchema($sourceAreaId, false)),
            $this->record->moveFields($this->record->virtualSchema($targetAreaId, false)),
        ];
    }

    /** Does the record have content in this field? (links: at least one) */
    private function hasValue(array $data, string $name, array $colDef): bool
    {
        $type = (string)($colDef['type'] ?? '');
        if (in_array($type, $this->cms->relationTypes, true)) {
            return $this->backend->relatedPage((int)$data['record_id'], $colDef, 0, 1)[1] > 0;
        }
        if ($this->cms->isMultilingualField($colDef)) {
            foreach ($this->instanceCache->languageIds((int)$data['instance_id']) as $languageId) {
                $cache = $this->cms->loadRecordCache((int)$data['record_id'], $languageId);
                $entry = $cache[$name] ?? null;
                if ($entry !== null && ($entry[1] ?? '') !== '' && ($entry[1] ?? null) !== [] && empty($entry[2])) return true;
            }
            return false;
        }
        $value = $data[$name] ?? null;
        return !($value === null || $value === '' || $value === []);
    }

    // ====================
    // Felder

    /**
     * A field for record.info / record.field_value.
     *
     * @param array $languages  language_id => code (contentLanguages())
     * @param array $caches     language_id => content cache
     * @return array|null       null: do not show the field (target area not readable)
     */
    private function fieldEntry(array $data, string $name, array $colDef, array $languages, array $caches, int $truncate): ?array
    {
        $type = (string)($colDef['type'] ?? '');
        $recordId = (int)$data['record_id'];
        $isMultilingual = $this->cms->isMultilingualField($colDef);
        $entry = ['label' => $this->label($colDef, $name), 'type' => $type, 'multilingual' => $isMultilingual];

        // links: the first RELATED_MAX, total count
        if (in_array($type, $this->cms->relationTypes, true)) {
            if (!$this->record->relationTargetReadable($colDef)) return null;
            [$ids, $total] = $this->backend->relatedPage($recordId, $colDef, 0, self::RELATED_MAX);
            $entry['value'] = array_map(fn($id) => $this->recordRef($id), $ids);
            $entry['total'] = $total;
            $entry['more'] = $total > count($ids);
            return $entry;
        }
        if ($name === 'parent_id') {
            $entry['value'] = $this->recordRef((int)($data['parent_id'] ?? 0));
            return $entry;
        }
        if ($name === 'position') {
            $entry['type'] = 'previous';
            $entry['value'] = $this->recordRef((int)$this->presenter->previousId($data, $this->record->isTreeArea((int)$data['area_id'])));
            return $entry;
        }

        if ($type === 'fulltext' && $this->context->maskedFields((int)$data['area_id'])) {
            // the full text quotes its source fields - with a protected field among
            // them nothing of it goes out
            $entry['value'] = $this->context->maskedValue($this->values->output($data[$name] ?? null, $colDef), ApiContext::PERSONAL_PLACEHOLDER);
            return $entry;
        }

        if ($isMultilingual && $caches) {
            $values = [];
            $fallback = [];
            foreach ($languages as $languageId => $code) {
                [$value, $isFallback] = $this->values->fromCache($caches[$languageId][$name] ?? null, $colDef);
                $values[$code] = $this->values->output($value, $colDef);
                if ($isFallback) $fallback[] = $code;
            }
            if (count($languages) > 1) {
                $entry['value'] = $values;
                $entry['fallback'] = $fallback;
            }
            else {
                $entry['value'] = reset($values);
                $entry['fallback'] = !empty($fallback);
            }
        }
        else {
            $entry['value'] = $this->values->output($data[$name] ?? null, $colDef);
        }

        // truncate long texts
        if ($truncate > 0 && in_array($type, self::TEXT_TYPES, true)) {
            $cut = false;
            $shorten = function ($text) use ($truncate, &$cut) {
                if (!is_string($text) || mb_strlen($text) <= $truncate) return $text;
                $cut = true;
                return mb_substr($text, 0, $truncate) . '…';
            };
            $entry['value'] = is_array($entry['value']) ? array_map($shorten, $entry['value']) : $shorten($entry['value']);
            if ($cut) $entry['truncated'] = true;
        }
        return $entry;
    }

    /**
     * The input fields of an embedded content ('link'), untruncated.
     */
    private function embeddedFields(array $data, array $languages): array
    {
        $schemaVirtual = $this->record->virtualSchema((int)$data['area_id'], false);
        $caches = $this->caches((int)$data['record_id'], $languages);
        $fields = [];
        foreach ($schemaVirtual as $name => $colDef) {
            if ((int)($colDef['visibility_input'] ?? 0) !== 1) continue;
            if ((string)($colDef['type'] ?? '') === 'fulltext') continue;
            $entry = $this->fieldEntry($data, $name, $colDef, $languages, $caches, 0);
            if ($entry !== null) $fields[$name] = $entry;
        }
        return $fields;
    }

    /**
     * Languages of the contents: language_id => code, only readable ones.
     *
     * @param string $language  code, 'all' or '' (language of the backend)
     */
    private function contentLanguages(int $instanceId, string $language): array
    {
        $all = [];
        foreach ($this->instanceCache->languages($instanceId) as $languageId => $row) {
            if ($this->access->languageRead((int)$languageId)) $all[(int)$languageId] = (string)$row['code'];
        }
        if ($language === 'all') return $all;
        if (trim($language) === '') {
            $languageId = $this->cms->recordLanguageId($instanceId);
            if (isset($all[$languageId])) return [$languageId => $all[$languageId]];
            return $all ? [array_key_first($all) => reset($all)] : [];
        }
        $languageId = $this->context->languageId($language, $instanceId);
        if ($languageId === null) throw new ApiException(ApiException::INVALID_PARAM, "unknown language \"{$language}\"");
        if (!isset($all[$languageId])) throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        return [$languageId => $all[$languageId]];
    }

    /**
     * Content caches (`record_cache`) of the languages - only for multilingual instances
     * (otherwise Record::load() supplies everything).
     */
    private function caches(int $recordId, array $languages): array
    {
        $caches = [];
        foreach (array_keys($languages) as $languageId) {
            $cache = $this->cms->loadRecordCache($recordId, (int)$languageId);
            if ($cache !== null) $caches[(int)$languageId] = $cache;
        }
        return $caches;
    }

    // ====================
    // Head, meta fields, history

    /**
     * Head data of a record (in every response of record.info).
     */
    private function head(array $data): array
    {
        $recordId = (int)$data['record_id'];
        $areaId = (int)$data['area_id'];
        $ownerId = isset($data['owner_id']) ? (int)$data['owner_id'] : null;
        $lock = $this->service->lockInfo($data);
        $open = $this->service->ownOpenCopy($recordId);
        // change: the current status must also be settable (Access::recordWrite())
        $areaWrite = $this->access->areaWrite($areaId, $ownerId);
        $write = $this->access->recordWrite($areaId, $ownerId, (int)($data['status_id'] ?? 0));
        $delete = $this->access->areaDelete($areaId, $ownerId);
        $targetsReadable = $this->record->relationTargetsReadable($areaId);

        $languages = [];
        foreach ($this->instanceCache->languages((int)$data['instance_id']) as $languageId => $row) {
            if (!$this->access->languageRead((int)$languageId)) continue;
            $languages[] = ['code' => (string)$row['code'], 'write' => $this->access->languageWrite((int)$languageId)];
        }

        return [
            'record_id'       => $recordId,
            'label'           => $this->recordLabel($recordId, $areaId),
            'area'            => $this->areaRef($areaId),
            'instance_id'     => (int)$data['instance_id'],
            'status'          => ['status_id' => (int)$data['status_id'], 'label' => $this->plainTeaser('status', (int)$data['status_id'])],
            'needs_review'    => !empty($data['needs_review']),
            'created_at'      => $this->values->output($data['created_at'] ?? null, ['type' => 'timestampl']),
            'created_by'      => $this->adminRef((int)($data['created_by'] ?? 0)),
            'changed_at'      => $this->values->output($data['changed_at'] ?? null, ['type' => 'timestampl']),
            'changed_by'      => $this->adminRef((int)($data['changed_by'] ?? 0)),
            'owner'           => $this->adminRef((int)($ownerId ?? 0)),
            'lock'            => $lock ? ['admin' => $this->adminRef($lock['admin_id']), 'since' => $this->context->isoTime(substr($lock['changed_at'], 0, 19))] : null,
            'open_in_backend' => $open ? ['since' => $this->context->isoTime(substr($open['changed_at'], 0, 19))] : null,
            'can'             => [
                'write'  => $write,
                'delete' => $delete,
                'copy'   => $this->access->areaCreate($areaId) && $targetsReadable,
                'move'   => $areaWrite && $delete && $targetsReadable,
            ],
            'languages'       => $languages,
        ];
    }

    /**
     * Tab meta: the fixed columns of `record` (tree fields only in the tree).
     */
    private function meta(array $data): array
    {
        $recordId = (int)$data['record_id'];
        $isTree = $this->record->isTreeArea((int)$data['area_id']);
        $meta = [
            'record_id'   => $recordId,
            'area_id'     => (int)$data['area_id'],
            'instance_id' => (int)$data['instance_id'],
            'status'      => ['status_id' => (int)$data['status_id'], 'label' => $this->plainTeaser('status', (int)$data['status_id'])],
            'template'    => (int)($data['template_id'] ?? 0) > 0
                ? ['template_id' => (int)$data['template_id'], 'label' => $this->plainTeaser('template', (int)$data['template_id'])]
                : null,
            'online_at'   => $this->values->output($data['online_at'] ?? null, ['type' => 'timestampl']),
            'offline_at'  => $this->values->output($data['offline_at'] ?? null, ['type' => 'timestampl']),
            'created_at'  => $this->values->output($data['created_at'] ?? null, ['type' => 'timestampl']),
            'created_by'  => $this->adminRef((int)($data['created_by'] ?? 0)),
            'changed_at'  => $this->values->output($data['changed_at'] ?? null, ['type' => 'timestampl']),
            'changed_by'  => $this->adminRef((int)($data['changed_by'] ?? 0)),
            'owner'       => $this->adminRef((int)($data['owner_id'] ?? 0)),
            'user_id'     => (int)($data['user_id'] ?? 0) ?: null,
            'needs_review'=> !empty($data['needs_review']),
        ];
        if ($isTree) {
            $meta['parent'] = $this->recordRef((int)($data['parent_id'] ?? 0));
            $meta['previous'] = $this->recordRef((int)$this->presenter->previousId($data, true));
            $meta['depth'] = (int)($data['depth'] ?? 0);
        }

        // "Used by": records that point here via any link field
        // (only in readable areas - Cms::select() restricts in any case)
        $this->db->pushResult();
        $this->cms->select(['relation' => 'any', 'dest_id' => $recordId, 'count' => 'true', 'result' => 'false',
            'sql' => substr($this->backend->areaAccessSql(false, '`record`.`area_id`'), 5) ?: '']);
        $meta['used_by'] = (int)$this->db->num_rows_unlimited;
        $this->db->popResult();
        $this->cms->errorsReset();
        return $meta;
    }

    /**
     * Tab history: the last entries from the audit log with the changes per
     * field (AuditDiff::plainChanges()). The IP address only for superusers. Older
     * entries and the whole history (also of deleted records) are supplied by
     * audit.history.
     */
    private function history(int $recordId, int $truncate, int $areaId): array
    {
        $mask = $this->context->auditMask('record', $areaId);
        $rows = $this->auditLog->historyPage('record', $recordId, self::HISTORY_MAX + 1, 0, false);
        $superuser = $this->access->isSuperuser();
        $entries = [];
        foreach (array_slice($rows, 0, self::HISTORY_MAX) as $row) {
            $entry = [
                'audit_id' => (int)$row['audit_id'],
                'time'     => $this->context->isoTime(substr((string)$row['created_at'], 0, 19)),
                'action'   => (string)$row['action'],
                'actor'    => $this->auditDiff->actorLabel($row),
                'origin'   => (string)$row['origin'],
                'changes'  => $this->auditDiff->plainChanges((array)($row['changes'] ?? []), $truncate, $this->context->masksProtected(), $mask),
            ];
            if ($superuser && !$this->context->masksProtected()) $entry['ip'] = (string)$row['ip'];
            $entries[] = $entry;
        }
        $more = count($rows) > self::HISTORY_MAX;
        return ['entries' => $entries, 'more' => $more] + ($more ? ['older' => 'audit.history (skip ' . self::HISTORY_MAX . ')'] : []);
    }

    // ====================
    // Hilfen

    /**
     * Load a record with read right - otherwise not_found or access_denied.
     */
    private function loadReadable(int $recordId): array
    {
        $this->cms->errorsReset();
        $data = $this->service->loadForAction($recordId, 'read');
        if ($data !== null) return $data;
        $denied = false;
        foreach ($this->cms->errors as $error) {
            if ((string)($error['text'] ?? '') === $this->cms->snippet('error_access_denied')) $denied = true;
        }
        throw $this->context->exceptionFromCms($denied ? ApiException::ACCESS_DENIED : ApiException::NOT_FOUND);
    }

    private function label(array $colDef, string $name): string
    {
        return $this->context->plain($this->cms->textOrSnippet((string)($colDef['label'] ?? $name)));
    }

    /** Teaser as text without link and symbol (status 0 is a valid status) */
    private function plainTeaser(string $type, int $id): string
    {
        if ($id < 1 && $type !== 'status') return '';
        return $this->context->plain($this->backend->teaser($type, $id, linked: false, icon: false));
    }

    private function recordRef(int $recordId): ?array
    {
        return $recordId > 0 ? ['record_id' => $recordId, 'label' => $this->recordLabel($recordId)] : null;
    }

    /**
     * Label of a record as text: the teaser = default field (Backend::teaser()) -
     * masked if it is protected (ApiContext::maskProtected(): encrypted or personal).
     *
     * @param int $areaId  area of the record, if known (0 = look it up)
     */
    private function recordLabel(int $recordId, int $areaId = 0): string
    {
        $label = $this->plainTeaser('record', $recordId);
        if ($label === '' || !$this->context->masksProtected()) return $label;
        if ($areaId < 1) {
            $this->db->pushResult();
            try {
                $this->db->query("SELECT `area_id` FROM `record` WHERE `record_id` = ?", 'i', [$recordId]);
                $areaId = (int)($this->db->fetchNum()[0] ?? 0);
            }
            finally {
                $this->db->popResult();
            }
        }
        if ($areaId < 1) return $label;
        $defaultField = $this->backend->getDefaultField($areaId);
        return $this->maskedField($defaultField) ? $this->context->placeholder($defaultField) : $label;
    }

    /** A placeholder of a masked value (also per language) and nothing else */
    private function onlyPlaceholder(mixed $value): bool
    {
        if (is_array($value)) {
            $values = array_filter($value, fn($item) => $item !== null && $item !== '');
            return $values && count(array_filter($values, fn($item) => $this->context->isPlaceholder($item))) === count($values);
        }
        return $this->context->isPlaceholder($value);
    }

    /** Is the field protected and the output masked (ApiContext::isMasked())? */
    private function maskedField(array $colDef): bool
    {
        return $colDef !== [] && $this->context->isMasked($colDef);
    }

    /** Masked value of a list cell as text: empty stays empty, otherwise the placeholder */
    private function maskedText(array $colDef, mixed $value): string
    {
        $empty = $value === null || $value === '' || $value === [] || ((string)($colDef['type'] ?? '') === 'file' && $this->values->file($value) === null);
        return $empty ? '' : $this->context->placeholder($colDef);
    }

    private function adminRef(int $adminId): ?array
    {
        return $adminId > 0 ? ['admin_id' => $adminId, 'name' => $this->plainTeaser('admin', $adminId)] : null;
    }

    private function areaRef(int $areaId): array
    {
        $areaData = $this->backend->areaData($areaId) ?? [];
        return [
            'area_id' => $areaId,
            'name'    => (string)($areaData['name'] ?? ''),
            'label'   => $this->context->plain($this->cms->textOrSnippet((string)($areaData['label'] ?? ''))),
        ];
    }
}
