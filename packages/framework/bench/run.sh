#!/bin/sh
# Builds the starter site, serves it with a real Apache and measures the targets of the design. Needs Docker.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
framework=$(cd "$here/.." && pwd)
skeleton=$(cd "$framework/../skeleton" && pwd)
work="$here/.work-$$"
name="mortise-bench-$$"
requests=${1:-300}
trap 'docker rm -f "$name" >/dev/null 2>&1 || true; rm -rf "$work"' EXIT
# dash skips the EXIT trap on Ctrl-C unless the signal is turned into an exit.
trap 'exit 130' INT TERM
mkdir -p "$work"
cp -r "$skeleton/config" "$skeleton/layouts" "$skeleton/pages" "$skeleton/components" "$skeleton/public" "$skeleton/app" "$work/"
echo '{ "require": { "mortise/framework": "@dev" }, "repositories": [ { "type": "path", "url": "/framework" } ], "autoload": { "classmap": [ "app/" ] } }' > "$work/composer.json"
echo "<?php return ['url' => 'http://localhost'];" > "$work/config/site.php"
printf "<server>\n  dynamic;\n  function head(Head \$head): void { \$head->title('Now'); \$head->description('Rendered on each request.'); }\n</server>\n<p>{date('H:i:s')}</p>\n" > "$work/pages/now.mor"

run() { docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$framework":/framework:ro -v "$work":/site -w /site composer:2 "$@"; }
run composer install -q --no-dev
run php vendor/bin/mortise build >/dev/null

# OPcache on, as on any real host.
docker run -d --name "$name" -v "$work/dist":/var/www/dist:ro php:8.3-apache sh -c \
    'sed -i "s|/var/www/html|/var/www/dist/public|g" /etc/apache2/sites-available/*.conf
     printf "<Directory /var/www/dist/public>\nAllowOverride All\nRequire all granted\n</Directory>\n" > /etc/apache2/conf-enabled/site.conf
     [ -f /usr/local/etc/php/conf.d/docker-php-ext-opcache.ini ] || php -m | grep -q OPcache || echo zend_extension=opcache > /usr/local/etc/php/conf.d/opcache.ini
     a2enmod -q rewrite headers && exec apache2-foreground' >/dev/null
sleep 3

# Median and 95th percentile of the time to the first byte, in milliseconds.
measure() {
    times=$(docker exec "$name" sh -c "i=0; while [ \$i -lt $requests ]; do curl -s -o /dev/null -w '%{http_code} %{time_starttransfer}\n' http://localhost$1; i=\$((i+1)); done")
    # A fast error page must not count as speed.
    if echo "$times" | grep -qv '^200 '; then echo "$2: $1 did not answer 200" >&2; exit 1; fi
    echo "$times" | awk '{ print $2 * 1000 }' | sort -n |
        awk -v what="$2" '{ t[NR] = $1 } END { p = int(NR * .95); printf "%-28s median %6.2f ms   p95 %6.2f ms\n", what, t[int((NR + 1) / 2)], t[p < 1 ? 1 : p] }'
}

echo "machine: $(uname -srm), $(nproc) x $(sed -n 's/^model name[^:]*: //p' /proc/cpuinfo | head -1)"
echo "php: $(docker exec "$name" php -r 'echo PHP_VERSION, extension_loaded("Zend OPcache") ? " with OPcache" : " WITHOUT OPcache";'), $requests requests each"
measure / "static page (target 10 ms)"
measure /now "dynamic page (target 30 ms)"
echo "scripts on a page without islands: $(docker exec "$name" curl -s http://localhost/ | grep -c '<script' || true) (target 0)"
echo "island runtime: $(gzip -9 -c "$framework/resources/runtime.js" | wc -c) bytes gzip (target under 3072)"

# Downloads Chromium and Lighthouse, so only on request: LIGHTHOUSE=1 bench/run.sh
if [ -n "${LIGHTHOUSE:-}" ]; then
    docker run --rm --network "container:$name" node:22-alpine sh -c '
        apk add -q chromium >/dev/null 2>&1
        CHROME_PATH=/usr/bin/chromium-browser npx -y lighthouse@12 http://localhost/ --quiet --form-factor=mobile \
            --chrome-flags="--headless --no-sandbox --disable-gpu" --output=json --output-path=/tmp/r.json >/dev/null 2>&1
        node -e "const c = require(\"/tmp/r.json\").categories; for (const k in c) console.log(\"lighthouse mobile \" + k + \": \" + Math.round(c[k].score * 100))"'
fi
