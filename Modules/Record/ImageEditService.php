<?php
/**
 * The work of the image editing - without interface: load and check, lock, render,
 * save (upload field: rotate, midtones, section with target size; thumbnail field:
 * the section). Used by the backend (RecordBackendImageEdit, the layer) and the API
 * (RecordApi: record.image_edit, record.thumbnail_crop) - the same code, so that the
 * two cannot drift apart.
 *
 * How the editing works (original kept under media_source, settings in
 * `data_fil`.data, thumbnails generated anew): see RecordBackendImageEdit.
 *
 * Errors go to Cms::errors (like the dataset classes); the callers turn them into a
 * message of their own (backend) or an ApiException (API).
 *
 * @see RecordBackendImageEdit
 * @see Camindo\Core\Processors\Magick\Magick::renderEdit()
 */
namespace Camindo\Core\Modules\Record;

use Camindo\Core\Access;
use Camindo\Core\Cms;
use Camindo\Core\Config;
use Camindo\Core\Crypt;
use Camindo\Core\Database;
use Camindo\Core\Session;
use Camindo\Core\System;
use Camindo\Core\Processors\Magick\Magick;

class ImageEditService
{
    /** Snippet of a watermark problem of the last saveEdit(), '' = none */
    private string $watermarkWarning = '';

    public function __construct(
        private Record $record,
        private RecordService $service,
        private Cms $cms,
        private Config $config,
        private Database $db,
        private Crypt $crypt,
        private Session $session,
        private System $system,
        private Access $access,
    )
    {
    }

    // ====================
    // What is possible

    /**
     * Which editing does a file allow: 'edit' (upload field), 'crop' (thumbnail field
     * of an ImageMagick converter with target width and/or height), null = none.
     */
    public function mode(array $colDef, array $value, int $id, ?int $fileLanguageId): ?string
    {
        if (($colDef['type'] ?? '') !== 'file') return null;
        $magick = $this->record->magickProcessor();
        if ($magick === null) return null;
        $mime = (string)($value['mime_type'] ?? '');
        $extension = (string)($value['extension'] ?? '');
        if (($colDef['display_type'] ?? '') !== 'thumbnail') {
            return $magick->canEdit($mime, $extension) ? 'edit' : null;
        }
        return $this->cropTarget($colDef, $id, $fileLanguageId) !== null ? 'crop' : null;
    }

    /**
     * Thumbnail field: source file and target size, if a section can be chosen.
     *
     * @return array|null  ['parent' => `data_fil` row of the source, 'parent_field_id',
     *                      'width', 'height' (target size of the converter), 'resize_when', 'max_pixels']
     */
    public function cropTarget(array $colDef, int $id, ?int $fileLanguageId): ?array
    {
        $parentFieldId = (int)($colDef['parent_field_id'] ?? 0);
        if ($parentFieldId < 1) return null;
        $parent = $this->record->fileRow($id, $parentFieldId, $fileLanguageId);
        if (!$parent || empty($parent['size']) || (string)($parent['token'] ?? '') !== '') return null;
        $mime = (string)$parent['mime_type'];
        $extension = (string)$parent['extension'];
        $converter = $this->record->effectiveConverter((int)$colDef['field_id'], $mime, $extension);
        if ($converter === null || !($converter['instance'] instanceof Magick)) return null;
        $details = (array)$converter['details'];
        $width = (int)($details['width'] ?? 0);
        $height = (int)($details['height'] ?? 0);
        // target width and/or height in pixels (only one: the box keeps the aspect
        // ratio of the source)
        if (($width < 1 && $height < 1) || ($details['unit'] ?? 'px') === 'percent') return null;
        if (!$converter['instance']->canCrop($mime, $extension)) return null;
        return ['parent' => $parent, 'parent_field_id' => $parentFieldId, 'width' => $width, 'height' => $height,
            'resize_when' => (string)($details['resize_when'] ?? 'always'), 'max_pixels' => (int)($details['max_pixels'] ?? 0)];
    }

    // ====================
    // Loading and checks

    /**
     * Record, field and file with all checks: the same rights as for the input mask
     * (RecordService::loadForAction(): area, with $write also the status; plus the
     * language of the file), file field of the area, editing possible. The edit lock is checked by the callers
     * (lockConflict(), lockHeld()).
     *
     * @param int      $id              productive record
     * @param int      $fieldId         upload or thumbnail field
     * @param int|null $fileLanguageId  language of the file (null: single-language)
     * @return array|null  ['id', 'fieldId', 'lang', 'mode', 'data', 'colDef', 'row', 'magick',
     *                      'source' (absolute path to calculate from), 'mime', 'extension',
     *                      'edit' (stored settings), 'crop' (cropTarget())]
     *                     null on error (Cms::error)
     */
    public function load(int $id, int $fieldId, ?int $fileLanguageId, bool $write): ?array
    {
        $lang = $fileLanguageId;
        if ($id < 1 || $fieldId < 1) {
            $this->cms->error($this->cms->snippet('record.error_image_edit_unsupported'));
            return null;
        }
        if (!$data = $this->service->loadForAction($id, $write ? 'edit' : 'read')) return null;
        $areaId = (int)$data['area_id'];
        if ($lang !== null && !($write ? $this->access->languageWrite($lang) : $this->access->languageRead($lang))) {
            $this->cms->error($this->cms->snippet('error_access_denied'));
            return null;
        }
        $colDef = null;
        foreach ($this->record->virtualSchema($areaId, false) as $name => $def) {
            if ((int)($def['field_id'] ?? 0) === $fieldId && ($def['type'] ?? '') === 'file') {
                $colDef = $def + ['name' => (string)$name];
                break;
            }
        }
        $row = $colDef ? $this->record->fileRow($id, $fieldId, $lang) : null;
        $mode = ($colDef && $row) ? $this->mode($colDef, $row, $id, $lang) : null;
        $magick = $this->record->magickProcessor();
        if ($mode === null || $magick === null || empty($row['size'])) {
            $this->cms->error($this->cms->snippet('record.error_image_edit_unsupported'));
            return null;
        }

        $mediaDir = (string)$this->config->get('paths.media_dir');
        $target = [
            'id' => $id, 'fieldId' => $fieldId, 'lang' => $lang, 'mode' => $mode, 'data' => $data,
            'colDef' => $colDef, 'row' => $row, 'magick' => $magick,
            'edit' => Magick::normalizeEdit([]), 'crop' => null,
        ];
        if ($mode === 'edit') {
            // calculate from the kept original, if the stored settings belong to it
            $target['mime'] = (string)$row['mime_type'];
            $target['extension'] = (string)$row['extension'];
            $target['source'] = $mediaDir . '/' . $this->cms->mediaPath($fieldId, $id, $lang, $target['extension']);
            $fileData = json_decode((string)($row['data'] ?? ''), true);
            $original = $this->originalFile($fieldId, $id, $lang, $target['extension']);
            if (is_array($fileData['edit'] ?? null) && is_file($original)) {
                $target['source'] = $original;
                $target['edit'] = Magick::normalizeEdit($fileData['edit']);
            }
        }
        else {
            $target['crop'] = $this->cropTarget($colDef, $id, $lang);
            $parent = $target['crop']['parent'];
            $target['mime'] = (string)$parent['mime_type'];
            $target['extension'] = (string)$parent['extension'];
            $target['source'] = $mediaDir . '/' . $this->cms->mediaPath(
                (int)$target['crop']['parent_field_id'], $id, $lang, $target['extension']);
        }
        if (!is_file($target['source'])) {
            $this->cms->error($this->cms->snippet('error_file_not_found'));
            return null;
        }
        return $target;
    }

    /** The stored section of a thumbnail (null = automatic) */
    public function storedCrop(array $target): ?array
    {
        $data = json_decode((string)($target['row']['data'] ?? ''), true);
        return is_array($data['crop'] ?? null) ? Magick::normalizeCrop($data['crop']) : null;
    }

    // ====================
    // Edit lock

    /**
     * Someone else's edit lock on the record (RecordService::lockInfo()) - null = none.
     *
     * @return array|null  admin_id, changed_at
     */
    public function lockConflict(array $target): ?array
    {
        return $this->service->lockInfo($target['data']) ?: null;
    }

    /** Has the session admin an input mask of their own open on the record (working copy with working state)? */
    public function ownMaskOpen(array $target): bool
    {
        $outdatedAt = gmdate('Y-m-d H:i:s', time() - (int)$this->config->get('admin.edit_lock_sec'));
        $this->db->pushResult();
        try {
            $this->db->query(
                'SELECT 1 FROM `record` `r` WHERE `r`.`tmp` = 1 AND `r`.`deleted` = 0 AND `r`.`origin_id` = ?'
                . ' AND `r`.`changed_by` = ? AND `r`.`changed_at` >= ?'
                . ' AND EXISTS (SELECT 1 FROM `record_cache` `c` WHERE `c`.`record_id` = `r`.`record_id`) LIMIT 1',
                'iis', [$target['id'], (int)$this->session->get('admin_id'), $outdatedAt]
            );
            return $this->db->num_rows > 0;
        }
        finally {
            $this->db->popResult();
        }
    }

    /**
     * Lock the record - like the input mask, but without a working copy
     * (Record::lockOnly()); older locks of one's own image editing become invalid.
     * Sign-out releases it.
     *
     * @return int  id of the lock (0 = failed)
     */
    public function lock(array $target): int
    {
        $lockId = (int)$this->record->lockOnly($target['data']);
        if ($lockId < 1) return 0;
        $this->session->registerWorkingCopy($lockId);
        return $lockId;
    }

    /** Is the lock still ours (someone may have lifted it in the input mask)? Renews it. */
    public function lockHeld(int $lockId, int $recordId): bool
    {
        return $this->record->lockHeld($lockId, $recordId);
    }

    /**
     * Release the lock - only a lock row of this record; Record::cancel() deletes only
     * rows of the session admin.
     */
    public function releaseLock(int $lockId, int $recordId): void
    {
        if ($lockId < 1 || $recordId < 1) return;
        $this->db->pushResult();
        try {
            $this->db->query('SELECT 1 FROM `record` WHERE `record_id` = ? AND `tmp` = 1 AND `origin_id` = ?',
                'ii', [$lockId, $recordId]);
            $found = $this->db->num_rows > 0;
        }
        finally {
            $this->db->popResult();
        }
        if ($found) $this->record->cancel($lockId);
    }

    // ====================
    // Preview

    /**
     * Calculate a preview of $edit from the source into $file (at most $maxSide pixels
     * per side, without metadata).
     *
     * @return array|null  ['width', 'height' (size of the result in full resolution),
     *                      'preview_width', 'preview_height'] - null on error (Cms::error)
     */
    public function render(array $target, array $edit, string $file, int $maxSide): ?array
    {
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, (int)($this->config->get('permissions.dir') ?? 0775), true);
        /** @var Magick $magick */
        $magick = $target['magick'];
        $info = $magick->imageInfo($target['source'], $target['mime'], $target['extension']);
        $preview = $info === null ? null : $magick->renderEdit(
            $target['source'], $target['mime'], $target['extension'], $file,
            pathinfo($file, PATHINFO_EXTENSION), $edit, $maxSide, 85, $error
        );
        if ($preview === null) {
            $this->cms->error($this->cms->snippet('record.error_image_edit_failed'));
            if (!empty($error)) $this->system->log('error', 'Image editing: ' . $error);
            return null;
        }
        [$width, $height] = $this->resultSize($info, $edit);
        return ['width' => $width, 'height' => $height, 'preview_width' => $preview['width'], 'preview_height' => $preview['height']];
    }

    /** Size of the source as shown (after the EXIF orientation) - null if unreadable */
    public function sourceSize(array $target): ?array
    {
        /** @var Magick $magick */
        $magick = $target['magick'];
        $info = $magick->imageInfo($target['source'], $target['mime'], $target['extension']);
        return $info === null ? null : [(int)$info['width'], (int)$info['height']];
    }

    /**
     * Size of the result in full resolution - like Magick::renderEdit() calculates it.
     *
     * @param array $info  Magick::imageInfo() of the source (aligned)
     * @return array       [width, height]
     */
    public function resultSize(array $info, array $edit): array
    {
        $w = (int)$info['width'];
        $h = (int)$info['height'];
        if ($edit['rotate'] === 90 || $edit['rotate'] === 270) [$w, $h] = [$h, $w];
        if ($edit['crop'] !== null && ($box = Magick::cropBox($edit['crop'], $w, $h)) !== null) {
            [$w, $h] = [$box[2], $box[3]];
            if ($edit['width'] > 0 && $edit['height'] > 0) {
                [$w, $h] = [$edit['width'], $edit['height']];
            }
            elseif ($edit['width'] > 0) {
                [$w, $h] = [$edit['width'], max(1, (int)round($h * $edit['width'] / $w))];
            }
            elseif ($edit['height'] > 0) {
                [$w, $h] = [max(1, (int)round($w * $edit['height'] / $h)), $edit['height']];
            }
        }
        return [$w, $h];
    }

    // ====================
    // Saving

    /** Snippet key of a watermark problem of the last saveEdit() ('' = none) */
    public function watermarkWarning(): string
    {
        return $this->watermarkWarning;
    }

    /**
     * Kept original of an edited upload file (outside the document root).
     */
    public function originalFile(int $fieldId, int $recordId, ?int $lang, string $extension): string
    {
        return $this->record->imageOriginalPath($fieldId, $recordId, $lang, $extension);
    }

    /**
     * Upload field: calculate the file anew from the original with $edit, store the
     * settings, generate the thumbnails.
     */
    public function saveEdit(array $target, array $edit): bool
    {
        return $this->record->logged((int)$target['id'], fn() => $this->storeEdit($target, $edit));
    }

    /** saveEdit() without the entry in the audit log */
    private function storeEdit(array $target, array $edit): bool
    {
        $this->watermarkWarning = '';
        $id = $target['id'];
        $fieldId = $target['fieldId'];
        $lang = $target['lang'];
        $extension = $target['extension'];
        $mediaFile = $this->config->get('paths.media_dir') . '/' . $this->cms->mediaPath($fieldId, $id, $lang, $extension);
        $original = $this->originalFile($fieldId, $id, $lang, $extension);
        $fileData = json_decode((string)($target['row']['data'] ?? ''), true);
        $fileData = is_array($fileData) ? $fileData : [];
        $edited = is_array($fileData['edit'] ?? null) && $target['source'] === $original;
        $unchanged = $edit === Magick::normalizeEdit([]);

        if ($unchanged && !$edited) return true;   // nothing to do
        /** @var Magick $magick */
        $magick = $target['magick'];

        if (!$edited) {
            // first editing (or after a new upload): keep the current file as original
            if (!is_dir(dirname($original))) @mkdir(dirname($original), (int)($this->config->get('permissions.dir') ?? 0775), true);
            if (!@copy($mediaFile, $original)) {
                $this->cms->error($this->cms->snippet('record.error_image_edit_failed'));
                return false;
            }
        }

        if ($unchanged) {
            // all settings undone: the original comes back
            $tmpFile = $mediaFile . '.' . $this->crypt->randomKey(8) . '.tmp';
            if (!@copy($original, $tmpFile)) {
                $this->cms->error($this->cms->snippet('record.error_image_edit_failed'));
                return false;
            }
            unset($fileData['edit']);
        }
        else {
            $info = $magick->imageInfo($original, $target['mime'], $extension);
            $tmpFile = dirname($mediaFile) . '/.edit-' . $this->crypt->randomKey(8) . '.' . $extension;
            $result = $info === null ? null : $magick->renderEdit($original, $target['mime'], $extension, $tmpFile,
                $extension, $edit, 0, (int)($info['quality'] ?? 0), $error);
            if ($result === null) {
                $this->cms->error($this->cms->snippet('record.error_image_edit_failed'));
                if (!empty($error)) $this->system->log('error', 'Image editing: ' . $error);
                return false;
            }
            $fileData['edit'] = $edit;
            // the section destroys an invisible watermark: mark the result again. If that
            // fails, the edited image is kept unmarked (error log + warning)
            $marked = $this->record->applyWatermark($fieldId, $tmpFile, $target['mime'], $extension,
                (int)($info['quality'] ?? 0), $error);
            if ($marked === null || ($marked !== [] && empty($marked['verified']))) {
                $this->system->log('error', 'Watermark (image editing, field ' . $fieldId . '): '
                    . ($marked === null ? $error : 'too weak to be read back (confidence ' . round((float)($marked['confidence'] ?? 0), 1) . ')'));
                $this->watermarkWarning = $marked === null ? 'warning_watermark' : 'warning_watermark_weak';
            }
        }
        @chmod($tmpFile, (int)($this->config->get('permissions.file') ?? 0664));
        if (!@rename($tmpFile, $mediaFile)) {
            @unlink($tmpFile);
            $this->cms->error($this->cms->snippet('record.error_image_edit_failed'));
            return false;
        }
        clearstatcache(true, $mediaFile);
        if ($unchanged) @unlink($original);

        $info = $magick->imageInfo($mediaFile, $target['mime'], $extension);
        $this->db->query(
            'UPDATE `data_fil` SET `size` = ?, `width` = ?, `height` = ?, `data` = ?, `version` = `version` + 1'
            . ' WHERE `record_id` = ? AND `field_id` = ? AND `file_language_id` <=> ?',
            'iiisiii', [
                (int)filesize($mediaFile), (int)($info['width'] ?? 0), (int)($info['height'] ?? 0),
                json_encode((object)$fileData, JSON_UNESCAPED_UNICODE), $id, $fieldId, $lang,
            ]
        );
        return $this->regenerate($target, $fieldId);
    }

    /**
     * Thumbnail field: store the section (null = automatic again) in all rows of the
     * thumbnail and generate it anew.
     */
    public function saveCrop(array $target, ?array $crop): bool
    {
        return $this->record->logged((int)$target['id'], fn() => $this->storeCrop($target, $crop));
    }

    /** saveCrop() without the entry in the audit log */
    private function storeCrop(array $target, ?array $crop): bool
    {
        $fileData = json_decode((string)($target['row']['data'] ?? ''), true);
        $fileData = is_array($fileData) ? $fileData : [];
        if ($crop === null) unset($fileData['crop']);
        else $fileData['crop'] = $crop;
        $this->db->query(
            'UPDATE `data_fil` SET `data` = ? WHERE `record_id` = ? AND `field_id` = ? AND `file_language_id` <=> ?',
            'siii', [json_encode((object)$fileData, JSON_UNESCAPED_UNICODE), $target['id'], $target['fieldId'], $target['lang']]
        );
        // the thumbnail chain starts at the upload field
        $rootId = (int)$target['crop']['parent_field_id'];
        $schemaVirtual = $this->record->virtualSchema((int)$this->record->load($target['id'])['area_id'], false);
        for ($i = 0; $i < 20; $i++) {
            $parent = null;
            foreach ($schemaVirtual as $def) {
                if ((int)($def['field_id'] ?? 0) === $rootId) $parent = $def;
            }
            if ($parent === null || ($parent['display_type'] ?? '') !== 'thumbnail') break;
            $rootId = (int)($parent['parent_field_id'] ?? 0);
        }
        return $this->regenerate($target, $rootId);
    }

    /**
     * Generate the thumbnails of a source field anew (with the stored sections) and
     * discard the content cache.
     */
    private function regenerate(array $target, int $sourceFieldId): bool
    {
        $data = $this->record->load($target['id']);
        $schemaVirtual = $this->record->virtualSchema((int)$data['area_id'], false);
        try {
            $this->record->regenerateThumbnails($target['id'], $schemaVirtual, $sourceFieldId, $target['lang']);
        }
        catch (\Throwable $e) {
            $this->cms->error($this->cms->snippet('record.error_image_edit_failed') . ' ' . strip_tags($e->getMessage()));
            return false;
        }
        $this->db->query('DELETE FROM `record_cache` WHERE `record_id` = ?', 'i', [$target['id']]);
        return true;
    }
}
