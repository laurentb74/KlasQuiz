#!/usr/bin/env python3
"""Valide un fichier questions.json V2 et construit un pack .zip importable dans web-evaluation."""

import argparse
import json
import math
import os
import re
import sys
import zipfile
from collections import Counter

ALLOWED_TYPES = {
    "single", "multiple", "text", "boolean", "numeric",
    "ordering", "matching", "fill_blanks", "open", "hotspot",
}
ALLOWED_SCORING_MODES = {
    "multiple": {"all_or_nothing", "partial", "negative"},
    "ordering": {"all_or_nothing", "partial"},
    "matching": {"all_or_nothing", "partial", "negative"},
    "fill_blanks": {"all_or_nothing", "partial", "negative"},
}
ALLOWED_IMG_EXT = {".jpg", ".jpeg", ".png", ".gif", ".webp"}
ALLOWED_FILE_EXT = {
    ".pdf", ".xlsx", ".xls", ".xlsm", ".ods", ".csv",
    ".docx", ".doc", ".odt", ".pptx", ".ppt", ".odp",
    ".txt", ".rtf", ".md", ".json", ".xml", ".yaml", ".yml", ".sql",
    ".zip", ".svg", ".dxf", ".dwg", ".step", ".stp", ".stl", ".pkt", ".drawio",
    ".py", ".c", ".cpp", ".h", ".java",
    ".mp3", ".wav", ".mp4",
    ".jpg", ".jpeg", ".png", ".gif", ".webp",
}
MAX_ZIP_FILES = 150
MAX_TOTAL_BYTES = 32 * 1024 * 1024
MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024

BASE_SECONDS_BY_TYPE = {
    "boolean": 30,
    "single": 45,
    "text": 50,
    "numeric": 55,
    "multiple": 65,
    "fill_blanks": 65,
    "hotspot": 60,
    "ordering": 90,
    "matching": 90,
    "open": 210,
}

BLANK_TOKEN_RE = re.compile(r"\{\{\s*blank\s*\}\}|\[\[[^\]]+\]\]|_{3,}", re.IGNORECASE)


def parse_number(val):
    if isinstance(val, bool) or val is None:
        return None
    if isinstance(val, (int, float)):
        return float(val) if math.isfinite(val) else None
    try:
        cleaned = str(val).replace("\u00a0", "").replace("\u202f", "").replace(" ", "").replace(",", ".")
        num = float(cleaned)
        return num if math.isfinite(num) else None
    except ValueError:
        return None


def validate_hotspot_zone(zone, ctx):
    errs = []
    if not isinstance(zone, dict):
        return [f"{ctx} : objet zone attendu."]
    shape = str(zone.get("shape", "circle")).lower()
    if shape == "polygon":
        pts_list = zone.get("points")
        if not isinstance(pts_list, list) or len(pts_list) < 3:
            errs.append(f"{ctx} (polygon) : minimum 3 points requis.")
        elif len(pts_list) > 100:
            errs.append(f"{ctx} (polygon) : maximum 100 points.")
        else:
            for p_idx, pt in enumerate(pts_list, start=1):
                if not isinstance(pt, dict) or "x" not in pt or "y" not in pt:
                    errs.append(f"{ctx} (polygon point #{p_idx}) : 'x' et 'y' requis.")
                    continue
                px = parse_number(pt["x"])
                py = parse_number(pt["y"])
                if px is None or py is None or not (0 <= px <= 100) or not (0 <= py <= 100):
                    errs.append(f"{ctx} (polygon point #{p_idx}) : coordonnées x/y hors [0, 100].")
    elif shape == "rect":
        vals = {}
        for k in ("x", "y", "width", "height"):
            if k not in zone:
                errs.append(f"{ctx} (rect) : champ '{k}' manquant.")
            else:
                v = parse_number(zone[k])
                if v is None:
                    errs.append(f"{ctx} (rect) : champ '{k}' numérique attendu.")
                vals[k] = v
        if "x" in vals and vals["x"] is not None and not (0 <= vals["x"] <= 100):
            errs.append(f"{ctx} (rect) : 'x' doit être dans [0, 100].")
        if "y" in vals and vals["y"] is not None and not (0 <= vals["y"] <= 100):
            errs.append(f"{ctx} (rect) : 'y' doit être dans [0, 100].")
        if "width" in vals and vals["width"] is not None and not (0 < vals["width"] <= 100):
            errs.append(f"{ctx} (rect) : 'width' doit être dans ]0, 100].")
        if "height" in vals and vals["height"] is not None and not (0 < vals["height"] <= 100):
            errs.append(f"{ctx} (rect) : 'height' doit être dans ]0, 100].")
    elif shape == "circle":
        vals = {}
        for k in ("x", "y", "radius"):
            if k not in zone:
                errs.append(f"{ctx} (circle) : champ '{k}' manquant.")
            else:
                v = parse_number(zone[k])
                if v is None:
                    errs.append(f"{ctx} (circle) : champ '{k}' numérique attendu.")
                vals[k] = v
        if "x" in vals and vals["x"] is not None and not (0 <= vals["x"] <= 100):
            errs.append(f"{ctx} (circle) : 'x' doit être dans [0, 100].")
        if "y" in vals and vals["y"] is not None and not (0 <= vals["y"] <= 100):
            errs.append(f"{ctx} (circle) : 'y' doit être dans [0, 100].")
        if "radius" in vals and vals["radius"] is not None and not (0 < vals["radius"] <= 100):
            errs.append(f"{ctx} (circle) : 'radius' doit être dans ]0, 100].")
    else:
        errs.append(f"{ctx} : forme '{shape}' invalide (circle|rect|polygon).")
    return errs


def recommend_global_seconds(questions):
    raw = sum(BASE_SECONDS_BY_TYPE.get(q.get("type", ""), 60) for q in questions)
    with_margin = raw * 1.18
    if with_margin <= 600:
        return int(math.ceil(with_margin / 60.0) * 60)
    return int(math.ceil(with_margin / 300.0) * 300)


def validate_package(data, images_dir, files_dir=None):
    errors = []
    warnings = []

    if isinstance(data, list):
        questions = data
        global_time = None
    elif isinstance(data, dict) and isinstance(data.get("questions"), list):
        questions = data["questions"]
        global_time = data.get("time_limit", data.get("global_time_limit_sec"))
        if "pass_threshold_pct" in data and data["pass_threshold_pct"] is not None:
            pct = parse_number(data["pass_threshold_pct"])
            if pct is None or not (0 <= pct <= 100):
                errors.append("Racine : 'pass_threshold_pct' doit être un nombre entre 0 et 100.")
    else:
        return ["Le JSON doit être un objet avec la clé 'questions' (liste)."], [], [], None, {}, {}

    if not questions:
        errors.append("La liste 'questions' est vide.")
        return errors, warnings, [], global_time, {}, {}

    if global_time is None or (isinstance(global_time, (int, float)) and global_time <= 0):
        rec = recommend_global_seconds(questions)
        warnings.append(
            f"Aucune durée globale ('time_limit') définie à la racine. Proposition réaliste : {rec} s ({rec // 60} min)."
        )

    referenced_images = {}
    referenced_images_lower = {}
    referenced_files = {}
    referenced_files_lower = {}
    for idx, q in enumerate(questions, start=1):
        ctx = f"Q{idx}"
        if not isinstance(q, dict):
            errors.append(f"{ctx} : objet JSON attendu.")
            continue

        qtype = str(q.get("type", "")).strip().lower()
        if qtype not in ALLOWED_TYPES:
            errors.append(f"{ctx} : type '{qtype}' non supporté.")
            continue

        prompt = str(q.get("question", q.get("prompt", ""))).strip()
        if not prompt:
            errors.append(f"{ctx} : énoncé vide.")

        pts = q.get("points", 1)
        pts_val = parse_number(pts)
        if pts_val is None or pts_val <= 0 or pts_val > 1000:
            errors.append(f"{ctx} : points ({pts}) hors plage [0.01, 1000].")

        if q.get("time_limit") or q.get("time_limit_sec"):
            warnings.append(
                f"{ctx} : contient un chrono individuel ('time_limit'). Il est conseillé d'utiliser uniquement la durée globale."
            )

        img = q.get("image")
        if qtype == "hotspot" and (not img or not str(img).strip()):
            errors.append(f"{ctx} (hotspot) : champ 'image' obligatoire.")

        if img and str(img).strip():
            base = os.path.basename(str(img).strip().replace("\\", "/"))
            ext = os.path.splitext(base)[1].lower()
            if ext not in ALLOWED_IMG_EXT:
                errors.append(f"{ctx} : format d'image '{base}' non supporté.")
            elif not images_dir:
                errors.append(f"{ctx} : image '{base}' référencée mais aucun --images-dir fourni.")
            else:
                low = base.lower()
                if low in referenced_images_lower and referenced_images_lower[low] != base:
                    errors.append(f"{ctx} : collision de nom d'image insensible à la casse ('{referenced_images_lower[low]}' vs '{base}').")
                candidate = os.path.join(images_dir, base)
                if not os.path.isfile(candidate):
                    errors.append(f"{ctx} : image introuvable -> {candidate}")
                else:
                    referenced_images[base] = candidate
                    referenced_images_lower[low] = base

        att = q.get("attachment") or q.get("attachment_filename")
        if att and str(att).strip():
            base = os.path.basename(str(att).strip().replace("\\", "/"))
            ext = os.path.splitext(base)[1].lower()
            if ext not in ALLOWED_FILE_EXT:
                errors.append(f"{ctx} : format de fichier joint '{base}' non autorisé.")
            elif not files_dir:
                errors.append(f"{ctx} : fichier joint '{base}' référencé mais aucun --files-dir fourni.")
            else:
                low = base.lower()
                if low in referenced_files_lower and referenced_files_lower[low] != base:
                    errors.append(f"{ctx} : collision de nom de fichier joint insensible à la casse ('{referenced_files_lower[low]}' vs '{base}').")
                candidate = os.path.join(files_dir, base)
                if not os.path.isfile(candidate):
                    errors.append(f"{ctx} : fichier joint introuvable -> {candidate}")
                elif os.path.getsize(candidate) > MAX_ATTACHMENT_BYTES:
                    errors.append(f"{ctx} : fichier joint '{base}' dépasse 10 Mo.")
                else:
                    referenced_files[base] = candidate
                    referenced_files_lower[low] = base

        correct = q.get("correct")
        options = q.get("options")
        config = q.get("config") if isinstance(q.get("config"), dict) else {}

        if qtype in ALLOWED_SCORING_MODES and "scoring_mode" in config:
            sm = str(config["scoring_mode"]).strip().lower()
            if sm not in ALLOWED_SCORING_MODES[qtype]:
                errors.append(f"{ctx} ({qtype}) : scoring_mode '{sm}' invalide ({sorted(ALLOWED_SCORING_MODES[qtype])}).")

        if qtype in ("single", "multiple"):
            n_opts = len(options) if isinstance(options, list) else 0
            if not isinstance(options, list) or n_opts < 2:
                errors.append(f"{ctx} ({qtype}) : au moins 2 options requises.")
            if qtype == "single":
                if isinstance(correct, int) and not isinstance(correct, bool):
                    if n_opts >= 2 and not (1 <= correct <= n_opts):
                        errors.append(f"{ctx} (single) : index correct {correct} hors [1, {n_opts}].")
                elif isinstance(correct, list) and len(correct) == 1 and isinstance(correct[0], int) and not isinstance(correct[0], bool):
                    if n_opts >= 2 and not (1 <= correct[0] <= n_opts):
                        errors.append(f"{ctx} (single) : index correct {correct[0]} hors [1, {n_opts}].")
                else:
                    errors.append(f"{ctx} (single) : 'correct' doit être un entier 1-based.")
            else:
                if not isinstance(correct, list) or len(correct) == 0:
                    errors.append(f"{ctx} (multiple) : 'correct' doit être une liste d'indices 1-based.")
                else:
                    for c_item in correct:
                        if not isinstance(c_item, int) or isinstance(c_item, bool):
                            errors.append(f"{ctx} (multiple) : indice '{c_item}' entier 1-based attendu.")
                        elif n_opts >= 2 and not (1 <= c_item <= n_opts):
                            errors.append(f"{ctx} (multiple) : indice {c_item} hors [1, {n_opts}].")
        elif qtype == "text":
            if not correct or (isinstance(correct, list) and not any(str(x).strip() for x in correct)):
                errors.append(f"{ctx} (text) : au moins une réponse attendue requise.")
        elif qtype == "boolean":
            if correct not in (1, 2, [1], [2], "vrai", "faux", "true", "false", True, False):
                errors.append(f"{ctx} (boolean) : 'correct' doit valoir 1 (Vrai) ou 2 (Faux).")
        elif qtype == "numeric":
            if not isinstance(correct, dict) or ("value" not in correct and "min" not in correct and "max" not in correct):
                errors.append(f"{ctx} (numeric) : 'correct' doit contenir 'value' ou 'min'/'max'.")
            elif "min" in correct and "max" in correct and correct["min"] is not None and correct["max"] is not None:
                min_v, max_v = parse_number(correct["min"]), parse_number(correct["max"])
                if min_v is not None and max_v is not None and min_v > max_v:
                    errors.append(f"{ctx} (numeric) : 'min' ne peut pas être supérieur à 'max'.")
        elif qtype == "ordering":
            if not isinstance(options, list) or len(options) < 2:
                errors.append(f"{ctx} (ordering) : au moins 2 éléments requis.")
            elif isinstance(correct, list) and len(correct) > 0:
                expected_perm = list(range(1, len(options) + 1))
                if not all(isinstance(x, int) and not isinstance(x, bool) for x in correct) or sorted(correct) != expected_perm:
                    errors.append(f"{ctx} (ordering) : 'correct' doit être une permutation valide de 1..{len(options)}.")
        elif qtype == "matching":
            if not isinstance(options, dict) or not isinstance(options.get("left"), list) or not isinstance(options.get("right"), list):
                errors.append(f"{ctx} (matching) : 'options' doit contenir 'left' et 'right'.")
            elif len(options["left"]) < 2 or len(options["right"]) < 2:
                errors.append(f"{ctx} (matching) : au moins 2 éléments dans 'left' et 'right'.")
            if not isinstance(correct, dict) or len(correct) == 0:
                errors.append(f"{ctx} (matching) : 'correct' doit être un objet de correspondances.")
            elif isinstance(options, dict) and isinstance(options.get("left"), list) and isinstance(options.get("right"), list):
                n_left, n_right = len(options["left"]), len(options["right"])
                for lk, rv in correct.items():
                    try:
                        li, ri = int(lk), int(rv)
                    except (TypeError, ValueError):
                        errors.append(f"{ctx} (matching) : paire invalide {lk!r} -> {rv!r}.")
                        continue
                    if not (1 <= li <= n_left) or not (1 <= ri <= n_right):
                        errors.append(f"{ctx} (matching) : paire {li} -> {ri} hors bornes (1..{n_left} / 1..{n_right}).")
        elif qtype == "fill_blanks":
            if not isinstance(correct, list) or len(correct) == 0:
                errors.append(f"{ctx} (fill_blanks) : 'correct' doit être une liste de variantes par trou.")
            else:
                blank_count = len(BLANK_TOKEN_RE.findall(prompt))
                if blank_count > 0 and blank_count != len(correct):
                    errors.append(f"{ctx} (fill_blanks) : {blank_count} trou(s) détecté(s) dans l'énoncé mais {len(correct)} entrée(s) dans 'correct'.")
        elif qtype == "open":
            if "max_chars" in config:
                mc = parse_number(config["max_chars"])
                if mc is None or not (100 <= mc <= 20000):
                    errors.append(f"{ctx} (open) : 'config.max_chars' doit être compris entre 100 et 20000.")
            if isinstance(correct, dict) and correct.get("rubric") and config.get("rubric") and str(correct["rubric"]).strip() != str(config["rubric"]).strip():
                warnings.append(f"{ctx} (open) : 'correct.rubric' et 'config.rubric' diffèrent ; alignez-les (normalize.php privilégie correct.rubric).")
        elif qtype == "hotspot":
            if not isinstance(correct, dict):
                errors.append(f"{ctx} (hotspot) : 'correct' doit être un objet zone ou {{'zones': [...]}}.")
            elif "zones" in correct:
                zones_list = correct.get("zones")
                if not isinstance(zones_list, list) or len(zones_list) < 1:
                    errors.append(f"{ctx} (hotspot) : 'zones' doit contenir au moins 1 zone.")
                elif len(zones_list) > 20:
                    errors.append(f"{ctx} (hotspot) : maximum 20 zones autorisées.")
                else:
                    for z_idx, z_item in enumerate(zones_list, start=1):
                        errors.extend(validate_hotspot_zone(z_item, f"{ctx} (hotspot zone #{z_idx})"))
            else:
                errors.extend(validate_hotspot_zone(correct, f"{ctx} (hotspot)"))

    return errors, warnings, questions, global_time, referenced_images, referenced_files


def main():
    parser = argparse.ArgumentParser(description="Valide et construit un ZIP web-evaluation V2.")
    parser.add_argument("--json", required=True, help="Chemin vers questions.json")
    parser.add_argument("--images-dir", default="", help="Dossier contenant les images référencées")
    parser.add_argument("--files-dir", default="", help="Dossier contenant les fichiers joints à télécharger")
    parser.add_argument("--output", required=True, help="Chemin du fichier .zip à créer")
    parser.add_argument("--dry-run", action="store_true", help="Valide uniquement sans écrire le ZIP")
    args = parser.parse_args()

    try:
        with open(args.json, "r", encoding="utf-8") as f:
            data = json.load(f)
    except Exception as exc:
        print(f"[ERREUR] Impossible de lire {args.json} : {exc}", file=sys.stderr)
        sys.exit(1)

    errors, warnings, questions, global_time, images, attachments = validate_package(
        data, args.images_dir or None, args.files_dir or None
    )

    for w in warnings:
        print(f"[AVERTISSEMENT] {w}")
    if errors:
        for e in errors:
            print(f"[ERREUR] {e}", file=sys.stderr)
        sys.exit(1)

    if len(images) + len(attachments) + 1 > MAX_ZIP_FILES:
        print(f"[ERREUR] Trop de fichiers dans le ZIP (max {MAX_ZIP_FILES}).", file=sys.stderr)
        sys.exit(1)

    json_bytes = json.dumps(data, ensure_ascii=False, indent=2).encode("utf-8")
    total_bytes = (
        len(json_bytes)
        + sum(os.path.getsize(p) for p in images.values())
        + sum(os.path.getsize(p) for p in attachments.values())
    )
    if total_bytes > MAX_TOTAL_BYTES:
        print("[ERREUR] Taille décompressée > 32 Mo.", file=sys.stderr)
        sys.exit(1)

    total_pts = sum(parse_number(q.get("points", 1)) or 0.0 for q in questions)
    rec_sec = recommend_global_seconds(questions)
    type_counts = Counter(str(q.get("type", "")).lower() for q in questions)

    print(
        f"[OK] Validation réussie : {len(questions)} question(s), {total_pts:g} pt(s), "
        f"{len(images)} image(s), {len(attachments)} fichier(s) joint(s)"
    )
    print("  Types : " + ", ".join(f"{k}={v}" for k, v in sorted(type_counts.items())))
    if global_time:
        print(f"  Durée globale configurée : {int(global_time)} s ({int(global_time) // 60} min)")
    print(f"  Durée globale recommandée : {rec_sec} s ({rec_sec // 60} min)")

    if args.dry_run:
        return

    out_dir = os.path.dirname(os.path.abspath(args.output))
    if out_dir and not os.path.isdir(out_dir):
        os.makedirs(out_dir, exist_ok=True)

    with zipfile.ZipFile(args.output, "w", compression=zipfile.ZIP_DEFLATED) as zf:
        zf.writestr("questions.json", json_bytes)
        for name, full_path in sorted(images.items()):
            zf.write(full_path, arcname=name)
        for name, full_path in sorted(attachments.items()):
            zf.write(full_path, arcname=f"files/{name}")

    print(f"[OK] ZIP créé : {args.output} ({os.path.getsize(args.output)} octets)")


if __name__ == "__main__":
    main()
