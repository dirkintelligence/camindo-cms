# 8 Medien: Uploads, Konverter und Thumbnails

camindo CMS nimmt Dateien über ***Upload-Felder*** entgegen und erzeugt daraus
automatisch die Versionen, die die Website braucht: verkleinerte Bilder in mehreren
Größen, Vorschaubilder, web-taugliche Videos, Standbilder aus Videos, komprimierte
Audiodateien. Drei Begriffe sind dabei wichtig:

| Begriff | Bedeutung |
|---|---|
| ***Prozessor*** | ein Programmbaustein, der Dateien umwandeln kann – etwa „GD Bibliothek“ oder „FFmpeg (Video)“ |
| ***Konverter*** | ein eingestellter Prozessor: *welche* Dateien er *wie* umwandelt – etwa „Bild 800 px breit, JPEG, Qualität 80“ |
| ***Thumbnail-Feld*** | ein Feld, das mit einem oder mehreren Konvertern aus der Datei eines anderen Felds eine Version erzeugt |

## Prozessoren

Mit dem Core werden ausgeliefert:

| Prozessor | Aufgabe | Voraussetzung |
|---|---|---|
| GD Bibliothek | Bilder skalieren, zuschneiden, umwandeln – Basisfunktionen ohne Zusatzsoftware | PHP-Erweiterung `gd` |
| ImageMagick | Bilder in sehr vielen Formaten (auch HEIC, TIFF, PSD), Expertenmodus mit eigenen Parametern, auch im Hintergrund | ImageMagick auf dem Server oder PHP-Erweiterung `imagick` |
| Poppler (PDF) | Bild einer PDF-Seite als PNG, JPEG oder TIFF – ohne Ghostscript | pdftoppm (Paket poppler-utils) |
| FFmpeg (Video) | Videos umwandeln, skalieren, komprimieren | ffmpeg |
| FFmpeg (Audio) | Audiodateien umwandeln, Lautheit angleichen, Ausschnitte | ffmpeg |
| FFmpeg (Vorschaubild) | Standbild aus einem Video | ffmpeg |

Weitere Prozessoren lassen sich als [Komponenten](./10-module.md#komponenten)
nachinstallieren. Ob ImageMagick und ffmpeg gefunden werden, zeigt das Modul
„Werkzeuge“ auf dem Reiter „Server“.

## Konverter einrichten

Konverter legen Sie im Modul „Medienkonverter“ an; das Modul ist Superusern vorbehalten. Die Installation richtet bereits den
Konverter ***„Interne Bildvorschau (GD)“*** ein: Er wandelt alle Bildformate, die die
GD Bibliothek liest, in JPEG-Bilder von höchstens 200 px Breite und 300 px Höhe um.


| Einstellung | Bedeutung |
|---|---|
| Prozessor | welcher Prozessor die Arbeit macht |
| Label | Name des Konverters |
| Eingeschlossene Medientypen | auf welche Dateien der Konverter anspringt: MIME-Typ (`image/jpeg`), Gruppe (`image/*`) oder Endung (`.pdf`), eine Angabe je Zeile |
| Ausgeschlossene Medientypen | Ausnahmen, etwa `image/gif`, damit animierte GIFs unverändert bleiben |
| Dateiendung | Format der erzeugten Datei, z. B. `.jpg` oder `.mp4`; leer = Format beibehalten |
| Konvertierungsoptionen | je nach Prozessor: Breite und Höhe, Einpassen oder Zuschneiden, Größe nur verkleinern bzw. vergrößern, Qualität, Hintergrundfarbe, Codec, Datenrate, Ausschnitt, Metadaten entfernen, Umwandlung im Hintergrund … |

***Eigene Parameter (Expertenmodus):*** Bei ImageMagick und FFmpeg können Sie zusätzliche
Parameter angeben. Gesperrt sind Pfade, URLs und Optionen, die weitere Dateien schreiben oder
lesen (etwa `-write` oder `-i`); camindo CMS speichert den Konverter dann nicht und nennt den
beanstandeten Parameter.

***Ausführung bei ImageMagick:*** Die Einstellung „Ausführung“ legt fest, womit der Konverter
arbeitet:

| Auswahl | Wirkung |
|---|---|
| Kommandozeilen-Werkzeug | Standard. Der Konverter ruft das Programm unter `paths.magick` auf. |
| Imagick-Library | Der Konverter arbeitet mit der PHP-Erweiterung `imagick`, ein ImageMagick-Programm auf dem Server ist nicht nötig. Er übersetzt die Formularwerte und die eigenen Parameter in Aufrufe der Erweiterung. |

Mit der Imagick-Library gilt:

- Eigene Parameter müssen übersetzbar sein. Übersetzt werden die gängigen Optionen, etwa
  `-strip`, `-colorspace`, `-resize`, `-crop`, `-extent`, `-gravity`, `-sharpen`,
  `-unsharp`, `-quality`, `-interlace`, `-define jpeg:…`, `-coalesce` und `-layers`. Eine
  andere Option lehnt camindo CMS beim Speichern ab und nennt sie.
- SVG und PDF verarbeitet der Konverter nicht; dafür ist der nächste Konverter des
  Thumbnail-Felds zuständig.
- Jede Umwandlung läuft in einem eigenen PHP-Prozess und wird nach spätestens zwei
  Minuten abgebrochen – eine defekte oder manipulierte Datei blockiert so weder das
  Speichern noch einen Hintergrundlauf. Dafür muss `paths.php` auf das PHP der
  Kommandozeile zeigen. Fehlt der Eintrag, wandelt der Konverter im laufenden Prozess um,
  ohne Zeitlimit und nie im Hintergrund; die Detailansicht des Konverters weist darauf hin.
- Die eigene Sicherheits-Policy von camindo CMS erreicht die Erweiterung nicht. Der
  Konverter erzwingt deshalb selbst das Dateiformat und setzt die Grenzen für Speicher
  und Bildgröße; die Policy des Servers gilt weiterhin.

Die Bildbearbeitung auf der Info-Seite eines Datensatzes, die Drehung beim Hochladen und
das Wasserzeichen in WebP- und AVIF-Dateien nutzen das Kommandozeilen-Werkzeug. Ist unter
`paths.magick` kein Programm eingetragen, arbeiten sie mit der PHP-Erweiterung `imagick`,
sofern sie geladen ist – ebenfalls in einem eigenen Prozess mit Zeitlimit.

***Hintergrundprozess bei ImageMagick:*** Mit dem Schalter „Im Hintergrund umwandeln“
(Einstellung „Hintergrundprozess“) wartet das Speichern eines Datensatzes nicht auf diese
Version. Das lohnt sich für sehr große Bilder. Bis die Datei fertig ist, zeigt das Backend
ein Platzhalterbild; den Fortschritt sehen Sie in der Prozessübersicht. Der Schalter gilt
für beide Arten der Ausführung und setzt den [Cronjob](./12-betrieb.md#cronjobs) voraus.
Läufe, die selbst schon im Hintergrund arbeiten – „Thumbnails neu erzeugen“, ein Import im
Hintergrund –, wandeln direkt um und starten nicht für jede Datei einen eigenen Prozess.

***Größe bei ImageMagick und der GD Bibliothek:*** Neben „Zielbreite“ und
„Zielhöhe“ legen vier Einstellungen fest, wie das Bild auf diese Größe kommt:

| Einstellung | Auswahl | Wirkung |
|---|---|---|
| Anpassung an das Format | Als Ganzes in das Format einpassen | das ganze Bild passt hinein, eine Seite kann kürzer sein |
| | Format ganz ausfüllen und beschneiden | füllt das Format, Überstehendes wird mittig abgeschnitten |
| | Format ganz ausfüllen, überstehen lassen | füllt das Format, eine Seite kann länger sein (nichts wird abgeschnitten) |
| | Genau auf das Format bringen, Seitenverhältnis ignorieren | Breite und Höhe exakt – das Bild wird dabei verzerrt |
| Größe ändern | Immer / Nur verkleinern / Nur vergrößern | „Nur verkleinern“: Kleinere Bilder behalten ihre Größe – ein Thumbnail mit 440 px Breite wird aus einem 300 px breiten Bild nicht hochgerechnet. „Nur vergrößern“: Größere Bilder behalten ihre Größe |
| Einheit | Pixel / Prozent des Originals | mit Prozent sind Zielbreite und -höhe Prozentwerte, z. B. `50` für die halbe Größe (nur mit Einpassen oder Verzerren) |
| Höchstzahl Pixel | Zahl | skaliert proportional, bis Breite × Höhe diesem Wert entspricht, z. B. `1000000` für ein Megapixel; wirkt nach Zielbreite und -höhe und folgt ebenfalls „Größe ändern“ – mit „Nur verkleinern“ werden nur größere Bilder verkleinert, mit „Immer“ auch kleinere vergrößert |

Ausfüllen, Beschneiden und Verzerren brauchen beide Maße; fehlt eines, wird eingepasst.
Beschneiden mit „Nur verkleinern“ schneidet kleinere Bilder nur mittig auf das
Zielformat zu, soweit das Bild reicht – einen Rand in der Hintergrundfarbe gibt es nicht.

***Abweichungen bei der GD Bibliothek:*** Statt „Anpassung an das Format“ gibt es dort
die Einstellung „Beschneiden“ mit nur zwei Auswahlen: „Als Ganzes in neues Format
einpassen“ und „Neues Format ganz ausfüllen“ (beschneidet mittig). „Größe ändern“,
„Einheit“ und „Höchstzahl Pixel“ wirken wie bei ImageMagick; Prozent gilt nur
ohne Beschneiden. Ein Prozentwert gilt für beide Seiten, zwei unterschiedliche
Prozentwerte skalieren Breite und Höhe getrennt.

Weitere Einstellungen:

| Einstellung | Auswahl | Wirkung |
|---|---|---|
| Qualität | Prozent | Qualität bei komprimierten Formaten wie JPEG; 100 % = beste Qualität, aber größte Datei |
| Anzahl Farben | Zahl oder `TrueColor` | Die Formate GIF und PNG erlauben eine reduzierte Farbpalette (höchstens 256 Farben). Die Anzahl kann hier angegeben werden, z. B. `2`, `8` oder `128`. `TrueColor`: Farbpalette nicht reduzieren |
| Transparenz | Alpha-Kanal erhalten | eingeschaltet: transparente Bereiche bleiben transparent; ausgeschaltet: sie werden mit der Hintergrundfarbe gefüllt |
| Hintergrundfarbe | Hexadezimalwert, z. B. `#ffffff` | ersetzt die Transparenz, wenn der Alpha-Kanal nicht erhalten bleibt |

Die Detailansicht eines Konverters zeigt auf dem Reiter „Verwendet von …“, welche
Thumbnail-Felder ihn nutzen. Wird ein verwendeter Konverter gelöscht, erzeugen diese
Felder keine Versionen mehr – die Rückfrage warnt davor.

> ***PDF und SVG mit ImageMagick:*** camindo CMS lässt ImageMagick nur mit einer eigenen
> Sicherheits-Policy arbeiten. SVG und PDF sind darin gesperrt, bis Sie sie in
> `.camindo.php` freigeben:
>
> ```php
> 'security' => [
>     'magick_allow' => ['svg'],          // oder ['svg', 'pdf']
> ],
> ```
>
> Solange SVG oder PDF nicht freigegeben sind, nennt die Eingabemaske eines Magick-Konverters das
> unter den Medientypen. Für Bilder von PDF-Seiten ist der Prozessor Poppler die sicherere Wahl.
>
> PDF liest ImageMagick über Ghostscript, das wiederholt Einfallstor für Angriffe über
> präparierte Dateien war – geben Sie es nur frei, wenn Sie es brauchen. Ob ein Format
> wirklich läuft, zeigt die Detailansicht des Konverters unter „Sicherheits-Policy“:
> Auch die Policy des Servers kann es sperren. PDF ist bei vielen Providern gesperrt,
> das können Sie in camindo CMS nicht ändern. Mehr dazu:
> [Betrieb – ImageMagick absichern](./12-betrieb.md#imagemagick-absichern).

### Vorschaubilder für PDF

Für PDF-Dateien empfiehlt sich der Prozessor ***Poppler (PDF)*** statt ImageMagick:
Er nutzt das Programm `pdftoppm`, das nur PDF darstellt und weder PostScript noch
JavaScript ausführt – Ghostscript wird dafür nicht gebraucht. Tragen Sie den Pfad in
`.camindo.php` unter `paths.pdftoppm` ein; `pdfinfo` muss im selben Verzeichnis liegen
(beides gehört zum Paket poppler-utils).

| Einstellung | Wirkung |
|---|---|
| Seite | Nummer der abgebildeten Seite; hat die Datei weniger Seiten, gilt die letzte |
| Zielbreite, Zielhöhe | die Seite wird mit ihrem Seitenverhältnis eingepasst; eine Angabe genügt |
| Seitenbereich | „Sichtbarer Bereich (CropBox)“ wie in einem PDF-Betrachter oder „Ganze Seite (MediaBox)“ einschließlich Beschnitt |
| Anmerkungen | Kommentare, Stempel und Formularfelder mit abbilden |
| Qualität | nur für JPEG |

Als Dateiendung sind `png`, `jpg` und `tif` möglich. Brauchen Sie WebP, legen Sie ein
weiteres Thumbnail-Feld an, das dieses als Quelle nutzt, mit einem Konverter der GD
Bibliothek oder von ImageMagick. Dateien, die nur `.pdf` heißen, aber keine PDF-Dateien
sind, übergibt der Konverter an den nächsten Konverter des Felds. Ein eigener
Expertenmodus fehlt bewusst: Die Aufrufparameter stehen fest.

## Thumbnail-Felder

Ein Thumbnail-Feld (Feldtyp „Dateiversion (Thumbnail)“) hat eine ***Quelle*** – ein
Upload-Feld oder ein anderes Thumbnail-Feld – und eine sortierte Liste von
***Konvertern***. Für jede neue Datei geht camindo CMS die Konverter der Reihe nach
durch; der erste, dessen Medientypen passen, erzeugt die Version. So kann ein Feld
„vorschau“ für Bilder einen Bildkonverter und für Videos einen Standbild-Konverter
verwenden.

Thumbnail-Felder lassen sich **verketten**. Beispiel für ein Video:

```
video                  Upload-Feld
 ├── video_web         FFmpeg (Video): MP4/H.264, 1920 px, im Hintergrund
 └── video_standbild   FFmpeg (Vorschaubild): Standbild bei 10 % der Laufzeit
      └── video_teaser ImageMagick: 400 × 225 px zugeschnitten, JPEG
```

Die Versionen entstehen beim Speichern des Datensatzes, einmal – nicht bei jedem
Zwischenspeichern. Bilder werden sofort umgewandelt, außer der Konverter arbeitet im
Hintergrund; Videos und andere aufwändige Umwandlungen laufen als Hintergrundprozess (dafür
muss der [Cronjob](./12-betrieb.md#cronjobs) laufen). Bis dahin zeigt das Backend ein
Platzhalterbild.

> Das Platzhalterbild bleibt auch nach Abschluss des Hintergrundprozesses in der Ansicht
> stehen – die Ansicht wird erst durch Klick auf die Schaltfläche „Aktualisieren“ erneuert.
>
> Der Prozessor „GD Bibliothek“ arbeitet nicht im Hintergrund. Soll eine Version aus einer Datei
> entstehen, die selbst erst im Hintergrund erzeugt wird (etwa aus dem Standbild eines Videos),
> verwenden Sie ImageMagick.

### Thumbnails neu erzeugen

Ändern Sie die Einstellungen eines Konverters oder fügen Sie einem Bereich ein neues
Thumbnail-Feld hinzu, gilt das zunächst nur für neue Uploads. Für den Bestand erzeugt
„Werkzeuge“ → „Daten“ → „Thumbnails neu erzeugen“ die Versionen aller Datensätze eines
Bereichs neu – bei vielen Datensätzen im Hintergrund. Nur einen Teil der Datensätze, etwa
ein Suchergebnis, erfassen Sie mit der Funktion „Thumbnails neu erzeugen“ der
[Stapelverarbeitung](../editors/07-stapelverarbeitung.md#thumbnails-neu-erzeugen).

## Upload-Felder

| Einstellung | Bedeutung |
|---|---|
| Erlaubte Dateitypen | MIME-Typen oder Endungen, eine Angabe je Zeile; leer = alle zulässigen |
| Mehrsprachig | je Sprache eine eigene Datei, etwa ein Prospekt je Sprache |
| Nur für angemeldete Frontend-User | Datei nur an angemeldete Frontend-User ausliefern (siehe [Kapitel 13](./13-community.md#geschützte-dateien)) |
| Unsichtbares Wasserzeichen einbetten | Bilder erhalten den Wasserzeichen-Code der Instanz (siehe [unten](#unsichtbares-wasserzeichen)); gibt es auch bei Thumbnail-Feldern |

Aus Sicherheitsgründen sind ausführbare Dateien (`.php`, `.phtml`, `.cgi`, `.sh`,
`.htaccess` u. a.) immer verboten, und camindo CMS prüft, ob der Inhalt einer Datei zu
ihrer Endung passt – ein als `.jpg` getarntes anderes Format wird abgewiesen.

### Große Dateien: das Upload-Verzeichnis

Die Größe eines Uploads über den Browser begrenzt die PHP-Konfiguration des Servers
(`upload_max_filesize`, `post_max_size`). Größere Dateien – etwa Videos – übertragen
Sie per FTP oder SCP in das Verzeichnis `var/upload/`. In der Eingabemaske und beim
Import wählen Redakteure sie über ![folder_open](../_/folder_open.svg) „Datei auf dem Server auswählen“,
die Schaltfläche rechts an jedem Upload-Feld.


## Unsichtbares Wasserzeichen

Bilder können ein ***unsichtbares Wasserzeichen*** tragen: einen Code aus ein bis sechs
Zeichen, der im Bild selbst steckt – nicht in den Metadaten, die beim Weiterverarbeiten
meist verloren gehen. Das Wasserzeichen übersteht Verkleinern, Vergrößern, JPEG-Kompression,
Drehen um 90° und Spiegeln. So lässt sich später prüfen, von welcher Website ein Bild stammt.

So richten Sie es ein:

1. Der Systemadministrator installiert das Programm `image-watermark` (ab Version 1.0.0) auf
   dem Server, trägt den Pfad als `paths.watermark` in die Konfiguration ein und erzeugt den geheimen
   Schlüssel mit `php Core/cron/camindo.php watermark key` (siehe [Kapitel 12](./12-betrieb.md)).
2. Im Modul „Instanzen“ erhält jede Instanz unter ***Wasserzeichen*** einen eigenen ***Code***,
   z. B. `GS-NRD` – ein bis sechs Zeichen aus den Buchstaben A–Z, den Ziffern 0–9 und dem
   Bindestrich. Kleinbuchstaben werden in Großbuchstaben umgewandelt.
3. In den Upload- und Thumbnail-Feldern, deren Bilder das Wasserzeichen tragen sollen,
   schalten Sie ***Unsichtbares Wasserzeichen einbetten*** ein.

Ab dann erhält jedes neu gespeicherte Bild dieser Felder den Code seiner Instanz – beim
Upload, bei jeder erzeugten Version und nach der Bildbearbeitung auf der Info-Seite. Für
vorhandene Thumbnails genügt „Thumbnails neu erzeugen“; bereits hochgeladene Originale
erhalten das Wasserzeichen erst mit dem nächsten Upload.

Gut zu wissen:

- Formate: JPEG und PNG, WebP nur mit ImageMagick. GIF, SVG und andere Formate bleiben
  unverändert.
- ***Zuschneiden***, Drehen und Einfügen in eine Collage: Ein schmaler Rand, eine leichte
  Drehung oder ein großer Anteil an einer Collage lassen den Code lesbar – ein
  Synchronisationsmuster im Bild zeigt der Prüfung, wo der ursprüngliche Bildrahmen lag. Fehlt
  ein größerer Teil des Bildes, ist der Code nicht mehr sicher lesbar. Schalten Sie das
  Wasserzeichen deshalb auch im Thumbnail-Feld ein, wenn das Thumbnail einen deutlich anderen
  Ausschnitt zeigt (etwa ein quadratisches Vorschaubild aus einem Breitformat) – dann wird es
  nach dem Zuschneiden neu eingebettet.
- Unter etwa 300 px Breite bzw. 200 px auf der kurzen Seite ist der Code nicht mehr
  sicher lesbar. Für sehr kleine Vorschaubilder lohnt sich das Wasserzeichen nicht.
- Auf Fotos ist es nicht zu sehen. Bei Grafiken und Screenshots mit großen einfarbigen
  Flächen können an Text und Kanten leichte Schlieren entstehen.
- Lässt sich das Wasserzeichen nicht einbetten – das Bild ist kleiner als 64 × 64 px oder
  beschädigt, Programm oder Schlüssel fehlen –, wird das Bild trotzdem gespeichert, nur ohne
  Wasserzeichen. Hat ein Bild zu wenig Struktur (große einfarbige Flächen), ist das
  Wasserzeichen womöglich nicht sicher lesbar. In beiden Fällen erscheint beim Speichern
  eine ***Warnung*** mit dem Namen des Felds, die Ursache steht im Fehlerprotokoll (Modul
  „Logdateien“). Fehlen Programm oder Schlüssel, weist auch die Instanz-Maske darauf hin.

Prüfen lässt sich ein Bild auf der Kommandozeile mit
`php Core/cron/camindo.php watermark detect bild.jpg` – die Ausgabe nennt den Code und die
Instanz –, im Backend mit dem Modul „Wasserzeichen“ ([Kapitel 10](./10-module.md#wasserzeichen)) oder mit
der Prüf-Website, die zum Programm gehört.

Das Programm, die Prüf-Website und die Anleitung zur Installation gibt es unter
[github.com/andreasmayercode/image-watermark](https://github.com/andreasmayercode/image-watermark)
(Downloads unter „Releases“). camindo ruft es mit `-namespace camindo-watermark` auf und
rechnet den Code selbst in die gespeicherte Zahl um. Die Prüf-Website des Programms braucht
deshalb `SetEnv IMAGE_WM_NAMESPACE camindo-watermark` und zeigt statt des Codes die Zahl;
den Code nennen das Modul „Wasserzeichen“ und `watermark detect`. Bilder, die noch mit dem
früheren Programm `camindo-watermark` markiert wurden, behalten ihren Code.

## Ablage und Auslieferung

Dateien liegen unter `public/media/` in der Struktur
`{instanz}/{feld}/{datensatz}.{endung}`. Die Adressen, die die Templates erzeugen,
tragen zusätzlich den ursprünglichen Dateinamen, etwa
`/media/1/12/1977,strand-nord.jpg` – gut für Suchmaschinen und für Besucher, die
eine Datei speichern.

- ***Domain-Sperre:*** Die Dateien einer Instanz werden nur über deren Domains (und die
  Domains der Instanzen, die sie lesen dürfen) ausgeliefert. Das verhindert, dass
  Dateien versehentlich über eine fremde Website verlinkt oder angezeigt werden.
  Eine Zugriffskontrolle ist es nicht (siehe Hinweis unten).
- ***Papierkorb:*** Wird ein Datensatz gelöscht, wandern seine Dateien mit in den
  Papierkorb und kommen bei einer Wiederherstellung zurück.
- ***Geschützte Felder:*** Dateien aus Feldern mit „Nur für angemeldete Frontend-User“ sind im
  Medienverzeichnis gesperrt und werden nur nach einer Prüfung ausgeliefert.

> ***Wichtig: Die Domain-Sperre ist kein Zugriffsschutz.***
> Welche Domain ein Request anspricht, entscheidet der Aufrufer: Er kann den
> Hostnamen frei setzen (Header `Host`). Wer die Adresse einer Datei kennt, kann sie
> deshalb auch dann abrufen, wenn er sich als eine andere, berechtigte Domain
> derselben Installation ausgibt. Damit sind auch Dateien einer anderen Instanz
> auslesbar.
> Einen vollständigen Schutz erreichen Sie nur mit getrennten camindo-Installationen;
> vgl. Abschnitt [Keine Mandantenfähigkeit](./03-instanzen-und-sprachen.md#keine-mandantenfähigkeit).
>
> ***Vertrauliche Dateien*** schützt ausschließlich die Feldoption „Nur für
> angemeldete Frontend-User“. Das Verzeichnis des Feldes ist dann auf dem Server
> vollständig gesperrt (`Require all denied`). Ausgeliefert wird nur über
> `file.php`, und erst nachdem eine gültige Session eines Frontend-Users geprüft wurde (siehe
> [Kapitel 13](./13-community.md#geschützte-dateien)).
