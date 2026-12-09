#!/usr/bin/env bash
# Construit le site client et produit deploy/frontend-client-dist.zip (.htaccess inclus).
# Usage : deploy/build.sh [test|prod|prod-complet]   (défaut : test)
#   prod          : API de production, site réduit à la vérification des certificats (09/12)
#   prod-complet  : API de production, site complet (le jour où le catalogue est prêt)
# L'adresse de l'API est FIGÉE dans le build : un changement d'API = reconstruire.
set -euo pipefail
cd "$(dirname "$0")/.."

ONLY=false
OUT=deploy/frontend-client-dist.zip
case "${1:-test}" in
  test) API="https://api.test.pekegnogroup.com/api" ;;
  prod) API="https://api.plateforme.pekegnogroup.com/api"; ONLY=true; OUT=deploy/frontend-client-dist-prod.zip ;;
  prod-complet) API="https://api.plateforme.pekegnogroup.com/api"; OUT=deploy/frontend-client-dist-prod.zip ;;
  *) echo "Usage : $0 [test|prod|prod-complet]" >&2; exit 1 ;;
esac

echo "API du build : $API — certificats seulement : $ONLY"
VITE_API_URL="$API" VITE_CERTIFICATES_ONLY="$ONLY" npm run build

test -f dist/.htaccess || { echo "ERREUR : dist/.htaccess manquant" >&2; exit 1; }
if grep -rq 'baseURL:"/api"' dist/assets; then
  echo "ERREUR : le build appelle /api (VITE_API_URL ignoré)" >&2; exit 1
fi
grep -rqF "$API" dist/assets || { echo "ERREUR : $API absent du build" >&2; exit 1; }

rm -f "$OUT"
(cd dist && zip -qr "../$OUT" . -x '*.map')
echo "OK : $OUT ($(du -h "$OUT" | cut -f1)) — API $API — certificats seulement : $ONLY"
