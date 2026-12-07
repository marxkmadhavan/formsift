<?php
/**
 * Example contact-form handler using formsift. Copy it and change the CONFIG lines.
 * Order: cheap bot traps, then the phone gate, a rate limit, then the content score.
 *   - Bot traps answer "200 OK" and keep nothing: only a script fills a hidden field.
 *   - A bad phone or an over-long message gets a visible 422: the sender may be a real person.
 *   - A message the score flags is still DELIVERED, with "[Possible spam]" in the subject, so a
 *     misjudged enquiry lands in a folder you can check instead of disappearing. Only a score of
 *     DROP_AT or more is dropped.
 */
declare(strict_types=1);
require __DIR__ . '/../src/Formsift.php';

use Formsift\Formsift;

// ---- CONFIG -----------------------------------------------------------------------------
// REQUIRED. A directory OUTSIDE your web root, writable by PHP and not shared with other sites:
// it holds the salt, the repeat-check hashes and the decision log. There is deliberately no
// default (a shared /tmp path can be read or pre-created by other accounts on the same host).
define('STATE_DIR', getenv('FORMSIFT_STATE') ?: '');
const HOME_CC     = '+65';             // '+65' or '+852': a bare 8-digit number needs no code. Else null.
const OWN_DOMAINS = ['example.com'];   // links to these never count
const SEND_TO     = 'you@example.com';
const PITCH       = [];                // Formsift::PITCH_PHRASES only if you never buy marketing/web/PR work
const DROP_AT     = 14;                // flagged at 7 (tagged and delivered), dropped from here up
const MAX_CHARS   = 5000;              // same as the form's maxlength
const MIN_FILL    = 3;                 // seconds; humans can't fill the form faster
const MAX_HOUR    = 6;                 // posts per visitor per hour
// Behind Cloudflare or another reverse proxy, every visitor arrives from the proxy's address and
// they all share one rate limit. Set this to the header your proxy writes the real address into
// (e.g. 'HTTP_CF_CONNECTING_IP'), but ONLY if PHP can be reached through that proxy alone:
// otherwise anyone can send the header and pick their own address.
const CLIENT_IP_FROM = null;
// ------------------------------------------------------------------------------------------

const ERRORS = [
    'fields' => 'Please fill in your name, a valid email and a message.',
    'long'   => 'Please keep your message under 5,000 characters.',
    'phone'  => 'Please check your phone number, or choose your country code.',
    'rate'   => 'Too many messages just now. Please try again later.',
    'mail'   => 'We could not send that. Please email us directly.',
    'setup'  => 'This form is not set up yet. Please email us directly.',
];

$json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
function done(int $code, string $err = ''): never {
    global $json;
    http_response_code($code);
    if ($json) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => $err === '', 'error' => $err === '' ? null : ERRORS[$err]]);
    } else {
        // The form page maps the key to its own text; it never displays what the URL says.
        header('Location: form.html?' . ($err === '' ? 'sent=1' : 'error=' . $err), true, 303);
    }
    exit;
}
function chars(string $s): int {
    return preg_match('//u', $s) ? strlen($s) - (int) preg_match_all('/[\x80-\xBF]/', $s) : strlen($s);
}
function decision(string $action, array $s = []): void {
    file_put_contents(STATE_DIR . '/log.jsonl', json_encode(['at' => date('c'), 'action' => $action,
        'score' => $s['score'] ?? null, 'reasons' => $s['reasons'] ?? []]) . "\n", FILE_APPEND | LOCK_EX);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit; }
if (STATE_DIR === '' || (!is_dir(STATE_DIR) && !@mkdir(STATE_DIR, 0700, true)) || !is_writable(STATE_DIR)) {
    error_log('formsift: set FORMSIFT_STATE (or STATE_DIR) to a writable directory outside the web root');
    done(500, 'setup');
}

$clean = fn(string $k) => trim(str_replace(["\r", "\n", "\0"], '', (string) ($_POST[$k] ?? '')));
$f = ['name' => $clean('name'), 'email' => $clean('email'), 'phone' => $clean('phone'),
      'message' => trim((string) ($_POST['message'] ?? ''))];

// 1. bot traps: an off-screen field humans never see, and a form filled faster than a human can.
if (($_POST['fs_hp'] ?? '') !== '') done(200);
// Best effort: 't' is set by the page's JS from the visitor's own clock, which can be minutes
// off. No 't' (no JS) skips the check; a timestamp "from the future" is a fast clock, not a bot.
$t = (int) ($_POST['t'] ?? 0);
$age = time() - $t;
if ($t > 0 && $age >= 0 && $age < MIN_FILL) done(200);

if ($f['name'] === '' || $f['message'] === '' || !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) done(422, 'fields');
if (chars($f['name']) > 200 || strlen($f['email']) > 254) done(422, 'fields');
if (chars($f['message']) > MAX_CHARS) done(422, 'long');

// 2. phone gate (before the rate limit, so a person fixing a typo isn't locked out)
$phone = Formsift::phone($clean('phone_cc'), $f['phone'], HOME_CC);
if ($phone === null) done(422, 'phone');
$f['phone'] = $phone;

// 3. rate limit per visitor. The address is keyed with a random per-install salt, so the file
//    names can't be reversed to addresses by hashing the IPv4 space.
$saltFile = STATE_DIR . '/salt';
if (!is_file($saltFile)) {
    // Write a temp file, then link(): link() fails if the salt already exists, so the first
    // request's salt wins and no request reads a half-written one.
    $tmpSalt = $saltFile . '.' . bin2hex(random_bytes(4));
    file_put_contents($tmpSalt, bin2hex(random_bytes(16)));
    if (!@link($tmpSalt, $saltFile) && !is_file($saltFile)) @rename($tmpSalt, $saltFile);   // no hard links on this disk
    @unlink($tmpSalt);
}
$salt = (string) @file_get_contents($saltFile);
if (strlen($salt) !== 32) done(500, 'setup');
$ip = (string) ((CLIENT_IP_FROM !== null ? ($_SERVER[CLIENT_IP_FROM] ?? '') : '') ?: ($_SERVER['REMOTE_ADDR'] ?? ''));
// rate-*.txt files are never pruned here: a daily cron can run  find STATE_DIR -name 'rate-*' -mmin +60 -delete
$fp = @fopen(STATE_DIR . '/rate-' . hash_hmac('sha256', $ip, $salt) . '.txt', 'c+');
if ($fp === false) done(500, 'setup');
flock($fp, LOCK_EX);                                // read-modify-write under one lock
$hits = array_filter(array_map('intval', preg_split('/\R/', (string) stream_get_contents($fp), -1, PREG_SPLIT_NO_EMPTY) ?: []),
    fn($x) => $x > time() - 3600);
$over = count($hits) >= MAX_HOUR;
if (!$over) { $hits[] = time(); ftruncate($fp, 0); rewind($fp); fwrite($fp, implode("\n", $hits)); }
flock($fp, LOCK_UN); fclose($fp);
if ($over) done(429, 'rate');

// 4. content score
$opt = ['state_dir' => STATE_DIR, 'own_domains' => OWN_DOMAINS, 'pitch_phrases' => PITCH];
$s = Formsift::score($f, $opt);
if ($s['score'] >= DROP_AT) {
    Formsift::remember($f, $opt);
    decision('dropped', $s);
    done(200);                                       // the sender sees the normal thank-you
}

// 5. deliver (swap for your mailer). Flagged mail is tagged, never thrown away.
// The full name is in the body. The subject gets the first 60 characters, encoded as several
// short RFC 2047 words (each must stay under 75 characters).
preg_match('/\A.{0,60}/su', preg_match('//u', $f['name']) ? $f['name'] : '?', $nm);
$subject = ($s['spam'] ? '[Possible spam] ' : '') . 'Website enquiry from ' . $nm[0];
preg_match_all('/.{1,10}/su', $subject, $parts);
$subject = implode(' ', array_map(fn($p) => '=?UTF-8?B?' . base64_encode($p) . '?=', $parts[0]));
$body = "Name: {$f['name']}\nEmail: {$f['email']}\nPhone: {$f['phone']}\n\n{$f['message']}\n";
if ($s['spam']) $body .= "\n--\nformsift score {$s['score']}: " . implode(', ', $s['reasons']) . "\n";
// base64 body: a 5,000-character message with no line breaks would break SMTP's line limit as 8bit.
$sent = @mail(SEND_TO, $subject, chunk_split(base64_encode($body)), [
    'Reply-To' => $f['email'], 'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => 'base64',
]);
if (!$sent) {
    decision('mail_failed', $s);                     // not remembered: the visitor's retry is not a "repeat"
    done(500, 'mail');
}
Formsift::remember($f, $opt);
decision($s['spam'] ? 'tagged' : 'delivered', $s);
done(200);
