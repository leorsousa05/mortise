#!/bin/sh
# Builds a small site and serves dist/ with a real Apache. Needs Docker; run from anywhere.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
framework=$(cd "$here/../.." && pwd)
work="$here/.work-$$"
name="mortise-apache-$$"
rm -rf "$work"
trap 'docker rm -f "$name" >/dev/null 2>&1 || true; rm -rf "$work"' EXIT
mkdir -p "$work/config" "$work/src/layouts" "$work/src/components" "$work/src/pages/blog" "$work/public"

cat > "$work/composer.json" <<'JSON'
{ "require": { "mortise/framework": "@dev" }, "repositories": [ { "type": "path", "url": "/framework" } ] }
JSON
echo "<?php return ['url' => 'http://localhost', 'name' => 'Shop'];" > "$work/config/site.php"
echo '<html><head></head><body><slot /></body></html>' > "$work/src/layouts/main.mor"
printf '<b>hi</b>\n<Client>\nexport function mount() {}\n</Client>\n' > "$work/src/components/Hello.mor"
echo '<Hello /><p>home</p>' > "$work/src/pages/index.mor"
echo '<p>about</p>' > "$work/src/pages/about.mor"
printf "<Server>prop string \$slug; static function paths(): array { return [['slug' => 'caf\303\251']]; }</Server>\n<h1>{\$slug}</h1>\n" > "$work/src/pages/blog/[slug].mor"
printf "<Server>dynamic;</Server>\n<p>q={request()->param('q')}</p>\n" > "$work/src/pages/search.mor"
printf "<Server>function submit(): mixed { return redirect('/about'); }</Server>\n<form method=\"post\"></form>\n" > "$work/src/pages/contact.mor"
echo '<h1>Lost</h1>' > "$work/src/pages/404.mor"
echo 'body{}' > "$work/public/app.css"
mkdir -p "$work/public/docs"
echo 'manual' > "$work/public/docs/index.html"

run() { docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$framework":/framework:ro -v "$work":/site -w /site composer:2 "$@"; }
run composer install -q
run php vendor/bin/mortise build

# As if uploaded by hand: the server has to refuse these whatever the build does.
echo SECRET > "$work/dist/public/.env"
echo SECRET > "$work/dist/public/error_log"
mkdir "$work/dist/public/.well-known"
echo known > "$work/dist/public/.well-known/security.txt"

# PHP is switched off for one check by hiding it, so the static pages must stand alone.
docker run -d --name "$name" -v "$work/dist":/var/www/dist:ro -e APACHE_DOCUMENT_ROOT=/var/www/dist/public php:8.3-apache sh -c \
    'sed -i "s|/var/www/html|$APACHE_DOCUMENT_ROOT|g" /etc/apache2/sites-available/*.conf
     printf "<Directory $APACHE_DOCUMENT_ROOT>\nAllowOverride All\nRequire all granted\n</Directory>\n" > /etc/apache2/conf-enabled/site.conf
     a2enmod -q rewrite headers && exec apache2-foreground' >/dev/null
sleep 3

failed=0
check() { # label, expected text in the status line, headers or body, curl arguments...
    label=$1 want=$2; shift 2
    got=$(docker exec "$name" curl -s -i --path-as-is "$@")
    if printf '%s' "$got" | grep -qiF -- "$want"; then echo "ok   $label"; else echo "FAIL $label (wanted: $want)"; printf '%s\n' "$got" | head -12; failed=1; fi
}
without() { # label, text that must not appear, curl arguments...
    label=$1 bad=$2; shift 2
    got=$(docker exec "$name" curl -s -i --path-as-is "$@")
    if printf '%s' "$got" | grep -qiF -- "$bad"; then echo "FAIL $label (found: $bad)"; failed=1; else echo "ok   $label"; fi
}

for url in / /about /blog/caf%C3%A9 '/about?x=1'; do
    check "static $url" '200 OK' "http://localhost$url"
    without "static $url skips PHP" 'X-Powered-By' "http://localhost$url"
done
check 'island page' 'data-island="/_mortise/hello-' http://localhost/
check 'trailing slash' 'Location: /about' http://localhost/about/
check 'dynamic page' 'q=xyz' 'http://localhost/search?q=xyz'
# The control for "skips PHP": a PHP answer does carry this header.
check 'dynamic page runs PHP' 'X-Powered-By' http://localhost/search
check 'post' '303' -X POST -H 'Origin: http://localhost' http://localhost/contact
check 'foreign post' '403' -X POST -H 'Origin: http://evil.test' http://localhost/contact
check '404 status' '404 Not Found' http://localhost/nope
check '404 page' '<h1>Lost</h1>' http://localhost/nope
check 'unknown path value' '404 Not Found' http://localhost/blog/other
check 'prebuilt folder hidden' '404 Not Found' "http://localhost/$(cd "$work/dist/public" && ls -d _html/*)/about/index.html"
check 'asset' 'body{}' http://localhost/app.css
check 'sitemap' '<loc>http://localhost/about</loc>' http://localhost/sitemap.xml
check 'robots' 'Sitemap: http://localhost/sitemap.xml' http://localhost/robots.txt
check 'llms.txt' '# Shop' http://localhost/llms.txt
check 'hashed assets cached' 'immutable' "http://localhost/$(cd "$work/dist/public" && ls _mortise/runtime-*.js)"
for url in /../private/manifest.php /%2e%2e/private/manifest.php /private/manifest.php /.htaccess; do
    without "private $url" '<?php' "http://localhost$url"
    without "private $url" 'RewriteEngine' "http://localhost$url"
done
without 'hidden file' 'SECRET' http://localhost/.env
without 'error log' 'SECRET' http://localhost/error_log
check 'well-known' 'known' http://localhost/.well-known/security.txt
check 'charset of static pages' 'charset=utf-8' http://localhost/about
check 'index.html in public/' 'manual' http://localhost/docs/
check 'and without its slash' 'Location: http://localhost/docs/' http://localhost/docs
exit $failed
