# Runs inside node:22; see compare.sh.
set -e
export NEXT_TELEMETRY_DISABLED=1 ASTRO_TELEMETRY_DISABLED=1 NUXT_TELEMETRY_DISABLED=1 CI=1
BODY='<h1>Corner Bakery</h1><p>Open today from 07:00.</p><ul><li>Sourdough 4.50</li><li>Dark rye 5.00</li><li>Focaccia 3.50</li></ul>'
cat > /tmp/weigh.js <<'JS'
const fs=require('fs'),path=require('path'),zlib=require('zlib');
const [name,out,secs]=process.argv.slice(2);
const html=fs.readFileSync(path.join(out,'index.html'),'utf8');
let js=0,seen=new Set();
for (const m of html.matchAll(/<script([^>]*)>([\s\S]*?)<\/script>|<link[^>]+>/g)) {
  const tag=m[0];
  if (tag.startsWith('<script') && /\snomodule/i.test(m[1])) continue;
  if (tag.startsWith('<script') && /type="application\/(ld\+)?json"/.test(m[1])) continue;
  let src=(tag.match(tag.startsWith('<script')?/\ssrc="([^"]+)"/:/href="([^"]+\.m?js)"/)||[])[1];
  if (tag.startsWith('<link') && !/rel="(module)?preload"/.test(tag)) continue;
  if (src) { const f=path.join(out,src.replace(/^\.?\//,'')); if(!seen.has(f)){seen.add(f); js+=zlib.gzipSync(fs.readFileSync(f)).length;} }
  else if (tag.startsWith('<script') && m[2].trim()) js+=zlib.gzipSync(m[2]).length;
}
const count=(d)=>fs.readdirSync(d,{withFileTypes:true}).reduce((n,e)=>{ if(!e.isDirectory())return n; const p=path.join(d,e.name); if(e.name.startsWith('@'))return n+count(p); if(e.name.startsWith('.'))return n; return n+(fs.existsSync(p+'/package.json')?1:0)+(fs.existsSync(p+'/node_modules')?count(p+'/node_modules'):0)},0);
const du=require('child_process').execSync('du -sm node_modules').toString().split('\t')[0];
console.log('RESULT',name,'packages',count('node_modules'),'disk_mb',du,'build_s',secs,'js_gzip_b',js,'html_gzip_b',zlib.gzipSync(html).length);
JS
build() { a=$(date +%s.%N); "$@" >/tmp/build.log 2>&1 || { tail -15 /tmp/build.log; return 1; }; SECS=$(echo "$(date +%s.%N) - $a" | node -p "eval(require('fs').readFileSync(0,'utf8')).toFixed(1)"); }
start() { rm -rf /tmp/$1; mkdir -p /tmp/$1; cd /tmp/$1; echo '{"private":true,"type":"module"}' > package.json; }
add() { npm i --no-audit --no-fund --loglevel=error "$@" >/dev/null; }

( start astro; add astro; mkdir -p src/pages
  printf -- '---\n---\n<html lang="en"><head><meta charset="utf-8"><title>Corner Bakery</title></head><body>%s</body></html>\n' "$BODY" > src/pages/index.astro
  build npx astro build; node /tmp/weigh.js astro dist $SECS; npm ls astro --depth=0 | grep astro@ ) || echo FAIL astro
( start next; add next react react-dom; mkdir app
  echo 'export default { output: "export" };' > next.config.mjs
  printf 'export const metadata = { title: "Corner Bakery" };\nexport default function L({ children }) { return <html lang="en"><body>{children}</body></html>; }\n' > app/layout.js
  printf 'export default function Page() { return <>%s</>; }\n' "$BODY" > app/page.js
  build npx next build; node /tmp/weigh.js next out $SECS; npm ls next --depth=0 | grep next@ ) || echo FAIL next
( start kit; add -D @sveltejs/kit @sveltejs/adapter-static @sveltejs/vite-plugin-svelte svelte vite; mkdir -p src/routes
  echo "import adapter from '@sveltejs/adapter-static'; import { sveltekit } from '@sveltejs/kit/vite'; export default { plugins: [sveltekit({ adapter: adapter() })] };" > vite.config.js
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8">%sveltekit.head%</head><body><div>%sveltekit.body%</div></body></html>' > src/app.html
  echo 'export const prerender = true;' > src/routes/+layout.js
  printf '<svelte:head><title>Corner Bakery</title></svelte:head>\n%s\n' "$BODY" > src/routes/+page.svelte
  build npx vite build; node /tmp/weigh.js sveltekit build $SECS; npm ls @sveltejs/kit --depth=0 | grep kit@ ) || echo FAIL sveltekit
( start nuxt; add nuxt
  printf '<script setup>\nuseHead({ title: "Corner Bakery" })\n</script>\n<template><div>%s</div></template>\n' "$BODY" > app.vue
  build npx nuxt generate; node /tmp/weigh.js nuxt .output/public $SECS; npm ls nuxt --depth=0 | grep nuxt@ ) || echo FAIL nuxt
node -v
