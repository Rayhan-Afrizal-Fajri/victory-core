# CI/CD deploy — status & sisa pekerjaan (per 2026-12-09)

Branch: `ci/github-actions-deploy` (dari `dev`), **belum di-commit / belum di-push**.

## Status review
- Review putaran 2 (`devils-advocate`) memberi BLOCKING. Semua temuannya sudah diperbaiki di working tree:
  - CR byte di `remote-deploy.sh`
  - warisan flag state saat resume
  - validasi composer sebelum `artisan down`
  - trap setelah merge gagal
  - timeout 30 menit
  - cek prasyarat server
- Perbaikan itu **belum** diuji ulang oleh QA dan **belum** di-review ulang. Sesi QA terakhir dihentikan sebelum selesai.

## Test yang belum dilakukan
1. QA ulang setelah perbaikan putaran 2:
   - Cek byte: CR = 0, lalu `bash -n` dan parse YAML.
   - Simulasi `remote-deploy.sh` dijalankan lewat stdin (`bash -s`), sebaiknya di Linux/WSL:
     - deploy pertama (untrack `public/build` + composer.lock + migration)
     - deploy normal
     - `force_composer` gagal → push normal berikutnya (composer jalan ulang, situs UP)
     - composer tidak ditemukan/invalid (situs tidak pernah down, HEAD tetap)
     - state BASE rusak (die)
     - state CRLF (`post` tetap jalan)
     - server lebih maju (ditolak)
   - `php artisan test --compact --filter='DocumentFilenameTest|DashboardTest|ExampleTest|DesignExportTest'`
2. Review ulang final oleh `devils-advocate`.
3. Belum pernah diuji sama sekali (hanya bisa di lingkungan nyata):
   - Run GitHub Actions sungguhan: Environments `dev`/`production`, secrets, `toJSON(vars)`, `jq`, artifact, concurrency.
   - SSH/rsync nyata ke Hostinger: host key, port, firewall terhadap IP runner, `rsync` ada di PATH non-interaktif.
   - `composer` di server ditemukan dan berupa phar, bukan wrapper shell.
   - `artisan down`/`up` asli dengan `/opt/alt/php84/usr/bin/php`.
   - Helper migration `Schema::getForeignKeys` di MySQL sungguhan (sejauh ini hanya dibaca dari source Laravel).
   - Matrix `tests.yml` PHP 8.4 di GitHub.
   - Full `./vendor/bin/phpunit` terakhir lulus 105/105 sebelum perubahan putaran 1–2 pada skrip. Kode app dan test tidak berubah sejak itu.

## Persiapan sebelum merge / deploy pertama
- Buat GitHub Environments `dev` dan `production`. Batasi deployment branch ke branch yang sama, tanpa reviewer.
- Isi Environment secrets: `SSH_HOST`, `SSH_PORT`, `SSH_USER`, `SSH_PRIVATE_KEY`, `SSH_KNOWN_HOSTS`.
- Opsional: repository variables `VITE_<NAMA>_<DEV|PRODUCTION>` (mis. `VITE_REVERB_HOST_PRODUCTION`). Tanpa variabel ini, nilai dari `.env.example` ikut ter-bake ke bundle.
- Folder `public_html/dev` di server harus git clone di branch `dev`, dengan `.env` sendiri.
- Tree tracked di server harus bersih.
- Detail lengkap: `.docs/deploy-ci.md`.

## Risiko yang dicatat (di luar lingkup PR ini)
- `app/Http/Controllers/Admin/DashboardController.php:19` (`$user->roles->first()->name`): user tanpa role mendapat error 500.
- `DesignExportTest` sekarang hanya mengecek nama file di header `content-disposition`, karena PDF disajikan inline (`stream`).
