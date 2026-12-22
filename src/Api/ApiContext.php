<?php
/**
 * State of the API in the running process: under which session, via which
 * interface and through which channel work is being done right now - and the translation
 * between the conventions of the stock (Cms::errors, language_id) and those of the
 * API (error list, language codes).
 *
 * INTERFACE AND CHANNEL
 * --------------------
 *     Interface   that of the session (`admin_session`.`interface`): backend, cli, php.
 *                 The group must be allowed to use it (Access::interface()).
 *     Channel     who works via the session - appears in the audit log as
 *                 origin (AuditLog::setContext()); the admin remains the acting party:
 *                     llm        an LLM in the chat of the backend (attach)
 *                     tool       a custom tool from a backend request (attach)
 *                     scheduler  a task of the scheduler (runAs)
 *                     cli, php   the interface itself
 *
 * "Attached" (attach) means: the API works along in the backend session of a
 * logged-in admin. Only then are there preview links (they hang on a
 * backend session, FrontendHandover), and logout() does not end the session.
 *
 * PROTECTED FIELDS MASKED
 * --------------------
 * maskProtected(true) - e.g. the assistant of the module Ai towards an external
 * language model: the API outputs the content of protected fields only as a placeholder
 * (ApiValues, record lists and labels, before/after in the audit history, the full text).
 * Protected are fields of type encrypted (ENCRYPTED_PLACEHOLDER) and fields with the
 * flag "contains personal data" (details.personal, PERSONAL_PLACEHOLDER) - see
 * Field::isPersonal(); a thumbnail field inherits the flag of its upload field. Of a
 * masked file only the file name is replaced, size and type remain. A slug field counts
 * as protected if the default field of its area is (the slug is made from it).
 * In the change history (auditMask()) every value whose field is not a known,
 * unprotected field of the area is masked as well - a renamed or purged field, a record
 * moved from another area. The IP address of an entry is left out.
 * Only the output is masked - reading and saving inside work with the real values.
 * Sending the placeholder back leaves the stored value unchanged (RecordApi,
 * DatasetWriter). Searching by the value of an encrypted field still works (comparison
 * via the HMAC, the content does not come back). end() switches it off.
 *
 * The decision belongs here, at the source: what the API does not output, no tool can
 * pass on by mistake. maskEncrypted() / masksEncrypted() are the former names (aliases).
 *
 * @see Camindo\Core\Api\ApiSession   establishes the state
 * @see Camindo\Core\Api\Api          checks it before each call (require())
 */
namespace Camindo\Core\Api;

use Camindo\Core\Access;
use Camindo\Core\AuditLog;
use Camindo\Core\Cms;
use Camindo\Core\Database;
use Camindo\Core\InstanceCache;
use Camindo\Core\Modules\Area\Field;
use Camindo\Core\Session;

class ApiContext
{
    public const CHANNELS = ['llm', 'tool', 'scheduler', 'cli', 'php'];

    /** Output of an encrypted value with maskProtected() */
    public const ENCRYPTED_PLACEHOLDER = '[encrypted]';

    /**
     * Output of a value of a field with details.personal with maskProtected() - plain
     * text inside, but not passed on. Distinct from ENCRYPTED_PLACEHOLDER, so that a
     * model can tell "encrypted, search only exact" from "readable, but withheld".
     */
    public const PERSONAL_PLACEHOLDER = '[personal data]';

    /** Fields of a backend user whose changes auditMask() lets through */
    private const AUDIT_ADMIN_FIELDS = ['admin_id', 'status_id', 'group_id', 'deleted', 'second_factor',
        'created_at', 'created_by', 'changed_at', 'changed_by'];

    private string $channel = '';
    private bool $attached = false;
    private bool $maskProtected = false;
    private array $warnings = [];

    /** field_id => field row (fieldById()) */
    private array $fieldCache = [];

    /** area_id => [name => placeholder, '' => placeholder of the default field or ''] */
    private array $protectedCache = [];

    /** area_id => [name => true] of all fields, filled with $protectedCache */
    private array $fieldNames = [];

    public function __construct(
        private Cms $cms,
        private Database $db,
        private Session $session,
        private Access $access,
        private AuditLog $auditLog,
        private InstanceCache $instanceCache,
    )
    {
    }

    // ====================
    // State

    /**
     * Start working via the API (ApiSession).
     *
     * @param string $channel   CHANNELS
     * @param bool   $attached  work along in a backend session
     */
    public function begin(string $channel, bool $attached = false): void
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new ApiException(ApiException::INVALID_PARAM, "invalid channel \"{$channel}\"");
        }
        $this->channel = $channel;
        $this->attached = $attached;
        $this->auditLog->setContext($channel);
    }

    /**
     * End working via the API (ApiSession::logout()).
     */
    public function end(): void
    {
        $this->channel = '';
        $this->attached = false;
        $this->maskProtected = false;
        $this->fieldCache = [];
        $this->protectedCache = [];
        $this->fieldNames = [];
        $this->auditLog->setContext('');
    }

    // ====================
    // Masking (see class comment)

    /** Output protected values (encrypted, details.personal) only as a placeholder */
    public function maskProtected(bool $mask = true): void
    {
        $this->maskProtected = $mask;
    }

    public function masksProtected(): bool
    {
        return $this->maskProtected;
    }

    /** @deprecated former name of maskProtected() */
    public function maskEncrypted(bool $mask = true): void
    {
        $this->maskProtected($mask);
    }

    /** @deprecated former name of masksProtected() */
    public function masksEncrypted(): bool
    {
        return $this->masksProtected();
    }

    /**
     * Is the output of this field masked? Only with maskProtected() and only for
     * protected fields (Field::isPersonal(): encrypted or details.personal). For a
     * thumbnail without $parentColDef the upload field is looked up (parent_field_id).
     *
     * @param array      $colDef        field definition (row of `field` / virtualSchema())
     * @param array|null $parentColDef  for a thumbnail: definition of the upload field
     */
    public function isMasked(array $colDef, ?array $parentColDef = null): bool
    {
        if (!$this->maskProtected) return false;
        if ($parentColDef === null && (string)($colDef['display_type'] ?? '') === 'thumbnail') {
            $parentColDef = $this->fieldById((int)($colDef['parent_field_id'] ?? 0));
        }
        if (Field::isPersonal($colDef, $parentColDef)) return true;
        // the slug repeats the default field ("jane-doe")
        return (string)($colDef['name'] ?? '') === 'slug'
            && isset($this->maskedFields((int)($colDef['area_id'] ?? 0))['']);
    }

    /** Placeholder for a protected field: encrypted or personal data */
    public function placeholder(array $colDef): string
    {
        return (string)($colDef['type'] ?? '') === 'encrypted' ? self::ENCRYPTED_PLACEHOLDER : self::PERSONAL_PLACEHOLDER;
    }

    /** One of the placeholders (and nothing else) */
    public function isPlaceholder(mixed $value): bool
    {
        return $value === self::ENCRYPTED_PLACEHOLDER || $value === self::PERSONAL_PLACEHOLDER;
    }

    /**
     * Masked output of a protected value: empty stays empty, otherwise the
     * placeholder (also per language resp. per entry).
     */
    public function maskedValue(mixed $value, string $placeholder = self::ENCRYPTED_PLACEHOLDER): mixed
    {
        if (is_array($value)) return array_map(fn($item) => $this->maskedValue($item, $placeholder), $value);
        return ($value === null || $value === '') ? $value : $placeholder;
    }

    /**
     * The protected fields of an area while masking: name => placeholder. The key ''
     * carries the placeholder of the default field (label of a record), if it is
     * protected; then the slug field is included too. Fields in the trash count as well
     * (their values are still in the history). Empty without maskProtected(). For values
     * that only carry the field name (audit entries, auditMask()).
     */
    public function maskedFields(int $areaId): array
    {
        if (!$this->maskProtected || $areaId < 1) return [];
        if (isset($this->protectedCache[$areaId])) return $this->protectedCache[$areaId];
        $rows = [];
        $this->db->pushResult();
        try {
            $this->db->query("SELECT * FROM `field` WHERE `area_id` = ?", 'i', [$areaId]);
            while ($row = $this->db->fetch()) {
                $rows[(int)$row['field_id']] = $row;
                $this->fieldCache[(int)$row['field_id']] = $row;
            }
        }
        finally {
            $this->db->popResult();
        }
        $fields = [];
        $names = [];
        foreach ($rows as $row) {
            $names[(string)$row['name']] = true;
            $parent = $rows[(int)($row['parent_field_id'] ?? 0)] ?? null;
            if (!Field::isPersonal($row, $parent)) continue;
            $fields[(string)$row['name']] = $this->placeholder($row);
            if ($this->bit($row['default_field'] ?? 0) && !$this->bit($row['deleted'] ?? 0)) $fields[''] = $this->placeholder($row);
        }
        if (isset($fields[''], $names['slug'])) $fields['slug'] ??= self::PERSONAL_PLACEHOLDER;
        $this->fieldNames[$areaId] = $names;
        return $this->protectedCache[$areaId] = $fields;
    }

    /** BIT column: "\x00" / "\x01" from Database::fetch() or a number */
    private function bit(mixed $value): bool
    {
        if (is_string($value) && strlen($value) === 1 && ord($value) < 2) return ord($value) === 1;
        return (int)$value === 1;
    }

    /**
     * Masking of the change history (AuditDiff::plainChanges()): a function that returns
     * the placeholder for a changed field or null (value may go out). null without
     * maskProtected().
     *
     *     record    protected fields of the area; also every field the area does not
     *               know (any more) - the entry does not say whether it was protected
     *     admin     everything except status, group and times (name, email, settings)
     *     ai_chat   the names of transferred files
     *
     * @param string $objectType  audit_log.object_type
     * @param int    $areaId      area of the record (0 = unknown: only the meta fields go out)
     */
    public function auditMask(string $objectType, int $areaId): ?\Closure
    {
        if (!$this->maskProtected) return null;
        // multilingual fields are logged per language: "{name}@{code}" (Record::auditSnapshot())
        $name = fn(string $key): string => explode('@', $key, 2)[0];
        if ($objectType === 'record') {
            $masked = $this->maskedFields($areaId);
            $known = $this->fieldNames[$areaId] ?? [];
            return fn(string $key): ?string => $masked[$name($key)]
                ?? (isset($known[$name($key)]) || isset($this->cms->schema[$name($key)]) ? null : self::PERSONAL_PLACEHOLDER);
        }
        if ($objectType === 'admin') {
            return fn(string $key): ?string => in_array($name($key), self::AUDIT_ADMIN_FIELDS, true) ? null : self::PERSONAL_PLACEHOLDER;
        }
        if ($objectType === 'ai_chat') {
            return fn(string $key): ?string => $name($key) === 'file' ? self::PERSONAL_PLACEHOLDER : null;
        }
        return null;
    }

    /** Placeholder for the label of a record of this area (default field protected) or null */
    public function maskedLabel(int $areaId): ?string
    {
        return $this->maskedFields($areaId)[''] ?? null;
    }

    /** Field row by its id (cached; null if unknown) */
    private function fieldById(int $fieldId): ?array
    {
        if ($fieldId < 1) return null;
        if (!array_key_exists($fieldId, $this->fieldCache)) {
            $this->db->pushResult();
            try {
                $this->db->query("SELECT * FROM `field` WHERE `field_id` = ?", 'i', [$fieldId]);
                $this->fieldCache[$fieldId] = $this->db->fetch() ?: null;
            }
            finally {
                $this->db->popResult();
            }
        }
        return $this->fieldCache[$fieldId];
    }

    public function active(): bool
    {
        return $this->channel !== '';
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function attached(): bool
    {
        return $this->attached;
    }

    /** Interface of the session ('' without session) */
    public function interface(): string
    {
        return (string)($this->session->get('interface') ?? '');
    }

    /**
     * Before each call: started, session loaded, rights loaded, interface allowed.
     * Without that Access would be unloaded - and unloaded Access denies nothing.
     *
     * @throws ApiException  NOT_LOGGED_IN
     */
    public function require(): void
    {
        $interface = $this->interface();
        if (!$this->active()
            || (int)$this->session->get('admin_id') < 1
            || !$this->access->isLoaded()
            || $interface === ''
            || !$this->access->interface($interface)
        ) {
            throw new ApiException(ApiException::NOT_LOGGED_IN, $this->cms->snippet('error_access_denied'));
        }
    }

    // ====================
    // Notes

    /** Note on the response of the running call (Api::call(): 'warnings') */
    public function warn(string $message): void
    {
        $this->warnings[] = $message;
    }

    /** Fetch notes and reset them */
    public function takeWarnings(): array
    {
        $warnings = $this->warnings;
        $this->warnings = [];
        return $warnings;
    }

    // ====================
    // Errors

    /**
     * Cms::errors as the error list of the API. Key "field" resp. "field.{language_id}"
     * (multilingual fields) become field + language (code); messages without HTML.
     *
     * @return array  list of ['field' => ?string, 'language' => ?string,
     *                'label' => ?string, 'message' => string]
     */
    public function errorsFromCms(): array
    {
        $list = [];
        foreach ($this->cms->errors as $key => $error) {
            $field = null;
            $language = null;
            if (!is_int($key)) {
                [$field, $languageId] = array_pad(explode('.', (string)$key, 2), 2, null);
                if ($languageId !== null && ctype_digit($languageId)) {
                    $language = $this->languageCode((int)$languageId) ?: $languageId;
                }
            }
            $list[] = [
                'field'    => $field,
                'language' => $language,
                'label'    => isset($error['label']) ? $this->plain($this->cms->textOrSnippet((string)$error['label'])) : null,
                'message'  => $this->plain((string)($error['text'] ?? '')),
            ];
        }
        return $list;
    }

    /**
     * Exception from the collected errors (Cms::errors) - and empty the collection.
     *
     * @param string $errorCode  ApiException code
     */
    public function exceptionFromCms(string $errorCode = ApiException::VALIDATION): ApiException
    {
        $errors = $this->errorsFromCms();
        $message = implode(' | ', array_map(
            fn($e) => ($e['label'] !== null ? $e['label'] . ': ' : '') . $e['message'],
            $errors
        ));
        $this->cms->errorsReset();
        return new ApiException($errorCode, $message, $errors);
    }

    /** Text without HTML and without superfluous whitespace */
    public function plain(string $text): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string)preg_replace('/[ \t]+/', ' ', $text));
    }

    // ====================
    // Time

    /**
     * UTC time taken directly from the database as ISO 8601 with offset in the time zone
     * of the admin ('2026-09-29T16:03:00+02:00') - the output format of the API for values
     * stored in UTC (values from Record::load() see isoLocal()).
     * null resp. '' stay null.
     */
    public function isoTime(?string $utc): ?string
    {
        if ($utc === null || trim($utc) === '') return null;
        $timezone = $this->cms->userTZ !== '' ? $this->cms->userTZ : date_default_timezone_get();
        $date = new \DateTime($utc, new \DateTimeZone('UTC'));
        $date->setTimezone(new \DateTimeZone($timezone));
        return $date->format('Y-m-d\\TH:i:sP');
    }

    /**
     * Time already present in the time zone of the admin (Record::load() and
     * Cms::fetch() convert `timestampl` from UTC), as ISO 8601 with offset.
     */
    public function isoLocal(?string $local): ?string
    {
        if ($local === null || trim($local) === '') return null;
        $timezone = $this->cms->userTZ !== '' ? $this->cms->userTZ : date_default_timezone_get();
        $date = new \DateTime(substr($local, 0, 19), new \DateTimeZone($timezone));
        return $date->format('Y-m-d\\TH:i:sP');
    }

    // ====================
    // Languages

    /**
     * language_id for a language code ('de_DE') or an ID - null if there is no
     * such language. With $instanceId only among the languages of this instance.
     */
    public function languageId(string|int $codeOrId, int $instanceId = 0): ?int
    {
        $languages = $this->languages($instanceId);
        if (is_int($codeOrId) || ctype_digit((string)$codeOrId)) {
            return isset($languages[(int)$codeOrId]) ? (int)$codeOrId : null;
        }
        $code = strtolower(str_replace('-', '_', (string)$codeOrId));
        foreach ($languages as $languageId => $language) {
            if (strtolower((string)$language['code']) === $code) return (int)$languageId;
        }
        return null;
    }

    /** Language code for a language_id ('' if unknown) */
    public function languageCode(int $languageId): string
    {
        return (string)($this->languages()[$languageId]['code'] ?? '');
    }

    /**
     * Languages of an instance resp. of all instances: language_id => language row
     */
    private function languages(int $instanceId = 0): array
    {
        if ($instanceId > 0) return $this->instanceCache->languages($instanceId);
        return $this->instanceCache->languagesOf(array_map('intval', (array)($this->instanceCache->all()['instance_ids'] ?? [])));
    }
}
