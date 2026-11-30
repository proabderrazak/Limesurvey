#!/usr/bin/env bash
# =============================================================================
#  limesurvey-update.sh — Mise à jour sûre d'une installation LimeSurvey
#
#  Étapes : vérifications -> téléchargement -> sauvegarde (fichiers + BDD)
#           -> préparation de la nouvelle arborescence -> bascule
#           -> migration de la base (console.php updatedb) -> nettoyage
#  En cas d'échec de la migration : retour arrière automatique.
#
#  Licence : MIT
# =============================================================================
set -Eeuo pipefail
# Droits standard (dossiers 755, fichiers 644) : sur un hébergement mutualisé,
# le serveur web tourne sous un autre utilisateur et doit pouvoir lire le site.
# Les sauvegardes sont protégées séparément (dossier en 700, identifiants en 600).
umask 022

SCRIPT_NAME="${0##*/}"
SCRIPT_VERSION="1.0.0"
REPO_URL="https://github.com/LimeSurvey/LimeSurvey"
TS="$(date +%Y%m%d-%H%M%S)"

# ----------------------------------------------------------------- défauts ---
COMMAND="update"
LS_DIR=""
TARGET_VERSION="latest"
SOURCE=""
BACKUP_DIR="/var/backups/limesurvey"
PHP_BIN="php"
WEB_USER=""
ALLOW_MAJOR=0
DRY_RUN=0
ASSUME_YES=0
FORCE=0
DO_DB_BACKUP=1
DO_FILES_BACKUP=1
DO_DB_UPGRADE=1
AUTO_ROLLBACK=1
MANIFEST=""
WORK_DIR=""
EXTRA_KEEP=()

# ------------------------------------------------------------------ sortie ---
if [[ -t 1 ]]; then
  C_R=$'\e[31m'; C_G=$'\e[32m'; C_Y=$'\e[33m'; C_B=$'\e[34m'; C_0=$'\e[0m'
else
  C_R=""; C_G=""; C_Y=""; C_B=""; C_0=""
fi
LOG_FILE=""
_log() { local line; line="[$(date '+%F %T')] $*"; [[ -n "$LOG_FILE" ]] && echo "$line" >>"$LOG_FILE"; return 0; }
info()  { echo "${C_B}==>${C_0} $*"; _log "INFO  $*"; }
ok()    { echo "${C_G} ✓${C_0} $*";  _log "OK    $*"; }
warn()  { echo "${C_Y} !${C_0} $*" >&2; _log "WARN  $*"; }
die()   { echo "${C_R} ✗ $*${C_0}" >&2; _log "ERROR $*"; exit 1; }

run() {  # exécute une commande, ou l'affiche en mode --dry-run
  if (( DRY_RUN )); then echo "   [dry-run] $*"; _log "DRY   $*"; return 0; fi
  _log "RUN   $*"; "$@"
}

confirm() {
  (( ASSUME_YES )) && return 0
  [[ -t 0 ]] || die "Confirmation requise mais pas de terminal interactif : utilisez --yes."
  local a; read -r -p "$1 [o/N] " a
  [[ "$a" =~ ^([oOyY]|oui|yes)$ ]]
}

usage() {
  printf '%s\n' "$SCRIPT_NAME $SCRIPT_VERSION — mise à jour d'une installation LimeSurvey

Usage :
  $SCRIPT_NAME [commande] -d <répertoire LimeSurvey> [options]

Commandes :
  update      (défaut) Met à jour l'installation
  backup      Sauvegarde uniquement la base de données (avec vérification)
  check       Affiche la version installée et la dernière version disponible
  list        Liste les versions disponibles (même version majeure par défaut)
  rollback    Restaure l'état précédant la dernière mise à jour (fichiers + BDD)

Options :
  -d, --dir PATH           Répertoire de l'installation LimeSurvey (obligatoire)
  -v, --version VERSION    Version cible : \"latest\" (défaut) ou p.ex. 6.6.4+241008
  -s, --source FICHIER|URL Archive .zip / .tar.gz à utiliser au lieu de GitHub
  -b, --backup-dir PATH    Dossier des sauvegardes (défaut : $BACKUP_DIR)
      --allow-major        Autorise le passage à une version majeure supérieure
      --keep PATH          Chemin (relatif à l'installation) à conserver en plus
                           (option répétable, p.ex. --keep .htaccess)
      --web-user USER      Utilisateur propriétaire des fichiers / exécutant PHP
                           (défaut : propriétaire actuel du répertoire)
      --php BIN            Binaire PHP CLI à utiliser (défaut : php)
      --no-db-backup       Ne pas sauvegarder la base (déconseillé)
      --no-files-backup    Ne pas créer l'archive tar des fichiers (l'ancien
                           répertoire est tout de même conservé à côté)
      --skip-db-upgrade    Ne pas lancer la migration de la base
      --no-auto-rollback   Ne pas revenir en arrière si la migration échoue
      --manifest FICHIER   (rollback) Manifeste précis à restaurer
      --force              Réinstaller même si la version est identique/inférieure
  -n, --dry-run            Simulation : n'effectue aucune modification
  -y, --yes                Ne pas demander de confirmation
  -h, --help               Affiche cette aide

Exemples :
  sudo $SCRIPT_NAME check  -d /var/www/limesurvey
  sudo $SCRIPT_NAME update -d /var/www/limesurvey --dry-run
  sudo $SCRIPT_NAME update -d /var/www/limesurvey -v 6.6.4+241008
  sudo $SCRIPT_NAME update -d /var/www/limesurvey -s ~/limesurvey6.6.4+241008.zip
  sudo $SCRIPT_NAME rollback -d /var/www/limesurvey"
}

# --------------------------------------------------------------- arguments ---
parse_args() {
  if [[ $# -gt 0 && "$1" != -* ]]; then COMMAND="$1"; shift; fi
  while [[ $# -gt 0 ]]; do
    case "$1" in
      -d|--dir)            LS_DIR="${2:?}"; shift ;;
      -v|--version)        TARGET_VERSION="${2:?}"; shift ;;
      -s|--source)         SOURCE="${2:?}"; shift ;;
      -b|--backup-dir)     BACKUP_DIR="${2:?}"; shift ;;
      --allow-major)       ALLOW_MAJOR=1 ;;
      --keep)              EXTRA_KEEP+=("${2:?}"); shift ;;
      --web-user)          WEB_USER="${2:?}"; shift ;;
      --php)               PHP_BIN="${2:?}"; shift ;;
      --no-db-backup)      DO_DB_BACKUP=0 ;;
      --no-files-backup)   DO_FILES_BACKUP=0 ;;
      --skip-db-upgrade)   DO_DB_UPGRADE=0 ;;
      --no-auto-rollback)  AUTO_ROLLBACK=0 ;;
      --manifest)          MANIFEST="${2:?}"; shift ;;
      --force)             FORCE=1 ;;
      -n|--dry-run)        DRY_RUN=1 ;;
      -y|--yes)            ASSUME_YES=1 ;;
      -h|--help)           usage; exit 0 ;;
      *) usage >&2; die "Option inconnue : $1" ;;
    esac
    shift
  done
  [[ "$COMMAND" =~ ^(update|check|list|rollback|backup)$ ]] || { usage >&2; die "Commande inconnue : $COMMAND"; }
  [[ -n "$LS_DIR" ]] || { usage >&2; die "L'option --dir est obligatoire."; }
  LS_DIR="$(cd "$LS_DIR" 2>/dev/null && pwd -P)" || die "Répertoire introuvable : $LS_DIR"
}

# ------------------------------------------------------------------ outils ---
need() { command -v "$1" >/dev/null 2>&1 || die "Commande requise introuvable : $1"; }

# Équivalents en bash pur : certains hébergements mutualisés (LWS…) n'ont pas
# basename, dirname, head, cmp, stat, base64, mktemp, tee, readlink.
# Découpe un texte en tableau (1 élément par ligne non vide) sans process substitution
# ni here-string : certains shells restreints n'ont ni /dev/fd ni /tmp accessible.
to_array() { local -n _arr="$1"; local IFS=$'\n'; set -f; _arr=( $2 ); set +f; }
bn() { local p="${1%/}"; echo "${p##*/}"; }
dn() { local p="${1%/}"; if [[ "$p" == */* ]]; then p="${p%/*}"; echo "${p:-/}"; else echo .; fi; }
first_line() { local l=""; IFS= read -r l || true; echo "$l"; }
human_size() {  # taille réelle du fichier (du donne l'espace disque, parfois trompeur)
  "$PHP_BIN" -r '$s = filesize($argv[1]); $u = ["o","Ko","Mo","Go","To"]; $i = 0;
    while ($s >= 1024 && $i < 4) { $s /= 1024; $i++; } printf($i ? "%.1f %s" : "%d %s", $s, $u[$i]);' "$1"
}
same_content() { [[ -f "$1" && -f "$2" && "$(< "$1")" == "$(< "$2")" ]]; }
hex_decode() { local h="$1" out="" c i; for (( i=0; i<${#h}; i+=2 )); do printf -v c "\\x${h:i:2}"; out+="$c"; done; printf '%s' "$out"; }
file_owner() {  # user:group du fichier
  if command -v stat >/dev/null 2>&1; then stat -c '%U:%G' "$1"; return; fi
  "$PHP_BIN" -r '$u = fileowner($argv[1]); $g = filegroup($argv[1]);
    if (function_exists("posix_getpwuid")) { $pu = posix_getpwuid($u); $pg = posix_getgrgid($g); $u = $pu ? $pu["name"] : $u; $g = $pg ? $pg["name"] : $g; }
    echo $u, ":", $g;' "$1"
}

ver_base()  { echo "${1%%+*}"; }                     # 6.6.4+241008 -> 6.6.4
ver_major() { local b; b="$(ver_base "$1")"; echo "${b%%.*}"; }
ver_lt()    { [[ "$(ver_base "$1")" != "$(ver_base "$2")" ]] && \
              [[ "$(printf '%s\n%s\n' "$(ver_base "$1")" "$(ver_base "$2")" | sort -V | first_line)" == "$(ver_base "$1")" ]]; }

run_in_dir_logged() {  # $1 = dossier ; affiche et journalise la sortie (remplace tee)
  local dir="$1" out rc=0; shift
  out="$( cd "$dir" && "$@" 2>&1 )" || rc=$?
  printf '%s\n' "$out"
  if [[ -n "$LOG_FILE" ]]; then printf '%s\n' "$out" >>"$LOG_FILE"; fi
  return $rc
}

as_web_user() {  # exécute en tant que propriétaire des fichiers si on est root
  if [[ $EUID -eq 0 && -n "$WEB_USER" && "$WEB_USER" != "root" && "$WEB_USER" != "0" ]]; then
    if command -v runuser >/dev/null 2>&1; then runuser -u "$WEB_USER" -- "$@"
    elif command -v sudo >/dev/null 2>&1; then sudo -u "$WEB_USER" -- "$@"
    else "$@"; fi
  else
    "$@"
  fi
}

# Lit une valeur de application/config/version.php d'une arborescence
read_version_php() {  # $1 = racine LimeSurvey, $2 = clé
  "$PHP_BIN" -r '
    define("BASEPATH", 1); $config = [];
    $r = include $argv[1] . "/application/config/version.php";
    if (is_array($r)) { $config = array_merge($config, $r); }
    echo isset($config[$argv[2]]) ? $config[$argv[2]] : "";
  ' "$1" "$2" 2>/dev/null
}

# Lit la configuration BDD de config.php -> variables DB_*
load_db_config() {
  local cfg="$LS_DIR/application/config/config.php" out line k v lines=()
  [[ -f "$cfg" ]] || die "config.php introuvable : $cfg"
  DB_DRIVER=""; DB_HOST=""; DB_PORT=""; DB_NAME=""; DB_SOCKET=""
  DB_USER=""; DB_PASS=""; DB_PREFIX=""
  out="$("$PHP_BIN" -r '
    define("BASEPATH", 1);
    $c = include $argv[1];
    if (!is_array($c) || empty($c["components"]["db"])) { fwrite(STDERR, "config invalide\n"); exit(1); }
    $db = $c["components"]["db"];
    $dsn = isset($db["connectionString"]) ? $db["connectionString"] : "";
    $out = ["DB_DRIVER" => strtolower(strstr($dsn, ":", true) ?: "")];
    $map = ["host"=>"DB_HOST","port"=>"DB_PORT","dbname"=>"DB_NAME","unix_socket"=>"DB_SOCKET","database"=>"DB_NAME","server"=>"DB_HOST"];
    foreach (explode(";", (string)substr(strstr($dsn, ":"), 1)) as $part) {
      $kv = explode("=", $part, 2);
      if (count($kv) == 2 && isset($map[strtolower(trim($kv[0]))])) { $out[$map[strtolower(trim($kv[0]))]] = trim($kv[1]); }
    }
    $out["DB_USER"]   = isset($db["username"]) ? $db["username"] : "";
    $out["DB_PASS"]   = isset($db["password"]) ? $db["password"] : "";
    $out["DB_PREFIX"] = isset($db["tablePrefix"]) ? $db["tablePrefix"] : "";
    foreach ($out as $k => $v) { echo $k, "\t", bin2hex((string)$v), "\n"; }
  ' "$cfg")" || die "Impossible de lire la configuration de la base dans $cfg"
  to_array lines "$out"
  for line in "${lines[@]}"; do
    k="${line%%$'\t'*}"; v="${line#*$'\t'}"
    [[ "$k" =~ ^DB_[A-Z]+$ ]] || continue
    printf -v "$k" '%s' "$(hex_decode "$v")"
  done
  [[ -n "$DB_DRIVER" ]] || die "connectionString introuvable dans $cfg"
  mysql_cnf_init
}

# --- MySQL / MariaDB ---------------------------------------------------------
MYCNF=""
# Crée le fichier d'identifiants dans le shell principal (et non dans un $(…),
# sinon il ne serait jamais supprimé). Appelé par load_db_config.
mysql_cnf_init() {
  [[ "$DB_DRIVER" == mysql && -z "$MYCNF" ]] || return 0
  mysql_cnf >/dev/null
}
mysql_cnf() {
  if [[ -z "$MYCNF" ]]; then
    mkdir -p "$BACKUP_DIR"
    MYCNF="$BACKUP_DIR/.my-$$.cnf"; ( umask 077; : >"$MYCNF" )
    {
      echo "[client]"
      echo "user=\"${DB_USER//\"/\\\"}\""
      echo "password=\"${DB_PASS//\"/\\\"}\""
      [[ -n "$DB_HOST"   ]] && echo "host=$DB_HOST"
      [[ -n "$DB_PORT"   ]] && echo "port=$DB_PORT"
      [[ -n "$DB_SOCKET" ]] && echo "socket=$DB_SOCKET"
    } >"$MYCNF"
  fi
  echo "$MYCNF"
}
mysql_cli()  { if command -v mysql >/dev/null; then echo mysql; else echo mariadb; fi; }
mysql_dump() { if command -v mysqldump >/dev/null; then echo mysqldump; else echo mariadb-dump; fi; }
like_escape() { local s="${1//\\/\\\\}"; s="${s//_/\\_}"; s="${s//%/\\%}"; echo "$s"; }

mysql_prefixed_tables() {
  "$(mysql_cli)" --defaults-extra-file="$(mysql_cnf)" -N -B "$DB_NAME" \
    -e "SHOW TABLES LIKE '$(like_escape "$DB_PREFIX")%'"
}

# --- PostgreSQL --------------------------------------------------------------
pg_env() {
  export PGPASSWORD="$DB_PASS" PGUSER="$DB_USER" PGDATABASE="$DB_NAME"
  if [[ -n "$DB_HOST" ]]; then export PGHOST="$DB_HOST"; elif [[ -n "$DB_SOCKET" ]]; then export PGHOST="$DB_SOCKET"; fi
  [[ -n "$DB_PORT" ]] && export PGPORT="$DB_PORT"
  return 0
}
pg_prefixed_tables() {
  pg_env
  psql -X -A -t -c "SELECT quote_ident(schemaname)||'.'||quote_ident(tablename) FROM pg_tables
                    WHERE schemaname = current_schema() AND left(tablename, length('$DB_PREFIX')) = '$DB_PREFIX'"
}

# Version du schéma réellement enregistrée en base (settings_global.DBVersion)
db_current_version() {
  local q="SELECT stg_value FROM ${DB_PREFIX}settings_global WHERE stg_name='DBVersion'"
  case "$DB_DRIVER" in
    mysql) "$(mysql_cli)" --defaults-extra-file="$(mysql_cnf)" -N -B "$DB_NAME" -e "$q" ;;
    pgsql) ( pg_env; psql -X -A -t -c "$q" ) ;;
    *)     read_version_php "$LS_DIR" dbversionnumber ;;  # non vérifiable : on fait confiance
  esac
}

db_check_tools() {
  case "$DB_DRIVER" in
    mysql)  command -v mysqldump >/dev/null || command -v mariadb-dump >/dev/null || die "mysqldump/mariadb-dump introuvable" ;;
    pgsql)  need pg_dump; need pg_restore; need psql ;;
    *)      die "Sauvegarde automatique non supportée pour le pilote '$DB_DRIVER'. Sauvegardez la base manuellement puis relancez avec --no-db-backup." ;;
  esac
}

# Nombre de tables contenues dans un dump
db_dump_table_count() {
  local n
  case "$DB_DRIVER" in
    mysql) n="$(gunzip -c "$1" 2>/dev/null | grep -c '^CREATE TABLE')" || true ;;
    pgsql) n="$(pg_restore -l "$1" 2>/dev/null | grep -c ' TABLE ')" || true ;;
  esac
  echo "${n:-0}"
}

db_backup() {  # $1 = fichier de destination
  local dest="$1"
  info "Sauvegarde de la base '$DB_NAME' ($DB_DRIVER, préfixe '${DB_PREFIX}')…"
  (( DRY_RUN )) && { echo "   [dry-run] dump -> $dest"; return 0; }
  local tables=()
  case "$DB_DRIVER" in
    mysql)
      if [[ -n "$DB_PREFIX" ]]; then
        to_array tables "$(mysql_prefixed_tables)"
        (( ${#tables[@]} )) || die "Aucune table avec le préfixe '$DB_PREFIX' trouvée."
      fi
      "$(mysql_dump)" --defaults-extra-file="$(mysql_cnf)" --single-transaction --quick \
        --no-tablespaces --default-character-set=utf8mb4 "$DB_NAME" "${tables[@]}" \
        | gzip >"$dest"
      ;;
    pgsql)
      pg_env
      if [[ -n "$DB_PREFIX" ]]; then
        pg_dump -Fc -t "${DB_PREFIX}*" -f "$dest"
      else
        pg_dump -Fc -f "$dest"
      fi
      ;;
  esac
  [[ -s "$dest" ]] || die "La sauvegarde de la base est vide : $dest"
  local n expected="${#tables[@]}"
  n="$(db_dump_table_count "$dest")"
  if (( n == 0 )) || { [[ "$DB_DRIVER" == mysql ]] && (( expected > 0 && n < expected )); }; then
    mv -f "$dest" "$dest.INVALIDE"
    die "Sauvegarde INVALIDE : $n table(s) dans le dump (attendu : ${expected:-≥1}). Rien n'a été modifié. Fichier : $dest.INVALIDE"
  fi
  ok "Base sauvegardée : $dest ($(human_size "$dest"), $n tables)"
}

db_restore() {  # $1 = fichier dump
  local dump="$1"
  [[ -s "$dump" ]] || die "Dump introuvable : $dump"
  local n; n="$(db_dump_table_count "$dump")"
  (( n > 0 )) || die "Le dump $dump ne contient aucune table : restauration refusée, la base n'a PAS été modifiée."
  info "Restauration de la base depuis $dump ($n tables)…"
  (( DRY_RUN )) && return 0
  case "$DB_DRIVER" in
    mysql)
      # Supprime les tables LimeSurvey (y compris celles créées par la migration)
      local t drop="SET FOREIGN_KEY_CHECKS=0;" tl=()
      if [[ -n "$DB_PREFIX" ]]; then to_array tl "$(mysql_prefixed_tables)"
      else to_array tl "$("$(mysql_cli)" --defaults-extra-file="$(mysql_cnf)" -N -B "$DB_NAME" -e "SHOW TABLES")"; fi
      for t in "${tl[@]+"${tl[@]}"}"; do drop+="DROP TABLE IF EXISTS \`${t//\`/\`\`}\`;"; done
      "$(mysql_cli)" --defaults-extra-file="$(mysql_cnf)" "$DB_NAME" -e "$drop"
      gunzip -c "$dump" | "$(mysql_cli)" --defaults-extra-file="$(mysql_cnf)" "$DB_NAME"
      ;;
    pgsql)
      pg_env
      local t tl=()
      if [[ -n "$DB_PREFIX" ]]; then to_array tl "$(pg_prefixed_tables)"
      else to_array tl "$(psql -X -A -t -c "SELECT quote_ident(schemaname)||'.'||quote_ident(tablename) FROM pg_tables WHERE schemaname = current_schema()")"; fi
      for t in "${tl[@]+"${tl[@]}"}"; do psql -X -q -c "DROP TABLE IF EXISTS $t CASCADE"; done
      pg_restore --no-owner -d "$DB_NAME" "$dump"
      ;;
  esac
  ok "Base restaurée."
}

# --------------------------------------------------------------- versions ---
list_remote_versions() {
  need git
  git ls-remote --tags --refs "$REPO_URL.git" 2>/dev/null \
    | sed 's#.*refs/tags/##' \
    | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\+[0-9]+$' \
    | sort -V
}

resolve_target() {
  local all
  if [[ -n "$SOURCE" ]]; then return 0; fi   # version déterminée après extraction
  all="$(list_remote_versions)" || true
  [[ -n "$all" ]] || die "Impossible de récupérer la liste des versions depuis $REPO_URL"
  if [[ "$TARGET_VERSION" == "latest" ]]; then
    if (( ALLOW_MAJOR )); then
      TARGET_VERSION="$(printf '%s\n' "$all" | tail -1)"
    else
      TARGET_VERSION="$(printf '%s\n' "$all" | grep -E "^$(ver_major "$CUR_VERSION")\." | tail -1)"
      local newest; newest="$(printf '%s\n' "$all" | tail -1)"
      if [[ "$(ver_major "$newest")" != "$(ver_major "$CUR_VERSION")" ]]; then
        warn "Une version majeure plus récente existe : $newest (utilisez --allow-major pour y passer)."
      fi
    fi
  elif [[ "$TARGET_VERSION" != *+* ]]; then
    # Version sans numéro de build : on complète (6.6.4 -> 6.6.4+241008)
    local m; m="$(printf '%s\n' "$all" | grep -E "^${TARGET_VERSION//./\\.}\+" | tail -1)"
    [[ -n "$m" ]] || die "Version introuvable : $TARGET_VERSION"
    TARGET_VERSION="$m"
  else
    printf '%s\n' "$all" | grep -qxF "$TARGET_VERSION" || die "Version introuvable : $TARGET_VERSION"
  fi
  [[ -n "$TARGET_VERSION" ]] || die "Aucune version cible trouvée."
}

# ------------------------------------------------------------ téléchargement --
fetch_release() {  # -> NEW_ROOT
  local work="$1" archive
  mkdir -p "$work/src"
  if [[ -n "$SOURCE" ]]; then
    if [[ "$SOURCE" =~ ^https?:// ]]; then
      archive="$work/$(bn "${SOURCE%%\?*}")"
      info "Téléchargement de $SOURCE…"
      curl -fL --retry 3 -o "$archive" "$SOURCE" || die "Échec du téléchargement."
    else
      [[ -f "$SOURCE" ]] || die "Archive introuvable : $SOURCE"
      archive="$SOURCE"
    fi
  else
    local enc="${TARGET_VERSION//+/%2B}"
    archive="$work/limesurvey-$TARGET_VERSION.tar.gz"
    info "Téléchargement de LimeSurvey $TARGET_VERSION depuis GitHub…"
    curl -fL --retry 3 -o "$archive" "$REPO_URL/archive/refs/tags/$enc.tar.gz" \
      || die "Échec du téléchargement de la version $TARGET_VERSION."
  fi
  info "Extraction de l'archive…"
  case "$archive" in
    *.zip)              need unzip; unzip -q "$archive" -d "$work/src" ;;
    *.tar.gz|*.tgz)     tar -xzf "$archive" -C "$work/src" ;;
    *.tar.bz2)          tar -xjf "$archive" -C "$work/src" ;;
    *)                  die "Format d'archive non reconnu : $archive" ;;
  esac
  local vp
  vp="$(find "$work/src" -maxdepth 4 -path '*/application/config/version.php' -print -quit)"
  [[ -n "$vp" ]] || die "L'archive ne semble pas contenir LimeSurvey (version.php absent)."
  NEW_ROOT="$(dn "$(dn "$(dn "$vp")")")"
  [[ -f "$NEW_ROOT/application/commands/console.php" ]] || die "Archive incomplète : console.php absent."
}

# -------------------------------------------------------------- manifeste ---
write_manifest() {
  {
    echo "# Manifeste de mise à jour LimeSurvey — $TS"
    printf 'LS_DIR=%q\n'        "$LS_DIR"
    printf 'OLD_DIR=%q\n'       "$OLD_DIR"
    printf 'FROM_VERSION=%q\n'  "$CUR_VERSION"
    printf 'TO_VERSION=%q\n'    "$NEW_VERSION"
    printf 'DB_DUMP=%q\n'       "$DB_DUMP"
    printf 'FILES_ARCHIVE=%q\n' "$FILES_ARCHIVE"
    printf 'OWNER=%q\n'         "$OWNER"
  } >"$MANIFEST"
}

# ---------------------------------------------------- préparation arborescence --
build_staging() {  # copie la nouvelle version + éléments conservés -> $STAGING
  info "Préparation de la nouvelle arborescence dans $STAGING…"
  run cp -a "$NEW_ROOT" "$STAGING"

  # 1) Fichiers de configuration propres à l'installation (config.php, security.php…)
  local f rel
  for f in "$LS_DIR"/application/config/* "$LS_DIR"/application/config/.[!.]*; do
    [[ -f "$f" ]] || continue
    rel="${f#"$LS_DIR"/}"
    if [[ ! -e "$NEW_ROOT/$rel" ]]; then
      run cp -a "$f" "$STAGING/$rel"; ok "Conservé : $rel"
    fi
  done

  # 2) Dossier upload/ (fichiers des enquêtes, thèmes et plugins utilisateurs)
  if [[ -d "$LS_DIR/upload" ]]; then
    run rm -rf "$STAGING/upload"
    # liens physiques : instantané et sans espace disque supplémentaire
    if (( DRY_RUN )) || cp -al "$LS_DIR/upload" "$STAGING/upload" 2>/dev/null; then
      _log "upload/ lié physiquement"
    else
      run cp -a "$LS_DIR/upload" "$STAGING/upload"
    fi
    ok "Conservé : upload/"
  fi

  # 3) Plugins et thèmes ajoutés à la main hors de upload/
  local d name
  for d in plugins themes/survey themes/admin themes/question; do
    [[ -d "$LS_DIR/$d" ]] || continue
    for name in "$LS_DIR/$d"/*/; do
      [[ -d "$name" ]] || continue
      name="$(bn "$name")"
      if [[ ! -e "$NEW_ROOT/$d/$name" ]]; then
        run mkdir -p "$STAGING/$d"
        run cp -a "$LS_DIR/$d/$name" "$STAGING/$d/$name"
        ok "Conservé (personnalisé) : $d/$name"
      fi
    done
  done

  # 3b) Éléments à la racine qui n'appartiennent pas à LimeSurvey
  #     (autres applications, .user.ini, fichiers de vérification…)
  local e
  for e in "$LS_DIR"/* "$LS_DIR"/.[!.]* "$LS_DIR"/..?*; do
    [[ -e "$e" || -L "$e" ]] || continue
    name="$(bn "$e")"
    # Fichiers de développement de LimeSurvey exclus des archives officielles
    # (export-ignore dans son .gitattributes) : inutiles en production.
    case "$name" in
      tests|gulpfile.js|composer.json|composer.lock|package.json|yarn.lock|manifest.yml|\
      phpci.yml|phpcs.ruleset.xml|phpunit.xml|psalm*.xml|CONTRIBUTING.md|\
      .bowerrc|.editorconfig|.eslint*|.flowconfig|.gitattributes|.github|.gitignore|.jshintrc)
        _log "Ignoré (fichier de développement LimeSurvey) : $name"; continue ;;
    esac
    if [[ ! -e "$NEW_ROOT/$name" && ! -L "$NEW_ROOT/$name" ]]; then
      run cp -a "$e" "$STAGING/$name"
      ok "Conservé (hors LimeSurvey) : $name"
    fi
  done

  # 3c) .htaccess modifié : on garde celui de la nouvelle version, mais on prévient
  if [[ -f "$LS_DIR/.htaccess" && -f "$NEW_ROOT/.htaccess" ]] \
     && ! same_content "$LS_DIR/.htaccess" "$NEW_ROOT/.htaccess" \
     && [[ " ${EXTRA_KEEP[*]+"${EXTRA_KEEP[*]}"} " != *" .htaccess "* ]]; then
    warn ".htaccess diffère de celui de la nouvelle version : celui de la nouvelle version sera utilisé."
    warn "   (ancien conservé dans la sauvegarde ; relancez avec --keep .htaccess pour garder le vôtre)"
  fi

  # 4) Chemins supplémentaires demandés
  local k
  for k in "${EXTRA_KEEP[@]+"${EXTRA_KEEP[@]}"}"; do
    k="${k#/}"
    if [[ -e "$LS_DIR/$k" ]]; then
      run rm -rf "$STAGING/$k"
      run mkdir -p "$(dn "$STAGING/$k")"
      run cp -a "$LS_DIR/$k" "$STAGING/$k"
      ok "Conservé (--keep) : $k"
    else
      warn "--keep : $k n'existe pas dans l'installation actuelle"
    fi
  done

  # 5) Dossiers temporaires propres et droits
  run mkdir -p "$STAGING/tmp/assets" "$STAGING/tmp/runtime" "$STAGING/tmp/upload" "$STAGING/upload"
  if [[ $EUID -eq 0 ]] && command -v chown >/dev/null 2>&1; then
    run chown -R "$OWNER" "$STAGING"
  fi
  run chmod -R u+rwX "$STAGING/tmp" "$STAGING/upload" "$STAGING/application/config"
  # Le serveur web doit pouvoir lire le code : droits standard sur la nouvelle version
  run find "$STAGING" -path "$STAGING/upload" -prune -o -type d ! -perm -0055 -exec chmod go+rx {} +
  run find "$STAGING" -path "$STAGING/upload" -prune -o -type f ! -perm -0044 -exec chmod go+r {} +
  # Même droits que l'ancienne racine (p.ex. 755 ou 750 selon l'hébergeur)
  local mode; mode="$("$PHP_BIN" -r 'printf("%o", fileperms($argv[1]) & 07777);' "$LS_DIR")"
  [[ -n "$mode" ]] && run chmod "$mode" "$STAGING"
}

swap_dirs() {  # $1 = répertoire à remplacer, $2 = remplaçant, $3 = destination de l'ancien
  run mv "$1" "$3"
  if ! run mv "$2" "$1"; then
    run mv "$3" "$1"
    die "Bascule impossible, installation d'origine remise en place."
  fi
}

clear_cache() {
  info "Vidage des caches (tmp/assets, tmp/runtime)…"
  run find "$LS_DIR/tmp/assets" "$LS_DIR/tmp/runtime" -mindepth 1 -maxdepth 1 \
      ! -name 'index.html' ! -name '.htaccess' -exec rm -rf {} +
}

# ================================================================ commandes ===
preflight() {
  # Toutes les commandes externes utilisées, vérifiées AVANT toute modification
  local c
  for c in "$PHP_BIN" tar gzip gunzip find cp mv rm mkdir chmod date sort sed grep tail; do need "$c"; done
  if [[ -z "$SOURCE" || "$SOURCE" =~ ^https?:// ]]; then need curl; fi
  if [[ -z "$SOURCE" ]]; then need git; fi
  if [[ "$SOURCE" == *.zip ]]; then need unzip; fi
  [[ -f "$LS_DIR/application/config/version.php" ]] || die "$LS_DIR n'est pas une installation LimeSurvey."
  [[ -f "$LS_DIR/application/config/config.php" ]]  || die "config.php absent : LimeSurvey n'est pas installé dans $LS_DIR."
  CUR_VERSION="$(read_version_php "$LS_DIR" versionnumber)"
  CUR_DBVERSION="$(read_version_php "$LS_DIR" dbversionnumber)"
  [[ -n "$CUR_VERSION" ]] || die "Impossible de lire la version installée."
  OWNER="$(file_owner "$LS_DIR")"
  [[ -n "$WEB_USER" ]] || WEB_USER="${OWNER%%:*}"
  load_db_config
}

cmd_backup() {
  preflight
  db_check_tools
  mkdir -p "$BACKUP_DIR"; chmod 700 "$BACKUP_DIR"
  LOG_FILE="$BACKUP_DIR/backup-$TS.log"; : >"$LOG_FILE"
  local name ext; name="$(bn "$LS_DIR")"
  case "$DB_DRIVER" in mysql) ext=sql.gz ;; pgsql) ext=pgdump ;; esac
  if [[ "$DB_DRIVER" == mysql ]]; then
    local t=(); to_array t "$(mysql_prefixed_tables)"
    info "Tables trouvées avec le préfixe '$DB_PREFIX' : ${#t[@]}"
    info "Outil de sauvegarde : $("$(mysql_dump)" --version 2>&1)"
  fi
  db_backup "$BACKUP_DIR/db-$name-$CUR_VERSION-$TS.$ext"
}

cmd_check() {
  preflight
  info "Installation : $LS_DIR"
  echo "   Version installée : $CUR_VERSION (BDD $CUR_DBVERSION)"
  echo "   Base de données   : $DB_DRIVER / $DB_NAME@${DB_HOST:-${DB_SOCKET:-localhost}} (préfixe '$DB_PREFIX')"
  echo "   Propriétaire      : $OWNER"
  resolve_target
  echo "   Dernière version  : $TARGET_VERSION"
  if ver_lt "$CUR_VERSION" "$TARGET_VERSION"; then
    warn "Mise à jour disponible : $CUR_VERSION -> $TARGET_VERSION"
  else
    ok "L'installation est à jour."
  fi
}

cmd_list() {
  preflight
  if (( ALLOW_MAJOR )); then list_remote_versions | tail -30
  else list_remote_versions | grep -E "^$(ver_major "$CUR_VERSION")\." | tail -30; fi
}

cmd_update() {
  preflight
  if [[ $EUID -ne 0 && ! -w "$LS_DIR" ]]; then
    die "Pas de droit d'écriture sur $LS_DIR : lancez le script avec le compte propriétaire des fichiers (ou root)."
  fi
  (( DO_DB_BACKUP )) && db_check_tools

  mkdir -p "$BACKUP_DIR"; chmod 700 "$BACKUP_DIR"
  LOG_FILE="$BACKUP_DIR/update-$TS.log"; : >"$LOG_FILE"
  info "Journal : $LOG_FILE"
  info "Installation : $LS_DIR — version $CUR_VERSION (BDD $CUR_DBVERSION), propriétaire $OWNER"

  resolve_target

  local parent name
  parent="$(dn "$LS_DIR")"; name="$(bn "$LS_DIR")"
  [[ -w "$parent" ]] || die "Le répertoire parent $parent doit être accessible en écriture."
  # Dossier de travail sur le même système de fichiers que l'installation
  WORK_DIR="$parent/.${name}.update-$TS-$$"
  mkdir "$WORK_DIR" || die "Impossible de créer $WORK_DIR"

  if [[ -z "$SOURCE" ]] && ! ver_lt "$CUR_VERSION" "$TARGET_VERSION" && (( ! FORCE )); then
    ok "Déjà à jour ($CUR_VERSION, dernière : $TARGET_VERSION). Rien à faire."
    return 0
  fi

  fetch_release "$WORK_DIR"
  NEW_VERSION="$(read_version_php "$NEW_ROOT" versionnumber)"
  local new_db; new_db="$(read_version_php "$NEW_ROOT" dbversionnumber)"
  [[ -n "$NEW_VERSION" ]] || die "Version de l'archive illisible."

  if ! ver_lt "$CUR_VERSION" "$NEW_VERSION" && (( ! FORCE )); then
    die "La version de l'archive ($NEW_VERSION) n'est pas plus récente que l'installée ($CUR_VERSION). Utilisez --force pour forcer."
  fi
  if [[ -n "$new_db" && -n "$CUR_DBVERSION" ]] && (( new_db < CUR_DBVERSION )); then
    die "Rétrogradation de schéma interdite (BDD $CUR_DBVERSION -> $new_db)."
  fi
  if [[ "$(ver_major "$NEW_VERSION")" != "$(ver_major "$CUR_VERSION")" ]] && (( ! ALLOW_MAJOR )); then
    die "Passage de version majeure ($CUR_VERSION -> $NEW_VERSION) : relancez avec --allow-major après avoir lu les notes de version."
  fi

  echo
  info "Mise à jour prévue : ${C_Y}$CUR_VERSION${C_0} -> ${C_G}$NEW_VERSION${C_0} (BDD $CUR_DBVERSION -> ${new_db:-?})"
  echo "   Sauvegardes dans : $BACKUP_DIR"
  (( DRY_RUN )) && warn "Mode simulation : aucune modification ne sera effectuée."
  confirm "Continuer ?" || die "Annulé par l'utilisateur."

  # ---- Sauvegardes ----------------------------------------------------------
  DB_DUMP=""; FILES_ARCHIVE=""
  if (( DO_DB_BACKUP )); then
    case "$DB_DRIVER" in
      mysql) DB_DUMP="$BACKUP_DIR/db-$name-$CUR_VERSION-$TS.sql.gz" ;;
      pgsql) DB_DUMP="$BACKUP_DIR/db-$name-$CUR_VERSION-$TS.pgdump" ;;
    esac
    db_backup "$DB_DUMP"
  else
    warn "Sauvegarde de la base désactivée (--no-db-backup)."
  fi
  if (( DO_FILES_BACKUP )); then
    FILES_ARCHIVE="$BACKUP_DIR/files-$name-$CUR_VERSION-$TS.tar.gz"
    info "Archivage des fichiers -> $FILES_ARCHIVE…"
    run tar -czf "$FILES_ARCHIVE" -C "$parent" --exclude="$name/tmp/*" "$name"
    (( DRY_RUN )) || ok "Fichiers archivés ($(human_size "$FILES_ARCHIVE"))"
  fi

  # ---- Nouvelle arborescence -------------------------------------------------
  STAGING="$WORK_DIR/new"
  OLD_DIR="$parent/.${name}.old-$CUR_VERSION-$TS"
  build_staging

  # ---- Bascule ---------------------------------------------------------------
  info "Bascule vers la nouvelle version…"
  swap_dirs "$LS_DIR" "$STAGING" "$OLD_DIR"
  ok "Fichiers en place. Ancienne version conservée dans $OLD_DIR"
  MANIFEST="$BACKUP_DIR/manifest-$name-$TS.env"
  (( DRY_RUN )) || { write_manifest; echo "$MANIFEST" >"$BACKUP_DIR/manifest-$name-latest.txt"; }

  # ---- Migration de la base -------------------------------------------------
  if (( DO_DB_UPGRADE )); then
    info "Migration de la base de données (console.php updatedb)…"
    if (( DRY_RUN )); then
      echo "   [dry-run] $PHP_BIN application/commands/console.php updatedb"
    elif run_in_dir_logged "$LS_DIR" as_web_user "$PHP_BIN" application/commands/console.php updatedb \
         && [[ "$(read_version_php "$LS_DIR" dbversionnumber)" == "$(db_current_version)" ]]; then
      ok "Base de données migrée (version de schéma $(db_current_version))."
    else
      warn "Échec de la migration de la base."
      if (( AUTO_ROLLBACK )); then
        warn "Retour arrière automatique…"
        do_rollback "$MANIFEST"
        die "Mise à jour annulée, l'installation $CUR_VERSION a été restaurée. Voir $LOG_FILE"
      fi
      die "Migration échouée. Restaurez avec : $SCRIPT_NAME rollback -d $LS_DIR"
    fi
  else
    warn "Migration non lancée (--skip-db-upgrade) : connectez-vous à l'administration pour la terminer."
  fi

  clear_cache

  local installed; installed="$( (( DRY_RUN )) && echo "$NEW_VERSION" || read_version_php "$LS_DIR" versionnumber)"
  echo
  if (( DRY_RUN )); then ok "Simulation terminée : $CUR_VERSION -> $installed (rien n'a été modifié)"; return 0; fi
  ok "LimeSurvey mis à jour : $CUR_VERSION -> $installed"
  echo "   Sauvegarde BDD     : ${DB_DUMP:-aucune}"
  echo "   Archive fichiers   : ${FILES_ARCHIVE:-aucune}"
  echo "   Ancienne version   : $OLD_DIR"
  echo "   Retour arrière     : bash $0 rollback -d $LS_DIR -b $BACKUP_DIR"
  echo "   Après vérification, vous pouvez supprimer : $OLD_DIR"
}

do_rollback() {  # $1 = manifeste
  local m="$1"
  [[ -f "$m" ]] || die "Manifeste introuvable : $m"
  # shellcheck disable=SC1090
  local LS_DIR_M OLD_DIR_M DB_DUMP_M FILES_M FROM_M OWNER_M
  manifest_get() {  # lit une variable du manifeste sans hériter des variables globales
    ( unset LS_DIR OLD_DIR DB_DUMP FILES_ARCHIVE FROM_VERSION TO_VERSION OWNER
      source "$m"; eval "printf '%s' \"\${$1-}\"" )
  }
  LS_DIR_M="$(manifest_get LS_DIR)"
  OLD_DIR_M="$(manifest_get OLD_DIR)"
  DB_DUMP_M="$(manifest_get DB_DUMP)"
  FILES_M="$(manifest_get FILES_ARCHIVE)"
  FROM_M="$(manifest_get FROM_VERSION)"
  OWNER_M="$(manifest_get OWNER)"
  [[ -n "$LS_DIR_M" ]] || die "Manifeste incomplet ou corrompu : $m"
  [[ "$LS_DIR_M" == "$LS_DIR" ]] || die "Le manifeste concerne $LS_DIR_M, pas $LS_DIR."

  # 0) Vérifie la sauvegarde de la base AVANT de toucher à quoi que ce soit
  if [[ -n "$DB_DUMP_M" ]]; then
    load_db_config
    db_check_tools
    [[ -s "$DB_DUMP_M" ]] || die "Sauvegarde de base introuvable : $DB_DUMP_M. Rien n'a été modifié."
    (( $(db_dump_table_count "$DB_DUMP_M") > 0 )) \
      || die "La sauvegarde $DB_DUMP_M ne contient aucune table : retour arrière refusé, rien n'a été modifié."
  fi

  # 1) Fichiers
  local failed; failed="$(dn "$LS_DIR")/.$(bn "$LS_DIR").failed-$(date +%Y%m%d-%H%M%S)"
  if [[ -d "$OLD_DIR_M" ]]; then
    info "Restauration des fichiers depuis $OLD_DIR_M…"
    swap_dirs "$LS_DIR" "$OLD_DIR_M" "$failed"
  elif [[ -f "$FILES_M" ]]; then
    info "Restauration des fichiers depuis l'archive $FILES_M…"
    run mv "$LS_DIR" "$failed"
    run tar -xzf "$FILES_M" -C "$(dn "$LS_DIR")"
    run mkdir -p "$LS_DIR/tmp/assets" "$LS_DIR/tmp/runtime" "$LS_DIR/tmp/upload"
    if [[ $EUID -eq 0 ]] && command -v chown >/dev/null 2>&1; then run chown -R "$OWNER_M" "$LS_DIR/tmp"; fi
  else
    die "Ni l'ancien répertoire ni l'archive de fichiers ne sont disponibles."
  fi
  # Les fichiers téléversés depuis la mise à jour sont dans upload/ (liens physiques
  # partagés) ; ceux créés après sont recopiés pour ne rien perdre.
  if [[ -d "$failed/upload" ]] && (( ! DRY_RUN )); then
    cp -an "$failed/upload/." "$LS_DIR/upload/" 2>/dev/null || true
  fi
  ok "Fichiers restaurés (version $FROM_M). Version défectueuse déplacée dans $failed"

  # 2) Base de données
  if [[ -n "$DB_DUMP_M" ]]; then
    load_db_config
    db_check_tools
    db_restore "$DB_DUMP_M"
  else
    warn "Aucune sauvegarde de base dans le manifeste : base non restaurée."
  fi
  clear_cache
}

cmd_rollback() {
  local name; name="$(bn "$LS_DIR")"
  mkdir -p "$BACKUP_DIR"
  LOG_FILE="$BACKUP_DIR/rollback-$TS.log"; : >"$LOG_FILE"
  [[ -n "$MANIFEST" ]] || { [[ -f "$BACKUP_DIR/manifest-$name-latest.txt" ]] && MANIFEST="$(< "$BACKUP_DIR/manifest-$name-latest.txt")"; } || true
  [[ -n "$MANIFEST" && -f "$MANIFEST" ]] || die "Aucun manifeste trouvé dans $BACKUP_DIR (utilisez --manifest)."
  need "$PHP_BIN"
  info "Manifeste : $MANIFEST"
  sed 's/^/   /' "$MANIFEST" | grep -v '^   #'
  confirm "Restaurer cette sauvegarde (fichiers ET base de données) ?" || die "Annulé."
  do_rollback "$MANIFEST"
  (( DRY_RUN )) || rm -f "$BACKUP_DIR/manifest-$name-latest.txt"
  ok "Retour arrière terminé."
}

cleanup() {
  if [[ -n "$MYCNF" ]]; then rm -f "$MYCNF"; fi
  if [[ -n "$WORK_DIR" && -d "$WORK_DIR" ]]; then rm -rf "$WORK_DIR"; fi
}

main() {
  parse_args "$@"
  trap cleanup EXIT
  case "$COMMAND" in
    check)    cmd_check ;;
    backup)   cmd_backup ;;
    list)     cmd_list ;;
    update)   cmd_update ;;
    rollback) cmd_rollback ;;
  esac
}

main "$@"
