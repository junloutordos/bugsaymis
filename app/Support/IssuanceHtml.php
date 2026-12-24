<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Allow-list for the issuance body. The rich text editor emits HTML and mPDF fetches any URL it finds in images,
 * stylesheets or CSS backgrounds, so only the formatting the editor's toolbar can produce is kept.
 */
final class IssuanceHtml
{
    private static ?HTMLPurifier $purifier = null;

    public static function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return $html;
        }

        return (self::$purifier ??= self::make())->purify($html);
    }

    private static function make(): HTMLPurifier
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null);
        $config->set('HTML.DefinitionID', 'issuance-body');
        $config->set('HTML.Allowed', 'h1[style],h2[style],h3[style],p[style],br,hr,strong,b,em,i,u,s,code,pre,blockquote,ul,ol[start],li,'
            .'a[href],span[style],mark[style],table[style],colgroup,col[style],tbody,thead,tr,th[colspan|rowspan|style],td[colspan|rowspan|style]');
        $config->set('CSS.AllowedProperties', 'text-align,font-size,color,background-color,width,min-width');
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        if ($def = $config->maybeGetRawHTMLDefinition()) {
            $def->addElement('mark', 'Inline', 'Inline', 'Common');
        }

        return new HTMLPurifier($config);
    }
}
