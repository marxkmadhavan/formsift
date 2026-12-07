<?php
/**
 * formsift: spam filtering for small-business contact forms, without a CAPTCHA.
 *
 * No third-party script, no API call, no dependency. Three calls:
 *
 *   Formsift::phone()     a phone FORMAT GATE. Joins a country-code dropdown with the typed
 *                         number and returns +E.164, '' (field left empty) or null (refuse).
 *                         Contact-form bots tend to type a random 10 or 11 digit number with no
 *                         country code. Where local numbers are a different length (Singapore and
 *                         Hong Kong: 8 digits) that one mismatch stops most of them. Where local
 *                         numbers are 10 digits (US, Canada, India) it stops very little.
 *
 *   Formsift::score()     a CONTENT SCORE for what gets past the gate: off-site links, keyboard
 *                         mash, invisible characters, repeated bodies, and (opt-in) cold-pitch
 *                         phrases. Every rule that fires is named in `reasons`. Read-only.
 *
 *   Formsift::remember()  records a hash of the message and sender for the repeat rules. Call it
 *                         only once the message has been handled (delivered, or deliberately
 *                         dropped), so a failed delivery that the visitor retries is not scored
 *                         as a duplicate.
 *
 * examples/handler.php shows the pattern: refuse a bad phone visibly, deliver flagged messages
 * with a subject tag, drop only at a much higher score.
 *
 * MIT licence. Copyright (c) 2026 Marxk Madhavan.
 */
declare(strict_types=1);

namespace Formsift;

final class Formsift
{
    /** Only this many characters of the message are scored. Bounds the cost of every rule. */
    public const MAX_SCORED_CHARS = 10000;

    /**
     * 8-digit countries. A bare number typed with no country code is accepted for these only
     * (see $home in phone()): an 8-digit number cannot be confused with the 10-11 digit strings
     * bots send. Other countries also have fixed lengths, but a bare 10-digit number could be
     * a US one, so for them we never guess.
     */
    private const FIXED = [
        '+65'  => '~^[3689]\d{7}$~',     // Singapore: 8 digits, starts 3/6/8/9
        '+852' => '~^[2-9]\d{7}$~',      // Hong Kong: 8 digits
    ];

    /**
     * National significant number lengths (digits after the country code, trunk 0 removed),
     * landlines and mobiles together, from each country's numbering plan. A number outside its
     * country's range is refused. Codes not listed fall back to the E.164 bound of 8-15 digits.
     * Lengths are checked, not whether the number exists.
     */
    public const LENGTHS = [
        '+1' => [10, 10],  '+44' => [9, 10], '+61' => [9, 9],  '+91' => [10, 10],
        '+86' => [10, 11], '+60' => [8, 10], '+62' => [8, 12], '+63' => [8, 10],
        '+66' => [8, 9],   '+84' => [9, 10], '+81' => [9, 10], '+82' => [8, 10],
        '+33' => [9, 9],   '+971' => [8, 9], '+64' => [8, 10], '+353' => [7, 9],
        '+886' => [8, 9],  '+34' => [9, 9],  '+39' => [6, 11], '+31' => [9, 9],
    ];

    /** Characters that render as nothing. All are removed before scoring. */
    private const INVISIBLE = '\x{200B}-\x{200D}\x{2060}-\x{2064}\x{FEFF}\x{00AD}';
    /** The ones that score. The soft hyphen (U+00AD) is left out: Word pastes it into real text. */
    private const INVISIBLE_SCORED = '\x{200B}-\x{200D}\x{2060}-\x{2064}\x{FEFF}';

    /** TLDs that are not English words: a bare lowercase "name.com" counts as a link. */
    private const TLD_ALONE = ['com', 'net', 'org', 'biz', 'io', 'xyz', 'ru', 'cn', 'test'];
    /** TLDs that are also words or common typos ("Hi.My son"): count only with a path. */
    private const TLD_WITH_PATH = ['info', 'ai', 'app', 'dev', 'top', 'shop', 'click', 'online', 'link',
        'store', 'site', 'live', 'club', 'co', 'me', 'sg', 'my', 'uk', 'us', 'in'];

    /**
     * Opt-in phrase list for cold sales pitches (SEO, press releases, "AI visibility" reports).
     * OFF by default. Turn it on with ['pitch_phrases' => Formsift::PITCH_PHRASES] only if your
     * business does not itself buy or sell marketing, web or PR services: for an agency, these
     * phrases describe its best leads. Each entry counts once, however often it matches.
     */
    public const PITCH_PHRASES = [
        'generate more leads', 'web visitors', 'lead generation', 'seo services', '(?-i:SEO) (?:for|agency|expert|specialist)',
        'rank(?:ing)? on google', 'boost your traffic', 'press release', 'newswire',
        'distribution services', '(?:more|online|business) visibility',
        'promote your (?:website|business|brand|product|company)', 'promotional packages?',
        'backlinks?', 'guest posts?', 'marketing services', 'your (?:business|website|company) (?:more|grow)',
        'visibility in (?:chatgpt|ai|search)', 'ai answers', 'potential customers?',
        'your competitors|competitors are', 'unsubscribe|email preferences',
    ];

    /**
     * @param string $cc    value of the country-code dropdown: '+65', '+44', 'other', or ''
     *                      when the form did not send one (old cached page, or a bot)
     * @param string $raw   what the person typed
     * @param string|null $home  your home country code; with no dropdown value, a bare number
     *                      is accepted only if this is '+65' or '+852' and the number fits it
     * @return string|null  '+E.164', '' for no phone (treat the field as optional), null = refuse
     */
    public static function phone(string $cc, string $raw, ?string $home = null): ?string
    {
        if (strlen($raw) > 64) return null;
        // "+44 (0)7700 …" is a common way to show the trunk 0 that is dropped internationally.
        $p = (string) preg_replace('~[\s().\-]~', '', (string) preg_replace('~\(0\)~', '', $raw));
        if ($p === '') return '';
        if (!preg_match('~^\+?\d+$~', $p)) return null;

        // A leading 00 is the international prefix: "0044 7700…" = "+44 7700…", and "0065…" under a
        // +44 dropdown is a Singapore number, not a UK one.
        if (str_starts_with($p, '00')) $p = '+' . substr($p, 2);
        if ($p[0] === '+') {
            $e = $p;                                         // a typed + always wins
        } elseif (preg_match('~^\+[1-9]\d{0,3}$~', $cc)) {
            // Drop ONE trunk 0 (UK 07…, MY 01…). Italy keeps its leading 0 inside the international number.
            $code = substr($cc, 1);
            $d = $p;
            if ($cc !== '+39') $d = (string) preg_replace('~^0~', '', $d);
            if ($cc === '+1' && strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);   // US "1-415-…"
            // "65" + 8 digits typed under +65 already contains the code. Only decidable for
            // 8-digit countries: an Indian mobile can itself start with 91.
            $fixed = self::FIXED[$cc] ?? null;
            $e = ($fixed && str_starts_with($d, $code) && preg_match($fixed, substr($d, strlen($code))))
                ? '+' . $d : $cc . $d;
        } elseif ($cc === '' && $home !== null && isset(self::FIXED[$home])) {
            $code = substr($home, 1);
            $d = str_starts_with($p, $code) && preg_match(self::FIXED[$home], substr($p, strlen($code)))
                ? substr($p, strlen($code)) : $p;
            if (!preg_match(self::FIXED[$home], $d)) return null;
            $e = $home . $d;
        } else {
            return null;                                     // 'other' without +, or a bare foreign number
        }

        foreach (self::FIXED as $code => $re) {
            if (str_starts_with($e, $code)) {
                return preg_match($re, substr($e, strlen($code))) ? $e : null;
            }
        }
        if (!preg_match('~^\+[1-9]\d{7,14}$~', $e)) return null;
        // US/Canada: area code and exchange can't start with 0 or 1.
        if (str_starts_with($e, '+1') && !preg_match('~^\+1[2-9]\d{2}[2-9]\d{6}$~', $e)) return null;
        $codes = array_keys(self::LENGTHS);
        usort($codes, fn($a, $b) => strlen($b) <=> strlen($a));   // longest code first
        foreach ($codes as $code) {
            if (str_starts_with($e, $code)) {
                [$min, $max] = self::LENGTHS[$code];
                $n = strlen($e) - strlen($code);
                return ($n >= $min && $n <= $max) ? $e : null;
            }
        }
        return $e;
    }

    /**
     * Score a submission. Reads the repeat-check files if state_dir is set; never writes.
     *
     * @param array $f     name, email, phone, message (+ any context field you configure)
     * @param array $opt   threshold (7), state_dir (null = repeat rules off), own_domains ([]),
     *                     blocked_domains ([]), pitch_phrases ([]; see PITCH_PHRASES),
     *                     context_field (null): a required field bots tend to leave empty
     *                     (e.g. a dropdown); a link with that field empty scores extra
     * @return array{score:int, reasons:string[], spam:bool}
     */
    public static function score(array $f, array $opt = []): array
    {
        $email = (string) ($f['email'] ?? '');
        $phone = (string) ($f['phone'] ?? '');
        [$msg, $msgBad, $chars] = self::prepare((string) ($f['message'] ?? ''), self::MAX_SCORED_CHARS);
        [$name, $nameBad] = self::prepare((string) ($f['name'] ?? ''), 200);
        $threshold = (int) ($opt['threshold'] ?? 7);
        $dir   = $opt['state_dir'] ?? null;
        $own   = array_map('strtolower', $opt['own_domains'] ?? []);

        $score = 0; $why = [];
        $add = function (int $n, string $r) use (&$score, &$why) { $score += $n; $why[] = $r; };

        // Bytes that are not UTF-8. Usually a script, but a page served as windows-1252 or
        // ISO-8859-1 sends its own encoding, so this is a weak signal. The text was decoded as
        // windows-1252 by prepare() and the other rules run on that.
        if ($msgBad || $nameBad) $add(3, 'invalid_utf8');

        // Invisible characters wedged between visible ASCII characters, e.g. "example.\u{200B}com".
        // Emoji ZWJ sequences and Persian/Indic ZWNJ sit beside non-ASCII text, so never match.
        // Weak on its own (a real person can paste one); with the link it splits, it adds up.
        if ($msg !== '' && preg_match('~[\x21-\x7E][' . self::INVISIBLE_SCORED . ']+[\x21-\x7E]~u', $msg)) {
            $add(3, 'invisible_chars');
        }
        $msg = self::stripInvisible($msg);

        $dom = strtolower(substr(strrchr($email, '@') ?: '', 1));
        foreach ($opt['blocked_domains'] ?? [] as $b) {
            $b = strtolower($b);
            if ($dom !== '' && ($dom === $b || str_ends_with($dom, '.' . $b))) { $add(10, 'blocked_sender_domain'); break; }
        }

        // Links to anywhere but your own site.
        $offSite = false;
        foreach (self::linkHosts($msg) as $h) {
            $mine = false;
            foreach ($own as $o) { if ($h === $o || str_ends_with($h, '.' . $o)) { $mine = true; break; } }
            if (!$mine) { $offSite = true; break; }
        }
        if ($offSite) {
            $add(4, 'url_in_message');
            $ctx = $opt['context_field'] ?? null;
            if ($ctx !== null && trim((string) ($f[$ctx] ?? '')) === '') $add(3, 'url_without_context');
        }

        // Cold-pitch vocabulary (opt-in), counted per PATTERN: one is 4, two or more is 7.
        $hits = 0;
        foreach ($msg !== '' ? ($opt['pitch_phrases'] ?? []) : [] as $ph) {
            // Whole words only, so "ai answers" can't match inside "Thai answers".
            if (preg_match('~\b(?:' . str_replace('~', '\~', $ph) . ')\b~i', $msg)) $hits++;
        }
        if ($hits) $add($hits >= 2 ? 7 : 4, 'pitch_vocab');

        if ($msg !== '' && preg_match('~hello\s+[a-z0-9 ]{1,40}\s+owner~i', $msg)) $add(5, 'owner_opener');
        if ($chars >= 1000) $add(2, 'very_long_message');
        // Only the first MAX_SCORED_CHARS are scored, so padding could push a link out of view.
        // A contact message this long is rare enough to flag: 5 + 2 above = 7.
        if ($chars > self::MAX_SCORED_CHARS) $add(5, 'over_scoring_limit');

        // Keyboard mash: one letters+digits token, or 3+ "words" averaging 13+ letters with a run
        // of 5+ consonants. Links are left out first. Text that is not plain ASCII is never judged.
        $words = array_values(array_filter(
            preg_split('/\s+/', trim($msg), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn($w) => !preg_match('~^https?://~i', $w) && !preg_match('~\.(?:com|net|org|sg)~i', $w)
        ));
        if ($words && !preg_match('~[^\x00-\x7F]~', implode('', $words))) {
            $coded  = count($words) === 1 && preg_match('~^[a-z]{3,}\d{5,}[a-z]{3,}$~i', $words[0]);
            $mashed = count($words) >= 3 && strlen(implode('', $words)) / count($words) >= 13
                && preg_match('~[bcdfghjklmnpqrstvwxyz]{5,}~i', implode(' ', $words));
            if ($coded || $mashed) $add(7, 'gibberish_message');
        }

        // Random-tail email local part: "name2v7t40d" (letters AND digits mixed, no vowels).
        $local = strtolower(strstr($email, '@', true) ?: '');
        if (strlen($local) <= 64 && !preg_match('~(?:19|20)\d{2}$~', $local) && preg_match('~[a-z0-9]{6}$~', $local, $tm)) {
            $tail = $tm[0];
            if (preg_match('~\d~', $tail) && preg_match('~[a-z]~', $tail) && !preg_match('~[aeiou]~', $tail)) $add(2, 'random_email_tail');
        }

        // Phone points only for a number the gate would refuse (if you use the gate, never).
        if ($phone !== '' && self::phone('', $phone) === null) $add(3, 'phone_not_valid');

        // Repeats, if you give it somewhere to remember (see remember()). Hashes only.
        if (is_string($dir) && is_dir($dir)) {
            $body = self::bodyKey($msg);
            // Short bodies ("Please call me", "Homeschooling") are sent by different real people.
            if ($body !== '' && self::charCount($body) >= 40 && self::seen("$dir/body_hashes.txt", $body)) $add(8, 'body_seen_before');
            // Weak: a real person does send a second message.
            if ($email !== '' && self::seen("$dir/email_hashes.txt", strtolower(trim($email)))) $add(2, 'email_seen_before');
        }

        return ['score' => $score, 'reasons' => $why, 'spam' => $score >= $threshold];
    }

    /**
     * Record this submission for the repeat rules (last 50 bodies, last 200 senders), as
     * truncated SHA-256 hashes. Call after the message was delivered or deliberately dropped.
     */
    public static function remember(array $f, array $opt = []): void
    {
        $dir = $opt['state_dir'] ?? null;
        if (!is_string($dir) || !is_dir($dir)) return;
        [$msg] = self::prepare((string) ($f['message'] ?? ''), self::MAX_SCORED_CHARS);
        $body = self::bodyKey(self::stripInvisible($msg));
        $email = strtolower(trim((string) ($f['email'] ?? '')));
        if ($body !== '') self::record("$dir/body_hashes.txt", $body, 50);
        if ($email !== '') self::record("$dir/email_hashes.txt", $email, 200);
    }

    /**
     * Make text safe to run /u regexes on, and bound its length.
     * @return array{0:string, 1:bool, 2:int}  text (at most $max characters), whether it was not
     *                                         valid UTF-8, character count of the whole input
     */
    private static function prepare(string $s, int $max): array
    {
        if (preg_match('//u', $s)) {
            $chars = self::charCount($s);
            if ($chars > $max) { preg_match('/\A.{0,' . $max . '}/su', $s, $m); $s = $m[0]; }
            return [$s, false, $chars];
        }
        return [self::fromWindows1252(substr($s, 0, $max)), true, strlen($s)];
    }

    private static function charCount(string $utf8): int
    {
        return strlen($utf8) - (int) preg_match_all('/[\x80-\xBF]/', $utf8);   // minus continuation bytes
    }

    private static function stripInvisible(string $s): string
    {
        return (string) preg_replace('~[' . self::INVISIBLE . ']+~u', '', $s);
    }

    private static function bodyKey(string $msg): string
    {
        return (string) preg_replace('/\s+/u', ' ', strtolower(trim($msg)));
    }

    /** Decode bytes as windows-1252 (a superset of ISO-8859-1's printable range) into UTF-8. */
    private static function fromWindows1252(string $s): string
    {
        static $c1 = [0x20AC, 0xFFFD, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x02C6, 0x2030,
            0x0160, 0x2039, 0x0152, 0xFFFD, 0x017D, 0xFFFD, 0xFFFD, 0x2018, 0x2019, 0x201C, 0x201D,
            0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161, 0x203A, 0x0153, 0xFFFD, 0x017E, 0x0178];
        $out = '';
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $b = ord($s[$i]);
            if ($b < 0x80) { $out .= $s[$i]; continue; }
            $cp = $b < 0xA0 ? $c1[$b - 0x80] : $b;
            $out .= $cp < 0x800
                ? chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F))
                : chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
        }
        return $out;
    }

    /**
     * Hosts of the links in a message. The text is split into tokens and each token is matched
     * from its start with possessive patterns, so the cost is linear in the message length.
     *  - Email addresses are not links ("reach me at name@gmail.com").
     *  - http(s):// and www. links count in any case; "https://x@host" is read as host.
     *  - A bare domain counts only in lowercase, so a missing space ("enquiry.Online", "Hi.My")
     *    is never a link. TLDs that are not words count alone ("spam-site.com", "x.com.sg");
     *    TLDs that are also words (.online, .ai, .my ...) count only with a path ("bargains.shop/x").
     * @return string[]
     */
    private static function linkHosts(string $msg): array
    {
        if ($msg === '') return [];
        $hosts = [];
        foreach (preg_split('~[\s<>()\[\]{}"\'`,;!|*]+~', $msg, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
            // Userinfo runs to the LAST @ before the path, as browsers read it: https://a@b@host
            if (preg_match('~^https?://(?:[^/?#]*@)?([a-z0-9-]++(?:\.[a-z0-9-]++)*+)~i', $t, $m)) {
                $hosts[] = strtolower($m[1]);
                continue;
            }
            if (preg_match('~^www\.([a-z0-9-]++(?:\.[a-z0-9-]++)++)~i', $t, $m)) {
                if (preg_match('~\.[a-z]{2,}$~i', $m[1])) $hosts[] = strtolower($m[1]);
                continue;
            }
            if (preg_match('~^[^/@]+@[^/@]+$~', $t)) continue;          // an email address
            $t = rtrim($t, '.:?');                                       // end of a sentence
            if (!preg_match('~^([a-z0-9-]++(?:\.[a-z0-9-]++)++)(.*)$~s', $t, $m)) continue;
            $l = explode('.', $m[1]);
            $n = count($l);
            $rest = $m[2];
            $ends = $rest === '' || strpbrk($rest[0], '/:?#') !== false;
            if ($ends && (in_array($l[$n - 1], self::TLD_ALONE, true)
                    || ($n >= 3 && strlen($l[$n - 1]) === 2 && in_array($l[$n - 2], self::TLD_ALONE, true)))) {
                $hosts[] = $m[1];
            } elseif (in_array($l[$n - 1], self::TLD_WITH_PATH, true) && strlen($l[$n - 2]) >= 2
                    && preg_match('~^/\S~', $rest)) {
                $hosts[] = $m[1];
            }
        }
        return $hosts;
    }

    /** Is this value among the hashes in $file? Read-only. */
    private static function seen(string $file, string $value): bool
    {
        $fp = @fopen($file, 'r');
        if ($fp === false) return false;
        flock($fp, LOCK_SH);
        $all = preg_split('/\R/', (string) stream_get_contents($fp), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        flock($fp, LOCK_UN);
        fclose($fp);
        return in_array(substr(hash('sha256', $value), 0, 16), $all, true);
    }

    /** Append a hash to $file, keeping the last $keep. Read-modify-write under one lock. */
    private static function record(string $file, string $value, int $keep): void
    {
        $fp = @fopen($file, 'c+');
        if ($fp === false) return;
        flock($fp, LOCK_EX);
        $all = preg_split('/\R/', (string) stream_get_contents($fp), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $all[] = substr(hash('sha256', $value), 0, 16);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, implode("\n", array_slice($all, -$keep)) . "\n");
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}
