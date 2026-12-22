<?php
/**
 * API methods of the trash: the deleted records, templates (and for superusers the
 * deleted areas and input fields) - like the list of the module Trash, i.e. only the
 * root of each deletion operation. Restore: trash.restore (all kinds, the same path
 * as the module: Trash::restore()) or record.restore.
 *
 * As in the UI, each administrator only sees what they deleted themselves, and only
 * from areas they may read; superusers with all = true see the deletions of all.
 *
 * @see Trash
 */
namespace Camindo\Core\Modules\Trash;

use Camindo\Core\Access;
use Camindo\Core\AuditLog;
use Camindo\Core\Backend;
use Camindo\Core\Cms;
use Camindo\Core\Config;
use Camindo\Core\Api\ApiContext;
use Camindo\Core\Api\ApiException;
use Camindo\Core\Api\ApiMethod;

class TrashApi
{
    /** What trash.restore restores (Trash::restore()) */
    public const TABLES = ['record', 'template', 'area', 'field'];

    public function __construct(
        private Trash $trash,
        private Access $access,
        private Backend $backend,
        private Cms $cms,
        private Config $config,
        private AuditLog $auditLog,
        private ApiContext $context,
    )
    {
    }

    /**
     * Deleted records, most recently deleted first: label, area, who and
     * when deleted, deleted descendants, when the trash permanently deletes them.
     * Deleted templates of template areas with write right. Superusers additionally get
     * the deleted areas and input fields.
     *
     * @param bool   $all     deletions of all administrators (superusers only; otherwise only their own)
     * @param string $search  partial word in the label of the record ('' = all)
     * @param int    $areaId  only from this area (0 = all)
     * @param int    $limit   maximum number (1-200)
     * @return array  records (record_id, label, area, deleted_at, deleted_by, children, expires_at), templates (template_id, name, label, type, area, deleted_at, deleted_by, expires_at), areas, fields (superusers only), more
     */
    #[ApiMethod('trash.list', '#trash.api_list')]
    public function list(bool $all = false, string $search = '', int $areaId = 0, int $limit = 50): array
    {
        $this->context->require();
        $limit = max(1, min(Trash::MAX_ENTRIES, $limit));
        $superuser = $this->access->isSuperuser();
        $needle = mb_strtolower(trim($search));

        $records = [];
        $more = false;
        foreach ($this->trash->records($all && $superuser, Trash::MAX_ENTRIES) as $row) {
            if ($areaId > 0 && (int)$row['area_id'] !== $areaId) continue;
            // protected default field (ApiContext::maskProtected()): only the placeholder -
            // also before the search, so it cannot be used to probe the label
            $label = $this->context->maskedLabel((int)$row['area_id']) ?? $this->label((int)$row['record_id']);
            if ($needle !== '' && !str_contains(mb_strtolower($label), $needle)) continue;
            if (count($records) >= $limit) {
                $more = true;
                break;
            }
            $areaData = $this->backend->areaData((int)$row['area_id']) ?? [];
            $records[] = [
                'record_id'  => (int)$row['record_id'],
                'label'      => $label,
                'area'       => ['area_id' => (int)$row['area_id'], 'label' => $this->context->plain($this->cms->textOrSnippet((string)($areaData['label'] ?? '')))],
                'deleted_at' => $this->context->isoTime((string)$row['changed_at']),
                'deleted_by' => $this->teaser('admin', (int)$row['changed_by']),
                'children'   => (int)$row['children'],
                'expires_at' => $this->expiresAt((string)$row['changed_at']),
            ];
        }
        $result = ['records' => $records, 'templates' => []];
        foreach ($this->trash->templates($all && $superuser, $limit) as $row) {
            if ($areaId > 0 && (int)$row['area_id'] !== $areaId) continue;
            $label = $this->context->plain($this->cms->textOrSnippet((string)$row['label']));
            if ($needle !== '' && !str_contains(mb_strtolower($label . ' ' . $row['name']), $needle)) continue;
            $areaData = $this->backend->areaData((int)$row['area_id']) ?? [];
            $result['templates'][] = [
                'template_id' => (int)$row['template_id'],
                'name'        => (string)$row['name'],
                'label'       => $label,
                'type'        => (string)$row['type'],
                'area'        => ['area_id' => (int)$row['area_id'], 'label' => $this->context->plain($this->cms->textOrSnippet((string)($areaData['label'] ?? '')))],
                'deleted_at'  => $this->context->isoTime((string)$row['changed_at']),
                'deleted_by'  => $this->teaser('admin', (int)$row['changed_by']),
                'expires_at'  => $this->expiresAt((string)$row['changed_at']),
            ];
        }
        if ($superuser && $areaId < 1) {
            $result['areas'] = [];
            foreach ($this->trash->areas($limit) as $row) {
                if ($needle !== '' && !str_contains(mb_strtolower($this->cms->textOrSnippet((string)$row['label'])), $needle)) continue;
                $result['areas'][] = [
                    'area_id'    => (int)$row['area_id'],
                    'label'      => $this->context->plain($this->cms->textOrSnippet((string)$row['label'])),
                    'name'       => (string)$row['name'],
                    'deleted_at' => $this->context->isoTime((string)$row['changed_at']),
                    'deleted_by' => $this->teaser('admin', (int)$row['changed_by']),
                    'subareas'   => (int)$row['subareas'],
                    'records'    => (int)$row['records'],
                    'expires_at' => $this->expiresAt((string)$row['changed_at']),
                ];
            }
        }
        if ($superuser) {
            $result['fields'] = [];
            foreach ($this->trash->fields($limit) as $row) {
                if ($areaId > 0 && (int)$row['area_id'] !== $areaId) continue;
                $label = $this->context->plain($this->cms->textOrSnippet((string)$row['label']));
                if ($needle !== '' && !str_contains(mb_strtolower($label . ' ' . $row['name']), $needle)) continue;
                $areaData = $this->backend->areaData((int)$row['area_id']) ?? [];
                $result['fields'][] = [
                    'field_id'      => (int)$row['field_id'],
                    'label'         => $label,
                    'name'          => (string)$row['name'],
                    'type'          => (string)$row['type'],
                    'area'          => ['area_id' => (int)$row['area_id'], 'label' => $this->context->plain($this->cms->textOrSnippet((string)($areaData['label'] ?? '')))],
                    'deleted_at'    => $this->context->isoTime((string)$row['changed_at']),
                    'deleted_by'    => $this->teaser('admin', (int)$row['changed_by']),
                    'counter_field' => (string)$row['counter_field'],
                    'thumbnails'    => (int)$row['thumbnails'],
                    'expires_at'    => $this->expiresAt((string)$row['changed_at']),
                ];
            }
        }
        return $result + ['more' => $more];
    }

    /**
     * Restore an entry of trash.list - the same path as the module Trash: a record
     * with the descendants deleted with it, an area with its subareas and records, an
     * input field with its counter and thumbnail fields, a template with its file and
     * assignments. Only what trash.list shows to the user (areas and fields: superusers).
     * Large operations run in the background (status background).
     *
     * @param string $table  record | template | area | field
     * @param int    $id     record_id, template_id, area_id resp. field_id
     * @return array  table, id, status (restored | background)
     */
    #[ApiMethod('trash.restore', '#trash.api_restore', write: true, level: ApiMethod::LEVEL_CHANGE)]
    public function restore(string $table, int $id): array
    {
        $this->context->require();
        if (!in_array($table, self::TABLES, true)) {
            throw new ApiException(ApiException::INVALID_PARAM, 'table must be one of ' . implode(', ', self::TABLES));
        }
        $this->cms->errorsReset();
        $status = $this->trash->restore($table, $id);
        if ($status === 'denied') throw new ApiException(ApiException::NOT_FOUND, "{$table} {$id} is not in the trash (see trash.list)");
        // name taken, values taken in the meantime (slug, unique fields): refused, the
        // reasons are in the messages
        if (in_array($status, ['failed', 'edit', 'conflicts'], true)) throw $this->context->exceptionFromCms(ApiException::VALIDATION);
        return ['table' => $table, 'id' => $id, 'status' => $status];
    }

    // ====================

    /** Label of a deleted record: teaser, otherwise the one from the audit log (state at deletion) */
    private function label(int $recordId): string
    {
        $label = $this->teaser('record', $recordId);
        if ($label === '' || $label === $this->cms->snippet('trash.label_record', ['id' => $recordId])) {
            $logged = (string)($this->auditLog->search(['object_type' => 'record', 'object_id' => $recordId], 1, 0)[0]['label'] ?? '');
            if ($logged !== '' && $logged !== '#' . $recordId) $label = $logged;
        }
        return $label !== '' ? $label : $this->cms->snippet('trash.label_record', ['id' => $recordId]);
    }

    private function teaser(string $type, int $id): string
    {
        return $id > 0 ? $this->context->plain($this->backend->teaser($type, $id, linked: false, icon: false)) : '';
    }

    /** When the trash cron job permanently deletes (as Trash::expiresAt(), as ISO 8601) */
    private function expiresAt(string $changedAt): ?string
    {
        $days = max(0, (int)($this->config->get('admin.trash_retention_days') ?? 7));
        $date = (new \DateTimeImmutable($changedAt, new \DateTimeZone('UTC')))->modify("+{$days} days");
        return $this->context->isoTime($date->format('Y-m-d H:i:s'));
    }
}
