<?php
declare(strict_types=1);

/**
 * Gerador mínimo de arquivos .xlsx (sem dependências além de ZipArchive).
 * Estilos disponíveis (constantes abaixo) cobrem o layout da planilha de controle.
 */
final class Xlsx
{
    public const NORMAL = 0, NEGRITO = 1, TITULO = 2, CABECALHO = 3, SUBCABECALHO = 4,
        TEXTO = 5, MOEDA = 6, MOEDA_TOTAL = 7, MOEDA_ALERTA = 8, MOEDA_SOLTA = 9, NEGRITO_DIREITA = 10;

    private array $abas = [];
    private int $atual = -1;

    public function aba(string $nome): void
    {
        $this->abas[] = ['nome' => mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $nome), 0, 31), 'celulas' => [], 'mesclas' => [], 'larguras' => []];
        $this->atual = count($this->abas) - 1;
    }

    /** $valor: string, número, ou ['f' => 'SUM(A1:A2)'] para fórmula. */
    public function celula(int $lin, int $col, $valor, int $estilo = self::NORMAL): void
    {
        $this->abas[$this->atual]['celulas'][$lin][$col] = [$valor, $estilo];
    }

    public function mesclar(int $l1, int $c1, int $l2, int $c2): void
    {
        $this->abas[$this->atual]['mesclas'][] = self::ref($l1, $c1) . ':' . self::ref($l2, $c2);
    }

    public function largura(int $col, float $largura): void
    {
        $this->abas[$this->atual]['larguras'][$col] = $largura;
    }

    public static function coluna(int $c): string
    {
        $s = '';
        while ($c > 0) {
            $c--;
            $s = chr(65 + $c % 26) . $s;
            $c = intdiv($c, 26);
        }
        return $s;
    }

    public static function ref(int $lin, int $col): string
    {
        return self::coluna($col) . $lin;
    }

    public function baixar(string $arquivo): never
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        $tipos = $rels = $sheets = '';
        foreach ($this->abas as $i => $aba) {
            $n = $i + 1;
            $tipos .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $rels .= "<Relationship Id=\"rId$n\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
            $sheets .= '<sheet name="' . self::x($aba['nome']) . "\" sheetId=\"$n\" r:id=\"rId$n\"/>";
            $zip->addFromString("xl/worksheets/sheet$n.xml", $x . $this->xmlAba($aba));
        }
        $nEst = count($this->abas) + 1;

        $zip->addFromString('[Content_Types].xml', $x . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $tipos . '</Types>');
        $zip->addFromString('_rels/.rels', $x . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $x . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheets . '</sheets><calcPr fullCalcOnLoad="1"/></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $x . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . "<Relationship Id=\"rId$nEst\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/></Relationships>");
        $zip->addFromString('xl/styles.xml', $x . self::estilos());
        $zip->close();

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $arquivo . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: no-store');
        readfile($tmp);
        unlink($tmp);
        exit;
    }

    private function xmlAba(array $aba): string
    {
        $cols = '';
        ksort($aba['larguras']);
        foreach ($aba['larguras'] as $c => $w) {
            $cols .= "<col min=\"$c\" max=\"$c\" width=\"$w\" customWidth=\"1\"/>";
        }
        $linhas = '';
        ksort($aba['celulas']);
        foreach ($aba['celulas'] as $l => $cels) {
            ksort($cels);
            $linhas .= "<row r=\"$l\">";
            foreach ($cels as $c => [$v, $s]) {
                $r = self::ref($l, $c);
                if (is_array($v)) {
                    $linhas .= "<c r=\"$r\" s=\"$s\"><f>" . self::x($v['f']) . '</f></c>';
                } elseif (is_int($v) || is_float($v)) {
                    $linhas .= "<c r=\"$r\" s=\"$s\"><v>$v</v></c>";
                } elseif ($v === null || $v === '') {
                    $linhas .= "<c r=\"$r\" s=\"$s\"/>";
                } else {
                    $linhas .= "<c r=\"$r\" s=\"$s\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . self::x((string) $v) . '</t></is></c>';
                }
            }
            $linhas .= '</row>';
        }
        $mesclas = '';
        if ($aba['mesclas']) {
            $mesclas = '<mergeCells count="' . count($aba['mesclas']) . '">';
            foreach ($aba['mesclas'] as $m) {
                $mesclas .= "<mergeCell ref=\"$m\"/>";
            }
            $mesclas .= '</mergeCells>';
        }
        return '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($cols ? "<cols>$cols</cols>" : '') . "<sheetData>$linhas</sheetData>$mesclas</worksheet>";
    }

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function estilos(): string
    {
        $b = '<border><left style="thin"><color rgb="FF999999"/></left><right style="thin"><color rgb="FF999999"/></right><top style="thin"><color rgb="FF999999"/></top><bottom style="thin"><color rgb="FF999999"/></bottom><diagonal/></border>';
        // xf: [fontId, fillId, borderId, numFmtId, alinhamento]
        $xfs = [
            [0, 0, 0, 0, ''],          // NORMAL
            [1, 0, 0, 0, ''],          // NEGRITO
            [2, 2, 0, 0, 'center'],    // TITULO
            [2, 3, 1, 0, 'center'],    // CABECALHO
            [1, 4, 1, 0, ''],          // SUBCABECALHO
            [0, 0, 1, 0, ''],          // TEXTO
            [0, 0, 1, 164, ''],        // MOEDA
            [1, 0, 1, 164, ''],        // MOEDA_TOTAL
            [0, 5, 1, 164, ''],        // MOEDA_ALERTA
            [1, 0, 0, 164, ''],        // MOEDA_SOLTA
            [1, 0, 0, 0, 'right'],     // NEGRITO_DIREITA
        ];
        $cell = '';
        foreach ($xfs as [$f, $fi, $bo, $nf, $al]) {
            $cell .= "<xf numFmtId=\"$nf\" fontId=\"$f\" fillId=\"$fi\" borderId=\"$bo\" xfId=\"0\" applyFont=\"1\" applyFill=\"1\" applyBorder=\"1\" applyNumberFormat=\"1\""
                . ($al ? " applyAlignment=\"1\"><alignment horizontal=\"$al\"/></xf>" : '/>');
        }
        $fill = fn(string $rgb) => "<fill><patternFill patternType=\"solid\"><fgColor rgb=\"FF$rgb\"/><bgColor indexed=\"64\"/></patternFill></fill>";
        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;R$&quot; #,##0.00"/></numFmts>'
            . '<fonts count="3"><font><sz val="10"/><name val="Arial"/></font><font><b/><sz val="10"/><name val="Arial"/></font><font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Arial"/></font></fonts>'
            . '<fills count="6"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . $fill('1E7B45') . $fill('404040') . $fill('F2F2F2') . $fill('F8B4B4') . '</fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $b . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($xfs) . '">' . $cell . '</cellXfs>'
            . '</styleSheet>';
    }
}
