<?php

namespace App\Modules\Pay;

use RuntimeException;
use ZipArchive;

/**
 * Writes a small Excel file (.xlsx), which is a zip of XML files.
 * Text, numbers and a bold first row are all the export needs, so there is no package.
 */
class Spreadsheet
{
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006';

    /**
     * @param  array<string, list<list<string|int|float|null>>>  $sheets  rows by sheet name, with headings first
     */
    public static function create(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'export');
        $zip = new ZipArchive;

        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the spreadsheet.');
        }

        $sheetTags = $relationTags = $typeTags = '';
        $number = 0;

        foreach ($sheets as $name => $rows) {
            $number++;
            $zip->addFromString("xl/worksheets/sheet{$number}.xml", self::sheet($rows));
            $sheetTags .= '<sheet name="'.self::escape($name)."\" sheetId=\"{$number}\" r:id=\"rId{$number}\"/>";
            $relationTags .= "<Relationship Id=\"rId{$number}\" Type=\"".self::RELATIONSHIPS."/worksheet\" Target=\"worksheets/sheet{$number}.xml\"/>";
            $typeTags .= "<Override PartName=\"/xl/worksheets/sheet{$number}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }

        $zip->addFromString('[Content_Types].xml', self::xml('<Types xmlns="'.self::PACKAGE.'/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$typeTags.'</Types>'));
        $zip->addFromString('_rels/.rels', self::xml('<Relationships xmlns="'.self::PACKAGE.'/relationships">'
            .'<Relationship Id="rId1" Type="'.self::RELATIONSHIPS.'/officeDocument" Target="xl/workbook.xml"/></Relationships>'));
        $zip->addFromString('xl/workbook.xml', self::xml('<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::RELATIONSHIPS."\"><sheets>{$sheetTags}</sheets></workbook>"));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::xml('<Relationships xmlns="'.self::PACKAGE."/relationships\">{$relationTags}"
            .'<Relationship Id="rIdStyles" Type="'.self::RELATIONSHIPS.'/styles" Target="styles.xml"/></Relationships>'));
        // Styles: 0 plain, 1 bold headings, 2 two decimal places.
        $zip->addFromString('xl/styles.xml', self::xml('<styleSheet xmlns="'.self::MAIN.'">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>'));
        $zip->close();

        $contents = (string) file_get_contents($path);
        unlink($path);

        return $contents;
    }

    /**
     * @param  list<list<string|int|float|null>>  $rows
     */
    private static function sheet(array $rows): string
    {
        $widths = [];
        $rowTags = '';

        foreach ($rows as $rowIndex => $row) {
            $cells = '';

            foreach ($row as $column => $value) {
                $widths[$column] = min(60, max($widths[$column] ?? 8, mb_strlen((string) $value) + 2));
                $reference = self::columnName($column).($rowIndex + 1);

                $cells .= match (true) {
                    $value === null => '',
                    // Text cells are never read as formulas, whatever they start with.
                    is_string($value) => "<c r=\"{$reference}\" t=\"inlineStr\"".($rowIndex === 0 ? ' s="1"' : '').'><is><t xml:space="preserve">'.self::escape($value).'</t></is></c>',
                    default => "<c r=\"{$reference}\"".(is_float($value) ? ' s="2"' : '').'><v>'.json_encode($value).'</v></c>',
                };
            }

            $rowTags .= '<row r="'.($rowIndex + 1)."\">{$cells}</row>";
        }

        $columnTags = '';

        foreach ($widths as $column => $width) {
            $columnTags .= '<col min="'.($column + 1).'" max="'.($column + 1)."\" width=\"{$width}\" customWidth=\"1\"/>";
        }

        // The headings stay in view while scrolling.
        return self::xml('<worksheet xmlns="'.self::MAIN.'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .($columnTags ? "<cols>{$columnTags}</cols>" : '')."<sheetData>{$rowTags}</sheetData></worksheet>");
    }

    /**
     * 0 is A, 25 is Z and 26 is AA.
     */
    private static function columnName(int $column): string
    {
        return ($column >= 26 ? self::columnName(intdiv($column, 26) - 1) : '').chr(65 + $column % 26);
    }

    private static function xml(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".$body;
    }

    /**
     * Control characters are not allowed in XML, so drop them.
     */
    private static function escape(string $text): string
    {
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
