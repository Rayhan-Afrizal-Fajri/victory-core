#!/usr/bin/env bash
#
# Remote deploy script. Dikirim dari GitHub Actions lewat SSH:
#
#   ssh deploy "PHP_BIN=... bash -s -- <phase> <project_dir> <branch> <sha> [force_composer] [force_migrate]" < remote-deploy.sh
#
# Urutan lengkap (rsync dijalankan dari runner, di antara dua phase):
#   1. runner : rsync ADITIF (tanpa --delete, tanpa manifest) -> public/build/ dan build/
#               (file hash baru sudah ada; manifest lama tetap valid; kode lama tidak kehilangan aset)
#   2. pre    : cek tree, fetch, deploy tepat <sha> (ff-only), maintenance + composer install (bersyarat)
#   3. runner : rsync FINAL (manifest baru + --delete-after) -> public/build/
#   4. post   : rsync public/build -> build/ (--delete-after), migrate (bersyarat), optimize:clear, up
#
# Env opsional:
#   PHP_BIN       default /opt/alt/php84/usr/bin/php
#   COMPOSER_BIN  path composer; default hasil `command -v composer`
#
set -euo pipefail

PHASE="${1:-}"
PROJECT_DIR="${2:-}"
BRANCH="${3:-}"
SHA="${4:-}"
FORCE_COMPOSER="${5:-false}"
FORCE_MIGRATE="${6:-false}"

PHP="${PHP_BIN:-/opt/alt/php84/usr/bin/php}"

log() { printf '==> %s\n' "$*"; }
warn() { printf 'WARNING: %s\n' "$*" >&2; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

[ -n "$PHASE" ] && [ -n "$PROJECT_DIR" ] && [ -n "$BRANCH" ] && [ -n "$SHA" ] \
  || die "usage: bash -s -- <pre|post> <project_dir> <branch> <sha> [force_composer] [force_migrate]"

[[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || die "sha '$SHA' bukan commit SHA 40 karakter hex"

[ -d "$PROJECT_DIR" ] || die "project dir '$PROJECT_DIR' tidak ditemukan (relatif terhadap $HOME)"
cd "$PROJECT_DIR"
[ -d .git ] || die "'$PROJECT_DIR' bukan git clone (.git tidak ada)"
[ -x "$PHP" ] || die "PHP binary '$PHP' tidak ditemukan / tidak executable (set PHP_BIN)"

STATE_FILE=".git/deploy-state"
BACKUP_DIR=".git/deploy-build-backup"

# Dipakai trap di phase pre.
DOWN_BY_US=0
MERGED=0
OLD_HEAD=""

# Baca satu nilai dari state file (CR dibuang, jaga-jaga bila file pernah tersentuh CRLF).
read_state() {
  sed -n "s/^$1=//p" "$STATE_FILE" | head -n1 | tr -d '\r'
}

find_composer() {
  if [ -n "${COMPOSER_BIN:-}" ]; then
    [ -e "$COMPOSER_BIN" ] || die "COMPOSER_BIN='$COMPOSER_BIN' tidak ada"
    printf '%s' "$COMPOSER_BIN"
    return
  fi
  local found
  found="$(command -v composer 2>/dev/null || true)"
  if [ -z "$found" ]; then
    for c in "$HOME/bin/composer" "$HOME/.local/bin/composer" "$HOME/composer.phar" /usr/local/bin/composer /usr/bin/composer; do
      if [ -f "$c" ]; then found="$c"; break; fi
    done
  fi
  [ -n "$found" ] || die "composer tidak ditemukan di PATH SSH non-interaktif. Set COMPOSER_BIN atau pasang composer di lokasi standar."
  printf '%s' "$found"
}

# Jalan saat phase pre keluar (sukses maupun gagal). Hanya bertindak jika kita yang menurunkan situs.
pre_exit_trap() {
  local status=$?
  if [ "$status" -ne 0 ] && [ "$DOWN_BY_US" = "1" ]; then
    if [ "$MERGED" = "0" ]; then
      # Merge belum sukses. Naikkan situs hanya jika HEAD tidak bergerak dan tree tracked bersih
      # (merge yang gagal di tengah bisa meninggalkan tree setengah jadi).
      local head_now dirty_now
      head_now="$(git rev-parse HEAD 2>/dev/null || true)"
      dirty_now="$(git -c core.fileMode=false status --porcelain --untracked-files=no 2>/dev/null || echo unknown)"
      if [ -n "$OLD_HEAD" ] && [ "$head_now" = "$OLD_HEAD" ] && [ -z "$dirty_now" ]; then
        if "$PHP" artisan up >/dev/null 2>&1; then
          warn "pre gagal sebelum kode berubah; situs dinaikkan kembali (artisan up)."
        else
          warn "pre gagal sebelum kode berubah, tetapi 'artisan up' gagal; naikkan manual."
        fi
      else
        warn "pre gagal dan HEAD/working tree TIDAK dalam keadaan semula; situs SENGAJA dibiarkan dalam maintenance mode."
        warn "Periksa 'git status' di server, bereskan, lalu jalankan ulang workflow."
      fi
    else
      # Kode baru sudah aktif tetapi vendor mungkin setengah terpasang: lebih aman tetap 503.
      warn "pre gagal SETELAH kode diganti; situs SENGAJA dibiarkan dalam maintenance mode."
      warn "Perbaiki penyebabnya lalu jalankan ulang workflow (atau 'artisan up' manual jika yakin aman)."
    fi
  fi
  exit "$status"
}

phase_pre() {
  trap pre_exit_trap EXIT
  trap 'exit 129' HUP
  trap 'exit 130' INT
  trap 'exit 143' TERM

  command -v rsync >/dev/null 2>&1 || die "rsync tidak terpasang di server (dibutuhkan untuk upload aset)"

  local current dirty
  current="$(git rev-parse --abbrev-ref HEAD)"
  [ "$current" = "$BRANCH" ] || die "branch di server '$current', seharusnya '$BRANCH'"

  # Hanya file tracked yang dihitung; build/ di root project memang untracked (hasil salinan).
  dirty="$(git -c core.fileMode=false status --porcelain --untracked-files=no)"
  if [ -n "$dirty" ]; then
    printf '%s\n' "$dirty" >&2
    die "working tree di server tidak bersih (perubahan tracked di atas). Bereskan manual dulu."
  fi

  local old base interrupted=0 prev_composer=0 prev_migrate=0 prev_down=0
  old="$(git rev-parse HEAD)"
  OLD_HEAD="$old"
  base="$old"

  # Deploy sebelumnya terhenti di tengah (state file masih ada): pakai base lama dan warisi flag-nya
  # (composer, migrate, situs diturunkan) supaya yang belum sempat selesai diulang pada deploy ini,
  # walau deploy ini sendiri tidak memicunya.
  if [ -f "$STATE_FILE" ]; then
    local prev_base
    interrupted=1
    prev_base="$(read_state BASE)"
    if [ -z "$prev_base" ] || ! git cat-file -e "${prev_base}^{commit}" 2>/dev/null; then
      die "state deploy sebelumnya ($STATE_FILE) rusak atau BASE '$prev_base' tidak valid. Periksa manual, hapus file itu jika yakin, lalu ulangi."
    fi
    log "deploy sebelumnya belum selesai; memakai base $prev_base"
    base="$prev_base"
    [ "$(read_state RUN_COMPOSER)" = "1" ] && prev_composer=1
    [ "$(read_state RUN_MIGRATE)" = "1" ] && prev_migrate=1
    [ "$(read_state DOWN)" = "1" ] && prev_down=1
  fi

  log "fetch origin/$BRANCH"
  git fetch --quiet origin "+refs/heads/$BRANCH:refs/remotes/origin/$BRANCH"

  git cat-file -e "${SHA}^{commit}" 2>/dev/null \
    || die "commit $SHA tidak ada di remote setelah fetch (branch di-force-push?)"
  git merge-base --is-ancestor "$SHA" "origin/$BRANCH" \
    || die "commit $SHA bukan bagian dari origin/$BRANCH (history ditulis ulang?)"

  if [ "$old" = "$SHA" ]; then
    log "server sudah di $SHA; tidak ada pull"
    MERGED=1 # kode sudah versi baru
  elif git merge-base --is-ancestor "$SHA" "$old"; then
    die "server ($old) sudah LEBIH MAJU dari $SHA; deploy mundur ditolak. Untuk rollback: revert commit lalu push."
  elif ! git merge-base --is-ancestor "$old" "$SHA"; then
    die "history server ($old) menyimpang dari $SHA; tidak bisa fast-forward."
  fi

  # Tentukan langkah bersyarat dari diff base..SHA (sebelum kode diganti).
  local changed run_composer=0 run_migrate=0
  changed="$(git diff --name-only "$base" "$SHA")"

  # Here-string (bukan pipe) agar grep -q yang keluar lebih awal tidak memicu SIGPIPE/pipefail.
  if grep -qx 'composer.lock' <<< "$changed" || [ "$FORCE_COMPOSER" = "true" ]; then
    run_composer=1
  fi
  if grep -q '^database/migrations/' <<< "$changed" || [ "$FORCE_MIGRATE" = "true" ]; then
    run_migrate=1
  fi
  # Warisi dari deploy yang terhenti.
  if [ "$prev_composer" = "1" ]; then run_composer=1; fi
  if [ "$prev_migrate" = "1" ]; then run_migrate=1; fi

  local was_down=0
  if [ -f storage/framework/down ] || [ -f storage/framework/maintenance.php ]; then
    was_down=1
  fi

  # State dipakai phase post dan deploy ulang bila terhenti. Ditulis sebelum langkah yang bisa gagal
  # (merge, composer), tetapi setelah keputusan maintenance supaya penolakan dini tidak meninggalkan state.
  write_state() {
    {
      printf 'BASE=%s\n' "$base"
      printf 'NEW=%s\n' "$SHA"
      printf 'RUN_COMPOSER=%s\n' "$run_composer"
      printf 'RUN_MIGRATE=%s\n' "$run_migrate"
      printf 'DOWN=%s\n' "$1"
    } > "$STATE_FILE"
  }

  # composer menyentuh vendor/: situs diturunkan memakai kode+vendor LAMA (masih konsisten),
  # sebelum kode diganti. Dinaikkan lagi di phase post.
  local state_down="$prev_down" composer=""
  if [ "$run_composer" = "1" ]; then
    # Pastikan composer bisa dipakai SEBELUM situs diturunkan dan kode diganti.
    composer="$(find_composer)"
    local composer_version
    composer_version="$("$PHP" "$composer" --version 2>/dev/null || true)"
    grep -q 'Composer' <<< "$composer_version" \
      || die "'$PHP $composer --version' tidak menghasilkan output Composer; composer tidak bisa dipakai. Deploy dibatalkan sebelum mengubah apa pun."

    if [ "$was_down" = "1" ] && [ "$interrupted" = "0" ]; then
      warn "situs sudah dalam maintenance mode sebelum deploy; tidak akan di-up otomatis."
    else
      log "artisan down --retry=15"
      if "$PHP" artisan down --retry=15; then
        # Jika deploy sebelumnya sudah menurunkan situs (prev_down), jangan di-up otomatis oleh trap.
        if [ "$prev_down" = "0" ]; then DOWN_BY_US=1; fi
        state_down=1
      elif [ "$interrupted" = "1" ]; then
        warn "artisan down gagal (deploy sebelumnya terhenti; vendor mungkin rusak). Lanjut."
      else
        die "artisan down gagal; deploy dibatalkan sebelum mengubah apa pun."
      fi
    fi
  fi
  write_state "$state_down"

  # Transisi pertama: public/build masih tracked di HEAD lama. Merge akan menghapus file tracked itu,
  # jadi cadangkan dulu dan kembalikan sesudahnya (sekarang diabaikan git => tidak dianggap dirty).
  if git ls-files --error-unmatch public/build/manifest.json >/dev/null 2>&1; then
    log "public/build masih tracked; cadangkan ke $BACKUP_DIR"
    rm -rf "$BACKUP_DIR"
    cp -a public/build "$BACKUP_DIR"
  fi

  if [ "$old" != "$SHA" ]; then
    log "fast-forward $old -> $SHA"
    git merge --ff-only "$SHA" \
      || die "tidak bisa fast-forward ke $SHA (lihat pesan git di atas, mis. file untracked yang bentrok)"
  fi
  MERGED=1

  if [ ! -f public/build/manifest.json ] && [ -d "$BACKUP_DIR" ]; then
    log "kembalikan public/build dari cadangan"
    mkdir -p public/build
    cp -an "$BACKUP_DIR"/. public/build/
  fi
  mkdir -p public/build

  if [ "$run_composer" = "1" ]; then
    log "composer install ($composer)"
    "$PHP" "$composer" install --no-dev --optimize-autoloader --no-interaction
  else
    log "composer.lock tidak berubah, composer install dilewati"
  fi
}

phase_post() {
  [ -f "$STATE_FILE" ] || die "state file '$STATE_FILE' tidak ada; jalankan phase 'pre' dulu"
  local RUN_MIGRATE=0 DOWN=0 NEW="" key value
  while IFS='=' read -r key value; do
    value="${value%$'\r'}"
    case "$key" in
      RUN_MIGRATE) RUN_MIGRATE="$value" ;;
      DOWN) DOWN="$value" ;;
      NEW) NEW="$value" ;;
    esac
  done < "$STATE_FILE"

  [ "$(git rev-parse HEAD)" = "$NEW" ] || die "HEAD server bukan $NEW; state tidak cocok"
  [ -f public/build/manifest.json ] || die "public/build/manifest.json tidak ada; upload aset gagal?"

  log "sinkron public/build -> build"
  mkdir -p build
  rsync -rlt --delete-after public/build/ build/

  if [ "$RUN_MIGRATE" = "1" ]; then
    log "artisan migrate --force"
    "$PHP" artisan migrate --force
  else
    log "database/migrations tidak berubah, migrate dilewati"
  fi

  log "artisan optimize:clear"
  "$PHP" artisan optimize:clear

  if [ "$DOWN" = "1" ]; then
    log "artisan up"
    "$PHP" artisan up
  fi

  rm -rf "$BACKUP_DIR"
  rm -f "$STATE_FILE"
  log "selesai"
}

case "$PHASE" in
  pre)  phase_pre ;;
  post) phase_post ;;
  *)    die "phase tidak dikenal: '$PHASE' (pre|post)" ;;
esac
