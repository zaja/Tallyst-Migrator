#!/bin/sh
# Rebuilds js/dist after changing js/src. Needs only Docker. Run from this folder.
# The build runs on a copy, so no node_modules ends up in the repository.
set -e
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W 2>/dev/null || pwd):/src" node:22 sh -ec '
  mkdir -p /b/js && cp /src/composer.json /b/ && cd /src/js
  cp -r admin.js package.json package-lock.json webpack.config.js src /b/js && cd /b/js
  npm install --no-audit --no-fund && npm run build
  mkdir -p /src/js/dist && cp dist/* /src/js/dist/ && cp package-lock.json /src/js/'
