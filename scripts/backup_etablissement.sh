#!/usr/bin/env bash
set -euo pipefail

# Sauvegarde intégrale automatisable (cron) de l'établissement "site WEB d'éval".
# Usage :
#   bash scripts/backup_etablissement.sh [--with-config] [--encrypt] [--out-dir backups]

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT_DIR="${ROOT_DIR}/backups"
WITH_CONFIG=0
ENCRYPT=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --with-config)
      WITH_CONFIG=1
      shift
      ;;
    --encrypt)
      ENCRYPT=1
      shift
      ;;
    --out-dir)
      if [[ $# -lt 2 || -z "${2}" ]]; then
        echo "Erreur : l'option --out-dir requiert un chemin de dossier." >&2
        exit 1
      fi
      OUT_DIR="$2"
      shift 2
      ;;
    -h|--help)
      echo "Usage: bash scripts/backup_etablissement.sh [--with-config] [--encrypt] [--out-dir <dossier>]"
      echo "Avec --encrypt, le mot de passe est lu depuis BACKUP_PASSWORD ou demandé de façon interactive."
      exit 0
      ;;
    *)
      echo "Option inconnue : $1" >&2
      exit 1
      ;;
  esac
done

BACKUP_PASS=""
if [[ "${ENCRYPT}" -eq 1 ]]; then
  if [[ -n "${BACKUP_PASSWORD:-}" ]]; then
    BACKUP_PASS="${BACKUP_PASSWORD}"
  else
    read -rs -p "Mot de passe de chiffrement AES-256 (min. 8 car.) : " BACKUP_PASS
    echo ""
    read -rs -p "Confirmez le mot de passe : " BACKUP_PASS_CONFIRM
    echo ""
    if [[ "${BACKUP_PASS}" != "${BACKUP_PASS_CONFIRM}" ]]; then
      echo "Erreur : les deux mots de passe ne correspondent pas." >&2
      exit 1
    fi
  fi
  if [[ ${#BACKUP_PASS} -lt 8 || ${#BACKUP_PASS} -gt 128 ]]; then
    echo "Erreur : le mot de passe doit contenir entre 8 et 128 caractères." >&2
    exit 1
  fi
fi

mkdir -p "${OUT_DIR}"
TS="$(date +%Y%m%d_%H%M%S)"
if [[ "${ENCRYPT}" -eq 1 ]]; then
  ARCHIVE="${OUT_DIR}/sauvegarde_etablissement_${TS}_chiffree.zip"
else
  ARCHIVE="${OUT_DIR}/sauvegarde_etablissement_${TS}.zip"
fi
TMP_SQLITE="$(mktemp)"
TMP_RAW_ZIP=""
CONTAINER_SNAP="/tmp/cli_eval_snapshot_${TS}_$$.sqlite"
CONTAINER_RAW_ZIP="/tmp/cli_eval_raw_${TS}_$$.zip"
CONTAINER_ENC_ZIP="/tmp/cli_eval_enc_${TS}_$$.zip"

cleanup() {
  rm -f "${TMP_SQLITE}"
  if [[ -n "${TMP_RAW_ZIP}" ]]; then
    rm -f "${TMP_RAW_ZIP}"
  fi
  (cd "${ROOT_DIR}" && docker compose exec -T php rm -f "${CONTAINER_SNAP}" "${CONTAINER_RAW_ZIP}" "${CONTAINER_ENC_ZIP}" >/dev/null 2>&1) || true
}
trap cleanup EXIT

echo "[1/3] Snapshot cohérent SQLite (VACUUM INTO) + contrôle d'intégrité..."
(cd "${ROOT_DIR}" && docker compose exec -T php php -r '
  $snap = $argv[1];
  require "/var/www/html/src/bootstrap.php";
  require "/var/www/html/src/db.php";
  $pdo = getDb();
  @unlink($snap);
  $pdo->exec("VACUUM INTO " . $pdo->quote($snap));
  $check = new PDO("sqlite:" . $snap);
  $check->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $integrity = (string) $check->query("PRAGMA integrity_check")->fetchColumn();
  if (strtolower(trim($integrity)) !== "ok") {
      fwrite(STDERR, "PRAGMA integrity_check échoué : " . $integrity . PHP_EOL);
      exit(1);
  }
' "${CONTAINER_SNAP}")

CID="$(cd "${ROOT_DIR}" && docker compose ps -q php)"
if [[ -z "${CID}" ]]; then
  echo "Erreur : le conteneur PHP ne semble pas démarré." >&2
  exit 1
fi
docker cp "${CID}:${CONTAINER_SNAP}" "${TMP_SQLITE}"

if [[ ! -s "${TMP_SQLITE}" ]]; then
  echo "Erreur : snapshot SQLite vide." >&2
  exit 1
fi

# Restriction immédiate des permissions avant écriture si des secrets serveur ou chiffrement sont inclus
if [[ "${WITH_CONFIG}" -eq 1 || "${ENCRYPT}" -eq 1 ]]; then
  umask 077
fi

TARGET_ZIP="${ARCHIVE}"
if [[ "${ENCRYPT}" -eq 1 ]]; then
  TMP_RAW_ZIP="$(mktemp)"
  TARGET_ZIP="${TMP_RAW_ZIP}"
fi

echo "[2/3] Création de l'archive ${ARCHIVE}..."
python3 - "${ROOT_DIR}" "${TMP_SQLITE}" "${TARGET_ZIP}" "${WITH_CONFIG}" "${ENCRYPT}" <<'PY'
import hashlib, json, os, sys, zipfile
from datetime import datetime, timezone

root_dir, snap_path, archive_path, with_cfg, is_enc = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4] == "1", sys.argv[5] == "1"
data_dir = os.path.join(root_dir, "data")

with open(snap_path, "rb") as f:
    header = f.read(16)
if header != b"SQLite format 3\x00":
    raise SystemExit("Erreur : le fichier snapshot n'est pas une base SQLite valide.")

def sha256_file(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()

created_at = datetime.now(timezone.utc).astimezone().isoformat(timespec="seconds")

with zipfile.ZipFile(archive_path, "w", compression=zipfile.ZIP_DEFLATED) as zf:
    zf.write(snap_path, "database/eval.sqlite")
    counts = {}
    for sub in ("branding", "images", "files", "imports"):
        src = os.path.join(data_dir, sub)
        c = 0
        if os.path.isdir(src):
            for r, _, fns in os.walk(src):
                for fn in sorted(fns):
                    if fn.startswith("."):
                        continue
                    fp = os.path.join(r, fn)
                    if os.path.islink(fp):
                        continue
                    rel = os.path.relpath(fp, src).replace("\\", "/")
                    zf.write(fp, f"{sub}/{rel}")
                    c += 1
        counts[sub] = c
    cfg_included = []
    if with_cfg:
        for cfg in ("config.local.yml", "docker-compose.override.yml", ".env"):
            fp = os.path.join(root_dir, cfg)
            if os.path.isfile(fp) and not os.path.islink(fp):
                zf.write(fp, f"config/{cfg}")
                cfg_included.append(cfg)
    db_sha = sha256_file(snap_path)
    manifest = {
        "app": "site WEB d'éval",
        "format": "establishment-backup-v1",
        "created_at": created_at,
        "db_sha256": db_sha,
        "includes_server_secrets": bool(cfg_included),
        "encrypted": bool(is_enc),
        "encryption_method": "AES-256" if is_enc else None,
        "config_files": cfg_included,
        "archive_entries": counts,
    }
    zf.writestr("manifest.json", json.dumps(manifest, ensure_ascii=False, indent=2))
    restaur_txt = (
        "SAUVEGARDE INTEGRALE - site WEB d'eval\n"
        f"Date : {created_at}\n"
        f"Empreinte SHA-256 SQLite : {db_sha}\n"
        f"Secrets serveur inclus : {'OUI' if cfg_included else 'NON'}\n\n"
        "Contenu de l'archive :\n"
        "- database/eval.sqlite : snapshot coherent SQLite (VACUUM INTO)\n"
        "- branding/            : logo d'etablissement personnalise\n"
        "- images/              : images des bibliotheques et sessions\n"
        "- files/               : pieces jointes telechargeables\n"
        "- imports/             : archives sources d'import conservees\n"
        "- manifest.json        : metadonnees et empreinte SHA-256 de verification\n"
        + ("- config/              : fichiers de configuration locale\n" if cfg_included else "")
        + "\nRESTAURATION CLI (recommandee) :\n"
        "  bash scripts/restore_backup.sh <archive.zip> [--yes]\n"
        "\nRESTAURATION WEB :\n"
        "  Admin -> Sauvegarde integrale -> Restaurer depuis une sauvegarde\n"
    )
    zf.writestr("RESTAURATION.txt", restaur_txt)
print("[OK]", archive_path, f"({os.path.getsize(archive_path)} bytes, secrets={bool(cfg_included)})")
PY

if [[ "${ENCRYPT}" -eq 1 ]]; then
  echo "[2b/3] Chiffrement AES-256 de l'archive via ZipArchive..."
  docker cp "${TMP_RAW_ZIP}" "${CID}:${CONTAINER_RAW_ZIP}"
  (cd "${ROOT_DIR}" && printf '%s' "${BACKUP_PASS}" | docker compose exec -T php php -r '
    $inPath = $argv[1];
    $outPath = $argv[2];
    $pwd = stream_get_contents(STDIN);
    if (!is_string($pwd) || strlen($pwd) < 8) {
        fwrite(STDERR, "Mot de passe invalide." . PHP_EOL);
        exit(1);
    }
    if (!defined("ZipArchive::EM_AES_256") || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
        fwrite(STDERR, "AES-256 non supporté par ZipArchive." . PHP_EOL);
        exit(1);
    }
    $inZip = new ZipArchive();
    if ($inZip->open($inPath) !== true) {
        fwrite(STDERR, "Impossible d\x27ouvrir le ZIP source." . PHP_EOL);
        exit(1);
    }
    $outZip = new ZipArchive();
    if ($outZip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        $inZip->close();
        fwrite(STDERR, "Impossible de créer le ZIP chiffré." . PHP_EOL);
        exit(1);
    }
    for ($i = 0; $i < $inZip->numFiles; $i++) {
        $name = $inZip->getNameIndex($i);
        $data = $inZip->getFromIndex($i);
        if ($name === false || $data === false) {
            continue;
        }
        $outZip->addFromString($name, $data);
        if (!$outZip->setEncryptionName($name, ZipArchive::EM_AES_256, $pwd)) {
            $inZip->close();
            $outZip->close();
            fwrite(STDERR, "Échec du chiffrement AES-256 sur " . $name . PHP_EOL);
            exit(1);
        }
    }
    $inZip->close();
    $outZip->close();
    @chmod($outPath, 0600);
  ' "${CONTAINER_RAW_ZIP}" "${CONTAINER_ENC_ZIP}")
  docker cp "${CID}:${CONTAINER_ENC_ZIP}" "${ARCHIVE}"
  chmod 600 "${ARCHIVE}"
elif [[ "${WITH_CONFIG}" -eq 1 ]]; then
  chmod 600 "${ARCHIVE}"
fi

echo "[3/3] Sauvegarde terminée : ${ARCHIVE}"
