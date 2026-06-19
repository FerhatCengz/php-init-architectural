<?php

require_once __DIR__ . '/../../vendor/autoload.php';

class SecurityHelper
{
    private static $purifier;

    private static function getPurifier()
    {
        if (!self::$purifier) {
            $config = HTMLPurifier_Config::createDefault();

            // Disable Caching to prevent 'Directory not writable' warnings and corrupt JSON responses
            $config->set('Cache.DefinitionImpl', null);

            // Allow iframes from trusted sources (Google Maps, YouTube)
            $config->set('HTML.SafeIframe', true);
            $config->set('URI.SafeIframeRegexp', '%^(https?:)?//(www\.youtube(?:-nocookie)?\.com/embed/|player\.vimeo\.com/video/|www\.google\.com/maps/embed)%'); // Adjust regex for Google Maps if needed

            // Allow basic formatting tags
            $config->set('HTML.Allowed', 'p,b,i,u,strong,em,a[href|title|target],ul,ol,li,br,span[style],div[style],img[src|alt|width|height],iframe[src|width|height|frameborder|allowfullscreen|data-src]');

            // Allow some styling
            $config->set('CSS.AllowedProperties', 'font-weight,font-style,text-decoration,padding-left,color,background-color,text-align');

            // Custom element definitions require an ID and Revision to be set
            $config->set('HTML.DefinitionID', 'YOUTHLEARN_custom_tags');
            $config->set('HTML.DefinitionRev', 1);

            // Add support for 'allowfullscreen' and 'data-src' on iframe to prevent warnings
            if ($def = $config->maybeGetRawHTMLDefinition()) {
                $def->addAttribute('iframe', 'allowfullscreen', 'Bool');
                $def->addAttribute('iframe', 'data-src', 'URI');
            } else {
                $def = $config->getHTMLDefinition(true);
                $def->addAttribute('iframe', 'allowfullscreen', 'Bool');
                $def->addAttribute('iframe', 'data-src', 'URI');
            }

            self::$purifier = new HTMLPurifier($config);
        }
        return self::$purifier;
    }

    /**
     * Sanitize HTML content to prevent XSS.
     * 
     * @param string $html
     * @return string
     */
    public static function cleanHTML($html)
    {
        if (empty($html))
            return '';
        return self::getPurifier()->purify($html);
    }

    /**
     * Sanitize plain text (strip tags).
     * 
     * @param string $text
     * @return string
     */
    public static function cleanText($text)
    {
        if (empty($text))
            return '';
        return htmlspecialchars(strip_tags($text), ENT_QUOTES, 'UTF-8');
    }
}
