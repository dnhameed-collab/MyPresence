#!/usr/bin/env bash
# ════════════════════════════════════════════════════════════════════════════
#  MyPresence — pasang / perbarui dari GitHub di shared hosting cPanel (lewat Terminal cPanel)
#
#  Pemasangan pertama (sekali):
#     curl -fsSL https://raw.githubusercontent.com/dnhameed-collab/MyPresence/master/deploy/cpanel/update-from-github.sh -o ~/mp-update.sh
#     bash ~/mp-update.sh parama.sbs
#
#  Perbarui ke versi terbaru di GitHub (setiap ada perubahan):
#     bash ~/mypresence/deploy/cpanel/update-from-github.sh
#
#  Struktur:  ~/mypresence   ← kode + .env + data (tidak bisa diakses dari internet)
#             ~/public_html  ← index.php + css/js/gambar (salinan folder public/)
#  .env dan storage/ (data sekolah, backup, log) TIDAK pernah ditimpa.
# ════════════════════════════════════════════════════════════════════════════
set -euo pipefail

REPO="${MP_REPO:-https://github.com/dnhameed-collab/MyPresence.git}"
BRANCH="${MP_BRANCH:-master}"
APP="${MP_APP_DIR:-$HOME/mypresence}"
WEB="${MP_WEB_DIR:-$HOME/public_html}"
DOMAIN="${1:-}"
STAMP="$(date +%Y%m%d-%H%M%S)"
CPUSER="${USER:-$(whoami)}"

# Skrip ini ikut diperbarui oleh git pull di bawah. Bash membaca skrip sedikit demi sedikit, jadi bila dijalankan dari
# dalam folder aplikasi, jalankan salinannya agar berkas yang sedang dibaca tidak tertimpa di tengah jalan.
if [ -z "${MP_REEXEC:-}" ]; then
  SELF="$(readlink -f "$0" 2>/dev/null || echo "$0")"
  case "$SELF" in
    "$(readlink -f "$APP" 2>/dev/null || echo "$APP")"/*)
      COPY="$(mktemp "${TMPDIR:-/tmp}/mp-update.XXXXXX")"; cp "$SELF" "$COPY"
      MP_REEXEC="$COPY" exec bash "$COPY" "$@" ;;
  esac
elif [ -f "$MP_REEXEC" ]; then
  trap 'rm -f "$MP_REEXEC"' EXIT
fi

say()  { printf '\n\033[1;34m▶ %s\033[0m\n' "$*"; }
ok()   { printf '  \033[32m✓\033[0m %s\n' "$*"; }
warn() { printf '  \033[33m!\033[0m %s\n' "$*"; }
fail() { printf '\n\033[1;31m✗ %s\033[0m\n' "$*"; exit 1; }

# ── PHP 8.2+ ──────────────────────────────────────────────────────────────
say "Memeriksa PHP"
PHP="${MP_PHP:-}"
if [ -z "$PHP" ]; then
  for c in php /usr/local/bin/ea-php83 /opt/cpanel/ea-php83/root/usr/bin/php /opt/alt/php83/usr/bin/php /usr/local/bin/ea-php82 /opt/cpanel/ea-php82/root/usr/bin/php /opt/alt/php82/usr/bin/php /usr/local/bin/php; do
    if command -v "$c" >/dev/null 2>&1 && "$c" -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' 2>/dev/null; then PHP="$(command -v "$c")"; break; fi
  done
fi
[ -n "$PHP" ] || fail "PHP 8.2+ tidak ditemukan. Pilih PHP 8.3 di cPanel → Select PHP Version / MultiPHP Manager, lalu jalankan ulang."
ok "$("$PHP" -r 'echo "PHP ", PHP_VERSION;') ($PHP)"
for ext in pdo_mysql mbstring intl zip gd fileinfo curl openssl xml dom tokenizer ctype; do
  "$PHP" -m 2>/dev/null | grep -qix "$ext" || warn "extension PHP '$ext' belum aktif (cPanel → Select PHP Version → Extensions)"
done
command -v git >/dev/null 2>&1 || fail "git tidak tersedia di hosting ini. Minta support hosting mengaktifkannya, atau pakai paket zip (deploy/cpanel/PANDUAN-CPANEL.md)."

# ── Kode dari GitHub ──────────────────────────────────────────────────────
FIRST=0
if [ -d "$APP/.git" ]; then
  say "Menarik perubahan terbaru dari GitHub"
  if [ -f "$APP/vendor/autoload.php" ] && [ -f "$APP/.env" ]; then
    if "$PHP" "$APP/artisan" down --retry=30 >/dev/null 2>&1; then
      ok "mode perbaikan aktif sementara"
      # Apa pun yang terjadi (sukses atau gagal di tengah), situs dihidupkan lagi saat skrip berakhir.
      trap '"$PHP" "$APP/artisan" up >/dev/null 2>&1 || true; [ -n "${MP_REEXEC:-}" ] && rm -f "$MP_REEXEC"' EXIT
    fi
  fi
  # Pasangan lama bisa masih menunjuk ke repo sebelumnya → arahkan ke repo yang sekarang.
  if [ "$(git -C "$APP" remote get-url origin 2>/dev/null || true)" != "$REPO" ]; then
    git -C "$APP" remote set-url origin "$REPO" 2>/dev/null || git -C "$APP" remote add origin "$REPO"
    ok "sumber kode diarahkan ke $REPO"
  fi
  git -C "$APP" fetch --quiet origin "$BRANCH"
  if ! git -C "$APP" diff --quiet || ! git -C "$APP" diff --cached --quiet; then
    git -C "$APP" stash push --quiet -m "perubahan lokal sebelum update $STAMP" && warn "ada perubahan langsung di server → disimpan dengan git stash (lihat: git -C $APP stash list)"
  fi
  if git -C "$APP" merge-base --is-ancestor HEAD "origin/$BRANCH" 2>/dev/null; then
    git -C "$APP" checkout --quiet -B "$BRANCH" "origin/$BRANCH"
  else
    # Riwayat di GitHub ditulis ulang (force push) → ikuti versi GitHub. .env & storage/ tidak dilacak git, jadi aman.
    git -C "$APP" branch -f "sebelum-update-$STAMP" HEAD >/dev/null 2>&1 || true
    # Bila versi lama ikut melacak .env atau berkas storage/, git akan menghapusnya saat pindah versi → amankan dulu.
    KEEP="$HOME/mypresence-data-sebelum-update-$STAMP"
    git -C "$APP" ls-files -z -- .env storage | tr '\0' '\n' | grep -v '/\.gitignore$' | while IFS= read -r f; do
      [ -f "$APP/$f" ] && mkdir -p "$KEEP/$(dirname "$f")" && cp -p "$APP/$f" "$KEEP/$f"
    done || true
    git -C "$APP" checkout --quiet -f -B "$BRANCH" "origin/$BRANCH"
    if [ -d "$KEEP" ]; then cp -an "$KEEP/." "$APP/" && ok ".env/berkas storage dari versi lama dipulihkan (salinan: $KEEP)"; fi
    warn "riwayat GitHub berbeda → kode diganti ke versi GitHub (versi lama disimpan di branch sebelum-update-$STAMP)"
  fi
  ok "versi: $(git -C "$APP" log -1 --format='%h · %s' | cut -c1-90)"
else
  FIRST=1
  OLD=""
  if [ -e "$APP" ]; then
    OLD="$APP-lama-$STAMP"
    say "Folder $APP sudah ada tanpa git (pasangan lama) → diamankan ke $OLD"
    mv "$APP" "$OLD"
  fi
  say "Mengambil kode dari GitHub"
  git clone --quiet --branch "$BRANCH" "$REPO" "$APP"
  ok "versi: $(git -C "$APP" log -1 --format='%h · %s' | cut -c1-90)"
  if [ -n "$OLD" ]; then
    [ -f "$OLD/.env" ] && cp -p "$OLD/.env" "$APP/.env" && ok ".env lama dipakai kembali"
    if [ -d "$OLD/storage" ]; then cp -a "$OLD/storage/." "$APP/storage/" && ok "data storage lama (berkas sekolah, backup, log) dipindahkan"; fi
  fi
fi
cd "$APP"

# ── Folder storage & cache ────────────────────────────────────────────────
mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
chmod -R u+rwX,g+rwX storage bootstrap/cache 2>/dev/null || true

# ── Dependensi PHP / vendor (tidak ikut di branch main) ────────────────────
say "Memasang dependensi PHP (vendor)"
VENDOR_URL="${MP_VENDOR_URL:-https://raw.githubusercontent.com/dnhameed-collab/MyPresence/cpanel-vendor}"
LOCK="$(git -C "$APP" rev-parse HEAD:composer.lock | cut -c1-12)"   # versi dependensi = hash composer.lock di git
if ! "$PHP" -r 'exit(function_exists("proc_open") ? 0 : 1);' 2>/dev/null; then
  # Hosting memblokir proc_open → composer tidak bisa jalan. Pakai vendor siap pakai yang dirakit dari composer.lock yang sama.
  if [ -f vendor/autoload.php ] && [ "$(cat vendor/.mp-lock 2>/dev/null)" = "$LOCK" ]; then
    ok "vendor sudah sesuai (versi $LOCK)"
  else
    TMPZ="$HOME/.mp-vendor-$LOCK.zip"
    curl -fsSL "$VENDOR_URL/vendor-$LOCK.zip" -o "$TMPZ" \
      || fail "vendor-$LOCK.zip belum tersedia di GitHub (branch cpanel-vendor). Minta Parama Tech menjalankan deploy/scripts/build-cpanel-vendor.sh."
    rm -rf vendor.baru && mkdir vendor.baru
    "$PHP" -r '$z = new ZipArchive; if ($z->open($argv[1]) !== true || ! $z->extractTo($argv[2])) { fwrite(STDERR, "zip rusak\n"); exit(1); } $z->close();' "$TMPZ" vendor.baru \
      || fail "vendor-$LOCK.zip tidak bisa diekstrak (extension zip PHP aktif?)."
    [ -f vendor.baru/autoload.php ] || fail "vendor-$LOCK.zip tidak berisi autoload.php."
    rm -rf vendor.lama; [ -d vendor ] && mv vendor vendor.lama; mv vendor.baru vendor; rm -rf vendor.lama "$TMPZ"
    echo "$LOCK" > vendor/.mp-lock
    rm -f bootstrap/cache/packages.php bootstrap/cache/services.php   # dibuat ulang otomatis dari vendor baru
    ok "vendor siap pakai diunduh dari GitHub (versi $LOCK; hosting memblokir proc_open)"
  fi
else
COMPOSER=""
# Hanya composer berbentuk berkas PHP/phar yang bisa dijalankan dengan PHP 8.2+ di atas; skrip pembungkus shell dilewati.
is_php_file() { [ -f "$1" ] && { head -c 200 "$1" | grep -qa 'php' || head -c 4 "$1" | grep -qa '<?ph'; }; }
for c in "$HOME/.local/bin/composer" "$(command -v composer 2>/dev/null || true)" /opt/cpanel/composer/bin/composer /usr/local/bin/composer; do
  if [ -n "$c" ] && is_php_file "$c" && "$PHP" "$c" --version >/dev/null 2>&1 && "$PHP" "$c" --version 2>/dev/null | grep -q 'Composer'; then COMPOSER="$c"; break; fi
done
if [ -z "$COMPOSER" ]; then
  mkdir -p "$HOME/.local/bin"
  "$PHP" -r "copy('https://getcomposer.org/installer', '$HOME/.local/bin/composer-setup.php');"
  "$PHP" "$HOME/.local/bin/composer-setup.php" --quiet --install-dir="$HOME/.local/bin" --filename=composer
  rm -f "$HOME/.local/bin/composer-setup.php"
  COMPOSER="$HOME/.local/bin/composer"
  ok "composer dipasang di $COMPOSER"
fi
COMPOSER_MEMORY_LIMIT=-1 "$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet \
  || fail "composer install gagal."
echo "$LOCK" > vendor/.mp-lock
ok "vendor dipasang dengan composer"
fi
[ -f vendor/autoload.php ] || fail "vendor/autoload.php tidak terbentuk."

# ── .env (hanya dibuat bila belum ada; tidak pernah ditimpa) ──────────────
if [ ! -f .env ]; then
  [ -n "$DOMAIN" ] || fail "Pemasangan pertama butuh nama domain. Contoh: bash $0 parama.sbs"
  say "Membuat .env untuk $DOMAIN"
  KEY="base64:$("$PHP" -r 'echo base64_encode(random_bytes(32));')"
  HEALTH="$("$PHP" -r 'echo bin2hex(random_bytes(24));')"
  BKP="$("$PHP" -r 'echo bin2hex(random_bytes(16));')"
  sed -e "s#__APP_KEY__#$KEY#" -e "s#__HEALTH_TOKEN__#$HEALTH#" -e "s#__BACKUP_PASSWORD__#$BKP#" \
      -e "s#mypresence\.id#$DOMAIN#g" \
      -e "s#^DB_DATABASE=USERCPANEL_mypresence#DB_DATABASE=${CPUSER}_mypresence#" \
      -e "s#^DB_USERNAME=USERCPANEL_mypresence#DB_USERNAME=${CPUSER}_mypresence#" \
      deploy/cpanel/env.cpanel.example > .env
  chmod 640 .env
  ok ".env dibuat dengan APP_KEY, HEALTH_TOKEN, BACKUP_PASSWORD acak (simpan BACKUP_PASSWORD di catatan aman)"
fi

# ── Salin berkas web ke public_html ───────────────────────────────────────
say "Memperbarui $WEB"
mkdir -p "$WEB"
if [ "$FIRST" = 1 ] && [ -n "$(ls -A "$WEB" 2>/dev/null | grep -vE '^(cgi-bin|\.well-known)$' || true)" ] && [ ! -f "$WEB/pwa/app.js" ]; then
  mkdir -p "$HOME/public_html-cadangan-$STAMP"
  find "$WEB" -mindepth 1 -maxdepth 1 ! -name cgi-bin ! -name .well-known -exec mv {} "$HOME/public_html-cadangan-$STAMP/" \;
  warn "isi public_html lama dipindahkan ke ~/public_html-cadangan-$STAMP"
fi
cp -a public/. "$WEB/"
cp deploy/cpanel/index.php "$WEB/index.php"
cp deploy/cpanel/.htaccess "$WEB/.htaccess"
rm -f "$WEB/hot"
ok "berkas web (PWA, css, js, ikon) diperbarui"

# ── Database & cache ──────────────────────────────────────────────────────
if grep -qE '^DB_PASSWORD=$' .env; then
  say "BERHENTI SEBENTAR: database belum diisi"
  echo "  1. cPanel → MySQL Database Wizard → database & user: ${CPUSER}_mypresence (ALL PRIVILEGES)"
  echo "  2. Edit $APP/.env → isi DB_PASSWORD (dan MAIL_PASSWORD bila email sudah dibuat)"
  echo "  3. Jalankan lagi:  bash $APP/deploy/cpanel/update-from-github.sh"
  exit 0
fi
say "Migrasi database & cache"
# Hanya cache berkas: cache:clear butuh tabel "cache" yang belum ada sebelum migrasi pertama.
for c in config:clear route:clear view:clear event:clear; do "$PHP" artisan "$c" >/dev/null 2>&1 || true; done
"$PHP" artisan migrate --force --no-interaction
"$PHP" artisan optimize >/dev/null && ok "config, rute, dan view di-cache"
"$PHP" artisan up >/dev/null 2>&1 || true

say "Selesai"
"$PHP" artisan platform:check 2>/dev/null | tail -n 25 || true
if [ "$FIRST" = 1 ]; then
  cat <<TXT

Langkah berikutnya (sekali saja):
  • Buat akun super-admin:   $PHP $APP/artisan platform:superadmin superadmin email-anda@gmail.com
  • Cron (cPanel → Cron Jobs, Once Per Minute):
      $PHP $APP/artisan schedule:run >> /dev/null 2>&1
      $PHP $APP/artisan queue:work --stop-when-empty --max-time=50 >> /dev/null 2>&1
  • Panduan lengkap (wildcard subdomain, Cloudflare, uji): $APP/deploy/cpanel/PANDUAN-CPANEL.md
TXT
fi
echo
echo "Perbarui lagi kapan saja:  bash $APP/deploy/cpanel/update-from-github.sh"
