<?php

/**
 * SVG Sanitizer
 * 
 * Removes dangerous elements and attributes from SVG files to prevent XSS.
 * SVGs can contain embedded scripts, event handlers, and external references
 * that execute JavaScript when rendered in a browser.
 */
class SvgSanitizer
{
    /** Why sanitize() answers false, for whoever refuses the file to say. */
    public const WHY_REFUSED = 'it does not read as XML, it uses entities its own DTD defines, or nothing of it may be kept';

    /** Elements that can execute code or load external content */
    private const DANGEROUS_ELEMENTS = [
        'script',
        'foreignObject',
        'handler',     // SVG animation event handler
        'set',         // Can modify attributes to inject scripts
    ];

    /**
     * The language of web pages. A browser gives an element of it a web page's
     * behaviour wherever it stands, in a drawing too, so none is kept, whatever
     * its name. The elements of any other language (a drawing program's own, the
     * licence and the author in <metadata>) do nothing in a browser and stay.
     */
    private const WEB_PAGE_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    /** Attributes that can execute JavaScript */
    private const DANGEROUS_ATTR_PREFIXES = [
        'on',  // onclick, onload, onerror, onmouseover, etc.
    ];

    /** URI attributes that could contain javascript:/data: payloads */
    private const URI_ATTRIBUTES = [
        'href',
        'xlink:href',
        'src',
        'action',
        'formaction',
    ];

    /** URI schemes that must be blocked */
    private const BLOCKED_SCHEMES = [
        'javascript:',
        'data:',
        'vbscript:',
    ];

    /**
     * SMIL animation elements. <set> is removed wholesale (DANGEROUS_ELEMENTS);
     * these are removed by the attribute they name (removeAnimationInjectors()).
     */
    private const ANIMATION_ELEMENTS = [
        'animate',
        'animateTransform',
        'animateMotion',
        'animateColor',
    ];

    /**
     * data: URIs permitted on URI attributes: passive raster images only.
     * Every other data: variant (image/svg+xml, text/html, application/*)
     * is blocked together with javascript:/vbscript:. Lets legit inline
     * images (common in exported SVGs) through without reopening the hole.
     */
    private const SAFE_DATA_IMAGE_RE = '#^data:image/(png|jpe?g|gif|webp|bmp)[;,]#';

    /**
     * Sanitize an SVG file in place.
     * 
     * @param string $filePath Absolute path to the SVG file
     * @param bool|null $lost Set to whether something was removed (sanitize())
     * @return bool True if sanitization succeeded
     */
    public static function sanitizeFile(string $filePath, ?bool &$lost = null): bool
    {
        $svgContent = file_get_contents($filePath);
        if ($svgContent === false) {
            return false;
        }

        $sanitized = self::sanitize($svgContent, $lost);
        if ($sanitized === false) {
            return false;
        }

        return file_put_contents($filePath, $sanitized) !== false;
    }

    /**
     * Sanitize SVG content string.
     * 
     * @param string $svgContent Raw SVG markup
     * @param bool|null $lost Set to whether an element or an attribute was removed: the text alone does not say it,
     *                   since a drawing that loses nothing is written again too
     * @return string|false Sanitized SVG, or false when it does not parse, its
     *                      root is an element that is removed, or it uses an
     *                      entity its own DTD defines
     */
    public static function sanitize(string $svgContent, ?bool &$lost = null): string|false
    {
        $lost = false;
        $dom = self::parseXml($svgContent);
        if ($dom === null) {
            return false;
        }

        // Remove dangerous elements
        $lost = self::removeDangerousElements($dom);

        // The root was one of them: no drawing is left.
        if ($dom->documentElement === null) {
            return false;
        }

        // Remove dangerous attributes from all remaining elements
        $lost = self::removeDangerousAttributes($dom) || $lost;

        // Remove SMIL animation elements that inject a URL/event attribute
        $lost = self::removeAnimationInjectors($dom) || $lost;

        // Remove <use>/<image> elements with external references
        $lost = self::removeExternalResourceRefs($dom) || $lost;

        // Remove <style> elements referencing an external resource
        $lost = self::removeExternalStyleRefs($dom) || $lost;

        // Serialize back to XML string
        $result = $dom->saveXML($dom->documentElement);
        if ($result === false) {
            return false;
        }

        // Prepend XML declaration for well-formed SVG
        $sanitized = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $result;

        // The tree was judged, and the text is what a browser reads. One that
        // does not read by itself is no drawing: it names an entity, whose
        // definition is not kept.
        return self::parseXml($sanitized) !== null ? $sanitized : false;
    }

    /**
     * Whether an XML document has an SVG root in the SVG namespace. Not known, so no, where PHP has no DOM extension:
     * what must clean a drawing asks for it first (qs_extension_refusal()).
     */
    public static function hasSvgRoot(string $content): bool
    {
        if (!class_exists('DOMDocument')) {
            return false;
        }
        $root = self::parseXml($content)?->documentElement;
        return $root !== null && $root->localName === 'svg' && $root->namespaceURI === 'http://www.w3.org/2000/svg';
    }

    private static function parseXml(string $content): ?DOMDocument
    {
        if ($content === '') {
            return null;
        }

        $previousErrors = libxml_use_internal_errors(true);
        $previousLoader = libxml_get_external_entity_loader();
        // Keep external entities unavailable, including local files.
        libxml_set_external_entity_loader(static function () { return null; });

        try {
            $dom = new DOMDocument();
            return $dom->loadXML($content, LIBXML_NONET) ? $dom : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
            libxml_set_external_entity_loader($previousLoader);
        }
    }

    /**
     * Remove all dangerous elements and their children: the ones named above,
     * and every element of the web page's language. Whether there was one, as each
     * of the removals below answers.
     */
    private static function removeDangerousElements(DOMDocument $dom): bool
    {
        $lost = false;
        $lists = [$dom->getElementsByTagNameNS(self::WEB_PAGE_NAMESPACE, '*')];
        foreach (self::DANGEROUS_ELEMENTS as $tagName) {
            $lists[] = $dom->getElementsByTagName($tagName);
        }
        foreach ($lists as $list) {
            // Collect nodes first (modifying during iteration breaks it)
            $nodes = [];
            for ($i = $list->length - 1; $i >= 0; $i--) {
                $nodes[] = $list->item($i);
            }
            foreach ($nodes as $node) {
                $node->parentNode->removeChild($node);
                $lost = true;
            }
        }
        return $lost;
    }

    /**
     * Remove event handler attributes and dangerous URI values.
     */
    private static function removeDangerousAttributes(DOMDocument $dom): bool
    {
        $lost = false;
        $xpath = new DOMXPath($dom);
        $allElements = $xpath->query('//*');

        foreach ($allElements as $element) {
            $attrsToRemove = [];

            foreach ($element->attributes as $attr) {
                $name = strtolower($attr->name);

                // Remove event handler attributes (on*)
                foreach (self::DANGEROUS_ATTR_PREFIXES as $prefix) {
                    if (str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                        $attrsToRemove[] = $attr;
                        continue 2;
                    }
                }

                // Check URI attributes for dangerous schemes
                if (in_array($name, self::URI_ATTRIBUTES, true)) {
                    $value = strtolower(trim($attr->value));
                    // Strip whitespace/control chars that could bypass detection
                    $value = preg_replace('/[\x00-\x20]+/', '', $value);
                    // Passive raster data-URIs (inline images) are allowed;
                    // all other data: variants fall through to the block list
                    // alongside javascript:/vbscript:.
                    if (preg_match(self::SAFE_DATA_IMAGE_RE, $value)) {
                        continue;
                    }
                    foreach (self::BLOCKED_SCHEMES as $scheme) {
                        if (str_starts_with($value, $scheme)) {
                            $attrsToRemove[] = $attr;
                            // continue the ATTRIBUTES loop (level 2), not the
                            // elements loop. A `continue 3` would skip past
                            // the removeAttributeNode block below, making the
                            // whole javascript:/data:/vbscript: filter dead
                            // code — the value would survive.
                            continue 2;
                        }
                    }
                }
            }

            // Remove via the attribute NODE, not its name: a namespaced
            // attribute (e.g. xlink:href) reports $attr->name === 'href',
            // so removeAttribute('href') would NOT drop the namespaced node
            // and the dangerous value (javascript:/data:) would survive.
            // removeAttributeNode handles both plain + namespaced attrs.
            foreach ($attrsToRemove as $attr) {
                $element->removeAttributeNode($attr);
                $lost = true;
            }
        }
        return $lost;
    }

    /**
     * Remove SMIL animation elements that animate a URL or event attribute:
     * they write its value when the drawing is shown, after the attribute sweep
     * has run. An animation is kept when the attribute it names is a plain word
     * (letters, digits, hyphens) and neither a URL attribute nor an on* one:
     * opacity, transform, a colour. One that names no attribute (<animateMotion>
     * needs none) is kept. Any other goes.
     */
    private static function removeAnimationInjectors(DOMDocument $dom): bool
    {
        $lost = false;
        foreach (self::ANIMATION_ELEMENTS as $tagName) {
            $nodes = [];
            $list = $dom->getElementsByTagName($tagName);
            for ($i = $list->length - 1; $i >= 0; $i--) {
                $nodes[] = $list->item($i);
            }
            foreach ($nodes as $node) {
                if (!$node->hasAttribute('attributeName')) {
                    continue;
                }
                $target = strtolower($node->getAttribute('attributeName'));
                $isPlainWord = preg_match('/^[a-z0-9-]+$/D', $target) === 1;
                $isUrlAttr = in_array($target, self::URI_ATTRIBUTES, true);
                $isEventAttr = str_starts_with($target, 'on') && strlen($target) > 2;
                if (!$isPlainWord || $isUrlAttr || $isEventAttr) {
                    $node->parentNode->removeChild($node);
                    $lost = true;
                }
            }
        }
        return $lost;
    }

    /**
     * Remove <use>/<image> elements whose href points at an EXTERNAL
     * resource (http(s):// or protocol-relative //). External <use> can
     * pull in remote SVG that bypasses sanitization; external <image> is an
     * SSRF-on-view / tracking beacon when the stored SVG is served. Local /
     * fragment / relative refs and inline data:image URIs are kept.
     */
    private static function removeExternalResourceRefs(DOMDocument $dom): bool
    {
        $lost = false;
        foreach (['use', 'image'] as $tagName) {
            $nodes = [];
            $list = $dom->getElementsByTagName($tagName);
            for ($i = $list->length - 1; $i >= 0; $i--) {
                $node = $list->item($i);
                $href = $node->getAttribute('href') ?: $node->getAttributeNS('http://www.w3.org/1999/xlink', 'href');
                // External if it starts with http://, https://, or // (protocol-relative)
                if ($href && preg_match('#^\s*(https?://|//)#i', $href)) {
                    $nodes[] = $node;
                }
            }
            foreach ($nodes as $node) {
                $node->parentNode->removeChild($node);
                $lost = true;
            }
        }
        return $lost;
    }

    /**
     * Remove <style> elements that reference an external resource via
     * @import or url(http(s)://…) / url(//…). External CSS is a privacy /
     * exfil vector, and @import can pull in remote rules. Internal <style>
     * with local url(#frag) / relative refs is kept.
     */
    private static function removeExternalStyleRefs(DOMDocument $dom): bool
    {
        $nodes = [];
        $list = $dom->getElementsByTagName('style');
        for ($i = $list->length - 1; $i >= 0; $i--) {
            $node = $list->item($i);
            $css = $node->textContent;
            if (preg_match('#@import|url\(\s*[\'"]?\s*(https?:)?//#i', $css)) {
                $nodes[] = $node;
            }
        }
        foreach ($nodes as $node) {
            $node->parentNode->removeChild($node);
        }
        return $nodes !== [];
    }
}
