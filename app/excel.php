<?php
declare(strict_types=1);

/*
 * Archivo de Excel (.xlsx) sin librerías ni la extensión zip: un .xlsx es un ZIP con archivos XML.
 * Los textos se guardan como texto: aunque empiecen con "=" Excel no los toma como fórmula.
 */

// Formatos de celda: posición en <cellXfs> de estilos_xlsx()
const XLSX_FORMATOS = ['texto' => 0, 'encabezado' => 1, 'entero' => 2, 'dinero' => 3, 'kilos' => 4, 'medida' => 5, 'cambio' => 6, 'porcentaje' => 7];

/**
 * Une los archivos en un ZIP sin comprimir y lo manda a la salida. Cada archivo es un texto o un temporal de hoja_xlsx():
 * así un inventario de 100,000 productos no tiene que caber en memoria. $antes recibe el tamaño total para las cabeceras.
 */
function enviar_zip(array $archivos, callable $antes): void
{
    $hora = getdate();
    $h = ($hora['hours'] << 11) | ($hora['minutes'] << 5) | intdiv($hora['seconds'], 2);
    $d = (($hora['year'] - 1980) << 9) | ($hora['mon'] << 5) | $hora['mday'];
    $partes = [];
    $indice = '';
    $pos = 0;
    foreach ($archivos as $nombre => $x) {
        [$crc, $bytes] = is_array($x) ? [$x['crc'], $x['bytes']] : [crc32($x), strlen($x)];
        $comun = pack('vvvvvVVVvv', 20, 0x0800, 0, $h, $d, $crc, $bytes, $bytes, strlen($nombre), 0);
        $indice .= "PK\x01\x02" . pack('v', 20) . $comun . pack('vvvVV', 0, 0, 0, 0, $pos) . $nombre;
        $partes[] = [$cab = "PK\x03\x04" . $comun . $nombre, $x];
        $pos += strlen($cab) + $bytes;
    }
    $n = count($archivos);
    $fin = $indice . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($indice), $pos, 0);
    $antes($pos + strlen($fin));
    $salida = fopen('php://output', 'wb');
    foreach ($partes as [$cab, $x]) {
        fwrite($salida, $cab);
        if (is_array($x)) { rewind($x['archivo']); stream_copy_to_stream($x['archivo'], $salida); fclose($x['archivo']); }
        else fwrite($salida, $x);
    }
    fwrite($salida, $fin);
}

function texto_xml($v): string
{
    $v = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub((string)$v));
    // Excel lee "_x0041_" como una letra escapada; se protege el guion bajo para que salga tal cual.
    $v = preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $v);
    return htmlspecialchars(mb_substr($v, 0, 32767), ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** 1 → A, 27 → AA */
function letra_columna(int $n): string
{
    for ($s = ''; $n > 0; $n = intdiv($n - 1, 26)) $s = chr(65 + ($n - 1) % 26) . $s;
    return $s;
}

function celda_xlsx(string $ref, $v, string $formato): string
{
    if ($v === null || $v === '') return '';
    $s = XLSX_FORMATOS[$formato];
    if (in_array($formato, ['texto', 'encabezado'], true)) {
        $espacios = trim((string)$v) === (string)$v ? '' : ' xml:space="preserve"';
        return "<c r=\"$ref\" s=\"$s\" t=\"inlineStr\"><is><t$espacios>" . texto_xml($v) . '</t></is></c>';
    }
    return "<c r=\"$ref\" s=\"$s\"><v>" . (is_float($v) ? json_encode($v) : (string)(0 + $v)) . '</v></c>';
}

/**
 * Escribe una hoja en un archivo temporal, renglón por renglón.
 * $columnas = [[título, formato, ancho], ...]; $filas = lista de listas en el mismo orden.
 */
function hoja_xlsx(array $columnas, iterable $filas): array
{
    $archivo = tmpfile();
    if (!$archivo) throw new RuntimeException('El servidor no dejó crear un archivo temporal para el Excel.');
    $suma = hash_init('crc32b');
    $bytes = 0;
    $escribir = function (string $t) use ($archivo, $suma, &$bytes) {
        if (fwrite($archivo, $t) !== strlen($t)) throw new RuntimeException('Se acabó el espacio temporal del servidor al crear el Excel.');
        hash_update($suma, $t);
        $bytes += strlen($t);
    };
    $cols = $enc = '';
    foreach (array_values($columnas) as $i => [$titulo, , $ancho]) {
        $n = $i + 1;
        $cols .= "<col min=\"$n\" max=\"$n\" width=\"$ancho\" customWidth=\"1\"/>";
        $enc .= celda_xlsx(letra_columna($n) . '1', $titulo, 'encabezado');
    }
    $formatos = array_column($columnas, 1);
    $letras = array_map('letra_columna', range(1, count($columnas)));
    $bloque = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft"/></sheetView></sheetViews>'
        . "<sheetFormatPr defaultRowHeight=\"15\"/><cols>$cols</cols><sheetData><row r=\"1\">$enc</row>";
    $r = 1;
    foreach ($filas as $fila) {
        $r++;
        $bloque .= "<row r=\"$r\">";
        // Un renglón de "Resumen" puede traer su propio formato: [valor, formato]
        foreach (array_values($fila) as $i => $v) $bloque .= is_array($v) ? celda_xlsx($letras[$i] . $r, $v[0], $v[1]) : celda_xlsx($letras[$i] . $r, $v, $formatos[$i]);
        $bloque .= '</row>';
        if (strlen($bloque) > 262144) { $escribir($bloque); $bloque = ''; }
    }
    $ultima = end($letras);
    $escribir($bloque . "</sheetData><autoFilter ref=\"A1:$ultima$r\"/></worksheet>");
    return ['archivo' => $archivo, 'crc' => hexdec(hash_final($suma)), 'bytes' => $bytes, 'filtro' => "\$A\$1:\$$ultima\$$r"];
}

function estilos_xlsx(): string
{
    $xf = fn(int $num, string $extra = 'fontId="0" fillId="0"') => "<xf numFmtId=\"$num\" $extra borderId=\"0\" xfId=\"0\" applyNumberFormat=\"1\"" . (str_contains($extra, 'fontId="1"') ? ' applyFont="1" applyFill="1"' : '') . '/>';
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="4"><numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0.00"/><numFmt numFmtId="165" formatCode="0.000"/><numFmt numFmtId="166" formatCode="0.0"/><numFmt numFmtId="167" formatCode="0.0000"/></numFmts>'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1C1C1E"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="8">' . $xf(49) . $xf(49, 'fontId="1" fillId="2"') . $xf(3) . $xf(164) . $xf(165) . $xf(166) . $xf(167) . $xf(2) . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
}

/** Manda el libro a la salida. $hojas = [nombre => hoja_xlsx()] */
function enviar_xlsx(array $hojas, callable $antes): void
{
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $paq = 'http://schemas.openxmlformats.org/package/2006';
    $tipo = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
    $tipos = $lista = $rels = $nombres = '';
    $archivos = [];
    $i = 0;
    foreach ($hojas as $nombre => $hoja) {
        $i++;
        $archivos["xl/worksheets/sheet$i.xml"] = $hoja;
        $tipos .= "<Override PartName=\"/xl/worksheets/sheet$i.xml\" ContentType=\"$tipo.worksheet+xml\"/>";
        $lista .= '<sheet name="' . texto_xml($nombre) . "\" sheetId=\"$i\" r:id=\"rId$i\"/>";
        $rels .= "<Relationship Id=\"rId$i\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet$i.xml\"/>";
        // Excel guarda el rango de cada filtro también como nombre oculto
        $nombres .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . ($i - 1) . "\" hidden=\"1\">'" . texto_xml($nombre) . "'!{$hoja['filtro']}</definedName>";
    }
    $rels .= '<Relationship Id="rId' . ($i + 1) . "\" Type=\"$rel/styles\" Target=\"styles.xml\"/>";
    enviar_zip([
        '[Content_Types].xml' => $x . "<Types xmlns=\"$paq/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/>"
            . "<Override PartName=\"/xl/workbook.xml\" ContentType=\"$tipo.sheet.main+xml\"/>$tipos<Override PartName=\"/xl/styles.xml\" ContentType=\"$tipo.styles+xml\"/></Types>",
        '_rels/.rels' => $x . "<Relationships xmlns=\"$paq/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
        'xl/workbook.xml' => $x . "<workbook xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\" xmlns:r=\"$rel\"><sheets>$lista</sheets><definedNames>$nombres</definedNames></workbook>",
        'xl/_rels/workbook.xml.rels' => $x . "<Relationships xmlns=\"$paq/relationships\">$rels</Relationships>",
        'xl/styles.xml' => estilos_xlsx(),
    ] + $archivos, $antes);
}
