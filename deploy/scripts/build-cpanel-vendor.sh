#!/usr/bin/env bash
# ════════════════════════════════════════════════════════════════════════════
#  Rakit vendor/ produksi untuk hosting cPanel yang memblokir proc_open (composer tidak bisa jalan di sana),
#  lalu simpan di branch "cpanel-vendor" sebagai vendor-<hash composer.lock>.zip.
#  deploy/cpanel/update-from-github.sh mengunduhnya otomatis bila proc_open diblokir.
#
#  Jalankan di komputer pengembang SETIAP KALI composer.lock berubah (sesudah commit & push ke master):
#     bash deploy/scripts/build-cpanel-vendor.sh
#  Butuh: git, PHP 8.2+ (extension zip), composer.
# ════════════════════════════════════════════════════════════════════════════
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PHP="${MP_PHP:-php}"
COMPOSER="${MP_COMPOSER:-composer}"
BRANCH=cpanel-vendor
LOCK="$(git -C "$ROOT" rev-parse HEAD:composer.lock | cut -c1-12)"
WORK="$(mktemp -d)"
trap 'git -C "$ROOT" worktree remove --force "$WORK/branch" >/dev/null 2>&1 || true; rm -rf "$WORK"; git -C "$ROOT" worktree prune' EXIT

echo "▶ Merakit vendor untuk composer.lock $LOCK (dari HEAD, tanpa paket dev)"
mkdir -p "$WORK/src"
git -C "$ROOT" archive HEAD | tar -x -C "$WORK/src"
(cd "$WORK/src" && COMPOSER_MEMORY_LIMIT=-1 $COMPOSER install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts --quiet)
[ -f "$WORK/src/vendor/autoload.php" ] || { echo "vendor gagal dirakit"; exit 1; }

echo "▶ Membuat vendor-$LOCK.zip"
# ZipArchive PHP: nama berkas di dalam zip selalu memakai "/" (aman diekstrak di Linux), walau dirakit di Windows.
"$PHP" -r '
  [$src, $out] = [$argv[1], $argv[2]];
  $z = new ZipArchive; $z->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || exit(1);
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
  $n = 0;
  foreach ($it as $f) { $rel = str_replace("\\", "/", substr($f->getPathname(), strlen($src) + 1)); $z->addFile($f->getPathname(), $rel); $n++; }
  $z->close(); echo "  $n berkas\n";' "$WORK/src/vendor" "$WORK/vendor-$LOCK.zip"

echo "▶ Menyimpan ke branch $BRANCH"
git -C "$ROOT" fetch --quiet origin "$BRANCH" 2>/dev/null || true
if git -C "$ROOT" show-ref --verify --quiet "refs/remotes/origin/$BRANCH"; then
  git -C "$ROOT" worktree add --quiet -B "$BRANCH" "$WORK/branch" "origin/$BRANCH"
else
  git -C "$ROOT" worktree add --quiet --orphan -b "$BRANCH" "$WORK/branch"
fi
cd "$WORK/branch"
git rm --quiet -f --ignore-unmatch 'vendor-*.zip' >/dev/null   # simpan hanya versi terbaru agar unduhan & repo tetap kecil
cp "$WORK/vendor-$LOCK.zip" .
cat > README.md <<TXT
# cpanel-vendor

Berisi \`vendor/\` produksi MyPresence (tanpa paket dev) untuk hosting cPanel yang memblokir \`proc_open\`.
Nama berkas = 12 karakter awal hash git \`composer.lock\` di branch master.
Dibuat oleh \`deploy/scripts/build-cpanel-vendor.sh\`, dipakai oleh \`deploy/cpanel/update-from-github.sh\`. Jangan diubah manual.
TXT
git add -A
git commit --quiet -m "vendor untuk composer.lock $LOCK" || echo "  (tidak ada perubahan)"
git push --quiet origin "$BRANCH"
echo "✓ vendor-$LOCK.zip ada di branch $BRANCH"
