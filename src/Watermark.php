<?php
/**
 * Invisible watermark in images (external program image-watermark,
 * https://github.com/andreasmayercode/image-watermark).
 *
 * The program hides a 32-bit number in the frequency domain of an image, in the
 * namespace "camindo-watermark" (flag -namespace). camindo packs a code of one to six
 * characters (A-Z, 0-9 and "-") into that number (codeToId()/idToCode(); codes of
 * camindo-watermark 1.0 stay readable). The code survives scaling, JPEG compression,
 * turning by 90° and mirroring - not cropping. Every instance can have its own code
 * (instance.details.watermark_code); upload and thumbnail fields with the
 * switch details.watermark mark their images with it:
 *
 *     upload field      VirtualFieldsTrait::_saveUploadField() after the EXIF turn
 *     thumbnail field   VirtualFieldsTrait::writeThumbnails() after the converter,
 *                       background thumbnails in TriggerMedia::finalize()
 *     image editing     RecordBackendImageEdit (the result is marked again)
 *
 * Configuration (.camindo.php):
 *
 *     paths.watermark            the program ('' = function off: files stay unmarked;
 *                                configured but not usable: files are saved unmarked,
 *                                with a warning)
 *     paths.watermark_key_file   secret key, created by "camindo.php watermark key"
 *
 * The key decides whether a watermark can be read at all: with another key
 * the detection finds nothing. Never replace it while marked images are in
 * circulation - keep the old one for checking.
 *
 *     paths.watermark_threads    CPU cores of the program (GOMAXPROCS, default 1)
 *
 * Threads: the program is written in Go, which by default starts up to one thread
 * per CPU core and more. On hosts with many cores and a per-user process limit
 * (shared hosting: "failed to create new OS thread") that breaks the run, and with a
 * CPU quota more threads are even slower - so every call gets
 * GOMAXPROCS=paths.watermark_threads (an existing GOMAXPROCS in the environment
 * is kept, see env()).
 *
 * Formats: JPEG and PNG directly; WebP over a lossless intermediate step
 * with ImageMagick (if installed). Other formats (GIF, SVG, AVIF, TIFF …) stay
 * unmarked.
 *
 * @see developer docs, chapter 07 (Media and background processes)
 */
namespace Camindo\Core;

use Camindo\Core\Processors\Magick\Magick;

class Watermark {

    /** Formats the program reads and writes itself */
    public const DIRECT_EXTENSIONS = ['jpg', 'jpeg', 'png'];

    /** Formats the program reads but cannot write: ImageMagick writes them from a PNG */
    public const MAGICK_EXTENSIONS = ['webp'];

    /** JPEG and WebP quality if neither the converter nor the file gives one
        (ImageMagick estimates JPEG quality, but not that of WebP) */
    public const DEFAULT_QUALITY = 92;
    public const DEFAULT_QUALITY_WEBP = 80;

    protected const TIMEOUT = 180;

    /** Namespace of the watermark (part of the key derivation): never change it -
        images marked with it stay readable only with it */
    public const NAMESPACE = 'camindo-watermark';

    /** codeForField() per field id within one request */
    private array $fieldCodes = [];

    public function __construct(
        protected Config $config,
        protected Database $db,
        protected Execute $execute,
        protected Crypt $crypt,
        protected ProcessorFactory $factory,
    ) {}

    /** Path of the program from paths.watermark ('' = not configured) */
    public function binary(): string
    {
        return trim((string)($this->config->get('paths.watermark') ?? ''));
    }

    /** Path of the key file */
    public function keyFile(): string
    {
        return (string)($this->config->get('paths.watermark_key_file') ?? '');
    }

    /** supportsNamespace() per program path within one request */
    private array $namespaceSupport = [];

    /**
     * Is the function ready? Program executable and recent enough (flag -namespace),
     * key file readable.
     *
     * @param ?string $problem  'binary' | 'outdated' | 'key' if not
     */
    public function available(?string &$problem = null): bool
    {
        $problem = null;
        $binary = $this->binary();
        if ($binary === '' || !is_file($binary) || !is_executable($binary)) {
            $problem = 'binary';
            return false;
        }
        if (!$this->supportsNamespace($binary)) {
            $problem = 'outdated';
            return false;
        }
        $key = $this->keyFile();
        if ($key === '' || !is_readable($key) || strlen(trim((string)@file_get_contents($key))) < 8) {
            $problem = 'key';
            return false;
        }
        return true;
    }

    /**
     * Create the key file if it does not exist (32 random bytes, base64, mode 0600).
     *
     * @return bool  true = created, false = existed already or could not be written
     */
    public function createKey(?string &$error = null): bool
    {
        $error = '';
        $file = $this->keyFile();
        if ($file === '') {
            $error = 'paths.watermark_key_file is empty';
            return false;
        }
        if (file_exists($file)) {
            $error = 'exists';
            return false;
        }
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            $error = 'cannot write ' . $file;
            return false;
        }
        @chmod($file, 0600);
        fwrite($handle, base64_encode(random_bytes(32)) . "\n");
        fclose($handle);
        // CLI as root: the web server must be able to read the file
        if (SecretFile::isRoot() && ($user = SecretFile::guessWebUser(dirname($file))) !== null) {
            SecretFile::chown($file, $user);
        }
        return true;
    }

    /** Characters of a code; each is a digit 1-37 in base 38, 0 = end of the code */
    public const CODE_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-';

    /** Longest code: 38^6 = 3 010 936 384 values fit into the 32 bits of the
        program (2^32 = 4 294 967 296), 38^7 not */
    public const CODE_MAX_LENGTH = 6;

    protected const CODE_BASE = 38;

    /** Codes of camindo-watermark 1.0 (until camindo 9.1.10): A-Z and "-" in base 28.
        Their numbers are below 28^6 = 481 890 304; the numbers of the current codes
        start there (CODE_OFFSET + base-38 value, at most 3 492 826 687 < 2^32), so both
        stay apart and images marked before keep their code. */
    protected const LEGACY_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ-';
    protected const LEGACY_BASE = 28;
    protected const CODE_OFFSET = 481890304;

    /**
     * Normalize a code: 1-6 characters A-Z, 0-9 and "-", lower case is converted,
     * surrounding blanks are dropped. null = invalid.
     */
    public static function normalizeCode(string $code): ?string
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z0-9-]{1,' . self::CODE_MAX_LENGTH . '}$/', $code)) return null;
        return $code;
    }

    /**
     * Pack a code into the 32-bit number of the program: CODE_OFFSET plus
     * CODE_MAX_LENGTH digits in base 38, left-aligned, 0 after the last character
     * (end of the code). "A" = CODE_OFFSET + 1·38^5 …  null = invalid code.
     */
    public static function codeToId(string $code): ?int
    {
        $code = self::normalizeCode($code);
        if ($code === null) return null;
        $value = 0;
        for ($i = 0; $i < self::CODE_MAX_LENGTH; $i++) {
            $digit = $i < strlen($code) ? strpos(self::CODE_ALPHABET, $code[$i]) + 1 : 0;
            $value = $value * self::CODE_BASE + $digit;
        }
        return self::CODE_OFFSET + $value;
    }

    /**
     * The code of a number read from an image: from CODE_OFFSET on a current code,
     * below it a code of camindo-watermark 1.0. null = the number is no valid code
     * (no character, too large, or a character after the end).
     */
    public static function idToCode(int $id): ?string
    {
        if ($id < 0 || $id >= self::CODE_OFFSET + self::CODE_BASE ** self::CODE_MAX_LENGTH) return null;
        if ($id < self::CODE_OFFSET) return self::unpackCode($id, self::LEGACY_ALPHABET, self::LEGACY_BASE);
        return self::unpackCode($id - self::CODE_OFFSET, self::CODE_ALPHABET, self::CODE_BASE);
    }

    /** CODE_MAX_LENGTH digits of $value in $base -> code (digit d = $alphabet[d - 1]) */
    private static function unpackCode(int $value, string $alphabet, int $base): ?string
    {
        $digits = [];
        for ($i = 0; $i < self::CODE_MAX_LENGTH; $i++) {
            array_unshift($digits, $value % $base);
            $value = intdiv($value, $base);
        }
        $code = '';
        $ended = false;
        foreach ($digits as $digit) {
            if ($digit === 0) {
                $ended = true;
                continue;
            }
            if ($ended) return null;
            $code .= $alphabet[$digit - 1];
        }
        return $code === '' ? null : $code;
    }

    /**
     * Code with which the files of this field are marked: switch details.watermark
     * of the field and code of the instance of its area. null = no watermark.
     */
    public function codeForField(int $fieldId): ?string
    {
        if ($fieldId < 1) return null;
        if (array_key_exists($fieldId, $this->fieldCodes)) return $this->fieldCodes[$fieldId];
        $this->db->pushResult();
        $this->db->query(
            'SELECT `f`.`details` AS `field_details`, `i`.`details` AS `instance_details` FROM `field` `f`'
            . ' JOIN `area` `a` ON `a`.`area_id` = `f`.`area_id`'
            . ' JOIN `instance` `i` ON `i`.`instance_id` = `a`.`instance_id`'
            . ' WHERE `f`.`field_id` = ?',
            'i', [$fieldId]
        );
        $row = $this->db->fetch() ?: [];
        $this->db->popResult();
        $fieldDetails = json_decode((string)($row['field_details'] ?? ''), true);
        $instanceDetails = json_decode((string)($row['instance_details'] ?? ''), true);
        $code = null;
        if (!empty($fieldDetails['watermark'])) {
            $code = self::normalizeCode((string)($instanceDetails['watermark_code'] ?? ''));
        }
        return $this->fieldCodes[$fieldId] = $code;
    }

    /** Forget the codes read in this request (after changes to fields/instances) */
    public function clearCache(): void
    {
        $this->fieldCodes = [];
    }

    /**
     * Instances that use a code - for the result of a check.
     *
     * @return array  [['instance_id' => int, 'label' => string], …]
     */
    public function instancesForCode(string $code): array
    {
        $this->db->pushResult();
        $this->db->query('SELECT `instance_id`, `label`, `details` FROM `instance` ORDER BY `position`, `instance_id`');
        $rows = $this->db->fetchAll();
        $this->db->popResult();
        $found = [];
        foreach ($rows as $row) {
            $details = json_decode((string)($row['details'] ?? ''), true);
            if (self::normalizeCode((string)($details['watermark_code'] ?? '')) === $code) {
                $found[] = ['instance_id' => (int)$row['instance_id'], 'label' => (string)$row['label']];
            }
        }
        return $found;
    }

    /** ImageMagick processor, if set up (WebP/AVIF) */
    protected function magick(): ?Magick
    {
        try {
            $processor = $this->factory->create('Magick');
        }
        catch (\Throwable) {
            return null;
        }
        return ($processor instanceof Magick && $processor->available()) ? $processor : null;
    }

    /** Can a file of this type be marked? (format only, not whether the program is set up) */
    public function supports(string $mime, string $extension): bool
    {
        $extension = strtolower($extension);
        if ($mime === 'image/gif' || str_contains($mime, 'svg')) return false;
        if (in_array($extension, self::DIRECT_EXTENSIONS, true)) return true;
        return in_array($extension, self::MAGICK_EXTENSIONS, true) && $this->magick() !== null;
    }

    /**
     * Embed the code into a file (in place).
     *
     * @param string $file       absolute path
     * @param string $mime       MIME type of the file
     * @param string $extension  its extension
     * @param string $code       code (normalizeCode())
     * @param int    $quality    JPEG/WebP quality of the result, 0 = that of the file
     *                           (ImageMagick) or DEFAULT_QUALITY(_WEBP)
     * @param ?string $error     reason on failure
     * @return array|null        ['verified' => bool, 'confidence' => float, 'size' => int]
     *                           (verified = false: image with too little texture, the
     *                           code may not be readable reliably); null = error
     */
    public function apply(string $file, string $mime, string $extension, string $code, int $quality = 0, ?string &$error = null): ?array
    {
        $error = '';
        $extension = strtolower($extension);
        $id = self::codeToId($code);
        if ($id === null) {
            $error = 'invalid code';
            return null;
        }
        if (!$this->available($problem)) {
            $error = 'not available (' . $problem . ')';
            return null;
        }
        if (!is_file($file)) {
            $error = 'file not found';
            return null;
        }
        $viaMagick = !in_array($extension, self::DIRECT_EXTENSIONS, true);
        $magick = $this->magick();
        // without a given quality: that of the file itself (ImageMagick estimates it
        // from the quantization tables), so the file does not grow or lose
        if ($quality <= 0 && $magick !== null && in_array($extension, ['jpg', 'jpeg', 'webp'], true)) {
            $quality = (int)($magick->imageInfo($file, $mime, $extension)['quality'] ?? 0);
        }
        if ($quality <= 0) $quality = $extension === 'webp' ? self::DEFAULT_QUALITY_WEBP : self::DEFAULT_QUALITY;
        $quality = min(100, max(50, $quality));
        if ($viaMagick && ($magick === null || !in_array($extension, self::MAGICK_EXTENSIONS, true))) {
            $error = 'format not supported: ' . $extension;
            return null;
        }

        $dir = dirname($file);
        $random = $this->crypt->randomKey(8);
        $tmpOut = $dir . '/.wm-' . $random . '.' . ($viaMagick ? 'png' : $extension);
        $result = $this->run([
            $this->binary(), 'embed', '-json', '-key-file', $this->keyFile(), '-namespace', self::NAMESPACE,
            '-id', (string)$id, '-quality', (string)$quality, '-in', $file, '-out', $tmpOut,
        ], $error);
        if ($result === null || empty($result['ok'])) {
            @unlink($tmpOut);
            return null;
        }

        if ($viaMagick) {
            // lossless intermediate step -> original format with the quality given
            $tmpFinal = $dir . '/.wm-' . $random . '.' . $extension;
            $rendered = $magick->renderEdit($tmpOut, 'image/png', 'png', $tmpFinal, $extension, [], 0, $quality, $magickError);
            @unlink($tmpOut);
            if ($rendered === null) {
                @unlink($tmpFinal);
                $error = 'magick: ' . $magickError;
                return null;
            }
            $tmpOut = $tmpFinal;
        }

        @chmod($tmpOut, fileperms($file) & 0777);
        if (!@rename($tmpOut, $file)) {
            @unlink($tmpOut);
            $error = 'cannot replace ' . basename($file);
            return null;
        }
        clearstatcache(true, $file);
        return [
            'verified'   => !empty($result['verified']),
            'confidence' => (float)($result['confidence'] ?? 0),
            'size'       => (int)filesize($file),
        ];
    }

    /**
     * Check a file for a watermark.
     *
     * @return array|null  JSON of the program ('status' found|present_unreadable|none,
     *                     'id', 'confidence', 'width', 'height' …) plus 'code'
     *                     (idToCode(), only if the number is a valid code) and
     *                     'instances' (instancesForCode()); null = error
     */
    public function detect(string $file, ?string &$error = null): ?array
    {
        $error = '';
        if (!$this->available($problem)) {
            $error = 'not available (' . $problem . ')';
            return null;
        }
        $result = $this->run([
            $this->binary(), 'detect', '-json', '-key-file', $this->keyFile(), '-namespace', self::NAMESPACE, '-in', $file,
        ], $error, [0, 1]);
        if ($result === null) return null;
        if (($result['status'] ?? '') === 'error') {
            $error = (string)($result['error'] ?? 'error');
            return null;
        }
        unset($result['code']);
        if (isset($result['id']) && ($code = self::idToCode((int)$result['id'])) !== null) {
            $result['code'] = $code;
        }
        $result['instances'] = isset($result['code']) ? $this->instancesForCode((string)$result['code']) : [];
        return $result;
    }

    /**
     * Does the program know the flag -namespace (image-watermark 1.0.0 or later)?
     * The former camindo-watermark also reports version 1.0.0 but lacks the flag -
     * every embed would fail. Checked via the help text, once per request.
     */
    protected function supportsNamespace(string $binary): bool
    {
        if (!isset($this->namespaceSupport[$binary])) {
            $exit = $this->execute->execute([$binary, 'help'], $stdout, $stderr, 10, $this->env());
            $this->namespaceSupport[$binary] = $exit === 0 && str_contains((string)$stdout . (string)$stderr, '-namespace');
        }
        return $this->namespaceSupport[$binary];
    }

    /** Version of the program, null = not executable */
    public function version(): ?string
    {
        $binary = $this->binary();
        if ($binary === '' || !is_executable($binary)) return null;
        $exit = $this->execute->execute([$binary, 'version'], $stdout, $stderr, 10, $this->env());
        return $exit === 0 ? trim((string)$stdout) : null;
    }

    /**
     * Environment of the program: limit the Go runtime to paths.watermark_threads
     * cores (default 1), unless GOMAXPROCS is set already.
     */
    protected function env(): array
    {
        if (getenv('GOMAXPROCS') !== false) return [];
        $threads = max(1, (int)($this->config->get('paths.watermark_threads') ?? 1));
        return ['GOMAXPROCS' => (string)$threads];
    }

    /**
     * Run the program and decode its JSON output.
     *
     * @param int[] $okCodes  exit codes that count as success
     */
    protected function run(array $command, ?string &$error, array $okCodes = [0]): ?array
    {
        $exit = $this->execute->execute($command, $stdout, $stderr, self::TIMEOUT, $this->env());
        $json = json_decode(trim((string)$stdout), true);
        if (!in_array($exit, $okCodes, true) || !is_array($json)) {
            $error = trim((string)$stderr) ?: (is_array($json) ? (string)($json['error'] ?? '') : '') ?: 'exit code ' . $exit;
            return null;
        }
        return $json;
    }
}
