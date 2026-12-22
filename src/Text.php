<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * The comment as the gateway sees it: plain text, and the way back to safe HTML.
 *
 * Pure functions; `mb_*` are available on every WordPress site (WordPress ships fallbacks
 * for `mb_substr` and `mb_strlen`).
 */
final class Text
{
    /**
     * The most the gateway assesses of one comment, in characters. A longer comment is
     * assessed on its first 3000 characters.
     */
    public const MAX_CHARS = 3000;

    /** The most `meta.link_domains` the contract takes. */
    public const MAX_LINK_DOMAINS = 10;

    /** The character the gateway puts in place of each hidden character of a masked text. */
    public const MASK = '█';

    /**
     * The whitespace {@see trim} removes, as UTF-8: the 26 characters PCRE's `[\s\p{Z}]`
     * matches with `/u` (`TextTest` holds the two equal), listed so trimming needs no regex.
     */
    private const SPACES = [
        "\t" => true, "\n" => true, "\x0B" => true, "\x0C" => true, "\r" => true, ' ' => true,
        "\u{85}" => true, "\u{A0}" => true, "\u{1680}" => true, "\u{180E}" => true,
        "\u{2000}" => true, "\u{2001}" => true, "\u{2002}" => true, "\u{2003}" => true,
        "\u{2004}" => true, "\u{2005}" => true, "\u{2006}" => true, "\u{2007}" => true,
        "\u{2008}" => true, "\u{2009}" => true, "\u{200A}" => true, "\u{2028}" => true,
        "\u{2029}" => true, "\u{202F}" => true, "\u{205F}" => true, "\u{3000}" => true,
    ];

    /**
     * An opening tag whose quoted values hold no `>` (kses, which filters every comment the
     * plugin moderates, ends a tag at its first `>`). Possessive, and stopping at the next
     * `<` outside quotes, so a comment full of unclosed tags costs linear time. A tag this
     * does not match is left to `strip_tags`.
     */
    private const TAG = '/<[a-z][^<>"\']*+(?:(?:"[^">]*+"|\'[^\'>]*+\')[^<>"\']*+)*+>/i';

    /**
     * An opening or closing block tag (or `<br>`), ended at its first `>` as kses ends it:
     * a line break in the plain text, so words on both sides of a block boundary stay apart.
     */
    private const BLOCK = '#</?(?:blockquote|p|div|li|ul|ol|pre|h[1-6]|br)\b[^<>]*+>#i';

    /**
     * What a reader does not see on its own: whitespace and separators, format characters
     * (`\p{Cf}`: a zero-width space, a soft hyphen, a word joiner, a byte order mark…),
     * marks (`\p{M}`: a combining grapheme joiner, a variation selector, an accent), controls,
     * and the blank fillers some scripts carry (the Hangul fillers, the blank Braille
     * pattern). A mark is read only on the character it combines with: alone it is no text,
     * and real text keeps its base characters (`e` + U+0301 still has the `e`).
     */
    private const INVISIBLE = '/[\s\p{Z}\p{Cf}\p{M}\p{Cc}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]+/u';

    /**
     * A `title` or `alt` attribute inside a tag, quoted or not. The character before it is
     * looked at, not taken: an attribute right after a quoted value (`title="a"alt="b"`,
     * which kses never stores but another filter may) still follows its closing quote.
     */
    private const TEXT_ATTRIBUTE = '/(?<=[\s"\'])(?:title|alt)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i';

    /** A link, in a link's `href` or in the text. */
    private const LINK = '#https?://[^\s"\'<>]+#i';

    /**
     * The attributes of a tag whose value counts for the links (shared rules F7, S2): a
     * link's `href`, and the `title` and `alt` text a reader sees, which is sent too. Not
     * an image's `src` or `srcset`, nor a quote's `cite`: an address the reader never sees
     * as a link is not one. Like {@see TEXT_ATTRIBUTE}, the character before it is looked
     * at, not taken.
     */
    private const LINK_ATTRIBUTE = '/(?<=[\s"\'])(?:href|title|alt)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i';

    /**
     * Second-level labels that are public suffixes under a country code (`co.uk`,
     * `com.pl`…): a short list in place of the Public Suffix List, which is too large to
     * ship. A miss merges two sites into one domain or keeps a subdomain apart; either way
     * only a domain from a link travels.
     */
    private const SECOND_LEVEL = ['ac', 'co', 'com', 'edu', 'gov', 'mil', 'net', 'nom', 'org', 'sch',
        'info', 'biz', 'ltd', 'plc', 'gob', 'or', 'ne', 'go', 'gv', 'waw', 'priv', 'gmina', 'powiat',
        'sklep', 'shop', 'media', 'agro', 'auto'];

    /** A bare domain, as the gateway accepts it in `meta.link_domains`. */
    private const DOMAIN = '/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    /**
     * The comment's plain text: tags removed (with the content of `script` and `style`),
     * the text of `title` and `alt` attributes kept in their place, block tags (`p`, `div`,
     * `blockquote`, lists, `pre`, headings, `br`) turned into line breaks, entities decoded,
     * surrounding whitespace trimmed. Inline tags go without a trace, so `zak<b>a</b>zane`
     * reads `zakazane`, as a reader sees it.
     *
     * Attribute text is assessed like any other text: a reader sees it (a tooltip, an
     * image's alternative), so dropping it would let words past the assessment. It goes
     * with the comment's own text only: a comment whose only content is attribute text (an
     * image with its `alt`, a blank link with a `title`) has no text to assess
     * ({@see ownText}, shared rule F7), because a verdict on the `alt` would stand for an
     * image the gateway never saw. A block
     * boundary is a line break for the reader too: without it,
     * `<blockquote>Zgoda</blockquote>zakazane` would read `Zgodazakazane` and the second
     * word would go unassessed.
     *
     * @param string $html The stored comment content.
     * @return string The text, or '' when it cannot be read whole ({@see extract}).
     */
    public static function plain(string $html): string
    {
        return self::extract($html) ?? '';
    }

    /**
     * {@see plain}, or null when the text cannot be read whole: the content is not valid
     * UTF-8, or one of the regexes gives up (a PCRE limit returns null). A text read in part
     * is never sent in place of the whole (shared rules F7, S1): skipping a step would send
     * what a reader never sees (the content of a `script`) or less than they see (attribute
     * text dropped, two words joined at a block boundary), so such a comment gets the
     * failure mode instead.
     *
     * @param string $html The stored comment content.
     * @return string|null The text, or null when it cannot be read whole.
     */
    public static function extract(string $html): ?string
    {
        if (preg_match('//u', $html) !== 1) {
            return null;
        }
        $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $html);
        if ($text === null) {
            return null;
        }
        $failed = false;
        $text = preg_replace_callback(self::TAG, static function (array $match) use (&$failed): string {
            $texts = self::attributeText($match);
            if ($texts === null) {
                $failed = true;
                return $match[0];
            }
            return $texts;
        }, $text);
        if ($text === null || $failed) {
            return null;
        }
        // After the attribute text, which a block tag with a `title` keeps in its place.
        $text = preg_replace(self::BLOCK, "\n", $text);
        if ($text === null) {
            return null;
        }
        return self::trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The comment's own text: {@see plain} without the text of `title` and `alt`
     * attributes. When it is empty the comment has no text to assess, whatever its
     * attributes say (shared rule F7): an image is not text, and its `alt` is sent only
     * beside text a reader sees.
     *
     * @param string $html The stored comment content.
     * @return string The text, or '' when the content is not valid UTF-8.
     */
    public static function ownText(string $html): string
    {
        if (preg_match('//u', $html) !== 1) {
            return '';
        }
        // Asked once extract() read the whole text: a regex that gives up here leaves its
        // input, so the comment counts as having text, never less.
        $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $html) ?? $html;
        $text = preg_replace(self::BLOCK, "\n", $text) ?? $text;
        return self::trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Whether the comment has text of its own that a reader sees: {@see ownText} with
     * something left once every invisible character ({@see INVISIBLE}) is removed. Without
     * it the comment has no text to assess (shared rule F7): a zero-width space in a
     * blank link or beside an image is not text, and must not carry an `alt` or a `title`
     * to the gateway. When the check cannot run (a PCRE limit) the answer is yes: the
     * comment is sent, more text and never less. What is sent stays {@see plain}.
     *
     * @param string $html The stored comment content.
     * @return bool The answer; false for content that is not valid UTF-8.
     */
    public static function hasOwnText(string $html): bool
    {
        $own = self::ownText($html);
        if ($own === '') {
            return false;
        }
        $visible = preg_replace(self::INVISIBLE, '', $own);
        return $visible === null || $visible !== '';
    }

    /**
     * Whether a plain text is longer than the gateway assesses, so what is sent is only its
     * beginning.
     *
     * @param string $plain The plain text.
     * @return bool The answer.
     */
    public static function isCut(string $plain): bool
    {
        return mb_strlen($plain, 'UTF-8') > self::MAX_CHARS;
    }

    /**
     * What is sent: the first {@see MAX_CHARS} characters of the plain text, trimmed.
     *
     * @param string $plain The plain text.
     * @return string The text to assess.
     */
    public static function cut(string $plain): string
    {
        return self::trim(mb_substr($plain, 0, self::MAX_CHARS, 'UTF-8'));
    }

    /**
     * Whether a masked text may stand for the text that was sent: the same number of
     * characters, each either the sent character or {@see MASK}. A masked text of another
     * length or with another character would publish words the gateway never assessed as
     * the author's, so the plugin holds such a comment instead.
     *
     * Plugin logic (what the plugin publishes), not a fork of the client's verification.
     *
     * @param string $sent   The text that was sent for assessment.
     * @param string $masked The gateway's `ocenzurowany`.
     * @return bool The answer; false for an empty or invalid UTF-8 text.
     */
    public static function maskFits(string $sent, string $masked): bool
    {
        $sentChars = preg_split('//u', $sent, -1, PREG_SPLIT_NO_EMPTY);
        $maskedChars = preg_split('//u', $masked, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($sentChars) || !is_array($maskedChars) || $sentChars === []
            || count($sentChars) !== count($maskedChars)) {
            return false;
        }
        foreach ($maskedChars as $i => $char) {
            if ($char !== $sentChars[$i] && $char !== self::MASK) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether stored content is plain text: what a reader sees is exactly its plain text,
     * with no markup, links or attribute text. Only such a comment may be replaced by its
     * masked text, because then the replacement changes nothing but the masked characters.
     *
     * @param string $html The stored comment content.
     * @return bool The answer.
     */
    public static function isPlain(string $html): bool
    {
        return self::plain($html) === self::trim(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Whether stored content is a masked text of an original: plain text that fits the
     * original's plain text ({@see isPlain}, {@see maskFits}).
     *
     * @param string $original The original content.
     * @param string $content  The stored content.
     * @return bool The answer.
     */
    public static function isMaskOf(string $original, string $content): bool
    {
        return self::isPlain($content) && self::maskFits(self::plain($original), self::plain($content));
    }

    /**
     * Plain text as HTML that shows exactly that text, as element content (never for an
     * attribute): `&`, `<` and `>` are escaped, so nothing in it is markup. Quotes and
     * apostrophes stay as they are, as WordPress stores them in a visitor's comment: its
     * content filters rewrite their numeric references (7.2 stores `&#039;` as `&#39;`,
     * earlier releases the reverse), and a write that reads back differently is refused.
     *
     * @param string $text The text.
     * @return string Escaped HTML.
     */
    public static function asHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * How many distinct `http(s)` links a comment carries: in a link's `href` or in its
     * text, where a bare address is a link too ({@see links}).
     *
     * @param string $html The stored comment content.
     * @return int The count, at most 100000 (the contract's ceiling).
     */
    public static function linkCount(string $html): int
    {
        return min(100000, count(self::links($html)));
    }

    /**
     * The registrable domains of a comment's `http(s)` links, for `meta.link_domains`: in
     * order of appearance, without repeats, at most {@see MAX_LINK_DOMAINS}. IP addresses,
     * single-label hosts and anything the gateway would not take as a bare domain are left
     * out. Only the content's links count, never the author's website.
     *
     * @param string $html The stored comment content.
     * @return array<int,string> The domains, lower case.
     */
    public static function linkDomains(string $html): array
    {
        $domains = [];
        foreach (self::links($html) as $url) {
            $domain = self::registrableDomain((string)parse_url($url, PHP_URL_HOST));
            if ($domain !== null) {
                $domains[$domain] = true;
                if (count($domains) === self::MAX_LINK_DOMAINS) {
                    break;
                }
            }
        }
        return array_keys($domains);
    }

    /**
     * The distinct links of a comment, trailing punctuation removed: each tag stands for
     * its `href`, `title` and `alt` values ({@see LINK_ATTRIBUTE}), so an image's address
     * is not a link (shared rules F7, S2) while a link's target and a bare address are.
     * When the regex gives up (a PCRE limit), the whole markup is read, as before: more
     * links, never fewer.
     *
     * @param string $html The stored comment content.
     * @return array<int,string> The links, lower case, in order of appearance.
     */
    private static function links(string $html): array
    {
        $readable = preg_replace_callback(self::TAG, [self::class, 'linkAttributes'], $html) ?? $html;
        preg_match_all(self::LINK, $readable, $matches);
        $links = [];
        foreach ($matches[0] as $url) {
            $links[strtolower(rtrim($url, '.,;:!?)'))] = true;
        }
        return array_map('strval', array_keys($links));
    }

    /**
     * A host's registrable domain: its last two labels, or three under a country code
     * whose second level is a public suffix ({@see SECOND_LEVEL}).
     *
     * @param string $host A URL's host.
     * @return string|null The domain, or null for an IP address or anything not a domain.
     */
    private static function registrableDomain(string $host): ?string
    {
        $host = rtrim(strtolower($host), '.');
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        if (preg_match('/[^\x00-\x7f]/', $host) === 1) {
            if (!function_exists('idn_to_ascii')) {
                return null;
            }
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (!is_string($ascii)) {
                return null;
            }
            $host = strtolower($ascii);
        }
        $labels = explode('.', $host);
        $count = count($labels);
        if ($count < 2) {
            return null;
        }
        $take = $count >= 3 && strlen($labels[$count - 1]) === 2
            && in_array($labels[$count - 2], self::SECOND_LEVEL, true) ? 3 : 2;
        $domain = implode('.', array_slice($labels, -$take));
        return preg_match(self::DOMAIN, $domain) === 1 ? $domain : null;
    }

    /**
     * {@see extract}'s callback: a tag with `title` or `alt` text becomes that text between
     * spaces; any other tag is left for `strip_tags`.
     *
     * @param array<int,string> $match The tag.
     * @return string|null The replacement, or null when the regex gave up.
     */
    private static function attributeText(array $match): ?string
    {
        if (preg_match_all(self::TEXT_ATTRIBUTE, $match[0], $attributes, PREG_SET_ORDER) === false) {
            return null;
        }
        $texts = [];
        foreach ($attributes as $attribute) {
            $value = trim(($attribute[1] ?? '') . ($attribute[2] ?? '') . ($attribute[3] ?? ''));
            if ($value !== '') {
                // Still HTML until the entities are decoded: a `<` in it must not open a tag.
                $texts[] = str_replace(['<', '>'], ['&lt;', '&gt;'], $value);
            }
        }
        return $texts === [] ? $match[0] : ' ' . implode(' ', $texts) . ' ';
    }

    /**
     * {@see links}'s callback: a tag becomes the values of its `href`, `title` and `alt`
     * attributes between spaces, and nothing else of it (the whole tag when the regex
     * gives up).
     *
     * @param array<int,string> $match The tag.
     * @return string The replacement.
     */
    private static function linkAttributes(array $match): string
    {
        if (preg_match_all(self::LINK_ATTRIBUTE, $match[0], $attributes, PREG_SET_ORDER) === false) {
            return $match[0];
        }
        $values = [];
        foreach ($attributes as $attribute) {
            $values[] = ($attribute[1] ?? '') . ($attribute[2] ?? '') . ($attribute[3] ?? '');
        }
        return ' ' . implode(' ', $values) . ' ';
    }

    /**
     * Removes Unicode whitespace ({@see SPACES}) from both ends.
     *
     * A scan, not a regex: `\s+$` backtracks through every run of interior whitespace, so it
     * is quadratic and, at the PCRE limit, returns null — which must never turn a text into
     * an empty one (an empty text gets the failure mode, and fail-open publishes it). Each
     * byte is looked at once or twice.
     *
     * @param string $text Valid UTF-8.
     * @return string The trimmed text.
     */
    private static function trim(string $text): string
    {
        $start = 0;
        $end = strlen($text);
        while (($length = self::spaceAt($text, $start, $end, true)) > 0) {
            $start += $length;
        }
        while (($length = self::spaceAt($text, $end, $start, false)) > 0) {
            $end -= $length;
        }
        return (string)substr($text, $start, $end - $start);
    }

    /**
     * The byte length of the whitespace character right after (`$forward`) or right before
     * `$at`, within the bound, or 0 when there is none. UTF-8 is self-synchronising, so a
     * listed sequence found against a character boundary is a whole character.
     *
     * @param string $text    Valid UTF-8.
     * @param int    $at      A byte offset at a character boundary.
     * @param int    $bound   The end of the text (forward) or the scan's start (backward).
     * @param bool   $forward The direction.
     * @return int 0 to 3.
     */
    private static function spaceAt(string $text, int $at, int $bound, bool $forward): int
    {
        for ($length = 1; $length <= 3; $length++) {
            $from = $forward ? $at : $at - $length;
            if ($forward ? $at + $length > $bound : $from < $bound) {
                return 0;
            }
            if (isset(self::SPACES[substr($text, $from, $length)])) {
                return $length;
            }
        }
        return 0;
    }
}
