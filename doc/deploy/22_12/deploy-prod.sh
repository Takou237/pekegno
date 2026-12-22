#!/usr/bin/env bash
# =====================================================================
# PEKEGNO — mise à jour de la PRODUCTION (22/12/2026)
#
# Contenu de cette livraison :
#   - Espace apprenant + examens en ligne + vérification des certificats
#     sur public.pekegnogroup.com (SANS catalogue, panier ni paiement)
#   - Circuit des entrées d'argent (caissière -> validation -> encaissement)
#   - 7 migrations PostgreSQL 9.6 + droits applicatifs
#
# À lancer dans le Terminal cPanel, depuis le dossier où le kit a été envoyé :
#     cd ~/maj-pekegno && bash deploy-prod.sh
#
# Rien n'est modifié avant la question « Lancer la mise à jour ? » : les
# étapes 0 (contrôles) peuvent être rejouées sans risque.
#
# Options (variables d'environnement) :
#   BRANCH=master              branche git à tirer (défaut : celle du dépôt serveur)
#   SKIP_DUMP=1                sans pg_dump (base déjà exportée via phpPgAdmin)
#   SKIP_CLIENT=1              ne pas toucher à public.pekegnogroup.com
#   DB_OWNER_USER=sc1fopa5058  rôle propriétaire PostgreSQL pour les migrations
#   REPO_DIR=...               défaut : $HOME/repositories/pekegno
#   ADMIN_DIR=...              défaut : $HOME/plateforme.pekegnogroup.com
#   CLIENT_DIR=...             défaut : $HOME/public.pekegnogroup.com
# =====================================================================
set -euo pipefail

MAJ="$(cd "$(dirname "$0")" && pwd)"
STAMP="$(date +%Y%m%d-%H%M)"
BACKUP="$HOME/sauvegardes-pekegno"

REPO_DIR="${REPO_DIR:-$HOME/repositories/pekegno}"
BACKEND_DIR="$REPO_DIR/backend"
ADMIN_DIR="${ADMIN_DIR:-$HOME/plateforme.pekegnogroup.com}"
CLIENT_DIR="${CLIENT_DIR:-$HOME/public.pekegnogroup.com}"
DB_OWNER_USER="${DB_OWNER_USER:-sc1fopa5058}"
API_URL="${API_URL:-https://api.plateforme.pekegnogroup.com}"
ADMIN_URL="${ADMIN_URL:-https://plateforme.pekegnogroup.com}"
CLIENT_URL="${CLIENT_URL:-https://public.pekegnogroup.com}"

say()  { printf '\n\033[1;33m==> %s\033[0m\n' "$*"; }
ok()   { printf '    \033[0;32m✓ %s\033[0m\n' "$*"; }
warn() { printf '    \033[0;35m! %s\033[0m\n' "$*"; }
die()  { printf '\n\033[1;31m✗ %s\033[0m\n' "$*" >&2; exit 1; }

envval() {
  [ -f "$BACKEND_DIR/.env" ] && grep -E "^$1=" "$BACKEND_DIR/.env" | tail -1 | cut -d= -f2- | sed -e 's/[[:space:]]*#.*$//' -e "s/^[\"']//" -e "s/[\"']$//" || true
}

# Après « artisan down », toute erreur laisse le site en maintenance : le dire clairement.
IN_MAINTENANCE=0
OPC_FILE=""
on_exit() {
  local code=$?
  [ -n "$OPC_FILE" ] && rm -f "$OPC_FILE"
  if [ "$code" -ne 0 ] && [ "$IN_MAINTENANCE" = "1" ]; then
    printf '\n\033[1;31mLe site est TOUJOURS EN MAINTENANCE.\033[0m\n' >&2
    printf 'Sauvegardes : %s (horodatage %s). Voir LISEZMOI.md, « Retour arrière ».\n' "$BACKUP" "$STAMP" >&2
    printf 'Pour rouvrir sans rien changer d’autre : cd %s && php artisan up\n' "$BACKEND_DIR" >&2
  fi
}
trap on_exit EXIT

# =====================================================================
say "0/8 Contrôles (aucune modification)"
for f in frontend-dist.zip frontend-client-dist.zip fix-permissions.sql SHA256SUMS.txt; do
  [ -f "$MAJ/$f" ] || die "$f manquant dans $MAJ."
done
( cd "$MAJ" && sha256sum -c --quiet SHA256SUMS.txt ) || die "Kit abîmé pendant l'envoi (empreintes différentes) : renvoyez les fichiers."
ok "Kit complet et intact"

[ -d "$REPO_DIR/.git" ] || die "Dépôt git introuvable : $REPO_DIR (définissez REPO_DIR=...)."
[ -f "$BACKEND_DIR/.env" ] || die "Fichier .env introuvable : $BACKEND_DIR/.env."
[ -d "$ADMIN_DIR" ] || die "Dossier admin introuvable : $ADMIN_DIR (définissez ADMIN_DIR=...)."
if [ "${SKIP_CLIENT:-0}" != "1" ]; then
  [ -d "$CLIENT_DIR" ] || die "Dossier du site public introuvable : $CLIENT_DIR (définissez CLIENT_DIR=... ou SKIP_CLIENT=1)."
fi
command -v unzip >/dev/null || die "unzip introuvable sur le serveur."
command -v psql  >/dev/null || die "psql introuvable sur le serveur."

# PHP >= 8.3
PHP=""
for c in php /usr/local/bin/php /opt/alt/php84/usr/bin/php /opt/alt/php83/usr/bin/php \
         /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php; do
  if command -v "$c" >/dev/null 2>&1 && "$c" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' 2>/dev/null; then
    PHP="$(command -v "$c")"; break
  fi
done
[ -n "$PHP" ] || die "PHP 8.3+ introuvable."
ok "PHP $("$PHP" -r 'echo PHP_VERSION;') ($PHP)"
"$PHP" -m 2>/dev/null | grep -qi '^gd$' && ok "Extension gd présente (cachet/signature des certificats)" \
  || warn "Extension gd absente : les certificats PDF n'auront ni cachet ni signature"

# --- .env : sans CLIENT_FRONTEND_URL, l'API refuse (CORS) les connexions des apprenants
CFU="$(envval CLIENT_FRONTEND_URL)"; FU="$(envval FRONTEND_URL)"
[ "${CFU%/}" = "$CLIENT_URL" ] || die "Dans $BACKEND_DIR/.env, mettez CLIENT_FRONTEND_URL=$CLIENT_URL (actuel : '${CFU}'). Sans cela, l'espace apprenant ne peut pas joindre l'API. Corrigez puis relancez."
[ "${FU%/}" = "$ADMIN_URL" ] || die "Dans $BACKEND_DIR/.env, mettez FRONTEND_URL=$ADMIN_URL (actuel : '${FU}'). Corrigez puis relancez."
ok "CORS : admin et site public autorisés"
case "$(envval APP_DEBUG)" in true|1) warn "APP_DEBUG=true en production : à passer à false" ;; esac
case "$(envval CLIENT_EMAILS_ENABLED)" in true|1) warn "CLIENT_EMAILS_ENABLED=true : les clients/apprenants RECEVRONT des e-mails" ;;
  *) ok "E-mails aux clients coupés (CLIENT_EMAILS_ENABLED=false) : les apprenants reçoivent leurs identifiants de l'agence" ;; esac
case "$(envval SECURITY_ENFORCE_2FA)" in false|0) warn "SECURITY_ENFORCE_2FA=false : double authentification désactivée" ;; esac

# --- Git : branche, propreté, ce qui va arriver
cd "$REPO_DIR"
CUR_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
BRANCH="${BRANCH:-$CUR_BRANCH}"
case "$BRANCH" in master|corrections) ;; *) die "Branche '$BRANCH' inattendue (le serveur est sur '$CUR_BRANCH'). Relancez avec BRANCH=master." ;; esac
DIRTY="$(git status --porcelain --untracked-files=no)"
[ -z "$DIRTY" ] || die "Des fichiers suivis ont été modifiés sur le serveur ; git pull les écraserait :
$DIRTY
Montrez cette liste avant de continuer."
git fetch -q origin || die "git fetch impossible (réseau / accès GitHub)."
git rev-parse -q --verify "origin/$BRANCH" >/dev/null || die "origin/$BRANCH n'existe pas."
git merge-base --is-ancestor HEAD "origin/$BRANCH" || die "Le serveur a des commits absents de origin/$BRANCH : avance rapide impossible. Ne pas forcer, analyser."
OLD_COMMIT="$(git rev-parse HEAD)"
NB_COMMITS="$(git rev-list --count HEAD.."origin/$BRANCH")"
ok "Dépôt propre sur '$CUR_BRANCH' (${OLD_COMMIT:0:8}) ; $NB_COMMITS commit(s) à tirer depuis origin/$BRANCH"
cd "$MAJ"

# --- PostgreSQL : rôle propriétaire + migrations en attente (calculées avant tout changement)
DB_HOST="$(envval DB_HOST)"; DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="$(envval DB_PORT)"; DB_PORT="${DB_PORT:-5432}"
DB_NAME="$(envval DB_DATABASE)"
[ -n "$DB_NAME" ] || die "DB_DATABASE absent dans $BACKEND_DIR/.env."

if [ -z "${DB_OWNER_PASS:-}" ]; then
  read -r -s -p "    Mot de passe PostgreSQL du rôle propriétaire ($DB_OWNER_USER, celui de phpPgAdmin) : " DB_OWNER_PASS || DB_OWNER_PASS=""; echo
fi
[ -n "$DB_OWNER_PASS" ] || die "Mot de passe PostgreSQL vide."
export PGPASSWORD="$DB_OWNER_PASS"
PSQL=(psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_OWNER_USER" -d "$DB_NAME" -X -q)

"${PSQL[@]}" -Atc "select 1" >/dev/null 2>&1 \
  || die "Connexion PostgreSQL refusée pour $DB_OWNER_USER sur $DB_NAME ($DB_HOST:$DB_PORT). Ne pas continuer."
ok "Base $DB_NAME joignable avec le rôle $DB_OWNER_USER"

DONE_MIGS="$("${PSQL[@]}" -Atc "select migration from migrations" | sort)"
ALL_MIGS="$(cd "$REPO_DIR" && git ls-tree --name-only "origin/$BRANCH" backend/database/migrations/ | xargs -n1 basename | sed 's/\.php$//' | sort)"
# Sans <(...) : le Terminal o2switch n'a pas /dev/fd.
TMP_DONE="$(mktemp)"; TMP_ALL="$(mktemp)"
printf '%s\n' "$DONE_MIGS" | sed '/^$/d' | sort > "$TMP_DONE"
printf '%s\n' "$ALL_MIGS"  | sed '/^$/d' | sort > "$TMP_ALL"
PENDING="$(comm -13 "$TMP_DONE" "$TMP_ALL")"
rm -f "$TMP_DONE" "$TMP_ALL"
NB_PENDING="$(printf '%s\n' "$PENDING" | sed '/^$/d' | wc -l | tr -d ' ')"
echo "    Dernière migration en base : $(printf '%s\n' "$DONE_MIGS" | tail -1)"
echo "    Migrations à appliquer ($NB_PENDING) :"
printf '%s\n' "$PENDING" | sed '/^$/d; s/^/      - /'
[ "$NB_PENDING" -le 7 ] || warn "Plus de 7 migrations en attente : la prod n'est pas au niveau attendu. Vérifiez avant de continuer."

echo
read -r -p "    Lancer la mise à jour (maintenance ~5 min) ? Tapez « oui » : " GO || GO=""
[ "$GO" = "oui" ] || die "Abandon : rien n'a été modifié."

# =====================================================================
say "1/8 Sauvegardes → $BACKUP"
mkdir -p "$BACKUP"
printf '%s\n' "$OLD_COMMIT" > "$BACKUP/commit-$STAMP.txt"
ok "Commit actuel noté : ${OLD_COMMIT:0:8} (commit-$STAMP.txt)"

if [ "${SKIP_DUMP:-0}" = "1" ]; then
  warn "pg_dump ignoré (SKIP_DUMP=1) : assurez-vous d'avoir l'export phpPgAdmin"
else
  pg_dump --clean --if-exists -h "$DB_HOST" -p "$DB_PORT" -U "$DB_OWNER_USER" "$DB_NAME" > "$BACKUP/base-$STAMP.sql" \
    || { rm -f "$BACKUP/base-$STAMP.sql"; die "pg_dump a échoué. Exportez via phpPgAdmin puis relancez avec SKIP_DUMP=1."; }
  [ -s "$BACKUP/base-$STAMP.sql" ] || die "Sauvegarde de la base vide."
  ok "Base sauvegardée : base-$STAMP.sql ($(du -h "$BACKUP/base-$STAMP.sql" | cut -f1))"
fi

tar -czf "$BACKUP/admin-$STAMP.tar.gz" -C "$ADMIN_DIR" . || die "Sauvegarde de l'admin impossible."
ok "Admin sauvegardé : admin-$STAMP.tar.gz"
if [ "${SKIP_CLIENT:-0}" != "1" ]; then
  tar -czf "$BACKUP/client-$STAMP.tar.gz" -C "$CLIENT_DIR" . || die "Sauvegarde du site public impossible."
  ok "Site public sauvegardé : client-$STAMP.tar.gz"
fi

# =====================================================================
say "2/8 Mise en maintenance"
( cd "$BACKEND_DIR" && "$PHP" artisan down ) || warn "artisan down a renvoyé un avertissement (on continue)"
IN_MAINTENANCE=1
ok "Application en maintenance"

# =====================================================================
say "3/8 Mise à jour du code (origin/$BRANCH)"
(
  cd "$REPO_DIR"
  [ "$CUR_BRANCH" = "$BRANCH" ] || git checkout "$BRANCH"
  git pull --ff-only origin "$BRANCH"
) || die "Mise à jour git échouée."
NEW_COMMIT="$(cd "$REPO_DIR" && git rev-parse --short HEAD)"
ok "Code à jour ($NEW_COMMIT)"

if command -v composer >/dev/null 2>&1; then
  ( cd "$BACKEND_DIR" && composer install --no-dev --optimize-autoloader --no-interaction ) \
    || die "composer install a échoué."
  ok "Dépendances Composer à jour"
else
  warn "composer introuvable : vendor/ inchangé"
fi
[ -f "$BACKEND_DIR/vendor/autoload.php" ] || die "vendor/autoload.php manquant."

# =====================================================================
say "4/8 Migrations (rôle propriétaire) & droits"
( cd "$BACKEND_DIR" && "$PHP" artisan config:clear >/dev/null )
(
  cd "$BACKEND_DIR"
  DB_USERNAME="$DB_OWNER_USER" DB_PASSWORD="$DB_OWNER_PASS" "$PHP" artisan migrate --force
) || die "Migration en erreur ! Lisez la sortie ci-dessus et ne relancez rien à l'aveugle."
ok "Migrations appliquées"

"${PSQL[@]}" -v ON_ERROR_STOP=1 -f "$MAJ/fix-permissions.sql" >/dev/null || die "fix-permissions.sql a échoué."
ok "Droits de l'utilisateur applicatif appliqués (fix-permissions.sql)"

# =====================================================================
say "5/8 Frontends"
# Admin : extraction en écrasant, sans supprimer les anciens assets/
# (les onglets déjà ouverts continuent de charger leurs pages).
unzip -oq "$MAJ/frontend-dist.zip" -d "$ADMIN_DIR"
[ -f "$ADMIN_DIR/.htaccess" ] || die ".htaccess absent dans $ADMIN_DIR."
ok "Admin déployé dans $ADMIN_DIR"

if [ "${SKIP_CLIENT:-0}" != "1" ]; then
  unzip -oq "$MAJ/frontend-client-dist.zip" -d "$CLIENT_DIR"
  [ -f "$CLIENT_DIR/.htaccess" ] || die ".htaccess absent dans $CLIENT_DIR."
  ok "Site public (espace apprenant + certificats) déployé dans $CLIENT_DIR"
else
  warn "Site public ignoré (SKIP_CLIENT=1)"
fi

# =====================================================================
say "6/8 Caches"
(
  cd "$BACKEND_DIR"
  "$PHP" artisan optimize:clear >/dev/null
  "$PHP" artisan cache:clear >/dev/null
  "$PHP" artisan storage:link >/dev/null 2>&1 || true
)
ok "Caches Laravel vidés"

# =====================================================================
say "7/8 Remise en ligne + OPcache"
( cd "$BACKEND_DIR" && "$PHP" artisan up )
IN_MAINTENANCE=0
ok "Application en ligne"

# L'OPcache du site web ne se vide pas en SSH : on appelle un script jetable.
OPC_NAME="opcache-$(date +%s)-$RANDOM.php"
OPC_FILE="$BACKEND_DIR/public/$OPC_NAME"
printf '%s\n' '<?php echo function_exists("opcache_reset") && opcache_reset() ? "OPCACHE_OK" : "OPCACHE_KO";' > "$OPC_FILE"
OPC_OUT="$(curl -s -m 20 "$API_URL/$OPC_NAME" || true)"
rm -f "$OPC_FILE"; OPC_FILE=""
case "$OPC_OUT" in
  *OPCACHE_OK*) ok "OPcache vidé" ;;
  *) warn "OPcache non vidé automatiquement (réponse : ${OPC_OUT:0:60}). Faites-le avec reset-opcache.php (README général §3.4)." ;;
esac

# =====================================================================
say "8/8 Vérifications"
( cd "$BACKEND_DIR" && "$PHP" artisan migrate:status | tail -9 | sed 's/^/    /' )
UP_CODE="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$API_URL/up" || true)"
ADMIN_CODE="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$ADMIN_URL/" || true)"
CLIENT_CODE="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$CLIENT_URL/verifier-certificat" || true)"
CORS="$(curl -s -m 20 -o /dev/null -D - -X OPTIONS -H "Origin: $CLIENT_URL" -H 'Access-Control-Request-Method: POST' "$API_URL/api/auth/login" | grep -i '^access-control-allow-origin' | tr -d '\r' || true)"
[ "$UP_CODE" = "200" ] && ok "API $API_URL/up : 200" || warn "API $API_URL/up : $UP_CODE"
[ "$ADMIN_CODE" = "200" ] && ok "Admin : 200" || warn "Admin : $ADMIN_CODE"
[ "$CLIENT_CODE" = "200" ] && ok "Site public : 200" || warn "Site public : $CLIENT_CODE"
[ -n "$CORS" ] && ok "CORS site public → API : ${CORS#*: }" || warn "CORS site public → API non confirmé (tester la connexion d'un apprenant)"

printf '\n\033[1;32mMise à jour terminée (%s → %s).\033[0m\n' "${OLD_COMMIT:0:8}" "$NEW_COMMIT"
printf 'Sauvegardes : %s (horodatage %s)\n' "$BACKUP" "$STAMP"
printf 'Contrôles manuels : voir LISEZMOI.md. Supprimez ~/maj-pekegno quand tout est validé.\n'
