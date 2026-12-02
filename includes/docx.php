<?php
/**
 * Documentos Word (.docx) en PHP puro.
 *
 * Un .docx es un ZIP con unos cuantos XML (Office Open XML). Para un informe
 * —títulos, párrafos, viñetas, tablas con color, imágenes, encabezado y pie con
 * número de página— no hace falta una librería de varios megas: hace falta
 * escribir bien esos XML. Esto es lo justo para eso, sin dependencias más allá
 * de ZipArchive, que ya usa PhpSpreadsheet.
 *
 * Uso:
 *   $d = new Docx(['titulo' => '…', 'autor' => '…', 'empresa' => '…']);
 *   $d->encabezado('/ruta/logo.png', 'Texto a la derecha');
 *   $d->pie('Texto del pie');                // «Página X de Y» va solo a la derecha
 *   $d->titulo1('Resumen'); $d->parrafo('…'); $d->tabla($cols, $filas);
 *   $d->guardar('/ruta/informe.docx');
 *
 * La primera página no lleva encabezado ni pie: es la portada.
 */
final class Docx
{
    /** Ancho útil de una carta con márgenes de 2 cm, en twips (1 cm = 567). */
    public const ANCHO = 12240 - 2 * 1134;

    public const AZUL      = '1D274C';
    public const AZUL_MEDIO = '47599E';
    public const GRIS      = '6B7280';
    public const TEXTO     = '1F2937';
    /** Comienzo del párrafo vacío que hace de espacio (ver espacio() y titulo1()). */
    private const ESPACIO  = '<w:p><w:pPr><w:spacing w:before="0" w:after="';

    private array $cuerpo = [];
    /** Imágenes: [rId => ['archivo' => 'media/x.png', 'datos' => bytes, 'parte' => 'documento'|'encabezado']] */
    private array $imagenes = [];
    private int $sigImagen = 1;
    private int $sigDocPr = 1;
    private ?string $encabezadoXml = null;
    private ?string $pieXml = null;

    public function __construct(private array $meta = []) {}

    /* ============================================================
     *  Bloques
     * ============================================================ */

    /**
     * $paginaNueva: el título abre página. Va en el propio párrafo (pageBreakBefore) y no
     * como un salto suelto: un salto que cae justo al final de una página llena deja
     * una página en blanco.
     */
    public function titulo1(string $texto, bool $paginaNueva = false): void
    {
        // El espacio vacío que dejan tablas y recuadros detrás puede caer solo en una
        // página nueva; si el título abre página, sobra.
        if ($paginaNueva) {
            while ($this->cuerpo && str_starts_with((string) end($this->cuerpo), self::ESPACIO)) array_pop($this->cuerpo);
        }
        $this->cuerpo[] = $this->p($texto, ['estilo' => 'Titulo1', 'paginaNueva' => $paginaNueva]);
    }
    public function titulo2(string $texto): void { $this->cuerpo[] = $this->p($texto, ['estilo' => 'Titulo2']); }
    public function titulo3(string $texto): void { $this->cuerpo[] = $this->p($texto, ['estilo' => 'Titulo3']); }

    /**
     * Un párrafo. $texto puede ser una cadena o una lista de tramos:
     *   [['t' => 'Negrita', 'b' => true], ['t' => ' y normal']]
     * Opciones: alin (left|center|right|both), tam (pt), color, b, i,
     * antes / despues (pt), estilo.
     */
    public function parrafo(string|array $texto, array $o = []): void
    {
        $this->cuerpo[] = $this->p($texto, $o);
    }

    /** Lista con viñetas. Cada elemento puede ser cadena o lista de tramos. */
    public function vinetas(array $items, int $nivel = 0): void
    {
        foreach ($items as $it) {
            $this->cuerpo[] = $this->p($it, ['estilo' => 'Lista', 'numId' => 1, 'nivel' => $nivel]);
        }
    }

    /** Espacio vertical, en puntos. */
    public function espacio(int $pt = 12): void
    {
        $this->cuerpo[] = self::ESPACIO . ($pt * 20) . '"/></w:pPr></w:p>';
    }

    public function saltoPagina(): void
    {
        $this->cuerpo[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
    }

    /**
     * Tabla.
     * $cols:  [['t' => 'Título', 'w' => 0.3], …]   w = fracción del ancho útil
     * $filas: cada fila es una lista de celdas: cadena, o
     *         ['t' => texto|tramos, 'fondo' => 'E7F6EC', 'color' => '1E7B45', 'b' => true, 'alin' => 'center']
     * Opciones: cabecera (bool, por defecto true), tam (pt del texto, 9 por defecto),
     *           fondoCabecera, bordes (bool).
     */
    public function tabla(array $cols, array $filas, array $o = []): void
    {
        $tam = $o['tam'] ?? 9;
        $fondoCab = $o['fondoCabecera'] ?? self::AZUL;
        $anchos = [];
        $suma = array_sum(array_map(fn($c) => (float) ($c['w'] ?? 1), $cols)) ?: 1;
        foreach ($cols as $c) $anchos[] = (int) round(self::ANCHO * ((float) ($c['w'] ?? 1)) / $suma);

        $bordes = ($o['bordes'] ?? true)
            ? '<w:tblBorders>'
              . '<w:top w:val="single" w:sz="4" w:color="D1D5DB"/><w:bottom w:val="single" w:sz="4" w:color="D1D5DB"/>'
              . '<w:insideH w:val="single" w:sz="4" w:color="E5E7EB"/>'
              . '<w:left w:val="nil"/><w:right w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders>'
            : '<w:tblBorders><w:top w:val="nil"/><w:bottom w:val="nil"/><w:left w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders>';

        $x = '<w:tbl><w:tblPr><w:tblW w:w="' . self::ANCHO . '" w:type="dxa"/><w:tblLayout w:type="fixed"/>' . $bordes
           . '<w:tblCellMar><w:top w:w="70" w:type="dxa"/><w:left w:w="100" w:type="dxa"/><w:bottom w:w="70" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar>'
           . '</w:tblPr><w:tblGrid>';
        foreach ($anchos as $a) $x .= '<w:gridCol w:w="' . $a . '"/>';
        $x .= '</w:tblGrid>';

        if ($o['cabecera'] ?? true) {
            $x .= '<w:tr><w:trPr><w:tblHeader/><w:cantSplit/></w:trPr>';
            foreach ($cols as $i => $c) {
                $x .= $this->celda(['t' => $c['t'], 'fondo' => $fondoCab, 'color' => 'FFFFFF', 'b' => true,
                                    'alin' => $c['alin'] ?? null], $anchos[$i], $tam);
            }
            $x .= '</w:tr>';
        }
        foreach ($filas as $fila) {
            $x .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
            foreach (array_values($fila) as $i => $cel) {
                if (!is_array($cel) || !isset($cel['t'])) $cel = ['t' => (string) $cel];
                if (!isset($cel['alin']) && isset($cols[$i]['alin'])) $cel['alin'] = $cols[$i]['alin'];
                $x .= $this->celda($cel, $anchos[$i] ?? 1000, $tam);
            }
            $x .= '</w:tr>';
        }
        $x .= '</w:tbl>';
        $this->cuerpo[] = $x;
        $this->espacio(6);
    }

    /** Recuadro destacado: una tabla de una celda con fondo y borde a la izquierda. $texto: cadena o lista de párrafos. */
    public function recuadro(string|array $texto, string $fondo = 'EEF2FF', string $borde = self::AZUL_MEDIO, array $o = []): void
    {
        $contenido = '';
        foreach ($this->parrafosDe($texto) as $par) {
            $contenido .= $this->p($par, ['tam' => $o['tam'] ?? 10, 'despues' => 3, 'color' => $o['color'] ?? null]);
        }
        $this->cuerpo[] = '<w:tbl><w:tblPr><w:tblW w:w="' . self::ANCHO . '" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            . '<w:tblBorders><w:left w:val="single" w:sz="24" w:color="' . $borde . '"/><w:top w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/></w:tblBorders>'
            . '<w:tblCellMar><w:top w:w="120" w:type="dxa"/><w:left w:w="200" w:type="dxa"/><w:bottom w:w="80" w:type="dxa"/><w:right w:w="200" w:type="dxa"/></w:tblCellMar>'
            . '</w:tblPr><w:tblGrid><w:gridCol w:w="' . self::ANCHO . '"/></w:tblGrid><w:tr><w:tc><w:tcPr><w:tcW w:w="' . self::ANCHO . '" w:type="dxa"/>'
            . '<w:shd w:val="clear" w:color="auto" w:fill="' . $fondo . '"/></w:tcPr>' . $contenido . '</w:tc></w:tr></w:tbl>';
        $this->espacio(8);
    }

    /** Imagen en línea, con su ancho en centímetros (el alto sale de la proporción). */
    public function imagen(string $ruta, float $anchoCm, string $alin = 'left'): void
    {
        $dib = $this->dibujo($ruta, $anchoCm, 'documento');
        if ($dib === '') return;
        $this->cuerpo[] = '<w:p><w:pPr><w:jc w:val="' . $alin . '"/><w:spacing w:after="120"/></w:pPr><w:r>' . $dib . '</w:r></w:p>';
    }

    /** Encabezado de las páginas interiores: logo a la izquierda y texto a la derecha. */
    public function encabezado(?string $logo, string $texto, float $anchoLogoCm = 3.2): void
    {
        $dib = $logo ? $this->dibujo($logo, $anchoLogoCm, 'encabezado') : '';
        $x = '<w:p><w:pPr><w:tabs><w:tab w:val="right" w:pos="' . self::ANCHO . '"/></w:tabs>'
           . '<w:pBdr><w:bottom w:val="single" w:sz="4" w:space="6" w:color="D1D5DB"/></w:pBdr><w:spacing w:after="0"/></w:pPr>';
        if ($dib !== '') $x .= '<w:r>' . $dib . '</w:r>';
        $x .= '<w:r><w:tab/></w:r>' . $this->tramo(['t' => $texto, 'color' => self::GRIS, 'tam' => 8]) . '</w:p>';
        $this->encabezadoXml = $x;
    }

    /** Pie de las páginas interiores: texto a la izquierda, «Página X de Y» a la derecha. */
    public function pie(string $texto): void
    {
        $r = fn(string $t) => $this->tramo(['t' => $t, 'color' => self::GRIS, 'tam' => 8]);
        $campo = fn(string $instr) => '<w:fldSimple w:instr=" ' . $instr . ' "><w:r><w:rPr><w:color w:val="' . self::GRIS . '"/><w:sz w:val="16"/></w:rPr><w:t>1</w:t></w:r></w:fldSimple>';
        $this->pieXml = '<w:p><w:pPr><w:tabs><w:tab w:val="right" w:pos="' . self::ANCHO . '"/></w:tabs>'
            . '<w:pBdr><w:top w:val="single" w:sz="4" w:space="6" w:color="D1D5DB"/></w:pBdr></w:pPr>'
            . $r($texto) . '<w:r><w:tab/></w:r>' . $r('Página ') . $campo('PAGE') . $r(' de ') . $campo('NUMPAGES') . '</w:p>';
    }

    /* ============================================================
     *  Salida
     * ============================================================ */

    public function guardar(string $ruta): void
    {
        $zip = new ZipArchive();
        if ($zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el documento Word.');
        }
        $tipos = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];
        $ext = array_unique(array_map(fn($i) => pathinfo($i['archivo'], PATHINFO_EXTENSION), $this->imagenes));

        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>';
        foreach ($ext as $e) $ct .= '<Default Extension="' . $e . '" ContentType="' . ($tipos[$e] ?? 'image/png') . '"/>';
        $ct .= '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>'
            . '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            . '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'
            . '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';
        $zip->addFromString('[Content_Types].xml', $ct);

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>');

        $relsDoc = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                 . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>'
                 . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
                 . '<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/>'
                 . '<Relationship Id="rId5" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>';
        $relsEnc = '';
        foreach ($this->imagenes as $rid => $img) {
            $rel = '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . $img['archivo'] . '"/>';
            if ($img['parte'] === 'encabezado') $relsEnc .= $rel; else $relsDoc .= $rel;
            $zip->addFromString('word/' . $img['archivo'], $img['datos']);
        }
        $rels = fn(string $r) => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $r . '</Relationships>';
        $zip->addFromString('word/_rels/document.xml.rels', $rels($relsDoc));
        $zip->addFromString('word/_rels/header1.xml.rels', $rels($relsEnc));

        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
            . 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';

        $sect = '<w:sectPr><w:headerReference w:type="default" r:id="rId4"/><w:footerReference w:type="default" r:id="rId5"/>'
              . '<w:pgSz w:w="12240" w:h="15840"/>'
              . '<w:pgMar w:top="1300" w:right="1134" w:bottom="1134" w:left="1134" w:header="567" w:footer="510" w:gutter="0"/>'
              . '<w:titlePg/></w:sectPr>';
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document ' . $ns . '><w:body>' . implode('', $this->cuerpo) . $sect . '</w:body></w:document>');
        $zip->addFromString('word/header1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr ' . $ns . '>'
            . ($this->encabezadoXml ?? '<w:p/>') . '</w:hdr>');
        $zip->addFromString('word/footer1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ' . $ns . '>'
            . ($this->pieXml ?? '<w:p/>') . '</w:ftr>');
        $zip->addFromString('word/styles.xml', $this->estilos());
        $zip->addFromString('word/numbering.xml', $this->numeracion());
        $zip->addFromString('word/settings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:defaultTabStop w:val="708"/><w:characterSpacingControl w:val="doNotCompress"/>'
            . '<w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat>'
            . '</w:settings>');

        $ahora = gmdate('Y-m-d\TH:i:s\Z');
        $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::x($this->meta['titulo'] ?? '') . '</dc:title>'
            . '<dc:subject>' . self::x($this->meta['asunto'] ?? '') . '</dc:subject>'
            . '<dc:creator>' . self::x($this->meta['autor'] ?? '') . '</dc:creator>'
            . '<cp:lastModifiedBy>' . self::x($this->meta['autor'] ?? '') . '</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $ahora . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $ahora . '</dcterms:modified>'
            . '</cp:coreProperties>');
        $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>NexoPOS</Application><Company>' . self::x($this->meta['empresa'] ?? '') . '</Company></Properties>');

        if (!$zip->close()) throw new RuntimeException('No se pudo cerrar el documento Word.');
    }

    /* ============================================================
     *  Piezas internas
     * ============================================================ */

    public static function x(string $s): string
    {
        // Fuera los caracteres de control que el XML no admite: un nombre de
        // producto con uno de ellos haría que Word no abriera el archivo.
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function p(string|array $texto, array $o = []): string
    {
        $ppr = '';
        if (!empty($o['estilo'])) $ppr .= '<w:pStyle w:val="' . $o['estilo'] . '"/>';
        if (!empty($o['paginaNueva'])) $ppr .= '<w:pageBreakBefore/>';
        if (isset($o['numId']))   $ppr .= '<w:numPr><w:ilvl w:val="' . (int) ($o['nivel'] ?? 0) . '"/><w:numId w:val="' . (int) $o['numId'] . '"/></w:numPr>';
        if (isset($o['antes']) || isset($o['despues'])) {
            $ppr .= '<w:spacing' . (isset($o['antes']) ? ' w:before="' . ((int) $o['antes'] * 20) . '"' : '')
                  . (isset($o['despues']) ? ' w:after="' . ((int) $o['despues'] * 20) . '"' : '') . '/>';
        }
        if (!empty($o['alin'])) $ppr .= '<w:jc w:val="' . $o['alin'] . '"/>';
        $base = array_intersect_key($o, array_flip(['b', 'i', 'color', 'tam', 'mayus', 'espaciado']));
        $tramos = is_array($texto) ? $texto : [['t' => $texto]];
        $r = '';
        foreach ($tramos as $t) {
            if (is_string($t)) $t = ['t' => $t];
            $r .= $this->tramo($t + $base);
        }
        return '<w:p>' . ($ppr !== '' ? '<w:pPr>' . $ppr . '</w:pPr>' : '') . $r . '</w:p>';
    }

    /**
     * Lo que se le pasa a una celda o un recuadro, como lista de párrafos:
     *   'texto'                                   → un párrafo
     *   ['línea 1', 'línea 2']                    → dos párrafos
     *   [['t' => 'a', 'b' => true], ['t' => 'b']] → un párrafo con dos tramos
     *   [[tramos…], [tramos…]]                    → dos párrafos con tramos
     */
    private function parrafosDe(string|array $t): array
    {
        if (is_string($t)) return [$t];
        $primero = $t[0] ?? null;
        if (is_string($primero)) return $t;
        if (is_array($primero) && array_is_list($primero)) return $t;
        return [$t];
    }

    private function tramo(array $t): string
    {
        $rpr = '';
        if (!empty($t['b']))      $rpr .= '<w:b/>';
        if (!empty($t['i']))      $rpr .= '<w:i/>';
        if (!empty($t['mayus']))  $rpr .= '<w:caps/>';
        if (!empty($t['espaciado'])) $rpr .= '<w:spacing w:val="' . (int) $t['espaciado'] . '"/>';
        if (!empty($t['color']))  $rpr .= '<w:color w:val="' . $t['color'] . '"/>';
        if (!empty($t['tam']))    $rpr .= '<w:sz w:val="' . (int) round($t['tam'] * 2) . '"/><w:szCs w:val="' . (int) round($t['tam'] * 2) . '"/>';
        $rpr = $rpr !== '' ? '<w:rPr>' . $rpr . '</w:rPr>' : '';
        // Los saltos de línea del texto se respetan como saltos dentro del párrafo.
        $partes = explode("\n", (string) ($t['t'] ?? ''));
        $out = '';
        foreach ($partes as $i => $parte) {
            if ($i > 0) $out .= '<w:r>' . $rpr . '<w:br/></w:r>';
            $out .= '<w:r>' . $rpr . '<w:t xml:space="preserve">' . self::x($parte) . '</w:t></w:r>';
        }
        return $out;
    }

    private function celda(array $c, int $ancho, float $tam): string
    {
        $tcpr = '<w:tcW w:w="' . $ancho . '" w:type="dxa"/>';
        if (!empty($c['fondo'])) $tcpr .= '<w:shd w:val="clear" w:color="auto" w:fill="' . $c['fondo'] . '"/>';
        $tcpr .= '<w:vAlign w:val="center"/>';
        $o = ['tam' => $c['tam'] ?? $tam, 'despues' => 0, 'b' => $c['b'] ?? false, 'color' => $c['color'] ?? null, 'alin' => $c['alin'] ?? null];
        $x = '';
        foreach ($this->parrafosDe($c['t']) as $par) $x .= $this->p($par, $o);
        return '<w:tc><w:tcPr>' . $tcpr . '</w:tcPr>' . $x . '</w:tc>';
    }

    /** El XML de una imagen en línea. Registra la imagen en la parte que la usa. */
    private function dibujo(string $ruta, float $anchoCm, string $parte): string
    {
        if (!is_file($ruta) || !($info = @getimagesize($ruta)) || $info[0] <= 0) return '';
        $ext = strtolower(image_type_to_extension($info[2], false));
        if ($ext === 'jpeg') $ext = 'jpg';
        if (!in_array($ext, ['png', 'jpg', 'gif'], true)) return '';
        $rid = 'rIdImg' . $this->sigImagen;
        $this->imagenes[$rid] = ['archivo' => 'media/imagen' . $this->sigImagen . '.' . $ext, 'datos' => file_get_contents($ruta), 'parte' => $parte];
        $this->sigImagen++;
        $id = $this->sigDocPr++;
        $cx = (int) round($anchoCm * 360000);
        $cy = (int) round($cx * $info[1] / $info[0]);
        return '<w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
             . '<wp:docPr id="' . $id . '" name="Imagen ' . $id . '"/>'
             . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
             . '<pic:nvPicPr><pic:cNvPr id="' . $id . '" name="imagen' . $id . '"/><pic:cNvPicPr/></pic:nvPicPr>'
             . '<pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
             . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
             . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing>';
    }

    private function estilos(): string
    {
        $h = fn(string $id, string $nombre, int $tam, string $color, int $antes, int $despues, string $extra = '') =>
            '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $nombre . '"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:keepLines/><w:spacing w:before="' . $antes . '" w:after="' . $despues . '"/>' . $extra . '</w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="' . $color . '"/><w:sz w:val="' . $tam . '"/><w:szCs w:val="' . $tam . '"/></w:rPr></w:style>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:eastAsia="Calibri" w:cs="Calibri"/>'
            . '<w:color w:val="' . self::TEXTO . '"/><w:sz w:val="21"/><w:szCs w:val="21"/><w:lang w:val="es-DO"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . $h('Titulo1', 'heading 1', 32, self::AZUL, 360, 140,
                 '<w:pBdr><w:bottom w:val="single" w:sz="8" w:space="4" w:color="' . self::AZUL_MEDIO . '"/></w:pBdr><w:outlineLvl w:val="0"/>')
            . $h('Titulo2', 'heading 2', 26, self::AZUL, 280, 100, '<w:outlineLvl w:val="1"/>')
            . $h('Titulo3', 'heading 3', 22, self::AZUL_MEDIO, 200, 80, '<w:outlineLvl w:val="2"/>')
            . '<w:style w:type="paragraph" w:styleId="Lista"><w:name w:val="List Paragraph"/><w:basedOn w:val="Normal"/>'
            . '<w:pPr><w:spacing w:after="60"/><w:ind w:left="567" w:hanging="283"/></w:pPr></w:style>'
            . '<w:style w:type="table" w:default="1" w:styleId="TablaNormal"><w:name w:val="Normal Table"/><w:tblPr><w:tblInd w:w="0" w:type="dxa"/>'
            . '<w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="108" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style>'
            . '</w:styles>';
    }

    private function numeracion(): string
    {
        $nivel = fn(int $n, string $car, int $izq) => '<w:lvl w:ilvl="' . $n . '"><w:start w:val="1"/><w:numFmt w:val="bullet"/>'
            . '<w:lvlText w:val="' . $car . '"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="' . $izq . '" w:hanging="283"/></w:pPr>'
            . '<w:rPr><w:color w:val="' . self::AZUL_MEDIO . '"/></w:rPr></w:lvl>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="hybridMultilevel"/>'
            . $nivel(0, '•', 567) . $nivel(1, '–', 1134) . $nivel(2, '·', 1701)
            . '</w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>';
    }
}
