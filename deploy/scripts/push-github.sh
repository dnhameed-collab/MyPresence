#!/usr/bin/env bash
# ════════════════════════════════════════════════════════════════════════════
#  MyPresence — kirim perubahan dari komputer pengembang ke GitHub (langkah 1 dari 2).
#
#     bash deploy/scripts/push-github.sh "pesan perubahan"          # tes → commit → push
#     bash deploy/scripts/push-github.sh "pesan" --skip-tests       # tanpa menjalankan tes
#
#  Langkah 2, di server (cPanel → Terminal):
#     bash ~/mypresence/deploy/cpanel/update-from-github.sh
#
#  Bila composer.lock berubah, vendor untuk hosting yang memblokir proc_open ikut dirakit ulang
#  (branch cpanel-vendor) lewat deploy/scripts/build-cpanel-vendor.sh.
#  Butuh: git, PHP 8.2+, composer. Jalankan dari Git Bash di Windows atau terminal biasa di Linux/macOS.
# ════════════════════════════════════════════════════════════════════════════
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
REPO="${MP_REPO:-https://github.com/dnhameed-collab/MyPresence.git}"
BRANCH="${MP_BRANCH:-master}"
PHP="${MP_PHP:-php}"

MSG=""; SKIP_TESTS=0
for a in "$@"; do
  case "$a" in
    --skip-tests) SKIP_TESTS=1 ;;
    *) MSG="$a" ;;
  esac
done

say()  { printf '\n\033[1;34m▶ %s\033[0m\n' "$*"; }
ok()   { printf '  \033[32m✓\033[0m %s\n' "$*"; }
fail() { printf '\n\033[1;31m✗ %s\033[0m\n' "$*"; exit 1; }

[ -d .git ] || { git init -q -b "$BRANCH"; ok "repo git dibuat"; }
if [ "$(git remote get-url origin 2>/dev/null || true)" != "$REPO" ]; then
  git remote set-url origin "$REPO" 2>/dev/null || git remote add origin "$REPO"
  ok "origin → $REPO"
fi

# ── Pengaman: rahasia & data sekolah tidak boleh ikut ──────────────────────
say "Memeriksa berkas yang akan dikirim"
git add -A
BAD="$(git diff --cached --name-only | grep -E '(^|/)\.env($|\.)|^storage/app/.+[^/]$|\.sql(\.gz)?$|\.(pem|key|p12|pfx)$' | grep -vE '(\.gitignore|\.env\.example)$' || true)"
if [ -n "$BAD" ]; then
  git reset -q
  fail "Berkas sensitif ikut ter-stage (dibatalkan):
$BAD
Tambahkan ke .gitignore lalu jalankan lagi."
fi
ok "tidak ada .env, dump database, kunci, atau berkas sekolah"

# ── Tes ───────────────────────────────────────────────────────────────────
if [ "$SKIP_TESTS" = 0 ] && [ -f vendor/autoload.php ]; then
  say "Menjalankan tes (lewati dengan --skip-tests)"
  "$PHP" artisan test --compact || fail "Tes gagal — perbaiki dulu sebelum dikirim."
  ok "tes lulus"
fi

# ── Commit & push ─────────────────────────────────────────────────────────
OLD_LOCK="$(git rev-parse -q --verify "origin/$BRANCH:composer.lock" 2>/dev/null || true)"
if git diff --cached --quiet; then
  ok "tidak ada perubahan baru untuk di-commit"
else
  say "Commit"
  git commit -q -m "${MSG:-Pembaruan MyPresence $(date +%Y-%m-%d\ %H:%M)}"
  ok "$(git log -1 --format='%h · %s')"
fi

say "Push ke $REPO ($BRANCH)"
git push -u origin "$BRANCH" || fail "Push ditolak. Pastikan akun GitHub di komputer ini punya akses tulis ke repo, atau tarik dulu perubahan dari GitHub."
ok "terkirim"

# ── Vendor untuk hosting tanpa proc_open ──────────────────────────────────
NEW_LOCK="$(git rev-parse HEAD:composer.lock)"
HAS_VENDOR_BRANCH="$(git ls-remote --heads origin cpanel-vendor 2>/dev/null | wc -l | tr -d ' ')"
if [ "$OLD_LOCK" != "$NEW_LOCK" ] || [ "$HAS_VENDOR_BRANCH" = 0 ]; then
  say "composer.lock berubah / branch cpanel-vendor belum ada → merakit vendor hosting"
  bash deploy/scripts/build-cpanel-vendor.sh
else
  ok "composer.lock tidak berubah → vendor hosting tetap"
fi

cat <<TXT

Selesai. Langkah berikutnya di server (cPanel → Terminal):
  bash ~/mypresence/deploy/cpanel/update-from-github.sh

Pemasangan pertama di server baru:
  curl -fsSL https://raw.githubusercontent.com/dnhameed-collab/MyPresence/$BRANCH/deploy/cpanel/update-from-github.sh -o ~/mp-update.sh
  bash ~/mp-update.sh domain-anda.com
TXT
