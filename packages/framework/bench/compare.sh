#!/bin/sh
# The same one-page site in Mortise, Next.js, Astro, SvelteKit and Nuxt, plus the install size of
# Laravel and Symfony. Takes the newest released versions, so numbers move. Needs Docker and a network.
cd "$(dirname "$0")" || exit 1
docker run -i --rm composer:2 sh < compare-php.sh
docker run -i --rm node:22 bash < compare-js.sh
