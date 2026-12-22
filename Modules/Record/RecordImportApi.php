<?php
/**
 * API methods of the import - a layer over RecordImport, the same steps as the
 * mask (RecordBackendImport): provide the file, look at it, import. The import
 * logic is not duplicated: prepare(), analyze*(), analyze() and run() / start()
 * work exactly as in the backend.
 *
 *     record.import_prepare   file into an import directory (token) - from a handover
 *                             (RecordImport::handover(), e.g. a file attached in the
 *                             chat of the module Ai) or from var/upload (serverfile)
 *     record.import_analyze   columns with suggested target fields and number of rows (CSV),
 *                             header and areas (XML), tables (DOCX) - WITHOUT example values
 *     record.import_sample    CSV: sample rows AFTER the mapping (at most SAMPLE_MAX)
 *     record.import           import into one area - simulate: what would be inserted,
 *                             updated, skipped (RecordImport::analyze()); large imports in
 *                             the background (token for system.process)
 *     record.import_global    XML with structures (areas, fields, templates) - superusers,
 *                             severity LEVEL_ADMIN
 *
 * RIGHTS as in the mask: an allowed format (RecordService::transferTypes('import')),
 * in the area the right to create; target columns only in writable languages; global
 * XML only for superusers. Changes to individual records are checked per record by
 * Record::save().
 *
 * PROTECTED VALUES (ApiContext::maskProtected())
 * --------------------
 * The sample shows the value of a column only if it goes into a field that is not
 * protected: columns with an encrypted or personal target field come as the
 * placeholder, columns WITHOUT target field as "[not imported]" - what is not imported,
 * the caller does not need to see (it may be a date of birth). Labels of records whose
 * default field is protected are masked; in messages of the import the values of
 * masked columns (CSV) are replaced by the placeholder, as are messages about
 * protected fields (they may quote the value).
 *
 * The analysis checks no field values - whether a record passes the input check is only
 * known at import (see RecordImport, ANALYSIS).
 *
 * @see RecordImport
 * @see RecordBackendImport  the masks
 */
namespace Camindo\Core\Modules\Record;

use Camindo\Core\Access;
use Camindo\Core\Cms;
use Camindo\Core\Config;
use Camindo\Core\Database;
use Camindo\Core\InstanceCache;
use Camindo\Core\Api\ApiContext;
use Camindo\Core\Api\ApiException;
use Camindo\Core\Api\ApiMethod;
use Camindo\Core\Modules\Area\Area;

class RecordImportApi
{
    /** Sample rows per call at most */
    public const SAMPLE_MAX = 20;

    /** Records listed individually in the trial run at most */
    public const ITEMS_MAX = 100;

    /** Value of a column without target field in the sample (with masking) */
    public const NOT_IMPORTED = '[not imported]';

    public function __construct(
        private RecordImport $import,
        private RecordService $service,
        private Record $record,
        private Access $access,
        private Cms $cms,
        private Config $config,
        private Database $db,
        private InstanceCache $instanceCache,
        private ApiContext $context,
    )
    {
    }

    // ====================
    // record.import_prepare

    /**
     * Provide an import file: from a handover or from var/upload - into an import
     * directory. Returns the token for the next steps and the candidate files (a ZIP
     * file can contain several).
     *
     * @param int    $areaId      target area (0 = global XML import with structures, superusers)
     * @param string $handover    token of a handed-over file (RecordImport::handover())
     * @param string $serverfile  file in var/upload (relative path, see files without both)
     * @return array  token, files (file, type), name - without handover and serverfile: serverfiles (importable files in var/upload)
     */
    #[ApiMethod('record.import_prepare', '#record.api_import_prepare')]
    public function prepare(int $areaId = 0, string $handover = '', string $serverfile = ''): array
    {
        $this->context->require();
        $this->allowed($areaId);
        if ($handover === '' && $serverfile === '') return ['serverfiles' => $this->import->uploadDirFiles()];
        if ($handover !== '' && $serverfile !== '') throw new ApiException(ApiException::INVALID_PARAM, 'give handover or serverfile, not both');
        if ($handover !== '') {
            $result = $this->import->prepareHandover($handover);
        }
        else {
            $serverfile = str_replace('\\', '/', $serverfile);
            if (!in_array($serverfile, $this->import->uploadDirFiles(), true)) {
                throw new ApiException(ApiException::NOT_FOUND, "\"{$serverfile}\" is not an importable file in var/upload");
            }
            $result = $this->import->prepare((string)$this->config->get('paths.upload_dir') . '/' . $serverfile, basename($serverfile), false);
            $result['name'] = basename($serverfile);
        }
        if (isset($result['error'])) throw new ApiException(ApiException::VALIDATION, $this->context->plain((string)$result['error']));
        $files = [];
        foreach ((array)$result['files'] as $file) {
            $type = $this->import->typeOf((string)$file);
            if (!in_array($type, $this->service->transferTypes('import'), true)) continue;
            $files[] = ['file' => (string)$file, 'type' => $type];
        }
        if (!$files) {
            $this->import->removeDir((string)$result['dir']);
            throw new ApiException(ApiException::ACCESS_DENIED, 'the file contains no import file of an allowed format');
        }
        return ['token' => (string)$result['dir'], 'name' => (string)($result['name'] ?? ''), 'files' => $files];
    }

    // ====================
    // record.import_analyze

    /**
     * Look at an import file - without example values. CSV: columns with the suggested
     * target field, number of data rows, the target fields; XML: header, areas,
     * records, templates; DOCX: records, mode, languages.
     *
     * @param string $token     from record.import_prepare
     * @param string $file      file from record.import_prepare (files.file)
     * @param int    $areaId    target area (0 = global XML)
     * @param array  $settings  CSV: separator, enclosure, eol
     * @return array  type and per type: columns, rows, header, stored, targets | header, count, templates, areas, structure, warnings, errors | records, mode, languages, fields
     */
    #[ApiMethod('record.import_analyze', '#record.api_import_analyze')]
    public function analyze(string $token, string $file, int $areaId = 0, array $settings = []): array
    {
        $this->context->require();
        $this->allowed($areaId);
        [$path, $type] = $this->path($token, $file);
        if ($type === 'csv') {
            if ($areaId < 1) throw new ApiException(ApiException::INVALID_PARAM, 'a CSV import needs area_id');
            $analysis = $this->import->analyzeCsv($path, $areaId, $this->csvSettings($settings));
            $targets = $this->targets($areaId);
            $columns = [];
            foreach ((array)$analysis['columns'] as $index => $name) {
                $suggest = (string)($analysis['suggest'][$index] ?? '');
                $columns[] = ['index' => (int)$index, 'name' => (string)$name, 'suggest' => isset($targets[$suggest]) ? $suggest : ''];
            }
            return [
                'type'    => 'csv',
                'columns' => $columns,
                'rows'    => max(0, (int)$analysis['rows'] - 1),
                'header'  => (bool)$analysis['header'],
                'stored'  => (bool)$analysis['stored'],
                'targets' => array_map(fn($label) => $this->context->plain((string)$label), $targets),
                'errors'  => array_map(fn($e) => $this->context->plain((string)$e), (array)$analysis['errors']),
                'note'    => 'rows counts the lines after the first one (the column names). No values are shown - see record.import_sample.',
            ];
        }
        if ($type === 'xml') {
            $analysis = $this->import->analyzeXml($path, $areaId);
            $header = (array)$analysis['header'];
            return [
                'type'      => 'xml',
                'ok'        => (bool)$analysis['ok'],
                'header'    => array_intersect_key($header, array_flip(['cms_version', 'exported_at', 'area', 'languages', 'structure', 'content'])),
                'count'     => (int)$analysis['count'],
                'templates' => (int)$analysis['templates'],
                'areas'     => array_map(fn($area) => array_intersect_key((array)$area, array_flip(['name', 'label', 'count', 'target_area_id'])), (array)$analysis['areas']),
                'structure' => array_map(fn($area) => array_intersect_key((array)$area, array_flip(['name', 'label', 'type', 'parent_id', 'fields', 'records', 'templates', 'target_by_name', 'target_by_id'])), (array)$analysis['structure']),
                'warnings'  => array_map(fn($e) => $this->context->plain((string)$e), (array)$analysis['warnings']),
                'errors'    => array_map(fn($e) => $this->context->plain((string)$e), (array)$analysis['errors']),
            ];
        }
        if ($areaId < 1) throw new ApiException(ApiException::INVALID_PARAM, 'a DOCX import needs area_id');
        $analysis = $this->import->analyzeDocx($path, $areaId);
        return [
            'type'      => 'docx',
            'ok'        => (bool)($analysis['ok'] ?? false),
            'records'   => (int)($analysis['records'] ?? 0),
            'mode'      => (string)($analysis['mode'] ?? 'translate'),
            'languages' => array_values(array_filter(array_map(fn($id) => $this->context->languageCode((int)$id), (array)($analysis['language_ids'] ?? [])))),
            'fields'    => array_values((array)($analysis['fields'] ?? [])),
            'errors'    => array_map(fn($e) => $this->context->plain((string)$e), (array)($analysis['errors'] ?? [])),
        ];
    }

    // ====================
    // record.import_sample

    /**
     * CSV: sample rows after the mapping - per row target field => value. Values of
     * columns with a protected target field and of columns without target field are
     * not shown while masking (see class comment).
     *
     * @param string $token     from record.import_prepare
     * @param string $file      CSV file
     * @param int    $areaId    target area
     * @param array  $mapping   column (index or name) => target field (record.import_analyze targets; '' = do not import)
     * @param array  $settings  separator, enclosure, eol
     * @param string $rows      data rows, e.g. "1-5" (row 1 = the first line after the column names; at most 20)
     * @return array  rows (row, values), masked (columns not shown)
     */
    #[ApiMethod('record.import_sample', '#record.api_import_sample')]
    public function sample(string $token, string $file, int $areaId, array $mapping, array $settings = [], string $rows = '1-5'): array
    {
        $this->context->require();
        $this->allowed($areaId);
        [$path, $type] = $this->path($token, $file);
        if ($type !== 'csv') throw new ApiException(ApiException::INVALID_PARAM, 'samples exist for CSV files only');
        $all = $this->import->csvRows($path, $this->csvSettings($settings));
        $columns = array_map(fn($name) => trim((string)$name), (array)($all[0] ?? []));
        $mapping = $this->mapping($mapping, $columns, $areaId);
        [$from, $to] = preg_match('/^\s*(\d+)\s*(?:-\s*(\d+))?\s*$/', $rows, $m)
            ? [max(1, (int)$m[1]), max(max(1, (int)$m[1]), (int)($m[2] ?? $m[1]))] : [1, 5];
        $to = min($to, $from + self::SAMPLE_MAX - 1, count($all) - 1);
        $masked = $this->maskedColumns($mapping, $columns, $areaId);
        $result = [];
        for ($row = $from; $row <= $to; $row++) {
            $values = [];
            foreach ($columns as $index => $name) {
                $target = $mapping[$index] ?? '';
                $key = $target !== '' ? $target : '(' . $name . ')';
                $values[$key] = $masked[$index] ?? (string)($all[$row][$index] ?? '');
            }
            $result[] = ['row' => $row, 'values' => $values];
        }
        return ['rows' => $result, 'total' => max(0, count($all) - 1), 'masked' => array_values(array_map(fn($index) => $columns[$index] ?? (string)$index, array_keys($masked)))];
    }

    // ====================
    // record.import / record.import_global

    /**
     * Import into an area: CSV with the mapping, XML of one area of the file, DOCX
     * (translation, proofreading). simulate shows what would be inserted, updated,
     * replaced or skipped - the input check of the values only runs at import. From the
     * background threshold the import runs in the background (token for system.process).
     * The import directory is removed after the import.
     *
     * @param string $token         from record.import_prepare
     * @param string $file          import file
     * @param int    $areaId        target area
     * @param string $mode          insert | update_or_insert | update | replace_or_insert | replace (DOCX: always update)
     * @param array  $mapping       CSV: column (index or name) => target field ('' = do not import)
     * @param array  $settings      CSV: separator, enclosure, eol, stored (values in database format, as after a CSV export)
     * @param bool   $header        CSV: the first line holds the column names (is not imported)
     * @param int    $skip          CSV: skip this many data rows
     * @param int    $limit         CSV: import at most this many rows (0 = all)
     * @param int    $sourceAreaId  XML: area_id of the file whose records are imported (record.import_analyze areas)
     * @param int    $parentId      parent of new records (tree; -1 = as the file says / root)
     * @param int    $previousId    insert new records after this record (-1 = after the last one)
     * @param bool   $force         override edit locks of other users
     * @param bool   $simulate      only analyze, import nothing
     * @param string $background    auto (from the threshold) | yes | no
     * @return array  simulate: total, inserted, updated, replaced, skipped, failed, items; otherwise also done, failed items with messages - or background (token, pid)
     */
    #[ApiMethod('record.import', '#record.api_import', write: true, level: ApiMethod::LEVEL_MASS)]
    public function run(string $token, string $file, int $areaId, string $mode = 'insert', array $mapping = [], array $settings = [],
        bool $header = true, int $skip = 0, int $limit = 0, int $sourceAreaId = 0, int $parentId = -1, int $previousId = -1,
        bool $force = false, bool $simulate = false, string $background = 'auto'): array
    {
        $this->context->require();
        if ($areaId < 1) throw new ApiException(ApiException::INVALID_PARAM, 'area_id is required - for structures use record.import_global');
        $this->allowed($areaId);
        [$path, $type] = $this->path($token, $file);
        if (!in_array($mode, RecordImport::MODES, true)) throw new ApiException(ApiException::INVALID_PARAM, 'mode must be one of ' . implode(', ', RecordImport::MODES));
        $job = ['type' => $type, 'area_id' => $areaId, 'dir' => $token, 'file' => $file, 'mode' => $type === 'docx' ? 'update' : $mode,
            'skip' => 0, 'limit' => 0, 'force' => $force];
        if ($parentId >= 0) $job['parent_id'] = $parentId;
        if ($previousId >= 0) $job['previous_id'] = $previousId;
        $maskValues = [];
        if ($type === 'csv') {
            $job['csv'] = $this->csvSettings($settings) + ['stored' => !empty($settings['stored'])];
            $all = $this->import->csvRows($path, $job['csv']);
            $columns = array_map(fn($name) => trim((string)$name), (array)($all[0] ?? []));
            $job['mapping'] = $this->mapping($mapping, $columns, $areaId);
            if (!array_filter($job['mapping'], fn($target) => $target !== '')) {
                throw new ApiException(ApiException::INVALID_PARAM, $this->cms->snippet('record.error_import_no_mapping'));
            }
            $job['skip'] = ($header ? 1 : 0) + max(0, $skip);
            $job['limit'] = max(0, $limit);
            $job['count'] = count($all);
            $maskValues = $this->maskedValues($all, array_keys($this->maskedColumns($job['mapping'], $columns, $areaId)));
        }
        elseif ($type === 'xml') {
            $analysis = $this->import->analyzeXml($path, $areaId);
            if (!isset($analysis['areas'][$sourceAreaId])) {
                throw new ApiException(ApiException::INVALID_PARAM, 'source_area_id must be one of the areas of the file (record.import_analyze areas)');
            }
            $job['source_area_id'] = $sourceAreaId;
            $job['count'] = (int)$analysis['areas'][$sourceAreaId]['count'];
        }
        else {
            $analysis = $this->import->analyzeDocx($path, $areaId);
            foreach ((array)($analysis['language_ids'] ?? []) as $languageId) {
                if (!$this->access->languageWrite((int)$languageId)) {
                    throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('record.error_import_language_denied'));
                }
            }
            $job['docx'] = ['punct' => !empty($settings['punct']), 'space' => !empty($settings['space']),
                'rtl' => in_array((string)($settings['rtl'] ?? ''), ['unicode', 'html', 'none'], true) ? (string)$settings['rtl'] : 'unicode'];
            $job['count'] = (int)($analysis['records'] ?? 0);
        }
        return $this->execute($job, $simulate, $background, $maskValues, $type === 'csv' && $header ? 1 : 0);
    }

    /**
     * XML import with structures (areas, fields, templates and their records) - as the
     * global mask, superusers only. Per area of the file what happens with its structure,
     * records and templates.
     *
     * @param string $token       from record.import_prepare (area_id 0)
     * @param string $file        XML file
     * @param array  $areas       area_id of the file => {structure, records, templates: insert | update_or_insert | update | replace_or_insert | replace | ignore, structure_by: name | area_id, records_by: slug | record_id, templates_by: name | template_id, name: other area name}
     * @param int    $folderId    target level: new areas below this folder (0 = top level)
     * @param int    $instanceId  instance of new areas (0 = from the file resp. target level)
     * @param array  $converters  converter_id of the file => "new" | "ignore" | converter_id (missing = automatic)
     * @param bool   $simulate    only analyze, import nothing
     * @param string $background  auto | yes | no
     * @return array  as record.import, simulate also areas (action, fields, templates, records per area) and converters
     */
    #[ApiMethod('record.import_global', '#record.api_import_global', write: true, level: ApiMethod::LEVEL_ADMIN)]
    public function runGlobal(string $token, string $file, array $areas, int $folderId = 0, int $instanceId = 0, array $converters = [],
        bool $simulate = false, string $background = 'auto'): array
    {
        $this->context->require();
        $this->allowed(0);
        [$path, $type] = $this->path($token, $file);
        if ($type !== 'xml') throw new ApiException(ApiException::INVALID_PARAM, 'structures come from XML files only');
        $job = ['type' => 'xml', 'area_id' => 0, 'dir' => $token, 'file' => $file, 'mode' => 'insert', 'skip' => 0, 'limit' => 0,
            'global' => true, 'folder_id' => $folderId, 'instance_id' => $instanceId, 'areas' => [], 'converters' => []];
        foreach ($areas as $fileAreaId => $set) {
            $set = (array)$set;
            $clean = ['name' => trim((string)($set['name'] ?? ''))];
            foreach (['structure', 'records', 'templates'] as $key) {
                $value = (string)($set[$key] ?? 'ignore');
                if (!in_array($value, RecordImport::GLOBAL_MODES, true)) throw new ApiException(ApiException::INVALID_PARAM, "areas.{$fileAreaId}.{$key}: invalid mode \"{$value}\"");
                $clean[$key] = $value;
            }
            $clean['structure_by'] = (string)($set['structure_by'] ?? 'name') === 'area_id' ? 'area_id' : 'name';
            $clean['records_by'] = (string)($set['records_by'] ?? 'slug') === 'record_id' ? 'record_id' : 'slug';
            $clean['templates_by'] = (string)($set['templates_by'] ?? 'name') === 'template_id' ? 'template_id' : 'name';
            $job['areas'][(int)$fileAreaId] = $clean;
        }
        foreach ($converters as $fileConverterId => $choice) {
            $choice = (string)$choice;
            $job['converters'][(int)$fileConverterId] = ctype_digit($choice) && (int)$choice > 0 ? (int)$choice : ($choice === 'new' ? 'new' : 'ignore');
        }
        $job['count'] = (int)$this->import->analyzeXml($path, 0)['count'];
        return $this->execute($job, $simulate, $background, []);
    }

    // ====================

    /**
     * Trial run (analyze()), background (start()) or import (run()) - with masked
     * labels and messages. The import directory is removed after a run in the request.
     */
    private function execute(array $job, bool $simulate, string $background, array $maskValues, int $headerRows = 0): array
    {
        if (!in_array($background, ['auto', 'yes', 'no'], true)) throw new ApiException(ApiException::INVALID_PARAM, 'background must be auto, yes or no');
        $count = max(0, (int)$job['count'] - (int)$job['skip']);
        $effective = (int)$job['limit'] > 0 ? min((int)$job['limit'], $count) : $count;

        if ($simulate) {
            $this->cms->errorsReset();
            $analysis = $this->import->analyze($job, true);
            if (!empty($analysis['error'])) throw new ApiException(ApiException::VALIDATION, $this->context->plain((string)$analysis['error']));
            $sum = ['inserted' => 0, 'updated' => 0, 'replaced' => 0, 'skipped' => 0, 'failed' => 0];
            $items = [];
            $areas = [];
            foreach ((array)$analysis['areas'] as $key => $area) {
                foreach ($sum as $status => $n) $sum[$status] += (int)($area['records'][$status] ?? 0);
                $targetArea = (int)($area['target_id'] ?? 0) ?: (int)$job['area_id'];
                foreach ((array)($area['items'] ?? []) as $item) {
                    if (count($items) >= self::ITEMS_MAX) break;
                    $items[] = [
                        'record_id' => (int)($item['record_id'] ?? 0) ?: null,
                        'label'     => $this->maskText($this->context->maskedLabel($targetArea) ?? (string)($item['label'] ?? ''), $maskValues),
                        'status'    => (string)($item['status'] ?? ''),
                        'messages'  => array_map(fn($text) => $this->maskText($this->context->plain((string)$text), $maskValues, $targetArea), (array)($item['messages'] ?? [])),
                    ];
                }
                if (!empty($job['global'])) {
                    $areas[$key] = array_intersect_key((array)$area, array_flip(['label', 'name', 'type', 'target_id', 'action', 'fields', 'templates', 'records']));
                }
            }
            return ['simulated' => true, 'total' => (int)$analysis['total'], 'skipped_rows' => max(0, (int)$analysis['skipped'] - $headerRows)] + $sum
                + ['background' => $background === 'yes' || ($background === 'auto' && $this->import->needsBackground($effective))]
                + ($areas ? ['areas' => $areas, 'converters' => (array)($analysis['converters'] ?? [])] : [])
                + ['items' => $items, 'note' => 'The values are checked only at import - records can still fail then.'];
        }

        if ($background === 'yes' || ($background === 'auto' && $this->import->needsBackground($effective))) {
            $error = '';
            $started = $this->import->start($job, $error);
            if ($started === null) throw new ApiException(ApiException::INTERNAL, $this->cms->snippet('record.error_batch_start') . ' ' . $error);
            return ['records' => $effective, 'background' => ['token' => (string)$started['token'], 'pid' => (int)$started['pid']]];
        }

        $this->cms->errorsReset();
        $result = $this->import->run($job);
        $this->import->removeDir((string)$job['dir']);
        if (!empty($result['error']) && empty($result['items'])) {
            throw new ApiException(ApiException::VALIDATION, $this->context->plain((string)$result['error']));
        }
        $failed = [];
        foreach ((array)$result['items'] as $item) {
            if (($item['status'] ?? '') !== 'failed') continue;
            if (count($failed) >= self::ITEMS_MAX) break;
            $areaId = (string)($item['kind'] ?? 'record') === 'record' ? (int)$job['area_id'] : 0;
            $failed[] = [
                'kind'     => (string)($item['kind'] ?? 'record'),
                'id'       => (int)($item['id'] ?? 0) ?: null,
                'label'    => $this->maskText(($areaId > 0 ? $this->context->maskedLabel($areaId) : null) ?? (string)($item['label'] ?? ''), $maskValues),
                'messages' => array_map(fn($text) => $this->maskText($this->context->plain((string)$text), $maskValues, $areaId), (array)($item['messages'] ?? [])),
            ];
        }
        // the line with the column names is not a skipped record
        $result['skipped'] = max(0, (int)$result['skipped'] - $headerRows);
        return array_intersect_key($result, array_flip(['total', 'done', 'failed', 'skipped', 'inserted', 'updated', 'replaced']))
            + ['failed_items' => $failed];
    }

    /**
     * Rights as in the mask (see class comment).
     *
     * @throws ApiException  ACCESS_DENIED, NOT_FOUND
     */
    private function allowed(int $areaId): void
    {
        if (!$this->service->transferTypes('import')) {
            throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
        }
        if ($areaId < 1) {
            if (!$this->access->isSuperuser()) throw new ApiException(ApiException::ACCESS_DENIED, 'imports with structures (area_id 0) are for superusers only');
            return;
        }
        $this->db->pushResult();
        try {
            $this->db->query("SELECT `type` FROM `area` WHERE `area_id` = ? AND `deleted` = 0", 'i', [$areaId]);
            $type = (string)($this->db->fetchNum()[0] ?? '');
        }
        finally {
            $this->db->popResult();
        }
        if (!in_array($type, Area::CONTENT_TYPES, true)) throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('area.error_area_not_found'));
        if (!$this->access->areaCreate($areaId)) throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
    }

    /**
     * Path and type of an import file of a token - the type must be allowed.
     *
     * @return array  [path, type]
     */
    private function path(string $token, string $file): array
    {
        $path = $this->import->filePath($token, str_replace('\\', '/', $file));
        if ($path === null) throw new ApiException(ApiException::NOT_FOUND, 'unknown token or file (record.import_prepare)');
        $type = $this->import->typeOf($file);
        if (!in_array($type, $this->service->transferTypes('import'), true)) {
            throw new ApiException(ApiException::ACCESS_DENIED, str_replace('{type}', strtoupper($type), $this->cms->snippet('record.error_import_type_denied')));
        }
        return [$path, $type];
    }

    private function csvSettings(array $settings): array
    {
        return [
            'separator' => (string)($settings['separator'] ?? ';'),
            'enclosure' => (string)($settings['enclosure'] ?? '"'),
            'eol'       => (string)($settings['eol'] ?? '\r\n'),
        ];
    }

    /**
     * CSV target fields of the area in writable languages: key => label.
     */
    private function targets(int $areaId): array
    {
        $targets = $this->import->csvTargets($areaId);
        if (!$this->access->isLoaded() || $this->access->isSuperuser()) return $targets;
        $this->db->pushResult();
        try {
            $this->db->query("SELECT `instance_id` FROM `area` WHERE `area_id` = ?", 'i', [$areaId]);
            $instanceId = (int)($this->db->fetchNum()[0] ?? 0);
        }
        finally {
            $this->db->popResult();
        }
        $languages = $this->instanceCache->languages($instanceId);
        $primaryId = $this->instanceCache->primaryLanguageId($instanceId);
        $byCode = [];
        foreach ($languages as $languageId => $language) $byCode[(string)$language['code']] = (int)$languageId;
        $schema = $this->record->virtualSchema($areaId, false);
        $result = [];
        foreach ($targets as $key => $label) {
            $languageId = null;
            if (isset($schema[$key])) {
                if ($this->cms->isMultilingualField($schema[$key])) $languageId = $primaryId;
            }
            elseif (($dot = strrpos((string)$key, '.')) !== false && isset($byCode[substr((string)$key, $dot + 1)])) {
                $languageId = $byCode[substr((string)$key, $dot + 1)];
            }
            if ($languageId !== null && !$this->access->languageWrite($languageId)) continue;
            $result[$key] = $label;
        }
        return $result;
    }

    /**
     * Mapping column index => target key from {index or column name => target}; every
     * column of the file gets an entry ('' = not imported).
     *
     * @throws ApiException  unknown column or target field
     */
    private function mapping(array $mapping, array $columns, int $areaId): array
    {
        $targets = $this->targets($areaId);
        $result = array_fill_keys(array_keys($columns), '');
        foreach ($mapping as $column => $target) {
            $index = is_int($column) || ctype_digit((string)$column) ? (int)$column : array_search((string)$column, $columns, true);
            if ($index === false || !array_key_exists($index, $columns)) {
                throw new ApiException(ApiException::INVALID_PARAM, "mapping: unknown column \"{$column}\"");
            }
            $target = trim((string)$target);
            if ($target !== '' && !isset($targets[$target])) {
                throw new ApiException(ApiException::INVALID_PARAM, "mapping: unknown or not writable target field \"{$target}\" (record.import_analyze targets)");
            }
            $result[$index] = $target;
        }
        return $result;
    }

    /**
     * Columns whose values are not shown while masking: index => placeholder
     * (protected target field, or no target field: NOT_IMPORTED).
     */
    private function maskedColumns(array $mapping, array $columns, int $areaId): array
    {
        if (!$this->context->masksProtected()) return [];
        $schema = $this->record->virtualSchema($areaId, false);
        $masked = [];
        foreach (array_keys($columns) as $index) {
            $target = (string)($mapping[$index] ?? '');
            if ($target === '') {
                $masked[$index] = self::NOT_IMPORTED;
                continue;
            }
            $colDef = $schema[$target] ?? $schema[explode('.', $target)[0]] ?? null;
            if ($colDef !== null && $this->context->isMasked($colDef)) $masked[$index] = $this->context->placeholder($colDef);
        }
        return $masked;
    }

    /** The values of the masked columns of a CSV file (for maskText()) - at least 3 characters */
    private function maskedValues(array $rows, array $indexes): array
    {
        $values = [];
        foreach (array_slice($rows, 1) as $row) {
            foreach ($indexes as $index) {
                $value = trim((string)($row[$index] ?? ''));
                if (mb_strlen($value) >= 3) $values[$value] = true;
            }
        }
        $values = array_keys($values);
        usort($values, fn($a, $b) => mb_strlen((string)$b) <=> mb_strlen((string)$a));
        return $values;
    }

    /**
     * A text of the import with the values of masked columns replaced, and messages
     * about a protected field ("Label: …") reduced to the label and the placeholder -
     * they may quote the value.
     */
    private function maskText(string $text, array $maskValues, int $areaId = 0): string
    {
        if (!$this->context->masksProtected()) return $text;
        foreach ($maskValues as $value) $text = str_replace((string)$value, ApiContext::PERSONAL_PLACEHOLDER, $text);
        if ($areaId > 0) {
            foreach ($this->record->virtualSchema($areaId, false) as $name => $colDef) {
                if (!$this->context->isMasked($colDef)) continue;
                $label = $this->context->plain($this->cms->textOrSnippet((string)($colDef['label'] ?? $name)));
                $prefix = $label . $this->context->plain($this->cms->snippet('colon'));
                if ($label !== '' && str_starts_with($text, $prefix)) {
                    return rtrim($prefix) . ' ' . $this->context->placeholder($colDef) . ' - ' . $this->cms->snippet('record.note_import_masked_message');
                }
            }
        }
        return $text;
    }
}
