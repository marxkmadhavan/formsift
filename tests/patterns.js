// Drives the REAL js/country-code.js against a minimal fake DOM, then checks each phone
// pattern the way a browser does (an HTML pattern is a v-flag regex, anchored).
// Run: node tests/patterns.js   (Node 20+ for the v flag)
const fs = require('fs');
const src = fs.readFileSync(__dirname + '/../js/country-code.js', 'utf8');

// restored: the value the browser put back after Back (null = the page's own default, option 0)
function makeForm(tz, options, restored = null) {
  let listener = null;
  const ph = { pattern: '', placeholder: '', title: '' };
  const opts = options.map((v, i) => ({ value: v, defaultSelected: i === 0 }));
  const cc = {
    options: opts, selectedIndex: restored ? options.indexOf(restored) : 0,
    get value() { return opts[this.selectedIndex] ? opts[this.selectedIndex].value : ''; },
    set value(v) { this.selectedIndex = options.indexOf(v); },
    getAttribute: k => (k === 'data-fs-default' ? '+65' : null),
    addEventListener: (_, fn) => { listener = fn; },
    form: { querySelector: () => ph },
  };
  global.document = { readyState: 'complete', querySelectorAll: () => [cc] };
  global.Intl = { DateTimeFormat: () => ({ resolvedOptions: () => ({ timeZone: tz }) }) };
  new Function(src)();                         // runs the IIFE exactly as the browser would
  return { cc, ph, set: v => { cc.value = v; listener(); } };
}

const OPTS = ['+65', '+60', '+852', '+44', '+1', '+33', '+39', '+61', '+91', '+86', '+81', 'other'];
let bad = 0;
const ok = (cond, label) => { if (!cond) bad++; console.log((cond ? 'PASS' : 'FAIL') + '  ' + label); };

// timezone preselect
for (const [tz, want] of [['Asia/Singapore', '+65'], ['Asia/Kuala_Lumpur', '+60'], ['Europe/London', '+44'],
                          ['America/Chicago', '+1'], ['Asia/Bangkok', 'other'], ['', '+65']]) {
  ok(makeForm(tz, OPTS).cc.value === want, `timezone ${tz || '(none)'} -> ${want}`);
}

// patterns per selected code
const f = makeForm('Asia/Singapore', OPTS);
const test = (v, x) => { f.set(v); return new RegExp('^(?:' + f.ph.pattern + ')$', 'v').test(x); };
const cases = [
  ['+65', '9123 4567', 1], ['+65', '+65 9123 4567', 1], ['+65', '0065 9123 4567', 1], ['+65', '9123.4567', 1],
  ['+65', '2025550147', 0], ['+65', '81255501234', 0], ['+60', '04-261 1234', 1], ['+66', '02 123 4567', 1],
  ['+44', '07700 900123', 1], ['+44', '+44 (0)7700 900123', 1], ['+44', '0044 7700 900123', 1], ['+44', '7700 9001', 0],
  ['+44', '44 7700 900123', 0], ['+1', '(415) 555-0123', 1], ['+1', '4155550123', 1], ['+1', '1-415-555-0123', 1], ['+1', '415 555 01234', 0],
  ['+60', '012-345 6789', 1], ['+60', '12-345 678901', 0], ['+39', '06 1234 5678', 1], ['+61', '0412 345 678', 1],
  ['+91', '98765 43210', 1], ['+86', '138 0013 8000', 1], ['+33', '06.12.34.56.78', 1], ['+33', '06.12.34.56.789', 0],
  ['+81', '090-1234-5678', 1], ['other', '4155550123', 0], ['other', '+1 415 555 0123', 1],
];
for (const [v, x, want] of cases) ok(test(v, x) === !!want, `${v.padEnd(6)}${JSON.stringify(x)} -> ${!!want}`);

// a choice the browser restored after Back is kept
ok(makeForm('Asia/Singapore', OPTS, '+44').cc.value === '+44', 'restored choice (+44) is not overwritten by the timezone guess');

// the JS length table is the PHP one
const php = fs.readFileSync(__dirname + '/../src/Formsift.php', 'utf8').match(/const LENGTHS = \[([\s\S]*?)\];/)[1];
const phpLen = {};
for (const m of php.matchAll(/'(\+\d+)' => \[(\d+), (\d+)\]/g)) phpLen[m[1]] = [+m[2], +m[3]];
const jsLen = JSON.parse(src.match(/var LEN = (\{[\s\S]*?\});/)[1].replace(/'/g, '"'));
ok(Object.keys(phpLen).length > 15 && JSON.stringify(phpLen) === JSON.stringify(jsLen), `JS LEN matches Formsift::LENGTHS (${Object.keys(phpLen).length} codes)`);

// placeholder resets after "Other"
f.set('other'); const a = f.ph.placeholder; f.set('+65');
ok(a !== '' && f.ph.placeholder === '', 'placeholder resets after leaving Other');

console.log(bad ? bad + ' FAILED' : 'ALL PASS');
process.exit(bad ? 1 : 0);
