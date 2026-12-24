#!/usr/bin/env bash
set -euo pipefail

# Restauration complète et vérifiée d'une sauvegarde "site WEB d'éval".
# Usage :
#   bash scripts/restore_backup.sh [--yes] <sauvegarde_etablissement_YYYYMMDD_HHMMSS.zip>

ASSUME_YES=0
ARCHIVE=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --yes|-y)
      ASSUME_YES=1
      shift
      ;;
    -h|--help)
      echo "Usage: bash scripts/restore_backup.sh [--yes] <archive.zip>"
      exit 0
      ;;
    --)
      shift
      if [[ $# -ge 1 ]]; then
        ARCHIVE="$1"
        shift
      fi
      ;;
    -*)
      echo "Option inconnue : $1" >&2
      exit 1
      ;;
    *)
      if [[ -n "${ARCHIVE}" ]]; then
        echo "Erreur : un seul fichier archive est attendu." >&2
        exit 1
      fi
      ARCHIVE="$1"
      shift
      ;;
  esac
done

if [[ -z "${ARCHIVE}" ]]; then
  echo "Usage: bash scripts/restore_backup.sh [--yes] <archive.zip>" >&2
  exit 1
fi

if [[ ! -f "${ARCHIVE}" ]]; then
  echo "Erreur : archive introuvable (${ARCHIVE})." >&2
  exit 1
fi

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DATA_DIR="${ROOT_DIR}/data"
TS="$(date +%Y%m%d_%H%M%S)"
SAFETY_DIR="${ROOT_DIR}/backups/pre_restore_${TS}"
STAGE_DIR="$(mktemp -d)"

CONTAINER_ENC_IN=""
CONTAINER_DEC_OUT=""

cleanup() {
  rm -rf "${STAGE_DIR}"
  if [[ -n "${CONTAINER_ENC_IN}" || -n "${CONTAINER_DEC_OUT}" ]]; then
    (cd "${ROOT_DIR}" && docker compose exec -T php rm -f "${CONTAINER_ENC_IN}" "${CONTAINER_DEC_OUT}" >/dev/null 2>&1) || true
  fi
}
trap cleanup EXIT

echo "[1/6] Vérification et extraction en zone tampon (staging) de ${ARCHIVE}..."
IS_ENCRYPTED="$(python3 - "${ARCHIVE}" <<'PY'
import sys, zipfile
with zipfile.ZipFile(sys.argv[1], "r") as zf:
    print("1" if any((i.flag_bits & 0x1) for i in zf.infolist() if not i.is_dir()) else "0")
PY
)"

EXTRACT_ARCHIVE="${ARCHIVE}"
CONTAINER_ENC_IN=""
CONTAINER_DEC_OUT=""
if [[ "${IS_ENCRYPTED}" == "1" ]]; then
  if [[ -n "${BACKUP_PASSWORD:-}" ]]; then
    RESTORE_PASS="${BACKUP_PASSWORD}"
  else
    read -rs -p "Cette archive est chiffrée (AES-256). Mot de passe : " RESTORE_PASS
    echo ""
  fi
  if [[ -z "${RESTORE_PASS}" ]]; then
    echo "Erreur : mot de passe requis pour déchiffrer cette sauvegarde." >&2
    exit 1
  fi
  CID="$(cd "${ROOT_DIR}" && docker compose ps -q php)"
  if [[ -z "${CID}" ]]; then
    echo "Erreur : le conteneur PHP doit être démarré pour déchiffrer l'archive AES-256." >&2
    exit 1
  fi
  CONTAINER_ENC_IN="/tmp/cli_restore_enc_${TS}_$$.zip"
  CONTAINER_DEC_OUT="/tmp/cli_restore_dec_${TS}_$$.zip"
  DEC_ARCHIVE="${STAGE_DIR}/decrypted.zip"
  docker cp "${ARCHIVE}" "${CID}:${CONTAINER_ENC_IN}"
  (cd "${ROOT_DIR}" && printf '%s' "${RESTORE_PASS}" | docker compose exec -T php php -r '
    $inPath = $argv[1];
    $outPath = $argv[2];
    $pwd = stream_get_contents(STDIN);
    $inZip = new ZipArchive();
    if ($inZip->open($inPath) !== true) {
        fwrite(STDERR, "Impossible d\x27ouvrir l\x27archive chiffrée." . PHP_EOL);
        exit(1);
    }
    $inZip->setPassword($pwd);
    $outZip = new ZipArchive();
    if ($outZip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        $inZip->close();
        fwrite(STDERR, "Impossible de créer le ZIP temporaire déchiffré." . PHP_EOL);
        exit(1);
    }
    for ($i = 0; $i < $inZip->numFiles; $i++) {
        $name = $inZip->getNameIndex($i);
        if ($name === false || str_ends_with($name, "/")) {
            continue;
        }
        $data = @$inZip->getFromIndex($i);
        if ($data === false) {
            $inZip->close();
            $outZip->close();
            @unlink($outPath);
            fwrite(STDERR, "Mot de passe incorrect ou archive corrompue (" . $name . ")." . PHP_EOL);
            exit(1);
        }
        $outZip->addFromString($name, $data);
    }
    $inZip->close();
    $outZip->close();
    @chmod($outPath, 0600);
  ' "${CONTAINER_ENC_IN}" "${CONTAINER_DEC_OUT}")
  docker cp "${CID}:${CONTAINER_DEC_OUT}" "${DEC_ARCHIVE}"
  (cd "${ROOT_DIR}" && docker compose exec -T php rm -f "${CONTAINER_ENC_IN}" "${CONTAINER_DEC_OUT}" >/dev/null 2>&1) || true
  chmod 600 "${DEC_ARCHIVE}"
  EXTRACT_ARCHIVE="${DEC_ARCHIVE}"
fi

python3 - "${EXTRACT_ARCHIVE}" "${STAGE_DIR}" <<'PY'
import hashlib, json, os, shutil, sqlite3, stat, sys, zipfile

archive_path, stage_dir = sys.argv[1], sys.argv[2]
ALLOWED_SUBS = ("branding", "images", "files", "imports")
ALLOWED_CFGS = ("config.local.yml", "docker-compose.override.yml", ".env")
MAX_ENTRIES = 5000
MAX_TOTAL_BYTES = 512 * 1024 * 1024
MAX_DB_BYTES = 256 * 1024 * 1024
MAX_MEDIA_BYTES = 20 * 1024 * 1024
MAX_IMPORT_BYTES = 64 * 1024 * 1024

stage_real = os.path.realpath(stage_dir)
manifest = None
total_bytes = 0
db_staged = None
restored_cfgs = []

with zipfile.ZipFile(archive_path, "r") as zf:
    infos = zf.infolist()
    if not infos or len(infos) > MAX_ENTRIES:
        raise SystemExit(f"Archive invalide ou trop d'entrées (max {MAX_ENTRIES}).")

    for info in infos:
        raw_name = info.filename.replace("\\", "/")
        if info.is_dir():
            continue
        # Rejeter les liens symboliques UNIX
        unix_mode = (info.external_attr >> 16) & 0o170000
        if unix_mode == stat.S_IFLNK:
            raise SystemExit(f"Archive rejetée (lien symbolique interdit) : {raw_name}")
        # Rejeter tout chemin absolu ou remontée de répertoire
        parts = raw_name.split("/")
        if raw_name.startswith("/") or any(p in ("..", "") for p in parts):
            raise SystemExit(f"Archive rejetée (chemin dangereux) : {raw_name}")

        if raw_name == "manifest.json":
            raw_manifest = zf.read(info)
            if len(raw_manifest) > 2 * 1024 * 1024:
                raise SystemExit("Archive rejetée : manifest.json trop volumineux.")
            manifest = json.loads(raw_manifest.decode("utf-8"))
            continue

        dest = None
        max_file_bytes = MAX_MEDIA_BYTES
        if raw_name == "database/eval.sqlite":
            dest = os.path.join(stage_real, "database", "eval.sqlite")
            max_file_bytes = MAX_DB_BYTES
        elif len(parts) >= 2 and parts[0] in ALLOWED_SUBS:
            dest = os.path.join(stage_real, *parts)
            max_file_bytes = MAX_IMPORT_BYTES if parts[0] == "imports" else MAX_MEDIA_BYTES
        elif len(parts) == 2 and parts[0] == "config" and parts[1] in ALLOWED_CFGS:
            dest = os.path.join(stage_real, "config", parts[1])
            max_file_bytes = 1 * 1024 * 1024
            restored_cfgs.append(parts[1])
        else:
            continue

        dest_real = os.path.realpath(os.path.dirname(dest))
        if not dest_real.startswith(stage_real + os.sep) and dest_real != stage_real:
            raise SystemExit(f"Archive rejetée (sortie de zone staging) : {raw_name}")

        os.makedirs(dest_real, exist_ok=True)
        written = 0
        with zf.open(info, "r") as src, open(dest, "wb") as out:
            while True:
                chunk = src.read(65536)
                if not chunk:
                    break
                written += len(chunk)
                total_bytes += len(chunk)
                if written > max_file_bytes:
                    raise SystemExit(f"Archive rejetée : fichier trop volumineux ({raw_name}).")
                if total_bytes > MAX_TOTAL_BYTES:
                    raise SystemExit("Archive rejetée : taille totale décompressée > 512 Mo.")
                out.write(chunk)
        if raw_name == "database/eval.sqlite":
            db_staged = dest

if not db_staged or not os.path.isfile(db_staged):
    raise SystemExit("Archive invalide : database/eval.sqlite manquant.")

if not isinstance(manifest, dict) or not manifest.get("db_sha256"):
    raise SystemExit("Archive invalide : manifest.json ou db_sha256 manquant.")

h = hashlib.sha256()
with open(db_staged, "rb") as f:
    for chunk in iter(lambda: f.read(65536), b""):
        h.update(chunk)
actual_sha = h.hexdigest().lower()
expected_sha = str(manifest["db_sha256"]).strip().lower()
if actual_sha != expected_sha:
    raise SystemExit(f"Empreinte SHA-256 invalide (attendu {expected_sha}, obtenu {actual_sha}).")

with open(db_staged, "rb") as f:
    if f.read(16) != b"SQLite format 3\x00":
        raise SystemExit("database/eval.sqlite n'a pas un en-tête SQLite valide.")

conn = sqlite3.connect(f"file:{db_staged}?mode=ro", uri=True)
try:
    integrity = conn.execute("PRAGMA integrity_check").fetchone()
    if not integrity or str(integrity[0]).strip().lower() != "ok":
        raise SystemExit(f"PRAGMA integrity_check échoué : {integrity}")
finally:
    conn.close()

print("[OK] Staging vérifié : SHA-256 OK, PRAGMA integrity_check OK,",
      total_bytes, "octets extraits, configs:", restored_cfgs or "aucune")
PY

if [[ "${ASSUME_YES}" -ne 1 ]]; then
  echo ""
  echo "ATTENTION : cette opération va REMPLACER la base SQLite et les médias de ${DATA_DIR}."
  echo "Une copie de sécurité sera enregistrée dans ${SAFETY_DIR}."
  read -r -p "Confirmer la restauration ? Tapez RESTAURER pour continuer : " CONFIRM
  if [[ "${CONFIRM}" != "RESTAURER" ]]; then
    echo "Restauration annulée."
    exit 1
  fi
fi

echo "[2/6] Arrêt temporaire du conteneur PHP..."
(cd "${ROOT_DIR}" && docker compose stop php)

echo "[3/6] Copie de sécurité de data/ vers ${SAFETY_DIR}..."
mkdir -p "${SAFETY_DIR}"
if [[ -d "${DATA_DIR}" ]]; then
  cp -a "${DATA_DIR}/." "${SAFETY_DIR}/"
fi

echo "[4/6] Remplacement atomique des données depuis la zone tampon..."
mkdir -p "${DATA_DIR}"
rm -f "${DATA_DIR}/eval.sqlite-wal" "${DATA_DIR}/eval.sqlite-shm"
cp -f "${STAGE_DIR}/database/eval.sqlite" "${DATA_DIR}/eval.sqlite.new"
mv -f "${DATA_DIR}/eval.sqlite.new" "${DATA_DIR}/eval.sqlite"

for sub in branding images files imports; do
  rm -rf "${DATA_DIR:?}/${sub}.new" "${DATA_DIR:?}/${sub}.old"
  if [[ -d "${STAGE_DIR}/${sub}" ]]; then
    cp -a "${STAGE_DIR}/${sub}" "${DATA_DIR}/${sub}.new"
  else
    mkdir -p "${DATA_DIR}/${sub}.new"
  fi
  if [[ -d "${DATA_DIR}/${sub}" ]]; then
    mv "${DATA_DIR}/${sub}" "${DATA_DIR}/${sub}.old"
  fi
  mv "${DATA_DIR}/${sub}.new" "${DATA_DIR}/${sub}"
  rm -rf "${DATA_DIR:?}/${sub}.old"
done

echo "[5/6] Restauration éventuelle des fichiers de configuration locale (chmod 600)..."
for cfg in config.local.yml docker-compose.override.yml .env; do
  if [[ -f "${STAGE_DIR}/config/${cfg}" ]]; then
    cp -f "${STAGE_DIR}/config/${cfg}" "${ROOT_DIR}/${cfg}"
    chmod 600 "${ROOT_DIR}/${cfg}"
    echo "[INFO] Fichier config restauré (600) : ${cfg}"
  fi
done

echo "[6/6] Redémarrage de la stack Docker (avec docker-compose.override.yml si présent)..."
(cd "${ROOT_DIR}" && docker compose up -d)

echo "[OK] Restauration terminée. Ancienne copie conservée dans ${SAFETY_DIR}."
