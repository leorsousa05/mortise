// What the live language does in the browser. src/Live/Ops.php does the same,
// and tests/fixtures/live-cases.json holds both to it.
const LOWER = 'abcdefghijklmnopqrstuvwxyzàáâãäåæçèéêëìíîïðñòóôõöøùúûüýþÿœšžąćęłńśźżčďěňřťůğşαβγδεζηθικλμνξοπρστυφχψωабвгдежзийклмнопрстуфхцчшщъыьэюяё';
const UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖØÙÚÛÜÝÞŸŒŠŽĄĆĘŁŃŚŹŻČĎĚŇŘŤŮĞŞΑΒΓΔΕΖΗΘΙΚΛΜΝΞΟΠΡΣΤΥΦΧΨΩАБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯЁ';
const SPACE = '[\\u0009-\\u000D\\u0020\\u00A0\\u1680\\u2000-\\u200A\\u2028\\u2029\\u202F\\u205F\\u3000\\uFEFF]';
const ENDS = new RegExp(`^${SPACE}+|${SPACE}+$`, 'g');
const SYMBOLS = { USD: '$', EUR: '€', GBP: '£', BRL: 'R$' };
const NBSP = '\u00A0';

const isNumber = (v) => typeof v === 'number';
const isText = (v) => typeof v === 'string';
const isRecord = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const finite = (v) => (Number.isFinite(v) ? v : null);
const both = (a, b) => isNumber(a) && isNumber(b);

// The shortest digits that give the number back, cut to 15 with halves going up, as PHP prints it.
function number(v) {
  if (v === 0) return '0';
  if (!Number.isFinite(v)) return '';
  const [mantissa, exponent] = Math.abs(v).toExponential().split('e');
  let digits = mantissa.replace('.', '');
  let point = Number(exponent) + 1;
  if (digits.length > 15) {
    const head = String(Number(digits.slice(0, 15)) + (digits[15] >= '5' ? 1 : 0));
    point += head.length - 15;
    digits = head;
  }
  digits = digits.replace(/0+$/, '');
  const { length } = digits;
  let text;
  if (length <= point && point <= 21) text = digits + '0'.repeat(point - length);
  else if (point > 0 && point <= 21) text = `${digits.slice(0, point)}.${digits.slice(point)}`;
  else if (point > -6 && point <= 0) text = `0.${'0'.repeat(-point)}${digits}`;
  else text = `${digits[0]}${length > 1 ? `.${digits.slice(1)}` : ''}e${point > 0 ? '+' : ''}${point - 1}`;
  return (v < 0 ? '-' : '') + text;
}

export function print(v) {
  if (v === null || v === undefined) return '';
  if (isText(v)) return v;
  if (isNumber(v)) return number(v);
  throw new TypeError('Cannot print this value');
}

export function add(a, b) {
  if (both(a, b)) return finite(a + b);
  const text = (v) => isText(v) || isNumber(v);
  return text(a) && text(b) ? print(a) + print(b) : null;
}
export const sub = (a, b) => (both(a, b) ? finite(a - b) : null);
export const mul = (a, b) => (both(a, b) ? finite(a * b) : null);
export const div = (a, b) => (both(a, b) && b !== 0 ? finite(a / b) : null);
export const mod = (a, b) => (both(a, b) && b !== 0 ? finite(a % b) : null);
export const neg = (a) => (isNumber(a) ? -a : null);
export const not = (a) => a !== true;

export function eq(a, b) {
  if (Array.isArray(a) && Array.isArray(b)) return a.length === b.length && a.every((v, i) => eq(v, b[i]));
  if (isRecord(a) && isRecord(b)) {
    const keys = Object.keys(a);
    return keys.length === Object.keys(b).length && keys.every((k) => Object.hasOwn(b, k) && eq(a[k], b[k]));
  }
  return a === b;
}

// By character code, as PHP compares text: "<" on strings would compare UTF-16 halves.
function compare(a, b) {
  const x = Array.from(a);
  const y = Array.from(b);
  for (let i = 0; i < x.length && i < y.length; i++) {
    if (x[i] !== y[i]) return Math.sign(x[i].codePointAt(0) - y[i].codePointAt(0));
  }
  return Math.sign(x.length - y.length);
}

const comparable = (a, b) => both(a, b) || (isText(a) && isText(b));
export const lt = (a, b) => (both(a, b) ? a < b : isText(a) && isText(b) && compare(a, b) < 0);
export const lte = (a, b) => comparable(a, b) && !lt(b, a);

export const length = (of) => {
  if (Array.isArray(of)) return of.length;
  return isText(of) ? Array.from(of).length : 0;
};

export function get(of, key) {
  if (isRecord(of)) {
    const name = print(key);
    return Object.hasOwn(of, name) ? of[name] : null;
  }
  if (!Array.isArray(of) && !isText(of)) return null;
  if (key === 'length') return length(of);
  if (!isNumber(key) || key < 0 || !Number.isInteger(key)) return null;
  return Array.from(of)[key] ?? null;
}

export function set(record, key, value) {
  // Defined, not assigned: "__proto__" is only a key.
  if (isRecord(record)) Object.defineProperty(record, key, { value, writable: true, enumerable: true, configurable: true });
}

const items = (list) => (Array.isArray(list) ? list : []);
export const filter = (list, keep) => items(list).filter((item) => keep(item) === true);
export const map = (list, to) => items(list).map((item) => to(item));
export const find = (list, match) => filter(list, match)[0] ?? null;
export const some = (list, match) => filter(list, match).length > 0;
export const every = (list, match) => filter(list, match).length === items(list).length;
export const sum = (list, of) => (of ? map(list, of) : items(list)).filter(isNumber).reduce((a, b) => a + b, 0);

const rank = (v) => {
  if (isNumber(v)) return 0;
  return isText(v) ? 1 : 2;
};

export function sort(list, by) {
  return [...items(list)].sort((first, second) => {
    const a = by ? by(first) : first;
    const b = by ? by(second) : second;
    if (rank(a) !== rank(b)) return rank(a) - rank(b);
    if (rank(a) === 0) return Math.sign(a - b);
    return rank(a) === 1 ? compare(a, b) : 0;
  });
}

export function slice(of, start, end) {
  const all = isText(of) ? Array.from(of) : items(of);
  const part = all.slice(isNumber(start) ? Math.trunc(start) : 0, isNumber(end) ? Math.trunc(end) : all.length);
  return isText(of) ? part.join('') : part;
}

export function includes(of, what) {
  if (isText(of)) return isText(what) && of.includes(what);
  return items(of).some((item) => eq(item, what));
}

export const join = (list, by) => items(list).map(print).join(print(by));

function cased(text, from, to) {
  if (!isText(text)) return null;
  const target = Array.from(to);
  const table = new Map(Array.from(from, (c, i) => [c, target[i]]));
  return Array.from(text, (c) => table.get(c) ?? c).join('');
}
export const toLowerCase = (text) => cased(text, UPPER, LOWER);
export const toUpperCase = (text) => cased(text, LOWER, UPPER);
export const trim = (text) => (isText(text) ? text.replace(ENDS, '') : null);

// Halves go away from zero.
function halfUp(size) {
  const whole = Math.floor(size);
  return size - whole >= 0.5 ? whole + 1 : whole;
}
export const round = (v) => {
  if (!isNumber(v)) return null;
  return v < 0 ? -halfUp(-v) : halfUp(v);
};

export const floor = (v) => (isNumber(v) ? Math.floor(v) : null);

function extreme(values, pick) {
  const all = Array.isArray(values[0]) ? values[0] : values;
  return all.length && all.every(isNumber) ? pick(...all) : null;
}
export const min = (...values) => extreme(values, Math.min);
export const max = (...values) => extreme(values, Math.max);

// Thousands, decimal point, and whether the symbol comes first.
function locale(language) {
  const name = language.toLowerCase();
  if (name === 'pt-br') return ['.', ',', true];
  return ['pt', 'de', 'es', 'fr', 'it'].includes(name.split('-')[0]) ? ['.', ',', false] : [',', '.', true];
}

function fixed(value, decimals, language) {
  const [thousands, point] = locale(language);
  const whole = halfUp(Math.abs(value) * 10 ** decimals);
  const digits = number(whole).padStart(decimals + 1, '0');
  const integer = digits.slice(0, digits.length - decimals).replace(/\B(?=(\d{3})+$)/g, thousands);
  return [value < 0 && whole > 0 ? '-' : '', integer + (decimals ? point + digits.slice(-decimals) : '')];
}

export function formatNumber(value, decimals, language) {
  if (!isNumber(value)) return null;
  if (Math.abs(value) >= 1e21) return number(value);
  const places = isNumber(decimals) ? Math.max(0, Math.min(10, Math.trunc(decimals))) : 0;
  return fixed(value, places, language).join('');
}

export function formatMoney(value, currency, language) {
  if (!isNumber(value) || !isText(currency)) return null;
  // Only A to Z, as PHP's strtoupper.
  const code = currency.replace(/[a-z]/g, (c) => c.toUpperCase());
  if (Math.abs(value) >= 1e21) return number(value) + NBSP + code;
  const [sign, amount] = fixed(value, 2, language);
  const known = Object.hasOwn(SYMBOLS, code);
  const symbol = known ? SYMBOLS[code] : code;
  if (!locale(language)[2]) return sign + amount + NBSP + symbol;
  return sign + symbol + (known && language.toLowerCase() !== 'pt-br' ? '' : NBSP) + amount;
}

export const addItem = (list, item) => [...items(list), item];
export const removeItem = (list, item) => items(list).filter((one) => !eq(one, item));
export const updateItem = (list, item, changes) => items(list).map(
  (one) => (eq(one, item) && isRecord(one) && isRecord(changes) ? { ...one, ...changes } : one),
);

// As Escape::safeUrl: a browser ignores spaces and control characters inside a scheme.
export function safeUrl(url) {
  const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(url.replace(/[\x00-\x20\x7F]+/g, ''));
  return !scheme || ['http', 'https', 'mailto', 'tel'].includes(scheme[1].toLowerCase());
}
