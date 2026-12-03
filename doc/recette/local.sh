#!/usr/bin/env bash
# =============================================================================
# Recette PEKEGNO en LOCAL (cahier de test du 03/12/2026)
#
#   doc/recette/local.sh reset     # (re)crée la base de recette + données de démo + 13 comptes
#   doc/recette/local.sh start     # lance base, API, plateforme, site client
#   doc/recette/local.sh stop      # arrête tout
#   doc/recette/local.sh artisan <commande…>   # commande artisan sur la base de recette
#   doc/recette/local.sh mails [adresse]       # derniers e-mails écrits dans le journal (mode MAIL=log)
#
# Ne touche PAS à votre base PostgreSQL de développement : la recette a sa propre
# base dans un conteneur Docker (pekegno-recette-pg, port 5440), jetable.
#
# E-mails : par défaut, ils partent VRAIMENT (SMTP Gmail du backend/.env : le
# compte mikeyken848@gmail.com). Pour les garder dans le journal à la place :
#   MAIL=log doc/recette/local.sh start
# =============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
BACKEND="$ROOT/backend"
RUN="$ROOT/doc/recette/.run"
mkdir -p "$RUN"

PG=pekegno-recette-pg
API=pekegno-recette-api
IMAGE=pekegno-php-gd-test
DB_PORT=5440
API_PORT=8010
ADMIN_PORT=5175
CLIENT_PORT=5176
MAIL_MODE="${MAIL:-smtp}"

DB_ENV=(-e DB_CONNECTION=pgsql -e DB_HOST=127.0.0.1 -e DB_PORT=$DB_PORT
        -e DB_DATABASE=pekegno_recette -e DB_USERNAME=pekegno -e DB_PASSWORD=secret)
APP_ENV_VARS=(-e APP_ENV=local -e APP_URL=http://localhost:$API_PORT
        -e FRONTEND_URL=http://localhost:$ADMIN_PORT -e CLIENT_FRONTEND_URL=http://localhost:$CLIENT_PORT
        -e CLIENT_EMAILS_ENABLED=false -e API_RESPONSE_CACHE=false -e PHP_CLI_SERVER_WORKERS=4)

say() { printf '\033[1;36m▶ %s\033[0m\n' "$*"; }

port_busy() { ss -ltn 2>/dev/null | grep -q ":$1 "; }

ensure_pg() {
  if ! docker ps -a --format '{{.Names}}' | grep -qx "$PG"; then
    say "Création de la base de recette ($PG, port $DB_PORT)"
    docker run -d --name "$PG" -p 127.0.0.1:$DB_PORT:5432 \
      -e POSTGRES_PASSWORD=secret -e POSTGRES_USER=pekegno -e POSTGRES_DB=pekegno_recette postgres:16 >/dev/null
  else
    docker start "$PG" >/dev/null
  fi
  for _ in $(seq 1 30); do docker exec "$PG" pg_isready -U pekegno >/dev/null 2>&1 && return 0; sleep 1; done
  echo "PostgreSQL ne répond pas" >&2; exit 1
}

artisan() {
  docker run --rm --network=host -v "$BACKEND":/app -w /app/public "${DB_ENV[@]}" "${APP_ENV_VARS[@]}" \
    -e MAIL_MAILER=log "$IMAGE" php artisan "$@"
}

cmd_reset() {
  ensure_pg
  say "Base vierge + données de démonstration (quelques minutes)"
  artisan migrate:fresh --seed --force
  say "Adresses fictives de la démo neutralisées (aucun e-mail vers @pekegno.com)"
  docker exec "$PG" psql -q -U pekegno -d pekegno_recette -c \
    "UPDATE users SET email = replace(email, '@pekegno.com', '@pekegno.invalid') WHERE email LIKE '%@pekegno.com';"
  say "Comptes de recette (mot de passe Pekegno@2026)"
  artisan recette:comptes --apply
}

cmd_start() {
  ensure_pg
  if ! docker exec "$PG" psql -tA -U pekegno -d pekegno_recette -c "select 1 from users limit 1" >/dev/null 2>&1; then
    cmd_reset
  fi

  docker rm -f "$API" >/dev/null 2>&1 || true
  say "API (http://localhost:$API_PORT) — e-mails : $MAIL_MODE"
  # Les variables passées ici l'emportent sur backend/.env (MAIL_HOST, identifiants Gmail… restent ceux du .env).
  # Routeur de « artisan serve » (lancé depuis public/) : sert les fichiers existants, dont /storage (signature, cachet…).
  docker run -d --name "$API" --network=host -v "$BACKEND":/app -w /app/public "${DB_ENV[@]}" "${APP_ENV_VARS[@]}" \
    -e MAIL_MAILER="$MAIL_MODE" "$IMAGE" php -S 127.0.0.1:$API_PORT -t /app/public /app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/dev/null

  if port_busy $ADMIN_PORT; then say "Plateforme déjà lancée sur $ADMIN_PORT"; else
    say "Plateforme (http://localhost:$ADMIN_PORT)"
    (cd "$ROOT/frontend" && VITE_API_URL=http://localhost:$API_PORT/api setsid nohup npx vite --port $ADMIN_PORT --strictPort --host 127.0.0.1 >"$RUN/admin.log" 2>&1 </dev/null &)
  fi
  if port_busy $CLIENT_PORT; then say "Site client déjà lancé sur $CLIENT_PORT"; else
    say "Site client (http://localhost:$CLIENT_PORT)"
    (cd "$ROOT/frontend_client" && VITE_API_URL=http://localhost:$API_PORT/api setsid nohup npx vite --port $CLIENT_PORT --strictPort --host 127.0.0.1 >"$RUN/client.log" 2>&1 </dev/null &)
  fi

  for _ in $(seq 1 30); do curl -s -o /dev/null "http://localhost:$API_PORT/api/public/countries" && break; sleep 1; done
  echo
  echo "  Plateforme  : http://localhost:$ADMIN_PORT"
  echo "  Site client : http://localhost:$CLIENT_PORT"
  echo "  Mot de passe des comptes de recette : Pekegno@2026"
  [ "$MAIL_MODE" = log ] && echo "  E-mails : doc/recette/local.sh mails <adresse>"
  echo "  (utiliser « localhost », pas « 127.0.0.1 »)"
}

cmd_stop() {
  docker rm -f "$API" >/dev/null 2>&1 || true
  docker stop "$PG" >/dev/null 2>&1 || true
  pkill -f "vite --port $ADMIN_PORT" 2>/dev/null || true
  pkill -f "vite --port $CLIENT_PORT" 2>/dev/null || true
  say "Arrêté (la base de recette est conservée ; « reset » la recrée)."
}

cmd_mails() {
  python3 - "$BACKEND/storage/logs/laravel.log" "${1:-}" <<'PY'
import sys, re, email, quopri
from email.header import decode_header, make_header
log, who = sys.argv[1], sys.argv[2].lower()
text = open(log, encoding="utf-8", errors="replace").read()
entries = re.split(r"\n(?=\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\] \w+\.DEBUG: From: )", text)
mails = []
for e in entries:
    m = re.match(r"\[(.*?)\] \w+\.DEBUG: (From: .*)", e, re.S)
    if not m: continue
    msg = email.message_from_string(m.group(2))
    to = str(msg.get("To", ""))
    if who and who not in to.lower(): continue
    subject = str(make_header(decode_header(msg.get("Subject", ""))))
    body = msg.get_payload()
    if msg.get("Content-Transfer-Encoding", "").lower() == "quoted-printable":
        body = quopri.decodestring(body.encode()).decode("utf-8", "replace")
    links = sorted(set(re.findall(r'https?://localhost:\d+[^"\s<]*', body)))
    code = re.search(r"\b\d{6}\b", subject) or re.search(r">\s*(\d{6})\s*<", body)
    pwd = re.search(r"(?:[Mm]ot de passe[^:<]*:\s*(?:<[^>]+>\s*)*)([^<\s]{6,})", body)
    mails.append((m.group(1), to, subject, code.group(1) if code and code.groups() else (code.group(0) if code else None), links, pwd.group(1) if pwd else None))
if not mails:
    print("Aucun e-mail" + (f" pour {who}" if who else "") + " dans le journal."); sys.exit()
for date, to, subject, code, links, pwd in mails[-5:]:
    print(f"\n{date}  →  {to}\n  Objet : {subject}")
    if code: print(f"  CODE : {code}")
    if pwd: print(f"  Mot de passe : {pwd}")
    for l in links: print(f"  Lien : {l}")
PY
}

case "${1:-}" in
  reset) cmd_reset ;;
  start) cmd_start ;;
  stop) cmd_stop ;;
  artisan) shift; ensure_pg; artisan "$@" ;;
  mails) shift; cmd_mails "${1:-}" ;;
  *) sed -n '2,20p' "$0" ;;
esac
