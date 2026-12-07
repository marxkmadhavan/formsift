<?php
/**
 * formsift test suite. No framework: `php tests/run.php`. Exit 0 = all pass.
 * Every sample is made up: shaped like real spam, but no real person, company, address or phone number.
 */
declare(strict_types=1);
require __DIR__ . '/../src/Formsift.php';

use Formsift\Formsift;

$fail = 0;
$check = function (bool $ok, string $label) use (&$fail) {
    $fail += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL') . "  $label\n";
};
$tmp = function (): string {
    $d = sys_get_temp_dir() . '/fs-test-' . bin2hex(random_bytes(4));
    mkdir($d);
    return $d;
};
$rm = function (string $d) { array_map('unlink', glob("$d/*")); rmdir($d); };

// ---------------------------------------------------------------- phone gate
// [country code from dropdown, typed number, expected +E.164 / '' / null]
$phones = [
    ['+65', '9123 4567', '+6591234567'], ['+65', '+65-9123-4567', '+6591234567'],
    ['+65', '6591234567', '+6591234567'], ['+65', '62345678', '+6562345678'],
    ['+65', '', ''], ['', '', ''], ['', '91234567', '+6591234567'],
    ['+60', '012-345 6789', '+60123456789'], ['+44', '07700 900123', '+447700900123'],
    ['+1', '(415) 555-0123', '+14155550123'], ['+91', '9123456789', '+919123456789'],
    ['+61', '0412 345 678', '+61412345678'], ['other', '+49 151 2345 6789', '+4915123456789'],
    ['+65', '+44 7700 900123', '+447700900123'],
    ['', '4155550123', null], ['', '20255501471', null], ['+65', '2025550147', null],
    ['+65', '81255501234', null], ['+65', '1234567', null], ['other', '4155550123', null],
    ['+65', 'call me', null], ['+99999', '91234567', null], ['', '+6512345678', null],
    // national-length table for common codes: right length passes, wrong length refused
    ['+1', '415 555 01234', null], ['+44', '7700 9001', null], ['+61', '0412 345 6789', null],
    ['+91', '91234 567890', null], ['+86', '138 0013 8000', '+8613800138000'], ['+86', '138001380', null],
    ['+60', '11-2345 6789', '+601123456789'], ['+60', '12-345 678901', null],
    ['other', '+1 415 555 01234', null], ['other', '+33 6 12 34 56 78', '+33612345678'],
    ['+60', '04-261 1234', '+6042611234'], ['+66', '02 123 4567', '+6621234567'], ['+63', '032 123 4567', '+63321234567'], ['+66', '081 234 5678', '+66812345678'],
    ['+65', str_repeat('9', 80), null], ['+1', '123 456 7890', null], ['+1', '415 155 0123', null],
    ['+39', '06 1234 5678', '+390612345678'], ['+1', '1-415-555-0123', '+14155550123'], ['+44', '+44 (0)7700 900123', '+447700900123'], ['+44', '0065 9123 4567', '+6591234567'], ['+33', '06.12.34.56.78', '+33612345678'], ['+44', '0044 7700 900123', '+447700900123'], ['+60', '0060 12-345 6789', '+60123456789'],
];
foreach ($phones as [$cc, $in, $want]) {
    $got = Formsift::phone($cc, $in, '+65');
    $check($got === $want, sprintf('phone %-6s %-18s -> %s', $cc === '' ? "''" : $cc, var_export($in, true), var_export($got, true)));
}

// a different home country
$check(Formsift::phone('', '07700 900123', '+44') === null, "home +44: bare number without code refused (only fixed-length home countries are inferred)");
$check(Formsift::phone('', '91234567', '+65') === '+6591234567', "home +65: bare 8-digit SG number accepted");

// ---------------------------------------------------------------- content score
// The main table runs as a tuition centre would: the opt-in B2C phrase list switched on.
$opts = ['own_domains' => ['example-school.com'], 'pitch_phrases' => Formsift::PITCH_PHRASES];
$cases = [
    // [label, expect spam, fields, prior submissions in the same state dir]
    ['cold SEO pitch with zero-width chars inside a URL', true, ['name' => 'Alex Rank', 'email' => 'rankfast01@mail.test',
        'phone' => '+12025550199', 'message' => "Hi team, I looked at www.example-school.\u{200B}com.\u{200B}sg and it is not ranking. I do SEO for local businesses. No cost for the look."]],
    ['press-release pitch (2+ pitch phrases)', true, ['name' => 'Pat Wire', 'email' => 'pat@wire.test',
        'phone' => '+12025550100', 'message' => 'Give your business more visibility with our press release distribution services. Ask about our promotional packages.']],
    ['off-site link drop', true, ['name' => 'Kim', 'email' => 'kim.r@mail.test', 'phone' => '',
        'message' => "Hey! Found these great swimsuits https://cheap-swim.test/sale you'll love them :)"],
        [], ['context_field' => 'child_age']],
    ['keyboard mash', true, ['name' => 'Qwerty', 'email' => 'qw77zz@mail.test', 'phone' => '',
        'message' => 'Jfeuwgduwefhw fuhefyugewfhqwyfuewu uwqduiqwhfqefhwduhwfe uwhidwdfefue']],
    ['coded token', true, ['name' => 'ZZTOP', 'email' => 'zz@mail.test', 'phone' => '', 'message' => 'QWRTZP4471902ZXCVBN']],
    ['.info link with a path (a bare .co alone is not counted)', true, ['name' => 'Kim', 'email' => 'kim@mail.test', 'phone' => '',
        'message' => 'Best prices at cheap-swim.co today, also see promo-deals.info/sale'], [], ['context_field' => 'child_age']],
    ['"Mr.Tan" and "e.g." are not links', false, ['name' => 'Tan', 'email' => 'tan@mail.test', 'phone' => '+6591234567',
        'message' => 'Hi, Mr.Tan here, e.g. weekday classes for my daughter?'], [], ['context_field' => 'child_age']],
    ['pitch hidden behind an invalid UTF-8 byte', true, ['name' => 'Bad', 'email' => 'bad@mail.test', 'phone' => '',
        'message' => "SEO services and backlinks, visit spam-site.com \xFF"]],
    ['no space after a full stop ("Hi.My son")', false, ['name' => 'Sam', 'email' => 'sam@mail.test', 'phone' => '+6591234567',
        'message' => 'Hi.My son is 6, any weekday slots?.Call.me after 5'],
        [['name' => 'Sam', 'email' => 'sam@mail.test', 'phone' => '+6591234567', 'message' => 'Do you have places?']]],
    ['link to a local .sg site with a path', true, ['name' => 'Kim', 'email' => 'kim@mail.test', 'phone' => '',
        'message' => 'Cheap tuition at bestprices.sg/deals now'], [], ['context_field' => 'child_age']],
    ['URL with userinfo is still a link', true, ['name' => 'U', 'email' => 'u@mail.test', 'phone' => '',
        'message' => 'Great offer https://x@cheap-pills.test/now'], [], ['context_field' => 'child_age']],
    ['invisible char next to a space hides a phrase', true, ['name' => 'I', 'email' => 'i@mail.test', 'phone' => '+12025550199',
        'message' => "We offer SEO \u{200B}services and back\u{200B}links for you"]],
    ['surname Seo and "Thai answers" are not pitches', false, ['name' => 'Jin Seo', 'email' => 'jin@mail.test', 'phone' => '+6591234567',
        'message' => 'Hi, this is Mrs Seo for my son. He asks a lot of questions and the Thai answers in his old school were short. Any slots?']],
    ['missing space before a word-like TLD ("enquiry.Online")', false, ['name' => 'Ai Ling', 'email' => 'ai@mail.test', 'phone' => '+6591234567',
        'message' => 'Following up on my enquiry.Online sessions are fine too. my enquiry.online is ok, Hi.Ai Ling here'],
        [['name' => 'Ai Ling', 'email' => 'ai@mail.test', 'phone' => '+6591234567', 'message' => 'Do you have places?']], ['context_field' => 'child_age']],
    ['word-like TLD with a path is a link', true, ['name' => 'K', 'email' => 'k@mail.test', 'phone' => '',
        'message' => 'Cheap deals at bargains.shop/today'], [], ['context_field' => 'child_age']],
    ['own domain used as userinfo to hide the real host', true, ['name' => 'U', 'email' => 'u@mail.test', 'phone' => '',
        'message' => 'Visit https://example-school.com@cheap-pills.online now'], [], ['context_field' => 'child_age']],
    ['same body twice', true, ['name' => 'Bot B', 'email' => 'b2@mail.test', 'phone' => '+12025550111', 'message' => 'Check our deals at deals.test today, best prices in town'],
        [['name' => 'Bot A', 'email' => 'b1@mail.test', 'phone' => '+12025550112', 'message' => 'Check our deals at deals.test today, best prices in town']]],

    ['parent, SG mobile', false, ['name' => 'Mei Ling', 'email' => 'meiling@mail.test', 'phone' => '+6591234567',
        'message' => 'Hi, my 5-year-old is struggling with reading. Could you share your schedule and fees?']],
    ['parent, own-site link', false, ['name' => 'Ravi', 'email' => 'ravi@mail.test', 'phone' => '+6581234567',
        'message' => 'I read https://example-school.com/blog/ and would like to know more about the holiday camp.']],
    ['parent, resends 3 min later', false, ['name' => 'Sam', 'email' => 'SAM.PARENT@MAIL.TEST', 'phone' => '+6598765432',
        'message' => 'Hi again, we would like to visit this week with our 6 year old. Weekday mornings work best.'],
        [['name' => 'Sam', 'email' => 'SAM.PARENT@MAIL.TEST', 'phone' => '+6598765432', 'message' => 'We would like to schedule a visit. When is the earliest time?']]],
    ['overseas parent +44, resends', false, ['name' => 'Emma', 'email' => 'emma@mail.test', 'phone' => '+447700900123',
        'message' => 'Following up: we move in March, could you send fees for a 9 year old?'],
        [['name' => 'Emma', 'email' => 'emma@mail.test', 'phone' => '+447700900123', 'message' => 'Hello, do you have places for a 9 year old?']]],
    ['one-word message', false, ['name' => 'Aisha', 'email' => 'aisha@mail.test', 'phone' => '+6598761234', 'message' => 'Homeschooling']],
    ['message in Chinese', false, ['name' => '陈美玲', 'email' => 'chen@mail.test', 'phone' => '+6591230000', 'message' => '你好 我想了解一下你们的课程和学费 谢谢']],
    ['family emoji (ZWJ)', false, ['name' => 'Wei', 'email' => 'wei@mail.test', 'phone' => '+6591234567',
        'message' => "Our family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467} would love a trial class."]],
    ['Persian with ZWNJ', false, ['name' => 'Sara', 'email' => 'sara@mail.test', 'phone' => '+989123456789',
        'message' => "سلام، می\u{200C}خواهم درباره کلاس\u{200C}ها بدانم"]],
    ['resend that includes another email address', false, ['name' => 'Ravi', 'email' => 'ravi@mail.test', 'phone' => '+6581234567',
        'message' => 'Following up, you can also reach me at ravi.k@example.com'],
        [['name' => 'Ravi', 'email' => 'ravi@mail.test', 'phone' => '+6581234567', 'message' => 'Do you have places for a 6 year old?']]],
    ['email local part ending in a birth year', false, ['name' => 'Rajesh', 'email' => 'rajesh1985@mail.test', 'phone' => '+6591234567',
        'message' => 'Hello, could you share the fees for primary level? We saw rankings online.']],
    ['long real words', false, ['name' => 'Lin', 'email' => 'lin@mail.test', 'phone' => '+6591234567',
        'message' => 'Accommodation recommendations appreciated']],
    ['singular and plural of one phrase', false, ['name' => 'Lee', 'email' => 'lee@mail.test', 'phone' => '+6591234567',
        'message' => 'My son writes guest posts for a school blog and wants to write more guest post pieces. Do you run writing classes?']],
    ['asks for a free trial and online call', false, ['name' => 'Kelly', 'email' => 'kelly@mail.test', 'phone' => '+6591234567',
        'message' => 'Found you on Google. Is the trial free of charge? Can we do an online call first?']],
];
foreach ($cases as $c) {
    [$label, $want, $f] = $c;
    $dir = $tmp();
    $o = $opts + ['state_dir' => $dir] + ($c[4] ?? []);
    foreach ($c[3] ?? [] as $earlier) { Formsift::score($earlier, $o); Formsift::remember($earlier, $o); }
    $r = Formsift::score($f, $o);
    $rm($dir);
    $check($r['spam'] === $want, sprintf('%-48s score=%-2d [%s]', $label, $r['score'], implode(',', $r['reasons'])));
}

$r = Formsift::score(['name' => 'R', 'email' => 'rajesh1985@mail.test', 'message' => 'hi'], []);
$check(!in_array('random_email_tail', $r['reasons'], true), 'birth-year email tail is not flagged');
$r = Formsift::score(['name' => 'K', 'email' => 'kevin123456@mail.test', 'message' => 'hi'], []);
$check(!in_array('random_email_tail', $r['reasons'], true), 'email ending in plain digits (a phone number) is not flagged');
$r = Formsift::score(['name' => 'R', 'email' => 'jg2v7t40d@mail.test', 'message' => 'hi'], []);
$check(in_array('random_email_tail', $r['reasons'], true), 'random alnum email tail is flagged');

$r = Formsift::score(['name' => 'X', 'email' => 'x@mail.test', 'message' => 'we sell a~b widgets'], ['pitch_phrases' => ['a~b']]);
$check($r['reasons'] === ['pitch_vocab'], 'a custom phrase containing the regex delimiter works');

$r = Formsift::score(['name' => 'Jin Seo', 'email' => 'jin@mail.test', 'message' => 'Hi, this is Mrs Seo for my son. The Thai answers were short.'], ['pitch_phrases' => Formsift::PITCH_PHRASES]);
$check($r['reasons'] === [], 'surname "Seo for" and "Thai answers" fire no rule at all');
$r = Formsift::score(['name' => 'S', 'email' => 's@mail.test', 'message' => 'I do SEO for local businesses'], ['pitch_phrases' => Formsift::PITCH_PHRASES]);
$check($r['reasons'] === ['pitch_vocab'], '"SEO for" in capitals is still a pitch');

// stateless mode: no state_dir means no dedup files and no crash
$r = Formsift::score(['name' => 'X', 'email' => 'x@mail.test', 'message' => 'hello'], []);
$check($r['spam'] === false && $r['score'] === 0, 'stateless mode scores without touching disk');

// threshold is configurable
$r = Formsift::score(['name' => 'X', 'email' => 'x@mail.test', 'message' => 'see https://elsewhere.test'], ['threshold' => 4]);
$check($r['spam'] === true, 'threshold option is honoured');

// ---------------------------------------------------------------- real people who must get through
$plain = fn(string $m, array $o = []) => Formsift::score(['name' => 'A', 'email' => 'a.person@mail.test', 'phone' => '+6591234567', 'message' => $m], $o);
$r = $plain('Hi, we are a dental clinic and need help with lead generation and SEO services. What are your rates?');
$check($r['spam'] === false && $r['score'] === 0, 'default options: a B2B lead asking for SEO services scores 0 (phrase list is opt-in)');
$r = $plain('Please unsubscribe me, I cannot find the email preferences page.', ['pitch_phrases' => Formsift::PITCH_PHRASES]);
$check($r['spam'] === false && $r['score'] === 4, 'B2C preset: "unsubscribe" + "email preferences" is one phrase, 4 points');
$r = $plain("Hi, I\x92d like to know your fees for a 7 year old.");
$check($r['spam'] === false && $r['reasons'] === ['invalid_utf8'], 'windows-1252 apostrophe from an old page: 3 points, delivered');
$r = $plain("Bonjour, je voudrais r\xE9server une place pour mon fils.");
$check($r['spam'] === false, 'ISO-8859-1 accented letter: delivered');
$r = $plain("We would like to co\u{00AD}operate on a school visit next week.");
$check($r['score'] === 0, 'soft hyphen pasted from Word scores nothing');
$r = $plain("Hello, my daughter\u{200B}s teacher recommended you.");
$check($r['spam'] === false && $r['reasons'] === ['invisible_chars'], 'zero-width space pasted mid-word: 3 points, delivered');
$r = $plain('Our school site is https://stmarys-primary.test, can you visit?', ['context_field' => 'child_age']);
$check($r['score'] === 7, 'link + empty context field = 7 (documented: context_field is for forms where that field is required)');

$d = $tmp();
$o = ['state_dir' => $d];
$first = ['name' => 'Sam', 'email' => 'sam@mail.test', 'phone' => '+6591234567', 'message' => 'Do you have places for a 6 year old?'];
Formsift::score($first, $o); Formsift::remember($first, $o);
$r = Formsift::score(['name' => 'Sam', 'email' => 'sam@mail.test', 'phone' => '+6591234567',
    'message' => "Following up, here is my son's report: https://drive.example.test/file/abc"], $o);
$check($r['spam'] === false && $r['score'] === 6, 'known sender follows up with a link: 4 + 2 = 6, delivered');
$other = ['name' => 'B', 'email' => 'b@mail.test', 'phone' => '+6591234568', 'message' => 'Homeschooling'];
Formsift::score($other, $o); Formsift::remember($other, $o);
$r = Formsift::score(['name' => 'C', 'email' => 'c@mail.test', 'phone' => '+6591234569', 'message' => 'Homeschooling'], $o);
$check($r['score'] === 0, 'a second person sends the same one-word message: not a repeat (short bodies are never compared)');
$long = ['name' => 'D', 'email' => 'd@mail.test', 'phone' => '+6591234560', 'message' => 'We would like to schedule a visit to your centre next week please.'];
Formsift::score($long, $o);                                  // delivery failed: remember() is NOT called
$r = Formsift::score($long, $o);
$check($r['score'] === 0, 'retry after a failed delivery is not scored as a duplicate (score() never writes)');
Formsift::remember($long, $o);
$r = Formsift::score($long, $o);
$check(in_array('body_seen_before', $r['reasons'], true) && in_array('email_seen_before', $r['reasons'], true), 'after remember(), the same long body from the same sender is a repeat');
$rm($d);

// ---------------------------------------------------------------- links
$hosts = fn(string $m) => Formsift::score(['name' => 'A', 'email' => 'a@mail.test', 'message' => $m])['reasons'];
$check($hosts('Visit HTTPS://SPAM.TEST/now') === ['url_in_message'], 'scheme links count in capitals');
$check($hosts('see (spam-site.com) today') === ['url_in_message'], 'a bare domain in brackets counts');
$check($hosts('mail me at ravi.k@example.com or call') === [], 'an email address is not a link');
$check($hosts('try spam.com.sg, it is cheap') === ['url_in_message'], 'country second-level domain (.com.sg) counts');
$check($hosts('the site.community page') === [], '"site.community" is not a .com link');
$check($hosts('promo at spam.com/@deals') === ['url_in_message'], 'a path containing @ is still a link');
$check($hosts('go https://a.test@b.test@spam.test/x') === ['url_in_message'] && Formsift::score(['name' => 'A', 'email' => 'a@mail.test', 'message' => 'see https://x@example-school.com@ok.example-school.com/'], ['own_domains' => ['example-school.com']])['reasons'] === [], 'userinfo runs to the last @');

// ---------------------------------------------------------------- cost: every rule is linear and the message is capped
foreach (['a-' => 100000, 'a.' => 100000, 'ab.cd ' => 35000, 'x@a.' => 50000, 'hello a ' => 25000] as $unit => $n) {
    $t = microtime(true);
    Formsift::score(['name' => str_repeat('n', 100000), 'email' => 'a@mail.test',
        'message' => str_repeat($unit, $n) . ' https://x.test'], ['pitch_phrases' => Formsift::PITCH_PHRASES]);
    $ms = (microtime(true) - $t) * 1000;
    $check($ms < 1000, sprintf('%d KB of "%s" scores in %.0f ms (bound 1 s; ~1 ms here)', strlen($unit) * $n / 1000, $unit, $ms));
}
$r = Formsift::score(['name' => 'A', 'email' => 'a@mail.test', 'message' => str_repeat('Lorem ipsum dolor. ', 600) . ' https://spam.test']);
$check($r['spam'] === true && in_array('over_scoring_limit', $r['reasons'], true), 'a link hidden after 10,000 characters of padding is still flagged');
$t = microtime(true);
Formsift::score(['name' => 'A', 'email' => 'a@mail.test', 'message' => str_repeat("\xFF", 1000000)]);
$check((microtime(true) - $t) < 1, '1 MB of invalid bytes is capped before decoding');

echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
