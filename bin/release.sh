#!/bin/sh
# Copies packages/framework and packages/skeleton to repositories of their own, which Packagist reads.
set -eu
version=${1:?usage: bin/release.sh v0.1.0}
echo "$version" | grep -Eq '^v[0-9]+\.[0-9]+\.[0-9]+$' || { echo "write the version like v0.1.0" >&2; exit 1; }
cd "$(dirname "$0")/.."
[ -z "$(git status --porcelain)" ] || { echo "commit your changes first" >&2; exit 1; }
for package in framework skeleton; do
    commit=$(git subtree split --quiet --prefix="packages/$package")
    git push --atomic "https://github.com/leorsousa05/mortise-$package.git" "$commit:refs/heads/main" "$commit:refs/tags/$version"
done
