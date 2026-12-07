# formsift

Spam filtering for a small business's website contact form, without a CAPTCHA. One PHP file, no dependencies, no third-party script, no call to anyone else's server.

[![tests](https://github.com/marxkmadhavan/formsift/actions/workflows/ci.yml/badge.svg)](https://github.com/marxkmadhavan/formsift/actions/workflows/ci.yml)

## Who it's for

A plain PHP contact form that must not load anyone else's script: no Google, no Cloudflare, nothing that raises a consent or data-transfer question. You can read the whole thing in ten minutes and every decision it makes comes with a named reason.

**You decide what counts as spam.** What's spam for one business is a lead for another: "we need help with SEO services" is junk to a tuition centre and the best enquiry an agency gets all week. So the phrase list is yours (and off until you set it), and so are the blocked sender domains and how strict the score is. When a message is flagged you see which rules fired, so you can change the one that was wrong. Anything beyond the [options](#options) is one readable file you can edit.

It is strongest where local phone numbers are **not** 10 digits (Singapore and Hong Kong: 8), because that is where its main check works. See [How it decides](#how-it-decides).

If you can accept a third-party script, [Cloudflare Turnstile](https://www.cloudflare.com/products/turnstile/) stops more bots with no tuning. Use that. See [Why not something else](#why-not-something-else).

## What you get

- `src/Formsift.php`: one file, plain PHP 8.1+, no Composer packages, no network calls.
  - `Formsift::phone()`: a phone format gate. Joins a country-code dropdown with the typed number and refuses numbers that don't fit.
  - `Formsift::score()`: a content score for what gets past the gate. Every rule that fires is named in the result. Read-only.
  - `Formsift::remember()`: records hashes for the repeat rules. Call it once the message has been delivered or deliberately dropped.
- `js/country-code.js`: a small vanilla JS file that preselects the country-code dropdown from the browser's time zone. It runs on the device: no IP lookup, no geo service.
- `examples/form.html` and `examples/handler.php`: a working form and handler to copy. A refused phone gets a visible "check your number" message; a flagged message is **delivered with `[Possible spam]` in the subject**, not thrown away.
- Tests: `php tests/run.php` and `node tests/patterns.js` (Node 20+). Exit code 0 means everything passed. CI runs them on PHP 8.1 to 8.4.

## Install

```bash
git clone https://github.com/marxkmadhavan/formsift
```

Copy `src/Formsift.php` and `js/country-code.js` into your project. That's the whole install. (Not on Packagist yet; the package name will be `marxkmadhavan/formsift`.)

Put a country-code dropdown next to the phone field and load the JS (full markup in `examples/form.html`):

```html
<select name="phone_cc" data-fs-cc data-fs-default="+65">
  <option value="+65" selected>SG +65</option>
  <option value="+44">UK +44</option>
  <option value="other">Other</option>
</select>
<input name="phone" type="tel" data-fs-phone>
<script src="country-code.js"></script>
```

In your form handler:

```php
require __DIR__ . '/Formsift.php';
use Formsift\Formsift;

// 1. Phone gate. Returns '+E.164', '' (field left empty) or null (refuse).
$phone = Formsift::phone($_POST['phone_cc'] ?? '', $_POST['phone'] ?? '', '+65');
if ($phone === null) {
    // Show the visitor "please check your phone number" and stop.
}

// 2. Content score. Pass the cleaned phone from step 1, not the raw input.
$fields = [
    'name'    => $_POST['name'] ?? '',
    'email'   => $_POST['email'] ?? '',
    'phone'   => $phone,
    'message' => $_POST['message'] ?? '',
];
$options = [
    'own_domains' => ['example.com'],
    'state_dir'   => '/var/lib/formsift',   // outside the web root, must exist and be writable
];
$result = Formsift::score($fields, $options);

// 3. Deliver. If $result['spam'], put "[Possible spam]" in the subject instead of dropping it.
//    Then, and only once it was delivered:
Formsift::remember($fields, $options);
```

`phone()` examples:

```php
Formsift::phone('+44', '07700 900123');        // '+447700900123'  (trunk 0 dropped)
Formsift::phone('+65', '9123 4567');           // '+6591234567'
Formsift::phone('+60', '04-261 1234');         // '+6042611234'    (Penang landline)
Formsift::phone('', '4155550123', '+65');      // null  (no country code, doesn't fit SG)
Formsift::phone('+65', '');                    // ''    (empty, treat as optional)
```

`score()` returns an array. For a message offering "SEO services and backlinks" with a link to another site, with the opt-in phrase list on:

```php
['score' => 11, 'reasons' => ['url_in_message', 'pitch_vocab'], 'spam' => true]
```

For a parent asking "Could you share your schedule and fees?":

```php
['score' => 0, 'reasons' => [], 'spam' => false]
```

## How it decides

### Step 1: phone format gate

Most contact-form bots I've seen fill the phone field with a random 10 or 11 digit number and no country code. A real person picks a code from the dropdown (or the JS has already picked it) and types a number that fits.

`phone($cc, $raw, $home)`:

- Spaces, brackets, dots and hyphens are stripped. Anything else that isn't a digit or a leading `+` means refuse.
- If the visitor typed a `+` (or `00`), their number is used as typed, whatever the dropdown says.
- Otherwise the dropdown code is joined to the number. One leading trunk 0 is dropped first, so UK `07700 900123` becomes `+447700900123`. Italy (`+39`) keeps its 0.
- If the dropdown sent nothing (an old cached page, or a bot posting directly), a bare number is accepted only if `$home` is `'+65'` or `'+852'` and the number fits. An 8-digit number can't be confused with the 10 or 11 digits bots send. For any other home country formsift doesn't guess.
- The result must be `+` and 8 to 15 digits (the E.164 limit). For about 20 common codes it must also have that country's national length, landlines and mobiles together (`Formsift::LENGTHS`). US and Canadian numbers must also have a valid area code and exchange.

**Where it works and where it doesn't.** On a Singapore site a bot's `7077060205` is refused: it isn't 8 digits. On a US site the same string is a valid-looking `+1` number and passes. India (+91) is the same. The gate checks format, not whether a number exists, and it does nothing for a form with no phone field or a bot that leaves the field empty. Like a honeypot, it relies on bots being lazy.

### Step 2: content score

Each rule adds points. At 7 or more (the default threshold), `spam` is `true`. Only a few rules reach 7 on their own: keyboard mash, a repeated message, a blocked sender domain, and (if you switch it on) two different pitch phrases.

| Reason | Points | Fires when |
|---|---|---|
| `url_in_message` | 4 | The message links to a domain not in `own_domains`: any `http(s)://` or `www.` link; a bare lowercase domain on a TLD that isn't a word (`.com`, `.net`, `.org`, `.biz`, `.io`, `.xyz`, `.ru`, `.cn`, or `.com.sg`-style); or a bare lowercase domain on a word-like TLD (`.online`, `.shop`, `.ai`, `.co`, `.sg`, `.my` and others) followed by a path. A missing space ("my enquiry.Online sessions", "Hi.My son") is not a link. Email addresses are not links. |
| `url_without_context` | +3 | An off-site link, and the field you named in `context_field` was left empty. Use it only for a field your form requires. |
| `pitch_vocab` | 4 or 7 | **Opt-in.** Cold-pitch phrases from your `pitch_phrases` list. One phrase scores 4, two or more different ones score 7. |
| `owner_opener` | 5 | The message contains "Hello <something> owner". |
| `gibberish_message` | 7 | Keyboard mash: one token of letters, 5+ digits and letters (`QWRTZP4471902ZXCVBN`), or 3+ words averaging 13+ letters with a run of 5+ consonants. Only plain ASCII text is judged. |
| `blocked_sender_domain` | 10 | The email's domain (or a subdomain of it) is in your `blocked_domains` list. |
| `invisible_chars` | 3 | Zero-width characters between two visible ASCII characters, e.g. `example.​com`. Spammers use them to split a URL or word past a filter. Emoji sequences and Persian or Indic text use the same characters next to non-ASCII letters and don't trigger it; soft hyphens pasted from Word don't either. All of them are removed before the other rules run. |
| `invalid_utf8` | 3 | The message or name isn't valid UTF-8. A script is the usual cause, but a page served as windows-1252 sends its own encoding, so the text is decoded as windows-1252 and the other rules still run on it. |
| `very_long_message` | 2 | 1,000 characters or more. |
| `over_scoring_limit` | 5 | Over 10,000 characters. Only the first 10,000 are scored (so the cost stays bounded), and padding must not push a link out of view. Set a lower limit in your handler; the example refuses over 5,000 with a visible message. |
| `random_email_tail` | 2 | The email address ends in six characters with letters and digits mixed and no vowels, e.g. `name2v7t40d@`. A year (`rajesh1985@`) or plain digits don't count. |
| `phone_not_valid` | 3 | The phone passed to `score()` would be refused by the gate. If you pass the output of `phone()`, this never fires. |
| `body_seen_before` | 8 | The same message text (case and whitespace ignored, 40+ characters) is among the last 50 you passed to `remember()`. Short messages like "Please call me" are never compared: different people send them. Needs `state_dir`. |
| `email_seen_before` | 2 | The same email address is among the last 200 you passed to `remember()`. Needs `state_dir`. |

`state_dir` holds the first 16 hex characters of a SHA-256 hash per entry, in `body_hashes.txt` and `email_hashes.txt`. Message text and email addresses are never written to disk.

### The phrase list is off by default

`Formsift::PITCH_PHRASES` lists phrases from the cold pitches small businesses get: "seo services", "backlinks", "press release", "potential customers" and so on. Switch it on with `'pitch_phrases' => Formsift::PITCH_PHRASES` only if your business doesn't buy or sell marketing, web or PR work. For an agency those phrases describe its best leads: "we need help with lead generation and SEO services" would be flagged. The list is English only.

### Built to fail safe for real people

- A flagged message is delivered with a subject tag in the example handler, not dropped. Only a score of 14 or more is dropped.
- `score()` never writes. A visitor whose first attempt failed to send and who presses Send again is not scored as a duplicate, because the handler calls `remember()` only after a delivery.
- A returning sender who adds a link scores 4 + 2 = 6 and gets through.
- A refused phone gets a visible "check your number" message, so a real person with a typo can fix it.
- Text that isn't plain ASCII (Chinese, Persian, Tamil and so on) is never judged by the gibberish rule.

All test samples are made up: no real person, company, address or phone number.

## Real-world result, and what it doesn't show

I built this for the contact form of a small education business in Singapore and replayed its log through it: 76 submissions between 29 Sep and 5 Dec 2026. Every one of them had **already got past a honeypot field and a 3-second fill timer**, which the site has run since launch. The log holds personal details, so it isn't published and you can't rerun this.

- The phone gate refused 65 of the 76.
- Of the 11 left, with the phrase list on: 4 were flagged (all cold pitches: SEO, an "AI visibility" report, link drops). The other 7 were delivered: 3 real enquiries (from 2 parents; one wrote twice), 2 of my own tests, and 2 one-word messages that are probably bots but can't be told apart from a terse person.
- With default options (phrase list off), those 4 pitches are delivered untagged. On this site the phone gate did the work.
- Real enquiries flagged or blocked: none, but there were only **3**. The rules were also written while looking at this log, so read this as "it fits the data it was built from", not as a measured false-positive rate.

In its first day live on that site, the gate refused one burst of 5 bot posts. All 5 sent the form's default `+65` with an 11-digit number.

That's one site, one country and a small sample. If you run it, a count of what it caught and what it got wrong on your own traffic is the most useful thing you could send back.

## Why not something else

| Option | What it does better | Why you might still use formsift |
|---|---|---|
| Honeypot field + fill timer | Simpler, never misjudges a message | Use one anyway: the example does. Every submission in the result above had already passed one. |
| Cloudflare Turnstile, hCaptcha, reCAPTCHA | Stop far more bots, maintained, no rules to tune | They load a third-party script, call out to verify, need an account, and send visitor signals to another company. formsift does none of that. |
| Akismet | Content model trained on a huge corpus, every language | Needs an API key and sends the message text off your server. |
| libphonenumber (`giggsey/libphonenumber-for-php`) | Correct phone validation for every country | It's a large dependency. formsift's table checks length only; if you already have libphonenumber, use it for the gate. |

## Limits and known bypasses

It's a heuristic filter, not a guarantee. A reader can beat it in one line, and I'd rather list how than have you find out:

- A bot that sends a `+` and a number of the right length passes the gate. So does one that leaves an optional phone field empty, or sends the dropdown's default code and 8 digits starting 3, 6, 8 or 9 on a Singapore form.
- A pitch with no link and none of the opt-in phrases scores 0 ("I build websites cheaply, reply to this email").
- One off-site link alone scores 4 and is delivered. So are `bit.ly/...`, `t.me/...`, bare domains in capitals (`CHEAP-PILLS.COM`) and bare domains on unlisted TLDs (`.de`, `.fr`, `.ly`).
- The name field is not scored for links.
- A domain written straight after Chinese or Japanese text with no space (`看看spam.com`) is not read as a link.
- An invented country code (`+99999999`) passes the gate: only about 20 codes have a length check.
- A message in another language with a link scores 4.
- Real people can trip it too: three long German compound words read as keyboard mash, and a real link with an empty `context_field` scores 7.
- The national-length table comes from public numbering plans and has not been checked against libphonenumber's data. If it refuses a real number, please open an issue.

## Using it outside Singapore

```php
// A UK site: no bare-number guessing, the dropdown is required.
$phone = Formsift::phone($_POST['phone_cc'] ?? '', $_POST['phone'] ?? '', null);
```

Put your own country first in the dropdown and set `data-fs-default` to it. On a +1 or +91 site, expect the gate to stop little and lean on the content score and a honeypot.

## Options

### `phone($cc, $raw, $home = null)`

| Argument | Meaning |
|---|---|
| `$cc` | Value of the country-code dropdown: `'+65'`, `'+44'`, `'other'`, or `''` if the form didn't send one. Codes longer than 4 digits are refused. With `'other'`, the visitor must type the `+` and code themselves. |
| `$raw` | What the visitor typed. Over 64 characters is refused. |
| `$home` | Your home country code. Only used when `$cc` is empty, and only for `'+65'` or `'+852'`. For anything else, a bare number with no code is refused. |

Returns `'+E.164'`, `''` for an empty field, or `null` to refuse.

### `score($fields, $options)` and `remember($fields, $options)`

`$fields` takes `name`, `email`, `phone`, `message`, plus any field you name in `context_field`. Pass the same `$options` to both.

| Option | Default | Meaning |
|---|---|---|
| `threshold` | `7` | Score at which `spam` becomes `true`. |
| `state_dir` | `null` | Directory for the repeat-check hash files: outside the web root, existing, writable. With `null`, the two repeat rules are off and `remember()` does nothing. |
| `own_domains` | `[]` | Your domains. Links to these (and their subdomains) don't count. |
| `blocked_domains` | `[]` | Sender email domains (and their subdomains) that add 10 points. |
| `pitch_phrases` | `[]` | A list of regex fragments, each tested case-insensitively as whole words and counted once. `Formsift::PITCH_PHRASES` is the built-in list. |
| `context_field` | `null` | A required field bots tend to leave empty, such as a dropdown. An off-site link with this field empty scores 3 more. |

## Contributing

Issues and pull requests are welcome. The most useful thing you can send is a spam sample that got through or a real enquiry that was flagged, anonymised: replace names, emails, phone numbers and domains with made-up ones, as `tests/run.php` does. Add a test case with any rule change and run both test files before opening a PR.

## Licence

MIT. Copyright (c) 2026 Marxk Madhavan. See [LICENSE](LICENSE).

Built by Marxk Madhavan at [LOOP](https://loop.com.sg), Singapore.
