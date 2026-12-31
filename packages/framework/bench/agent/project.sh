#!/bin/sh
# A fresh starter site in $1, with the framework installed the way Composer would lay it out.
set -e
# FRAMEWORK: another copy of packages/framework to build on, with skeleton/ beside it, such as an older tag.
framework=${FRAMEWORK:-$(cd "$(dirname "$0")/../.." && pwd)}
mkdir -p "$1/vendor/bin" "$1/vendor/mortise/framework/vendor" "$1/storage"
cp -r "$framework/../skeleton/." "$1"
cp -r "$framework/src" "$framework/bin" "$framework/resources" "$framework/ai" "$1/vendor/mortise/framework/"
# Skills sit at the repository root; in this flat layout "sync" looks for them in vendor/skills.
[ ! -d "$framework/../../skills" ] || cp -r "$framework/../../skills" "$1/vendor/"
cat > "$1/vendor/autoload.php" <<'PHP'
<?php
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Mortise\\')) {
        require __DIR__ . '/mortise/framework/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
    }
});
require_once __DIR__ . '/mortise/framework/src/Runtime/functions.php';
PHP
echo '<?php require __DIR__ . "/../../../autoload.php";' > "$1/vendor/mortise/framework/vendor/autoload.php"
printf '#!/bin/sh\nexec php "$(dirname "$0")/../mortise/framework/bin/mortise" "$@"\n' > "$1/vendor/bin/mortise"
chmod +x "$1/vendor/bin/mortise"
# A task that starts from a broken site.
broken=$(cd "$(dirname "$0")" && pwd)/broken/${2:-none}
[ ! -d "$broken" ] || cp -r "$broken/." "$1"
cd "$1" && vendor/bin/mortise sync >/dev/null
