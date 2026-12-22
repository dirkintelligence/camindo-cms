<?php
/**
 * Image editing on the info page of a record (extension for RecordBackend).
 *
 * Entry points (scripts in backend/):
 *
 *     record_image_edit.php  -> open()  layer "Image editing" (upload field) or
 *                                       "Define section" (thumbnail field)
 *     ajax_image_edit.php    -> ajax()  function = preview | save | cancel (POST),
 *                                       image (GET: the temporary preview)
 *
 * Only with ImageMagick (processor Magick), on the productive record. While the layer is
 * open, the record is locked like by the input mask - by a row without working copy
 * (Record::lockOnly(), _acquireLock()); "Save" and "Cancel" release it, sign-out
 * too, otherwise it runs out after admin.edit_lock_sec without activity. Every
 * preview renews it; if someone has lifted it in the input mask, saving is refused.
 *
 * UPLOAD FIELD: IMAGE EDITING
 * --------------------
 * Rotate clockwise, midtones (gamma) and a freely chosen section with an optional
 * target size. Every step is calculated from the ORIGINAL (Magick::renderEdit()) into a
 * temporary preview under paths.tmp_dir/image_edit - outside the document root,
 * delivered only by ajax() to the logged-in user with read right, the name derived
 * from the session. Only "Save" replaces the file of the field:
 *
 *     - the unchanged original is kept under {var_dir}/media_source/{field_id}/
 *       {record_id}[_{language_id}].{ext} (outside the document root) - the next
 *       editing starts from it again
 *     - the settings are stored in `data_fil`.data as "edit"
 *       ({rotate, gamma, crop, width, height}, Magick::normalizeEdit())
 *     - size, dimensions, version (new address) change; the thumbnails are generated
 *       anew, sections chosen for them by hand are applied again
 *
 * A new upload into the field writes `data_fil`.data anew ({}): the settings are gone,
 * the kept original is discarded with the next editing.
 *
 * THUMBNAIL FIELD: DEFINE SECTION
 * --------------------
 * Only if the converter that generates the thumbnail is an ImageMagick converter with
 * target width and/or height in pixels (VirtualFieldsTrait::effectiveConverter()). The box
 * has their aspect ratio - with only one of them that of the source - and lies on the
 * source file of the thumbnail; it is stored as
 * fractions in `data_fil`.data of the thumbnail as "crop" and applied by
 * writeThumbnails() (details.manual_crop) - also with every later regeneration, until
 * a new upload.
 *
 * The work (load and check, lock, render, save) is done by ImageEditService - the
 * same code as for the API (record.image_edit, record.thumbnail_crop); this class is the
 * interface: layer, ajax, the temporary preview of the session.
 *
 * @see ImageEditService
 * @see Camindo\Core\Processors\Magick\Magick::renderEdit()
 * @see Camindo\Core\VirtualFieldsTrait::regenerateThumbnails()
 */
namespace Camindo\Core\Modules\Record;

use Camindo\Core\Backend;
use Camindo\Core\Cms;
use Camindo\Core\Config;
use Camindo\Core\Crypt;
use Camindo\Core\Database;
use Camindo\Core\InstanceCache;
use Camindo\Core\MassDeletion;
use Camindo\Core\Session;
use Camindo\Core\System;
use Camindo\Core\Modules\Area\Area;
use Camindo\Core\Processors\Magick\Magick;

class RecordBackendImageEdit extends RecordBackend {

    /** Longest side of the preview in pixels */
    public const PREVIEW_MAX = 1600;

    /** Temporary previews older than this are removed when a layer opens */
    protected const PREVIEW_MAX_AGE = 86400;

    public function __construct(
        Config $config,
        Backend $backend,
        Crypt $crypt,
        Session $session,
        Database $db,
        System $system,
        Cms $cms,
        MassDeletion $massDeletion,
        Area $area,
        Record $record,
        InstanceCache $instanceCache,
        RecordService $service,
        RecordPresenter $presenter,
        private ImageEditService $imageEdit,
    )
    {
        parent::__construct($config, $backend, $crypt, $session, $db, $system, $cms, $massDeletion, $area, $record,
            $instanceCache, $service, $presenter);
    }

    // ====================
    // Info page

    /**
     * Links below the file name in the folded details of a file field (info page,
     * Backend::$fileActionHook): "Image editing" for upload fields, "Define section"
     * for thumbnail fields - each only if ImageMagick can do it.
     *
     * @param array    $value           file metadata (`data_fil` / cache entry)
     * @param int      $id              record id
     * @param array    $colDef          field definition (virtual schema)
     * @param int|null $fileLanguageId  language of the file (null: single-language)
     */
    public function fileActions(array $value, int $id, array $colDef, ?int $fileLanguageId): string
    {
        if (empty($value['size']) || !empty($value['token']) || !empty($value['temporary'])) return '';
        $fieldId = (int)($colDef['field_id'] ?? 0);
        if ($fieldId < 1) return '';
        if ($fileLanguageId !== null && !$this->backend->access()->languageWrite($fileLanguageId)) return '';
        $mode = $this->imageEdit->mode($colDef, (array)$value, $id, $fileLanguageId);
        if ($mode === null) return '';
        $url = 'Record/record_image_edit.php?id=' . $id . '&field_id=' . $fieldId
            . '&lang=' . ($fileLanguageId === null ? '' : $fileLanguageId);
        return $this->backend->template('record.file_image_action', [
            '{icon}' => $mode === 'edit' ? 'tune' : 'crop',
            '{label}' => $mode === 'edit' ? '{#record.image_edit_link}' : '{#record.image_crop_link}',
            '{script}' => 'cApp.layers.add(' . $this->backend->jsString($url) . ')',
        ]);
    }

    // ====================
    // Layer

    /**
     * Layer "Image editing" / "Define section" (record_image_edit.php).
     *
     * Request: id (productive record), field_id, lang ('' = single-language file)
     */
    public function open(): void
    {
        echo $this->backend->template('container_header');
        $target = $this->_load(true);
        if ($target === null) {
            $this->errors();
            echo $this->backend->template('container_footer');
            return;
        }
        $isEdit = $target['mode'] === 'edit';
        $this->backend->setNaviLabel($isEdit ? '#record.image_edit_title' : '#record.image_crop_title');

        // the lock is a change: only via POST (like the check-out of the input mask) -
        // a GET (bookmark, F5, back button) shows a placeholder with a button
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST' && PHP_SAPI !== 'cli') {
            $elementId = 'c9-open-' . bin2hex(random_bytes(6));
            echo $this->backend->template('record.image_edit_open_stub', [
                '{element_id}' => $elementId,
                '{button}' => $this->backend->escape($this->cms->snippet($isEdit ? 'record.image_edit_title' : 'record.image_crop_title')),
                '{onclick}' => "cApp.layers.openPost('{$elementId}', true)",
            ]);
            $this->backend->script("cApp.layers.openPost('{$elementId}');");
            echo $this->backend->template('container_footer');
            return;
        }
        $lockId = $this->_acquireLock($target);
        if ($lockId < 1) {
            if ($lockId < 0) $this->errors();
            echo $this->backend->template('container_footer');
            return;
        }
        $this->_cleanupPreviews();

        // first preview: the current settings (edit) resp. the whole source (crop)
        $edit = $isEdit ? $target['edit'] : Magick::normalizeEdit([]);
        $preview = $this->_renderPreview($target, $edit);
        if ($preview === null) {
            $this->record->cancel($lockId);
            $this->errors();
            echo $this->backend->template('container_footer');
            return;
        }

        $colDef = $target['colDef'];
        $label = $this->cms->textOrSnippet((string)(($colDef['label'] ?? '') ?: $colDef['name'] ?? ''));
        echo $this->backend->template('headline1', [
            '{text}' => $this->backend->template('icon', ['{name}' => $isEdit ? 'tune' : 'crop'])
                . ' ' . $this->backend->escape($this->cms->snippet($isEdit ? 'record.image_edit_title' : 'record.image_crop_title')
                . ': ' . $label),
        ]);

        $crop = $isEdit ? null : $this->imageEdit->storedCrop($target);
        $toolbar = $isEdit
            ? $this->backend->template('record.image_edit_toolbar', [
                '{gamma}' => (string)$edit['gamma'],
                '{width}' => $edit['width'] > 0 ? (string)$edit['width'] : '',
                '{height}' => $edit['height'] > 0 ? (string)$edit['height'] : '',
            ])
            : $this->backend->template('record.image_crop_toolbar', [
                '{size}' => $this->_targetSizeText((int)$target['crop']['width'], (int)$target['crop']['height']),
            ]);
        echo $this->backend->template('record.image_edit', [
            '{mode}' => $target['mode'],
            '{lock}' => (string)$lockId,
            '{id}' => (string)$target['id'],
            '{field_id}' => (string)$target['fieldId'],
            '{lang}' => $target['lang'] === null ? '' : (string)$target['lang'],
            '{state}' => $this->backend->escape(json_encode($isEdit ? $edit : ['crop' => $crop], JSON_THROW_ON_ERROR)),
            // crop: aspect ratio of the box - target size, with only width or height
            // that of the source (the preview shows it whole)
            '{ratio}' => $isEdit ? '' : (string)(($target['crop']['width'] > 0 && $target['crop']['height'] > 0)
                ? $target['crop']['width'] / $target['crop']['height']
                : $preview['width'] / max(1, $preview['height'])),
            '{src}' => $this->backend->escape($preview['url']),
            // edit: size of the result; crop: size of the source, the thumbnail size
            // follows from the box and the converter (backend-image-edit.js)
            '{result_label}' => $isEdit ? '{#record.image_result}' : '{#record.image_source_size}',
            '{target}' => $isEdit ? '' : (int)$target['crop']['width'] . ' ' . (int)$target['crop']['height'] . ' '
                . preg_replace('/[^a-z]/', '', $target['crop']['resize_when']) . ' ' . (int)$target['crop']['max_pixels'],
            '{result_width}' => (string)$preview['width'],
            '{result_height}' => (string)$preview['height'],
            '{toolbar}' => $toolbar,
            '{hint}' => $isEdit ? '{#record.image_edit_hint}' : '{#record.image_crop_hint}',
        ]);
        echo $this->backend->template('container_footer');
    }

    /** Target size of the converter as text: "640 × 640 px", "Width: 640 px" … */
    private function _targetSizeText(int $width, int $height): string
    {
        if ($width > 0 && $height > 0) return "{$width} × {$height} px";
        return $width > 0
            ? $this->cms->snippet('record.image_width') . ": {$width} px"
            : $this->cms->snippet('record.image_height') . ": {$height} px";
    }

    /**
     * Ajax entry point (ajax_image_edit.php).
     *
     *     image    GET   the temporary preview (image data)
     *     preview  POST  edit (JSON) -> new preview, response JSON
     *     save     POST  edit (JSON) resp. crop (JSON) -> replace the file / store the
     *                    section, generate the thumbnails, response JSON
     *     cancel   POST  remove the temporary preview
     */
    public function ajax(): void
    {
        $function = (string)($_REQUEST['function'] ?? '');
        if ($function === 'image') {
            $this->_sendPreview();
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        if (!$this->backend->requirePost()) {
            echo json_encode(['ok' => false, 'error' => $this->cms->snippet('error_access_denied')]);
            return;
        }
        $lockId = (int)($_POST['lock'] ?? 0);
        if ($function === 'cancel') {
            // release the lock in any case, also if the file has gone meanwhile
            if ($target = $this->_load(false)) @unlink($this->_previewFile($target));
            $this->_releaseLock($lockId, (int)($_REQUEST['id'] ?? 0));
            echo json_encode(['ok' => true]);
            return;
        }
        $target = $this->_load(true);
        if ($target === null) {
            echo json_encode(['ok' => false, 'error' => strip_tags($this->cms->errorMsg())]);
            return;
        }
        // still our lock? (someone else may have lifted it in the input mask, or it is
        // outdated) - every step renews it
        if (!$this->imageEdit->lockHeld($lockId, $target['id'])) {
            echo json_encode(['ok' => false, 'error' => $this->cms->snippet('record.error_image_edit_lock_lost')]);
            return;
        }
        $input = json_decode((string)($_POST['edit'] ?? ''), true);
        $input = is_array($input) ? $input : [];

        switch ($function) {
            case 'preview':
                if ($target['mode'] !== 'edit') break;
                $preview = $this->_renderPreview($target, Magick::normalizeEdit($input));
                if ($preview === null) {
                    echo json_encode(['ok' => false, 'error' => strip_tags($this->cms->errorMsg())]);
                    return;
                }
                echo json_encode(['ok' => true] + $preview);
                return;

            case 'save':
                $ok = $target['mode'] === 'edit'
                    ? $this->imageEdit->saveEdit($target, Magick::normalizeEdit($input))
                    : $this->imageEdit->saveCrop($target, is_array($input['crop'] ?? null) ? Magick::normalizeCrop($input['crop']) : null);
                @unlink($this->_previewFile($target));
                if (!$ok) {
                    echo json_encode(['ok' => false, 'error' => strip_tags($this->cms->errorMsg())]);
                    return;
                }
                $this->_releaseLock($lockId, $target['id']);
                // files kept without (or with a too weak) watermark: saving went on
                $warnings = [];
                if ($this->imageEdit->watermarkWarning() !== '') {
                    $warnings[] = str_replace('{label}', htmlspecialchars($this->cms->textOrSnippet((string)($target['colDef']['label'] ?? ''))), $this->cms->snippet($this->imageEdit->watermarkWarning()));
                }
                foreach ($this->record->watermarkWarnings() as $warning) {
                    $warnings[] = str_replace('{label}', htmlspecialchars($this->cms->textOrSnippet((string)$warning['label'])), $this->cms->snippet($warning['snippet']));
                }
                echo json_encode(['ok' => true, 'message' => $this->cms->snippet('record.message_image_saved'), 'warnings' => array_values(array_unique($warnings))]);
                return;
        }
        echo json_encode(['ok' => false, 'error' => 'unknown function']);
    }

    // ====================
    // Loading and checks

    /**
     * Record, field and file of the request (id, field_id, lang) with all checks -
     * ImageEditService::load().
     *
     * @return array|null  see ImageEditService::load(); null on error (cms->error)
     */
    private function _load(bool $write): ?array
    {
        $lang = trim((string)($_REQUEST['lang'] ?? ''));
        return $this->imageEdit->load((int)($_REQUEST['id'] ?? 0), (int)($_REQUEST['field_id'] ?? 0),
            ($lang === '' || !ctype_digit($lang)) ? null : (int)$lang, $write);
    }

    // ====================
    // Edit lock

    /**
     * Lock the record for the time of the editing - like the input mask, but
     * without a working copy (Record::lockOnly()). Someone else's lock: notice with
     * the button "Lift lock" (request unlock=1, the other person can then no longer
     * save, as in the input mask). An input mask of one's own still open: error.
     *
     * @return int  id of the lock; 0 = notice shown, -1 = error (cms->error)
     */
    private function _acquireLock(array $target): int
    {
        if (empty($_REQUEST['unlock']) && ($lock = $this->imageEdit->lockConflict($target))) {
            $text = strtr($this->cms->snippet('record.alert_record_locked'), [
                '{admin_name}' => $this->backend->teaser('admin', $lock['admin_id']),
                '{changed_at}' => $this->cms->_formatDate($this->cms->utcToUserTZ(substr($lock['changed_at'], 0, 19))),
            ]);
            echo $this->backend->template('record.image_edit_locked', [
                '{text}' => $text,
                '{script}' => 'cApp.layers.replacePost(' . $this->backend->jsString('Record/record_image_edit.php?id='
                    . $target['id'] . '&field_id=' . $target['fieldId'] . '&lang=' . ($target['lang'] ?? '') . '&unlock=1') . ')',
            ]);
            return 0;
        }
        // an input mask of one's own (working copy with working state) is not taken away
        if ($this->imageEdit->ownMaskOpen($target)) {
            $this->cms->error($this->cms->snippet('record.error_image_edit_locked'));
            return -1;
        }
        $lockId = $this->imageEdit->lock($target);
        return $lockId > 0 ? $lockId : -1;
    }

    /**
     * Release the lock (Save, Cancel) - only a lock row of this record; Record::cancel()
     * deletes only rows of the session admin.
     */
    private function _releaseLock(int $lockId, int $recordId): void
    {
        $this->imageEdit->releaseLock($lockId, $recordId);
    }

    // ====================
    // Preview

    /**
     * Calculate the preview from the source into the temporary file.
     *
     * @return array|null  ['url', 'width', 'height' (size of the result in full
     *                      resolution), 'preview_width', 'preview_height']
     */
    private function _renderPreview(array $target, array $edit): ?array
    {
        $result = $this->imageEdit->render($target, $edit, $this->_previewFile($target), self::PREVIEW_MAX);
        if ($result === null) return null;
        return [
            'url' => $this->config->get('paths.backend') . '/module.php?_path=Record/ajax_image_edit.php&function=image'
                . '&id=' . $target['id'] . '&field_id=' . $target['fieldId']
                . '&lang=' . ($target['lang'] === null ? '' : $target['lang']) . '&t=' . time() . mt_rand(100, 999),
        ] + $result;
    }

    /**
     * Temporary preview of this user for this file - under paths.tmp_dir (not
     * reachable from the web), the name derived from the session: another session
     * neither finds nor overwrites it.
     */
    private function _previewFile(array $target): string
    {
        $key = hash_hmac('sha256', $target['id'] . '|' . $target['fieldId'] . '|' . ($target['lang'] ?? ''),
            $this->session->csrfToken() . '|' . (int)$this->session->get('admin_id'));
        $extension = in_array(strtolower((string)$target['extension']), ['jpg', 'jpeg'], true) ? 'jpg' : 'png';
        return $this->config->get('paths.tmp_dir') . '/image_edit/' . substr($key, 0, 40) . '.' . $extension;
    }

    /**
     * Deliver the temporary preview (GET, read right on the record).
     */
    private function _sendPreview(): void
    {
        $target = $this->_load(false);
        $file = $target ? $this->_previewFile($target) : '';
        if ($file === '' || !is_file($file)) {
            http_response_code(404);
            return;
        }
        header('Content-Type: ' . (str_ends_with($file, '.jpg') ? 'image/jpeg' : 'image/png'));
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        readfile($file);
    }

    /** Remove forgotten previews (layer closed without "Cancel") */
    private function _cleanupPreviews(): void
    {
        $dir = $this->config->get('paths.tmp_dir') . '/image_edit';
        foreach (glob($dir . '/*.{jpg,png}', GLOB_BRACE) ?: [] as $file) {
            if (filemtime($file) < time() - self::PREVIEW_MAX_AGE) @unlink($file);
        }
    }
}
