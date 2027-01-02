// fetch in live components. Only a component that has one loads this file.
const called = (value) => (value === null ? 'null' : Array.isArray(value) ? 'a list'
  : { string: 'text', number: 'a number', boolean: 'bool' }[typeof value] ?? 'a record');

/** The declared fields of a reply, or an error that names the place. */
const pick = (value, shape, at) => {
  if (value === null) return null;
  if (typeof shape === 'string') {
    if (shape === 'text' ? typeof value === 'string' : shape === 'bool' ? typeof value === 'boolean' : Number.isFinite(value)) return value;
  } else if (Array.isArray(shape)) {
    if (Array.isArray(value)) return value.map((one, i) => pick(one, shape[0], `${at}[${i}]`));
  } else if (typeof value === 'object' && !Array.isArray(value)) {
    return Object.fromEntries(Object.entries(shape).map(([key, inner]) => {
      if (!Object.hasOwn(value, key)) throw new Error(`${at}.${key} is missing`);
      return [key, pick(value[key], inner, `${at}.${key}`)];
    }));
  }
  const wanted = typeof shape === 'string' ? shape : Array.isArray(shape) ? 'a list' : 'a record';
  throw new Error(`${at} is ${called(value)}, not ${wanted}`);
};

/** One fetch of one component: ask(address) asks when the address is new, ask() forgets it, to ask again. */
export function asker(el, context, file, name, shape, put, show) {
  const window = el.ownerDocument.defaultView;
  let last;
  let request = 0;
  let abort;
  const load = async (address, signal) => {
    const folder = context.folder ?? '/';
    const root = new URL(folder, el.ownerDocument.baseURI);
    // Neither ".." nor an encoded slash, which a server may decode and follow out of the folder.
    const url = /^\/(?![/\\])(?!.*(?:%2f|%5c|(?:^|\/)\.\.(?:[/?#]|$)))/i.test(address) ? new URL(folder + address.slice(1), root) : null;
    // Dots, tabs and backslashes can lead elsewhere: the address as the browser reads it decides.
    if (url?.origin !== root.origin || !url.pathname.startsWith(root.pathname)) throw new Error(`'${address}' is not a file of this site`);
    const reply = await window.fetch(url.href, { mode: 'same-origin', cache: 'no-cache', signal });
    if (reply.url && !new URL(reply.url).pathname.startsWith(root.pathname)) throw new Error(`${address} was sent elsewhere`);
    if (!reply.ok) throw new Error(`${address} answered ${reply.status}`);
    return pick(await reply.json(), shape, name);
  };
  return (address) => {
    if (address === last) return;
    last = address;
    if (address === undefined) return;
    const mine = ++request;
    abort?.abort();
    put(null, address !== null, false);
    if (address === null) return;
    abort = new window.AbortController();
    // A late reply, or one for a row that is gone, changes nothing.
    const arrive = (value, error) => {
      if (mine !== request || !el.isConnected) return;
      if (error) window.console.error(`${file}: ${name}: ${error.message}`);
      put(value, false, !!error);
      show();
    };
    load(address, abort.signal).then((value) => arrive(value), (error) => arrive(null, error));
  };
}
