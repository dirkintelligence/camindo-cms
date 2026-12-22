<?php
/**
 * API methods of the templates: list template areas and templates, read a
 * template including its source code and its assignments, create and change it,
 * move it to the trash (template.delete - back with trash.restore), assign it to
 * content areas (template.access).
 *
 * Saved as in the mask: the source code is compiled in the process
 * (Template::hookOnSave()); compiler errors do not prevent saving,
 * they are then stored in error_text. The trial run only compiles and names them
 * (compile_errors). Rights: module Templates and the write right on the
 * template area (Dataset::save()).
 *
 * Assignments (template.access) go through Template::saveAccess() like the tab
 * "Access" of the module: per content area default, selectable, override - plus
 * standalone and type. The default of an area is also set by area.update
 * (default_template_id); the list/overview templates and triggers only there.
 *
 * @see Camindo\Core\Api\DatasetApi
 */
namespace Camindo\Core\Modules\Template;

use Camindo\Core\Access;
use Camindo\Core\Cms;
use Camindo\Core\Database;
use Camindo\Core\History;
use Camindo\Core\Api\ApiContext;
use Camindo\Core\Api\ApiException;
use Camindo\Core\Api\ApiMethod;
use Camindo\Core\Api\DatasetApi;
use Camindo\Core\Api\DatasetWriter;
use Camindo\Core\Modules\Area\Area;

class TemplateApi extends DatasetApi
{
    protected const MODULE = 'Template';
    protected const SCRIPTS = ['list' => 'template_list.php', 'info' => 'template_info.php', 'edit' => 'template_edit.php'];
    protected const FIELDS = ['area_id', 'instance_id', 'type', 'name', 'label', 'standalone', 'error_text', 'changed_at', 'code'];
    protected const WRITABLE = ['area_id', 'name', 'label', 'code'];
    protected const HINTS = ['instance_id' => 'derived from area_id', 'error_text' => 'set by the compiler', 'changed_at' => 'set by the server'];
    /** In the list without source code */
    private const LIST_FIELDS = ['area_id', 'type', 'name', 'label', 'standalone', 'error_text', 'changed_at'];

    public function __construct(
        private Template $template,
        DatasetWriter $writer,
        private Access $access,
        private Cms $cms,
        private Database $db,
        private History $history,
        private ApiContext $context,
    )
    {
        parent::__construct($template, $writer);
    }

    /**
     * The template areas that the admin may read.
     */
    #[ApiMethod('template.areas', '#template.api_areas')]
    public function areas(): array
    {
        $this->writer->requireScript(self::MODULE, 'template_areas.php');
        $this->db->pushResult();
        try {
            $this->db->query("SELECT `area_id`, `name`, `label`, `instance_id` FROM `area` WHERE `type` = 'template' AND `deleted` = 0 ORDER BY `lft`");
            $rows = $this->db->fetchAll();
        }
        finally {
            $this->db->popResult();
        }
        $list = [];
        foreach ($rows as $row) {
            if (!$this->access->areaRead((int)$row['area_id'])) continue;
            $list[] = ['area_id' => (int)$row['area_id'], 'name' => (string)$row['name'],
                'label' => $this->context->plain($this->cms->textOrSnippet((string)$row['label'])), 'instance_id' => (int)$row['instance_id'],
                'write' => $this->access->areaWrite((int)$row['area_id'], null)];
        }
        return ['areas' => $list];
    }

    /**
     * The templates of a template area (without source code).
     *
     * @param int $areaId  template area (template.areas)
     */
    #[ApiMethod('template.list', '#template.api_list')]
    public function list(int $areaId): array
    {
        $this->readableArea($areaId);
        $this->writer->requireScript(self::MODULE, self::SCRIPTS['list']);
        return ['items' => $this->writer->list($this->template, self::LIST_FIELDS, '`area_id` = ?', 'i', [$areaId])];
    }

    /**
     * A template with source code and compiler messages.
     *
     * @param int  $id          template_id
     * @param bool $withSchema  also the description of the fields
     */
    #[ApiMethod('template.info', '#template.api_info')]
    public function info(int $id, bool $withSchema = false): array
    {
        $data = $this->writer->load($this->template, $id);
        $this->readableArea((int)$data['area_id']);
        return $this->apiInfo($id, $withSchema);
    }

    /**
     * Create a template.
     *
     * @param int   $areaId    template area
     * @param array $data      name (required), label, code
     * @param bool  $simulate  only check and compile, create nothing
     */
    #[ApiMethod('template.create', '#template.api_create', write: true, level: ApiMethod::LEVEL_ADMIN)]
    public function create(int $areaId, array $data, bool $simulate = false): array
    {
        $this->readableArea($areaId);
        unset($data['area_id']);
        $result = $this->apiCreate($data, $simulate, ['defaults' => ['area_id' => $areaId]]);
        return $this->finish($result, $simulate, (string)($data['code'] ?? ''), $areaId);
    }

    /**
     * Change a template (source code, name, label, area).
     *
     * @param int   $id        template_id
     * @param array $data      field => value, only the ones to change
     * @param bool  $simulate  only check and compile, change nothing
     */
    #[ApiMethod('template.update', '#template.api_update', write: true, level: ApiMethod::LEVEL_ADMIN)]
    public function update(int $id, array $data, bool $simulate = false): array
    {
        $current = $this->writer->load($this->template, $id);
        $this->readableArea((int)$current['area_id']);
        $result = $this->apiUpdate($id, $data, $simulate, ['also' => ['styled_code', 'error_text']]);
        $code = array_key_exists('code', $data) ? (string)$data['code'] : (string)$current['code'];
        return $this->finish($result, $simulate, $code, (int)($data['area_id'] ?? $current['area_id']));
    }

    /**
     * Move a template to the trash (restorable with trash.restore, table template).
     * The assignments stay; while it is in the trash they act like a missing template -
     * the trial run names them (usage).
     *
     * @param int  $id        template_id
     * @param bool $simulate  only name what would be affected, delete nothing
     * @return array  id, name, simulated, status (deleted), usage (areas: area_id => roles default|list|overview|trigger|selectable, instances, scheduler, records: total, ids)
     */
    #[ApiMethod('template.delete', '#template.api_delete', write: true, level: ApiMethod::LEVEL_DELETE)]
    public function delete(int $id, bool $simulate = false): array
    {
        $data = $this->writer->load($this->template, $id);
        $this->writableArea((int)$data['area_id']);
        $this->writer->requireScript(self::MODULE, self::SCRIPTS['edit']);
        $result = ['id' => $id, 'name' => (string)$data['name'], 'simulated' => $simulate, 'usage' => $this->usage($id)];
        if ($simulate) return $result;
        $this->cms->errorsReset();
        if (!$this->template->delete($id)) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return $result + ['status' => 'deleted', 'restore' => 'trash.restore (table template)'];
    }

    /**
     * Assign a template to content areas, set standalone and type (tab "Access"
     * of the module). Only the named areas change, the others stay as they are;
     * all flags false removes the assignment. "default" makes it the default template
     * of the area (and selectable). template.info returns the current state (access).
     *
     * @param int       $id          template_id
     * @param array     $areas       area_id => {default, selectable, override} (bool; flags not named stay)
     * @param bool|null $standalone  may be called without record contents (null = unchanged)
     * @param string    $type        '' page/component, 'scheduler' time-controlled (never via an address, never standalone); 'unchanged' = keep
     * @param bool      $simulate    only check, change nothing
     * @return array  id, simulated, changed_areas, before, after (access, standalone, type)
     */
    #[ApiMethod('template.access', '#template.api_access', write: true, level: ApiMethod::LEVEL_ADMIN)]
    public function access(int $id, array $areas = [], ?bool $standalone = null, string $type = 'unchanged', bool $simulate = false): array
    {
        $data = $this->writer->load($this->template, $id);
        $this->writableArea((int)$data['area_id']);
        $this->writer->requireScript(self::MODULE, 'template_access.php');
        if ($type !== 'unchanged' && !in_array($type, Template::TYPES, true)) {
            throw new ApiException(ApiException::INVALID_PARAM, 'type must be "", "scheduler" or "unchanged"');
        }

        $current = $this->template->accessRows($id);
        $rows = $current;
        $changed = [];
        foreach ($areas as $areaId => $flags) {
            $areaId = (int)$areaId;
            if (!is_array($flags)) throw new ApiException(ApiException::INVALID_PARAM, "areas.{$areaId} must be an object of flags");
            $unknown = array_diff(array_keys($flags), ['default', 'selectable', 'override']);
            if ($unknown) throw new ApiException(ApiException::INVALID_PARAM, 'unknown flag "' . implode('", "', $unknown) . '"');
            $this->assignableArea($areaId, (int)$data['instance_id']);
            $row = $rows[$areaId] ?? ['default' => false, 'selectable' => false, 'override' => false];
            foreach ($flags as $flag => $value) $row[$flag] = (bool)filter_var($value, FILTER_VALIDATE_BOOLEAN);
            if ($row['default']) $row['selectable'] = true;
            $rows[$areaId] = $row;
            $changed[] = $areaId;
        }
        $newType = $type === 'unchanged' ? (string)$data['type'] : $type;
        $newStandalone = $newType === 'scheduler' ? false : ($standalone ?? (bool)(int)$data['standalone']);
        if ($newType === 'scheduler' && array_filter($rows, fn($row) => $row['default'] || $row['selectable'] || $row['override'])) {
            $this->context->warn('a time-controlled template (type scheduler) is never called via an address - area assignments have no effect');
        }

        if (!$simulate) {
            $this->cms->errorsReset();
            if (!$this->template->saveAccess($id, array_map(fn($row) => array_map('intval', $row), $rows), (int)$newStandalone, $newType)) {
                throw $this->context->exceptionFromCms(ApiException::VALIDATION);
            }
            $this->history->touch('template', $id);
        }
        $after = $simulate ? $rows : $this->template->accessRows($id);
        return [
            'id'            => $id,
            'simulated'     => $simulate,
            'changed_areas' => $changed,
            'before'        => ['access' => $this->accessList($current), 'standalone' => (bool)(int)$data['standalone'], 'type' => (string)$data['type']],
            'after'         => ['access' => $this->accessList($after), 'standalone' => $newStandalone, 'type' => $newType],
        ];
    }

    // ====================

    /** template.info: the assignments to content areas */
    protected function extra(int $id, array $data): array
    {
        return ['access' => $this->accessList($this->template->accessRows($id))];
    }

    /** Assignments as a list with the label of the area */
    private function accessList(array $rows): array
    {
        $list = [];
        foreach ($rows as $areaId => $row) {
            if (!$row['default'] && !$row['selectable'] && !$row['override']) continue;
            $list[] = ['area_id' => (int)$areaId, 'label' => $this->areaLabel((int)$areaId)] + $row;
        }
        return $list;
    }

    /** Usage (Template::usage()) with the labels of the areas */
    private function usage(int $id): array
    {
        $usage = $this->template->usage($id);
        $areas = [];
        foreach ($usage['areas'] as $areaId => $roles) {
            $areas[] = ['area_id' => (int)$areaId, 'label' => $this->areaLabel((int)$areaId), 'roles' => array_values(array_unique($roles))];
        }
        $usage['areas'] = $areas;
        return $usage;
    }

    private function areaLabel(int $areaId): string
    {
        $this->db->pushResult();
        try {
            $this->db->query("SELECT `label`, `name` FROM `area` WHERE `area_id` = ?", 'i', [$areaId]);
            $row = $this->db->fetch() ?? [];
        }
        finally {
            $this->db->popResult();
        }
        return $this->context->plain($this->cms->textOrSnippet((string)($row['label'] ?? $row['name'] ?? '')));
    }

    /** Content area of the instance of the template, live and readable - otherwise INVALID_PARAM / ACCESS_DENIED */
    private function assignableArea(int $areaId, int $instanceId): void
    {
        $this->db->pushResult();
        try {
            $this->db->query("SELECT `type`, `instance_id` FROM `area` WHERE `area_id` = ? AND `deleted` = 0", 'i', [$areaId]);
            $row = $this->db->fetch();
        }
        finally {
            $this->db->popResult();
        }
        if (!$row || !in_array((string)$row['type'], Area::CONTENT_TYPES, true)) {
            throw new ApiException(ApiException::INVALID_PARAM, "area {$areaId} is not a content area");
        }
        if ((int)$row['instance_id'] !== $instanceId) {
            throw new ApiException(ApiException::INVALID_PARAM, "area {$areaId} belongs to another instance than the template");
        }
        if (!$this->access->areaRead($areaId)) throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
    }

    /** Template area with write right (Access::templateWrite()) */
    private function writableArea(int $areaId): void
    {
        $this->readableArea($areaId);
        if (!$this->access->templateWrite($areaId)) throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
    }

    /** Trial run: compiler messages; saved: "Last changed" */
    private function finish(array $result, bool $simulate, string $code, int $areaId): array
    {
        if ($simulate) {
            $parsed = $this->template->parse($code, $areaId);
            $result['compile_errors'] = array_values(array_map(fn($e) => $this->context->plain((string)$e), (array)($parsed['errors'] ?? [])));
        }
        elseif ($result['id'] > 0) {
            $this->history->touch('template', (int)$result['id']);
        }
        return $result;
    }

    /** Template area with read right - otherwise not_found resp. access_denied */
    private function readableArea(int $areaId): void
    {
        $this->db->pushResult();
        try {
            $this->db->query("SELECT 1 FROM `area` WHERE `area_id` = ? AND `type` = 'template' AND `deleted` = 0", 'i', [$areaId]);
            $found = $this->db->num_rows > 0;
        }
        finally {
            $this->db->popResult();
        }
        if (!$found) throw new ApiException(ApiException::NOT_FOUND, $this->cms->snippet('area.error_area_not_found'));
        if (!$this->access->areaRead($areaId)) throw new ApiException(ApiException::ACCESS_DENIED, $this->cms->snippet('error_access_denied'));
    }
}
