/*! formsift country-code.js — MIT, (c) 2026 Marxk Madhavan — https://github.com/marxkmadhavan/formsift
 * Preselects the phone country code from the browser's timezone and keeps the number
 * field's pattern in step with it. Runs on the device: no IP lookup, no third party.
 *
 * Markup:
 *   <select name="phone_cc" data-fs-cc> ...<option value="+65">SG +65</option>... <option value="other">Other</option></select>
 *   <input name="phone" type="tel" data-fs-phone>
 * Optional: data-fs-default="+65" on the select (used when the timezone is unknown).
 */
(function () {
  var TZ = {
    'Asia/Singapore': '+65', 'Asia/Kuala_Lumpur': '+60', 'Asia/Kuching': '+60',
    'Asia/Jakarta': '+62', 'Asia/Makassar': '+62', 'Asia/Jayapura': '+62', 'Asia/Pontianak': '+62',
    'Asia/Bangkok': '+66', 'Asia/Manila': '+63', 'Asia/Ho_Chi_Minh': '+84', 'Asia/Saigon': '+84',
    'Asia/Hong_Kong': '+852', 'Asia/Shanghai': '+86', 'Asia/Kolkata': '+91', 'Asia/Calcutta': '+91',
    'Asia/Tokyo': '+81', 'Asia/Seoul': '+82', 'Asia/Dubai': '+971', 'Asia/Taipei': '+886',
    'Europe/London': '+44', 'Europe/Dublin': '+353', 'Europe/Paris': '+33', 'Europe/Berlin': '+49',
    'Europe/Madrid': '+34', 'Europe/Rome': '+39', 'Europe/Amsterdam': '+31',
    'Pacific/Auckland': '+64', 'America/Sao_Paulo': '+55', 'America/Mexico_City': '+52'
  };
  var NANP = /^America\/(New_York|Chicago|Denver|Phoenix|Los_Angeles|Anchorage|Toronto|Vancouver|Edmonton|Winnipeg|Halifax|Detroit|Regina|St_Johns)$|^Pacific\/Honolulu$/;
  // Patterns are written for the browser's v-flag regex mode (escape ( ) - inside classes).
  var FIXED = { '+65': '[3689]\\d{3}[\\s\\-\\.]?\\d{4}', '+852': '[2-9]\\d{3}[\\s\\-\\.]?\\d{4}' };
  var HINT = 'Check the number, or choose your country code';
  var ANY_PLUS = '\\+[1-9][\\d\\s\\(\\)\\-\\.]{7,18}';
  // National number lengths, same table as Formsift::LENGTHS (tests/patterns.js checks they match),
  // so a wrong-length number is stopped in the browser instead of bouncing off the server.
  var LEN = {
    '+1': [10, 10], '+44': [9, 10], '+61': [9, 9], '+91': [10, 10], '+86': [10, 11], '+60': [8, 10],
    '+62': [8, 12], '+63': [8, 10], '+66': [8, 9], '+84': [9, 10], '+81': [9, 10], '+82': [8, 10],
    '+33': [9, 9], '+971': [8, 9], '+64': [8, 10], '+353': [7, 9], '+886': [8, 9], '+34': [9, 9],
    '+39': [6, 11], '+31': [9, 9]
  };
  function lenPattern(v) {
    var r = LEN[v], code = v.replace('+', '');
    // optional "+code" or "00code" (a bare code is only read for SG/HK), an optional "(0)" or
    // trunk 0 (not for Italy), then min..max digits with separators: space - . ( )
    return '((\\+|00)' + code + '[\\s\\-\\.]?)?' + (v === '+39' ? '\\(?' : v === '+1' ? '(1[\\s\\-\\.]?)?\\(?' : '(\\(0\\)[\\s]?|\\(?0?)') +
      '(?:\\d[\\s\\(\\)\\-\\.]{0,2}){' + (r[0] - 1) + ',' + (r[1] - 1) + '}\\d';
  }

  function guess(fallback) {
    var tz = '';
    try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    if (TZ[tz]) return TZ[tz];
    if (NANP.test(tz)) return '+1';
    if (tz.indexOf('Australia/') === 0) return '+61';
    return tz ? 'other' : fallback;
  }

  function hasDefault(cc) {
    for (var i = 0; i < cc.options.length; i++) if (cc.options[i].defaultSelected) return true;
    return false;
  }

  function wire(cc) {
    var form = cc.form || document;
    var ph = form.querySelector('[data-fs-phone]');
    if (!ph) return;
    var base = ph.placeholder;                       // whatever the page author set
    function sync() {
      ph.placeholder = base;
      var v = cc.value, code = v.replace('+', '');
      if (FIXED[v]) {
        ph.pattern = '((\\+|00)?' + code + '[\\s\\-\\.]?)?' + FIXED[v] + '|' + ANY_PLUS;
        ph.title = HINT;
      } else if (v === 'other') {
        ph.pattern = ANY_PLUS;
        ph.placeholder = '+ country code and number';
        ph.title = 'Start with + and your country code';
      } else if (LEN[v]) {
        ph.pattern = lenPattern(v) + '|' + ANY_PLUS;
        ph.title = HINT;
      } else {
        ph.pattern = '\\+?[\\d\\s\\(\\)\\-\\.]{6,20}';
        ph.title = HINT;
      }
    }
    var dflt = cc.getAttribute('data-fs-default') || cc.value;
    var has = function (v) { for (var i = 0; i < cc.options.length; i++) if (cc.options[i].value === v) return true; return false; };
    var g = guess(dflt);
    // A country we know but the dropdown doesn't list goes to "Other", never to the default:
    // a Bangkok visitor must not be handed +65.
    if (!has(g)) g = (g !== dflt && has('other')) ? 'other' : dflt;
    // Only replace the page's own default. If the browser restored another choice (Back button)
    // or the visitor already picked one, keep it. Mark the page's default option with `selected`; without it,
    // a restored first option looks like the default and is replaced.
    var sel = cc.options[cc.selectedIndex];
    if (!sel || sel.defaultSelected || cc.selectedIndex === 0 && !hasDefault(cc)) cc.value = g;
    sync();
    cc.addEventListener('change', sync);
  }

  function init() {
    var all = document.querySelectorAll('[data-fs-cc]');
    for (var i = 0; i < all.length; i++) wire(all[i]);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
