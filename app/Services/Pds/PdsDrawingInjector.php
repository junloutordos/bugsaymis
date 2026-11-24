<?php

namespace App\Services\Pds;

use ZipArchive;

/**
 * Adds pictures to a saved .xlsx at the zip level. PhpSpreadsheet drops pictures on sheets that already carry
 * the template's own shapes (C1, C4 hold text boxes + checkbox placeholders), so images are injected afterwards.
 *
 * A placement is: ['sheet' => 'C1', 'col' => 3, 'colOffPx' => 4, 'row' => 60, 'rowOffPx' => 2, 'w' => 120, 'h' => 36, 'png' => binary]
 * (col/row are zero-based).
 */
final class PdsDrawingInjector
{
    private const EMU = 9525;
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @param  array<string,array<string,bool>>  $checks  sheet => linked cell => ticked (patched into the native checkbox controls)
     * @param  array<string,int>  $dropSel  sheet => selected index of the sheet's dropdown control
     */
    public static function inject(string $xlsxPath, array $placements, array $checks = [], array $dropSel = []): void
    {
        if (! $placements && ! $checks && ! $dropSel) {
            return;
        }
        $zip = new ZipArchive();
        $zip->open($xlsxPath);

        $sheetFiles = self::sheetFiles($zip);
        self::patchControls($zip, $sheetFiles, $checks, $dropSel);
        $seq = 0;
        $bySheet = [];
        foreach ($placements as $p) {
            $bySheet[$p['sheet']][] = $p;
        }

        foreach ($bySheet as $name => $list) {
            $sheetPath = $sheetFiles[$name] ?? null;
            if (! $sheetPath) {
                continue;
            }
            $drawingPath = self::drawingFor($zip, $sheetPath);
            $relsPath = dirname($drawingPath).'/_rels/'.basename($drawingPath).'.rels';
            $rels = $zip->getFromName($relsPath) ?: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>';
            $xml = $zip->getFromName($drawingPath);

            $anchors = '';
            foreach ($list as $p) {
                $seq++;
                $media = "xl/media/pds_img_{$seq}.png";
                $zip->addFromString($media, $p['png']);
                $rid = "rIdPds{$seq}";
                $rels = str_replace('</Relationships>', '<Relationship Id="'.$rid.'" Type="'.self::NS_REL.'/image" Target="../media/pds_img_'.$seq.'.png"/></Relationships>', $rels);
                $cx = (int) $p['w'] * self::EMU;
                $cy = (int) $p['h'] * self::EMU;
                $id = 9000 + $seq;
                $anchors .= '<xdr:oneCellAnchor><xdr:from><xdr:col>'.(int) $p['col'].'</xdr:col><xdr:colOff>'.((int) $p['colOffPx'] * self::EMU).'</xdr:colOff><xdr:row>'.(int) $p['row'].'</xdr:row><xdr:rowOff>'.((int) $p['rowOffPx'] * self::EMU).'</xdr:rowOff></xdr:from>'
                    .'<xdr:ext cx="'.$cx.'" cy="'.$cy.'"/>'
                    .'<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="'.$id.'" name="PDS image '.$seq.'"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
                    .'<xdr:blipFill><a:blip xmlns:r="'.self::NS_REL.'" r:embed="'.$rid.'"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                    .'<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';
            }

            $zip->addFromString($drawingPath, str_replace('</xdr:wsDr>', $anchors.'</xdr:wsDr>', $xml));
            $zip->addFromString($relsPath, $rels);
        }

        self::ensureContentTypes($zip);
        $zip->close();
    }

    /**
     * PhpSpreadsheet keeps the template's form controls but not their state. A control shows ticked when its ctrlProp says
     * checked="Checked" (Excel 2010+) and its legacy VML says <x:Checked>1</x:Checked>; the linked cell is written by the exporter.
     */
    private static function patchControls(ZipArchive $zip, array $sheetFiles, array $checks, array $dropSel): void
    {
        foreach (array_unique([...array_keys($checks), ...array_keys($dropSel)]) as $name) {
            $sheetPath = $sheetFiles[$name] ?? null;
            $rels = $sheetPath ? $zip->getFromName(dirname($sheetPath).'/_rels/'.basename($sheetPath).'.rels') : false;
            if (! $rels) {
                continue;
            }
            preg_match_all('#<Relationship [^>]*>#', $rels, $all);
            foreach ($all[0] as $tag) {
                if (! preg_match('#Target="([^"]+)"#', $tag, $t)) {
                    continue;
                }
                $part = self::resolve(dirname($sheetPath), $t[1]);
                if (str_contains($part, '/ctrlProps/')) {
                    self::patchCtrlProp($zip, $part, $checks[$name] ?? [], $dropSel[$name] ?? null);
                } elseif (str_ends_with($part, '.vml')) {
                    self::patchVml($zip, $part, $checks[$name] ?? [], $dropSel[$name] ?? null);
                }
            }
        }
    }

    private static function patchCtrlProp(ZipArchive $zip, string $part, array $states, ?int $sel): void
    {
        $xml = $zip->getFromName($part);
        if (! $xml || ! preg_match('#fmlaLink="([A-Z]+\d+)"#', $xml, $m)) {
            return;
        }
        if (str_contains($xml, 'objectType="CheckBox"') && array_key_exists($m[1], $states)) {
            $xml = preg_replace('# checked="[^"]*"#', '', $xml);
            if ($states[$m[1]]) {
                $xml = str_replace('objectType="CheckBox"', 'objectType="CheckBox" checked="Checked"', $xml);
            }
            $zip->addFromString($part, $xml);
        } elseif (str_contains($xml, 'objectType="Drop"') && $sel !== null) {
            $zip->addFromString($part, preg_replace('# sel="\d+"#', ' sel="'.$sel.'"', $xml));
        }
    }

    private static function patchVml(ZipArchive $zip, string $part, array $states, ?int $sel): void
    {
        $xml = $zip->getFromName($part);
        if (! $xml) {
            return;
        }
        $out = preg_replace_callback('#<v:shape\b.*?</v:shape>#s', function ($m) use ($states, $sel) {
            $shape = $m[0];
            if (! preg_match('#<x:FmlaLink>([A-Z]+\d+)</x:FmlaLink>#', $shape, $l)) {
                return $shape;
            }
            if (str_contains($shape, 'ObjectType="Checkbox"') && array_key_exists($l[1], $states)) {
                $shape = preg_replace('#\s*<x:Checked>\d*</x:Checked>#', '', $shape);
                if ($states[$l[1]]) {
                    $shape = str_replace($l[0], $l[0].'<x:Checked>1</x:Checked>', $shape);
                }
            } elseif (str_contains($shape, 'ObjectType="Drop"') && $sel !== null) {
                $shape = preg_replace('#<x:Sel>\d+</x:Sel>#', '<x:Sel>'.$sel.'</x:Sel>', $shape);
            }

            return $shape;
        }, $xml);
        if ($out !== null && $out !== $xml) {
            $zip->addFromString($part, $out);
        }
    }

    /** Resolve a relationship target ("../ctrlProps/ctrlProp1.xml") against the part's directory. */
    private static function resolve(string $dir, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $parts = explode('/', $dir);
        foreach (explode('/', $target) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.' && $seg !== '') {
                $parts[] = $seg;
            }
        }

        return implode('/', $parts);
    }

    /** @return array<string,string> sheet name => part path (xl/worksheets/sheetN.xml) */
    private static function sheetFiles(ZipArchive $zip): array
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        preg_match_all('#<Relationship [^>]*Id="([^"]+)"[^>]*Target="([^"]+)"#', $rels, $m1, PREG_SET_ORDER);
        preg_match_all('#<Relationship [^>]*Target="([^"]+)"[^>]*Id="([^"]+)"#', $rels, $m2, PREG_SET_ORDER);
        $target = [];
        foreach ($m1 as $m) {
            $target[$m[1]] = $m[2];
        }
        foreach ($m2 as $m) {
            $target[$m[2]] ??= $m[1];
        }
        $out = [];
        preg_match_all('#<sheet [^>]*name="([^"]+)"[^>]*r:id="([^"]+)"#', $wb, $sheets, PREG_SET_ORDER);
        foreach ($sheets as $s) {
            $t = ltrim($target[$s[2]] ?? '', '/');
            $out[html_entity_decode($s[1])] = str_starts_with($t, 'xl/') ? $t : 'xl/'.$t;
        }

        return $out;
    }

    /** Returns the drawing part for a sheet, creating one (and its sheet rel + <drawing/> element) when the sheet has none. */
    private static function drawingFor(ZipArchive $zip, string $sheetPath): string
    {
        $relsPath = dirname($sheetPath).'/_rels/'.basename($sheetPath).'.rels';
        $rels = $zip->getFromName($relsPath) ?: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>';

        if (preg_match('#<Relationship [^>]*Type="[^"]*/drawing"[^>]*Target="([^"]+)"#', $rels, $m) || preg_match('#<Relationship [^>]*Target="([^"]+)"[^>]*Type="[^"]*/drawing"#', $rels, $m)) {
            return 'xl/drawings/'.basename($m[1]);
        }

        $n = 1;
        while ($zip->locateName("xl/drawings/drawing{$n}.xml") !== false) {
            $n++;
        }
        $path = "xl/drawings/drawing{$n}.xml";
        $zip->addFromString($path, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"></xdr:wsDr>');
        $rels = str_replace('</Relationships>', '<Relationship Id="rIdPdsDrawing" Type="'.self::NS_REL.'/drawing" Target="../drawings/drawing'.$n.'.xml"/></Relationships>', $rels);
        $zip->addFromString($relsPath, $rels);

        $sheetXml = $zip->getFromName($sheetPath);
        $tag = '<drawing xmlns:r="'.self::NS_REL.'" r:id="rIdPdsDrawing"/>';
        // <drawing> must precede legacyDrawing/tableParts/extLst and follow pageSetup/headerFooter/rowBreaks.
        $sheetXml = preg_match('#<(legacyDrawing|legacyDrawingHF|picture|oleObjects|controls|webPublishItems|tableParts|extLst)[ />]#', $sheetXml, $mm, PREG_OFFSET_CAPTURE)
            ? substr_replace($sheetXml, $tag, $mm[0][1], 0)
            : str_replace('</worksheet>', $tag.'</worksheet>', $sheetXml);
        $zip->addFromString($sheetPath, $sheetXml);

        $ct = $zip->getFromName('[Content_Types].xml');
        if (! str_contains($ct, "/xl/drawings/drawing{$n}.xml")) {
            $ct = str_replace('</Types>', '<Override PartName="/xl/drawings/drawing'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/></Types>', $ct);
            $zip->addFromString('[Content_Types].xml', $ct);
        }

        return $path;
    }

    private static function ensureContentTypes(ZipArchive $zip): void
    {
        $ct = $zip->getFromName('[Content_Types].xml');
        if (! preg_match('#<Default [^>]*Extension="png"#i', $ct)) {
            $zip->addFromString('[Content_Types].xml', str_replace('<Override', '<Default Extension="png" ContentType="image/png"/><Override', $ct));
        }
    }
}
