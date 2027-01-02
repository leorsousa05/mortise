# Runs inside composer:2; see compare.sh.
export HOME=/tmp
pk() { php -r '$j=json_decode(file_get_contents("vendor/composer/installed.json"),true); echo count($j["packages"]);'; }
mkdir /tmp/m && cd /tmp/m && composer require -q mortise/framework && vendor/bin/mortise init >/dev/null
printf '<Server>\n  function head(Head $head): void\n  {\n      $head->title(%s);\n      $head->description(%s);\n  }\n</Server>\n\n<h1>Corner Bakery</h1><p>Open today from 07:00.</p><ul><li>Sourdough 4.50</li><li>Dark rye 5.00</li><li>Focaccia 3.50</li></ul>\n' "'Corner Bakery'" "'Breads baked daily.'" > src/pages/index.mor
a=$(php -r 'echo microtime(true);'); vendor/bin/mortise build --static >/tmp/b.log 2>&1 || cat /tmp/b.log; b=$(php -r 'echo microtime(true);')
echo "RESULT mortise scripts $(grep -c '<script type=\"module\"\|<script src' dist/public/index.html)"
echo "RESULT mortise packages $(pk) disk_mb $(du -sm vendor | cut -f1) build_s $(php -r "printf('%.1f', $b-$a);") html_gzip_b $(php -r 'echo strlen(gzencode(file_get_contents("dist/public/index.html"),9));')"; composer show mortise/framework 2>/dev/null | grep versions
for p in laravel/laravel symfony/skeleton; do cd /tmp; composer create-project -q --no-dev --no-scripts $p x >/dev/null 2>&1 && cd x && echo "RESULT $p packages $(pk) disk_mb $(du -sm vendor | cut -f1)"; cd /tmp; rm -rf x; done
