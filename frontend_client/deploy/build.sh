#!/usr/bin/env bash
# Construit le site client et produit deploy/frontend-client-dist.zip (.htaccess inclus).
# Usage : deploy/build.sh [test|prod]   (défaut : test)
# L'adresse de l'API est FIGÉE dans le build : un changement d'API = reconstruire.
set -euo pipefail
cd "$(dirname "$0")/.."

case "${1:-test}" in
  test) API="https://api.test.pekegnogroup.com/api" ;;
  prod) API="https://api.plateforme.pekegnogroup.com/api" ;;
  *) echo "Usage : $0 [test|prod]" >&2; exit 1 ;;
esac

echo "API du build : $API"
VITE_API_URL="$API" npm run build

test -f dist/.htaccess || { echo "ERREUR : dist/.htaccess manquant" >&2; exit 1; }
if grep -rq 'baseURL:"/api"' dist/assets; then
  echo "ERREUR : le build appelle /api (VITE_API_URL ignoré)" >&2; exit 1
fi
grep -rqF "$API" dist/assets || { echo "ERREUR : $API absent du build" >&2; exit 1; }

rm -f deploy/frontend-client-dist.zip
(cd dist && zip -qr ../deploy/frontend-client-dist.zip . -x '*.map')
echo "OK : deploy/frontend-client-dist.zip ($(du -h deploy/frontend-client-dist.zip | cut -f1)) — API $API"
