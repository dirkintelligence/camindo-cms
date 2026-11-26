# 8 Media: uploads, converters and thumbnails

camindo CMS accepts files via ***upload fields*** and automatically creates from them the
versions that the website needs: reduced images in several sizes, preview images, web-compatible
videos, still images from videos, compressed audio files. Three terms are important here:

| Term | Meaning |
|---|---|
| ***Processor*** | a program module that can convert files – for example “GD library” or “FFmpeg (video)” |
| ***Converter*** | a configured processor: *which* files it converts *how* – for example “Image 800 px wide, JPEG, quality 80” |
| ***Thumbnail field*** | a field that generates a version from the file of another field with one or more converters |

## Processors

The following processors are delivered with the core:

| Processor | Task | Requirement |
|---|---|---|
| GD library | scale, crop, convert images – basic functions without additional software | PHP extension `gd` |
| ImageMagick | images in very many formats (also HEIC, TIFF, PSD), expert mode with your own parameters, also in the background | ImageMagick on the server or PHP extension `imagick` |
| Poppler (PDF) | image of a PDF page as PNG, JPEG or TIFF – without Ghostscript | pdftoppm (package poppler-utils) |
| FFmpeg (video) | convert, scale, compress videos | ffmpeg |
| FFmpeg (audio) | convert audio files, align loudness, excerpts | ffmpeg |
| FFmpeg (preview image) | still image from a video | ffmpeg |

Further processors can be installed later as [components](./10-modules.md#components).
Whether ImageMagick and ffmpeg are found is shown by the module “Tools” on the tab “Server”.

## Setting up converters

You create converters in the module “Media converters”; the module is reserved for superusers. The installation already sets up
the converter ***“Internal Image Preview (GD)”***: it converts every image format the
GD library reads into JPEG images of at most 200 px width and 300 px height.


| Setting | Meaning |
|---|---|
| Processor | which processor does the work |
| Label | name of the converter |
| Included media types | which files the converter applies to: MIME type (`image/jpeg`), group (`image/*`) or extension (`.pdf`), one entry per line |
| Excluded media types | exceptions, for example `image/gif`, so that animated GIFs remain unchanged |
| File extension | format of the generated file, e.g. `.jpg` or `.mp4`; empty = keep the format |
| Conversion options | depending on the processor: width and height, fit or crop, only reduce or only enlarge the size, quality, background color, codec, data rate, excerpt, remove metadata, conversion in the background … |

***Own parameters (expert mode):*** With ImageMagick and FFmpeg you can add parameters of
your own. Paths, URLs and options that write or read further files (such as `-write` or `-i`)
are blocked; camindo CMS then does not save the converter and names the rejected parameter.

***Engine with ImageMagick:*** The setting “Engine” determines what the converter works
with:

| Option | Effect |
|---|---|
| Command line tool | Default. The converter calls the program under `paths.magick`. |
| Imagick library | The converter works with the PHP extension `imagick`; no ImageMagick program is needed on the server. It translates the form values and your own parameters into calls of the extension. |

With the Imagick library:

- Your own parameters must be translatable. The common options are translated, such as
  `-strip`, `-colorspace`, `-resize`, `-crop`, `-extent`, `-gravity`, `-sharpen`,
  `-unsharp`, `-quality`, `-interlace`, `-define jpeg:…`, `-coalesce` and `-layers`.
  camindo CMS rejects any other option when saving and names it.
- The converter does not process SVG and PDF; the next converter of the thumbnail field
  takes over.
- Every conversion runs in a separate PHP process and is aborted after two minutes at the
  latest – a broken or manipulated file blocks neither saving nor a background run. For
  this, `paths.php` must point to the command line PHP. Without that entry, the converter
  converts in the running process, without a time limit and never in the background; the
  detail view of the converter points this out.
- The own security policy of camindo CMS does not reach the extension. The converter
  therefore enforces the file format itself and sets the limits for memory and image
  size; the server's policy still applies.

Image editing on the info page of a record, the rotation on upload and the watermark in
WebP and AVIF files use the command line tool. If no program is entered under
`paths.magick`, they work with the PHP extension `imagick`, provided it is loaded – also
in a separate process with a time limit.

***Background process with ImageMagick:*** With the switch “Convert in the background”
(setting “Background process”), saving a record does not wait for this version. This pays
off for very large images. Until the file is ready, the back end shows a placeholder image;
you can follow the progress in the process overview. The switch applies to both engines and
requires the [cron job](./12-operation.md#cron-jobs). Runs that already work in the
background – “Regenerate thumbnails”, an import in the background – convert directly and do
not start a separate process for each file.

***Size with ImageMagick and the GD library:*** In addition to “Target width” and
“Target height”, four settings determine how the image is brought to this size:

| Setting | Choice | Effect |
|---|---|---|
| Fit to format | Fit the whole image into the format | the whole image fits inside, one side may be shorter |
| | Fill the format completely and crop | fills the format; overhang is cropped at the center |
| | Fill the format completely, let it overhang (^) | fills the format; one side may be longer (nothing is cropped) |
| | Force the exact format, ignore the aspect ratio (!) | width and height exact – the image is distorted in the process |
| Resize | Always / Shrink only / Enlarge only | “Shrink only”: smaller images keep their size – a thumbnail 440 px wide is not scaled up from a 300 px wide image. “Enlarge only”: larger images keep their size |
| Unit | Pixels / Percent of the original (%) | with percent, target width and height are percentage values, e.g. `50` for half the size (only with fit or distort) |
| Maximum number of pixels | number | scales proportionally until width × height equals this value, e.g. `1000000` for one megapixel; applies after target width and height and likewise follows “Resize” – with “Shrink only”, only larger images are reduced, with “Always”, smaller ones are enlarged as well |

Fill, crop, and distort require both dimensions; if one is missing, fit applies.
Cropping with “Shrink only” crops smaller images only to the target format at the center, as far
as the image extends – there is no border in the background color.

***Differences with the GD library:*** Instead of “Fit to format”, there is the
setting “Crop” with only two choices: “Fit entirely into new dimensions” and “Fill new dimensions
completely” (crops at the center). “Resize”, “Unit” and “Maximum number of pixels” work as with
ImageMagick; percent applies only without cropping. One percentage value applies to both
sides; two different percentage values scale width and height separately.

Further settings:

| Setting | Choice | Effect |
|---|---|---|
| Quality | percent | quality of compressed formats such as JPEG; 100 % = best quality, but the largest file |
| Number of colors | number or `TrueColor` | The formats GIF and PNG allow a reduced color palette (at most 256 colors). The number can be entered here, e.g. `2`, `8` or `128`. `TrueColor`: do not reduce the color palette |
| Transparency | keep alpha channel | switched on: transparent areas remain transparent; switched off: they are filled with the background color |
| Background color | hexadecimal value, e.g. `#ffffff` | replaces the transparency if the alpha channel is not kept |

The detail view of a converter shows on the tab “Used by …” which thumbnail fields use it. If a
converter in use is deleted, these fields no longer generate versions – the confirmation warns
about this.

> ***PDF and SVG with ImageMagick:*** camindo CMS allows ImageMagick to work only with its own
> security policy. SVG and PDF are blocked in it until you release them in `.camindo.php`:
>
> ```php
> 'security' => [
>     'magick_allow' => ['svg'],          // or ['svg', 'pdf']
> ],
> ```
>
> As long as SVG or PDF is not allowed, the input mask of a Magick converter says so below the
> media types. For images of PDF pages, the processor Poppler is the safer choice.
>
> ImageMagick reads PDF via Ghostscript, which has repeatedly been a gateway for attacks via
> manipulated files – release it only if you need it. Whether a format really works is shown in the
> detail view of the converter under “Security policy”: the policy of the server can also block it.
> PDF is blocked by many providers; camindo CMS cannot change this. More on this:
> [Operation – securing ImageMagick](./12-operation.md#securing-imagemagick).

### Preview images for PDF

For PDF files, the processor ***Poppler (PDF)*** is recommended instead of ImageMagick:
it uses the program `pdftoppm`, which only renders PDF and runs neither PostScript nor
JavaScript – Ghostscript is not needed. Enter the path in `.camindo.php` under
`paths.pdftoppm`; `pdfinfo` has to be in the same directory (both belong to the package
poppler-utils).

| Setting | Effect |
|---|---|
| Page | number of the page shown; if the file has fewer pages, the last one is used |
| Target width, target height | the page is fitted with its aspect ratio; one value is enough |
| Page area | “Visible area (CropBox)” as in a PDF viewer or “Whole page (MediaBox)” including bleed |
| Annotations | include comments, stamps and form fields |
| Quality | JPEG only |

Possible file extensions are `png`, `jpg` and `tif`. If you need WebP, add another
thumbnail field with this one as its source, with a converter of the GD library or of
ImageMagick. Files that are only named `.pdf` but are not PDF files are passed on to the
next converter of the field. There is deliberately no expert mode: the call parameters
are fixed.

## Thumbnail fields

A thumbnail field (field type “File version (thumbnail)”) has a ***source*** – an upload field or
another thumbnail field – and a sorted list of ***converters***. For each new file, camindo CMS
goes through the converters in turn; the first one whose media types match creates the version.
So a field “preview” can use an image converter for images and a still-image converter for videos.

Thumbnail fields can be ***chained***. Example for a video:

```
video                  upload field
 ├── video_web         FFmpeg (video): MP4/H.264, 1920 px, in the background
 └── video_standbild   FFmpeg (preview image): still image at 10 % of the runtime
      └── video_teaser ImageMagick: 400 × 225 px cropped, JPEG
```

The versions are created when the record is saved, once – not with every interim save.
Images are converted immediately unless the converter works in the background; videos and other complex conversions run as a background process
(for this, the [cron job](./12-operation.md#cron-jobs) must be running). Until then, the back end
shows a placeholder image.

> The placeholder image remains in the view even after the background process has finished – the
> view is only refreshed by clicking the button “Refresh”.
>
> The processor “GD library” does not work in the background. If a version is to be created from a
> file that is itself only generated in the background (for example from the still image of a video),
> use ImageMagick.

### Regenerating thumbnails

If you change the settings of a converter or add a new thumbnail field to an area, this initially
applies only to new uploads. For the existing content, “Tools” → “Data” → “Regenerate thumbnails”
recreates the versions of all records of an area – in the background for many records. To cover
only some records, such as a search result, use the function “Regenerate thumbnails” of
[batch processing](../editors/07-batch-processing.md#regenerate-thumbnails).

## Upload fields

| Setting | Meaning |
|---|---|
| Allowed file types | MIME types or extensions, one entry per line; empty = all permitted |
| Multilingual | one file per language, for example a brochure in each language |
| Signed-in frontend users only | deliver the file only to signed-in frontend users (see [chapter 13](./13-community.md#protected-files)) |
| Embed invisible watermark | images get the watermark code of the instance (see [below](#invisible-watermark)); also available for thumbnail fields |

For security reasons, executable files (`.php`, `.phtml`, `.cgi`, `.sh`, `.htaccess` and others)
are always forbidden, and camindo CMS checks whether the content of a file matches its extension –
another format disguised as `.jpg` is rejected.

### Large files: the upload directory

The size of an upload via the browser is limited by the PHP configuration of the server
(`upload_max_filesize`, `post_max_size`). Larger files – such as videos – are transferred to the
directory `var/upload/` via FTP or SCP. In the input mask and during import, editors select them via
![folder_open](../_/folder_open.svg) “Select file on the server”, the button to the right of each
upload field.

## Invisible watermark

Images can carry an ***invisible watermark***: a code of one to six characters that is part
of the image itself – not of the metadata, which usually gets lost when an image is processed
further. The watermark survives scaling down and up, JPEG compression, turning by 90° and
mirroring. So you can check later which website an image comes from.

How to set it up:

1. The system administrator installs the program `image-watermark` (version 1.0.0 or later)
   on the server, enters its path as `paths.watermark` in the configuration and creates the secret key with
   `php Core/cron/camindo.php watermark key` (see [chapter 12](./12-operation.md)).
2. In the module “Instances”, every instance gets its own ***code*** under ***Watermark***,
   e.g. `GS-NRD` – one to six characters from the letters A–Z, the digits 0–9 and the
   hyphen. Lower case is converted to upper case.
3. In the upload and thumbnail fields whose images should carry the watermark, switch on
   ***Embed invisible watermark***.

From then on, every newly saved image of these fields gets the code of its instance – on upload,
in every version created from it and after image editing on the info page. For existing
thumbnails, “Regenerate thumbnails” is enough; originals that were uploaded before only get the
watermark with the next upload.

Good to know:

- Formats: JPEG and PNG, WebP only with ImageMagick. GIF, SVG and other formats stay unchanged.
- ***Cropping***, rotating and pasting into a collage: a narrow border, a slight rotation or a
  large share of a collage leave the code readable – a synchronization pattern in the image
  shows the check where the original frame was. If a larger part of the image is missing, the
  code can no longer be read reliably. Therefore also switch the watermark on in the thumbnail
  field if the thumbnail shows a clearly different section (for example a square preview image
  from a wide format) – then it is embedded again after cropping.
- Below about 300 px width or 200 px on the short side, the code can no longer be read reliably.
  The watermark is not worth it for very small preview images.
- It cannot be seen on photos. On graphics and screenshots with large areas of one color, slight
  smudges can appear at text and edges.
- If the watermark cannot be embedded – the image is smaller than 64 × 64 px or broken, the
  program or key is missing –, the image is saved anyway, just without a watermark. If an image
  has too little texture (large areas of one color), the watermark may not be readable reliably.
  In both cases a ***warning*** with the name of the field appears when saving, and the cause is
  in the error log (module “Log files”). If the program or key is missing, the instance form
  points this out as well.

You can check an image on the command line with
`php Core/cron/camindo.php watermark detect image.jpg` – the output names the code and the
instance –, in the back end with the module “Watermark” ([chapter 10](./10-modules.md#watermark)) or with
the checking website that comes with the program.

The program, the checking website and the installation instructions are available at
[github.com/andreasmayercode/image-watermark](https://github.com/andreasmayercode/image-watermark)
(downloads under “Releases”). camindo calls it with `-namespace camindo-watermark` and converts
the code into the stored number itself. The program’s checking website therefore needs
`SetEnv IMAGE_WM_NAMESPACE camindo-watermark` and shows the number instead of the code; the
module “Watermark” and `watermark detect` show the code. Images marked with the former
program `camindo-watermark` keep their code.

## Storage and delivery

Files are stored under `public/media/` in the structure
`{instance}/{field}/{record}.{extension}`. The addresses that the templates generate also carry the
original file name, for example `/media/1/12/1977,beach-north.jpg` – good for search engines and for
visitors who save a file.

- ***Domain lock:*** The files of an instance are delivered only via its domains (and the domains of
  the instances that may read them). This prevents files from being linked or displayed unintentionally
  via a foreign website. It is not an access control (see note below).
- ***Trash:*** If a record is deleted, its files go with it into the trash and return when it is restored.
- ***Protected fields:*** Files from fields with “Signed-in frontend users only” are blocked in the
  media directory and are delivered only after a check.

> ***Important: the domain lock is not access protection.***
> Which domain a request addresses is decided by the caller: they can set the host name freely (header
> `Host`). Anyone who knows the address of a file can therefore retrieve it even if they pose as another,
> authorized domain of the same installation. As a result, files of another instance can also be read.
> Complete protection can only be achieved with separate camindo installations;
> cf. the section [No multi-tenancy](./03-instances-and-languages.md#no-multi-tenancy).
>
> ***Confidential files*** are protected exclusively by the field option “Only for signed-in frontend
> users”. The directory of the field is then completely blocked on the server (`Require all denied`).
> Delivery takes place only via `file.php`, and only after a valid session of a frontend user has been
> checked (see [chapter 13](./13-community.md#protected-files)).
