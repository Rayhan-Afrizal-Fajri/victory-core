# CI/CD deploy (GitHub Actions)

Workflow: `.github/workflows/deploy.yml`. Script server: `.github/scripts/remote-deploy.sh`.

| Push ke branch | Folder di server (relatif ke home user SSH) | GitHub Environment |
|---|---|---|
| `production` | `domains/victorylabs.id/public_html/core` | `production` |
| `dev` | `domains/victorylabs.id/public_html/dev` | `dev` |

Alur: job `test` (composer install, build aset, phpunit) -> job `deploy` (hanya jika test lulus, tanpa approval manual).
Pull request ke `dev`/`production`/`main` hanya menjalankan `tests.yml` (tidak deploy).
Job `deploy` hanya jalan untuk `refs/heads/dev` dan `refs/heads/production` (tag/ref lain ditolak).

## Yang dideploy: commit yang lolos test

Server tidak mengikuti ujung branch, melainkan di-fast-forward ke **tepat** `github.sha` yang dites dan di-build di
CI, sehingga kode dan aset selalu dari commit yang sama. Aturan di server:

- server sudah di SHA itu: tidak ada pull (langkah lain tetap jalan, jadi aman untuk re-run);
- SHA adalah leluhur HEAD server (server sudah lebih maju): **ditolak** dengan error, server tidak pernah dimundurkan;
- SHA bukan bagian dari `origin/<branch>` atau history menyimpang: ditolak;
- selain itu `git merge --ff-only <sha>`.

Akibatnya, jika dua push berdekatan, run lama yang tertunda (antre per branch) bisa ditolak karena server sudah
dimajukan run yang lebih baru. Itu perilaku yang benar.

## Urutan langkah

1. **Upload aset aditif** (runner, rsync, tanpa `--delete`, tanpa `manifest.json`/`fonts-manifest.json`) ke
   `<path>/public/build/` dan `<path>/build/`. File ber-hash baru sudah ada sebelum kode diganti; manifest lama tetap
   valid, jadi kode lama tidak kehilangan aset dan `build/` tidak pernah menunjuk file yang hilang.
2. **`pre`** (SSH): cek branch dan working tree bersih, `git fetch`, validasi SHA, lalu:
   - jika `composer.lock` berubah (atau `force_composer`): `artisan down --retry=15` memakai kode+vendor lama;
   - jika `public/build` masih tracked (deploy pertama setelah perubahan ini): cadangkan ke
     `.git/deploy-build-backup`, lalu kembalikan setelah merge supaya manifest dan aset lama tetap ada;
   - `git merge --ff-only <sha>`;
   - `composer install --no-dev --optimize-autoloader` (bersyarat).
3. **Upload aset final** (runner): `manifest.json` baru + `--delete-after` di `public/build/`.
4. **`post`** (SSH): `rsync --delete-after public/build/ -> build/`, `artisan migrate --force` hanya jika ada
   perubahan di `database/migrations/` (atau `force_migrate`), `artisan optimize:clear`, `artisan up` jika kita yang
   menurunkan situs.

Perubahan dideteksi dengan `git diff --name-only <HEAD lama> <SHA>` di server, sebelum kode diganti.

### Jika deploy gagal di tengah

State disimpan di `<path>/.git/deploy-state` (dihapus saat `post` sukses). Deploy berikutnya memakai HEAD lama dari
deploy yang terhenti sebagai basis diff dan **mewarisi flag-nya**: composer, migrate, dan "situs diturunkan"
di-OR dengan hasil deploy baru. Jadi `force_composer`/`force_migrate` yang gagal, atau situs yang tertinggal
maintenance, ditangani oleh deploy berikutnya walau deploy itu sendiri tidak memicunya (mis. push biasa tanpa
perubahan `composer.lock`): composer jalan lagi dan situs di-up di akhir. Jika `BASE` di state tidak valid, deploy
**berhenti** dengan error (bukan diam-diam memakai HEAD); periksa lalu hapus `deploy-state` secara manual bila yakin.

- Sebelum situs diturunkan, script memastikan composer ketemu dan benar-benar jalan
  (`php <composer> --version` harus mengeluarkan "Composer"). Jika tidak, deploy dibatalkan, situs tidak pernah
  diturunkan, dan kode tidak berubah.
- Gagal sebelum kode diganti (dirty tree, SHA ditolak, `artisan down` gagal, merge ditolak git): tidak ada yang
  berubah; jika situs sudah diturunkan oleh script, dinaikkan lagi otomatis **hanya jika** HEAD masih sama dan tree
  tracked bersih. Jika tidak (merge gagal setengah jalan), situs dibiarkan maintenance dan perlu diperiksa manual
  (`git status` di server).
- Gagal **setelah** kode diganti (mis. `composer install` error): situs **sengaja dibiarkan dalam maintenance mode
  (503)**, karena vendor bisa setengah terpasang dan kode baru mungkin tidak bisa jalan. Perbaiki penyebabnya lalu
  jalankan ulang workflow (Re-run job aman: SHA sama = tanpa pull). Naikkan manual hanya jika yakin aman:
  `php artisan up`.
- Gagal di `post` (mis. migrate error): jika deploy itu menjalankan composer, situs tetap maintenance; jika tidak,
  situs **tetap online** dengan migrasi yang mungkin setengah jalan. Periksa database lalu jalankan ulang workflow.
- **Jangan menekan Cancel workflow saat langkah `pre`/`post` berjalan** (terutama saat composer install). Cancel
  memutus SSH di tengah composer; script akan membiarkan situs tetap maintenance, tetapi vendor bisa rusak dan perlu
  deploy ulang.

## Environment dan secrets

Buat dua Environment di Settings -> Environments: `dev` dan `production`. Untuk masing-masing:

- **Deployment branches and tags**: pilih *Selected branches and tags* dan tambahkan hanya branch yang cocok
  (`dev` untuk environment `dev`, `production` untuk environment `production`).
- **Required reviewers**: kosongkan (deploy otomatis, tanpa approval).
- Simpan SSH secrets sebagai **Environment secrets**, bukan Repository secrets, supaya hanya job deploy di branch
  yang cocok yang bisa membacanya. Hapus secret dengan nama sama dari Repository secrets jika pernah dibuat.

| Environment secret | Isi |
|---|---|
| `SSH_HOST` | hostname/IP server |
| `SSH_PORT` | port SSH (Hostinger biasanya bukan 22, mis. `65002`) |
| `SSH_USER` | user SSH |
| `SSH_PRIVATE_KEY` | private key deploy (seluruh isi file, termasuk baris BEGIN/END) |
| `SSH_KNOWN_HOSTS` | output `ssh-keyscan -p <port> <host>` (host key diverifikasi; StrictHostKeyChecking aktif) |

Opsional (Variables, bukan secret): `PHP_BIN` untuk mengganti default `/opt/alt/php84/usr/bin/php`
(Environment variable atau Repository variable).

Boleh memakai key yang sama untuk kedua environment, tetapi key terpisah per environment lebih aman.

## Variabel VITE_* (dibakar saat build)

Aset di-build di CI memakai `.env.example`, jadi `VITE_APP_NAME`, `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`,
`VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` tertanam di JavaScript hasil build. **Nilai `VITE_*` di `.env` server tidak
berpengaruh.** Default dari `.env.example` (`REVERB_HOST=127.0.0.1`, `REVERB_PORT=8080`, `http`) hampir pasti salah
untuk server; timpa lewat **Repository variables** (Settings -> Secrets and variables -> Actions -> Variables) dengan
nama `<NAMA_VITE>_<BRANCH_HURUF_BESAR>`, mis.:

```
VITE_REVERB_HOST_PRODUCTION   VITE_REVERB_HOST_DEV
VITE_REVERB_PORT_PRODUCTION   VITE_REVERB_PORT_DEV
VITE_REVERB_SCHEME_PRODUCTION VITE_REVERB_SCHEME_DEV
VITE_REVERB_APP_KEY_PRODUCTION  VITE_REVERB_APP_KEY_DEV
VITE_APP_NAME_PRODUCTION      VITE_APP_NAME_DEV
```

Variabel yang tidak dibuat memakai nilai `.env.example`. Variabel ini publik (masuk ke bundle), jangan isi rahasia.
Ini harus dibuat sebelum deploy pertama; kalau tidak, build produksi memakai nilai lokal.

## Persiapan server (sekali saja)

1. Folder `core` adalah git clone di branch `production`; folder `dev` adalah git clone di branch `dev`
   dengan `.env` sendiri. Pastikan `git remote -v` valid dan `git fetch origin` jalan dari server tanpa prompt
   (mis. deploy key read-only untuk repo di GitHub).
2. Working tree harus bersih untuk file tracked (script menolak deploy jika ada perubahan tracked di server).
   Folder `build/` di root project untracked dan tidak masalah.
3. Server harus punya `rsync` dan `composer` (di PATH SSH non-interaktif, atau di `~/bin`, `~/.local/bin`,
   `~/composer.phar`, `/usr/local/bin`, `/usr/bin`). Langkah workflow "Check server prerequisites" memeriksa
   koneksi SSH, `rsync`, dan bahwa folder target adalah git clone **sebelum** upload aset apa pun.
   Batas waktu job `deploy` 30 menit.
4. Buat key khusus deploy (di mesin lokal, bukan di repo):
   ```bash
   ssh-keygen -t ed25519 -C "github-actions-deploy" -f deploy_key -N ""
   ```
   - Tambahkan `deploy_key.pub` ke `~/.ssh/authorized_keys` di server.
   - Isi `deploy_key` (private) ke secret `SSH_PRIVATE_KEY`, lalu hapus file lokalnya.
5. Ambil host key: `ssh-keyscan -p <port> <host>` dan isi hasilnya ke `SSH_KNOWN_HOSTS`
   (cocokkan fingerprint dengan yang dikenal sebelum dipakai).
6. Pastikan branch `dev` dan `production` ada di GitHub.

## Deploy pertama (transisi `public/build` tidak lagi di-commit)

`public/build` ada di `.gitignore`, tetapi di server masih tracked pada commit lama. Script menangani transisi ini:
aset baru diupload aditif dulu, `public/build` lama dicadangkan, `git merge` menghapus file tracked lama, lalu
cadangan dikembalikan (kini diabaikan git, jadi tidak dianggap dirty). Hasilnya manifest dan aset lama tetap ada
sampai langkah upload final menggantinya; tidak ada jendela tanpa aset. Pastikan `VITE_*` (bagian di atas) sudah
diatur sebelum deploy pertama.

## Memaksa composer / migrate

Actions -> **deploy** -> *Run workflow* -> pilih branch (`dev` atau `production`; target folder dan environment
mengikuti branch yang dipilih) -> centang `force_composer` dan/atau `force_migrate`. Test tetap dijalankan sebelum
deploy. Commit yang dideploy adalah ujung branch pada saat dispatch.

## Rollback

Tidak ada rollback otomatis, dan server tidak akan dimundurkan oleh workflow (SHA yang lebih lama dari HEAD server
ditolak). Re-run run lama juga ditolak untuk alasan yang sama. Cara yang benar:

1. `git revert <sha-bermasalah>` (atau revert merge) di branch terkait lalu push. Revert adalah commit baru, jadi
   CI mendeploy-nya secara normal (test, build aset, ff-only) dan kode serta aset kembali konsisten.
2. Jika revert mengubah `composer.lock`, composer jalan otomatis; jika perlu paksa lewat `force_composer`.
3. Database: migration tidak di-rollback otomatis. Jika perlu, jalankan di server dengan sadar dan backup dulu:
   `php artisan migrate:rollback --step=N --force`. Revert commit yang menghapus file migration tidak membatalkan
   migration yang sudah jalan.
4. Darurat (situs rusak dan CI tidak bisa dipakai): di server `git reset --hard <sha-lama>` lalu
   `composer install --no-dev --optimize-autoloader` dan `php artisan optimize:clear`. Setelah itu revert di GitHub
   secepatnya; selama server lebih mundur dari branch, deploy berikutnya tetap bisa fast-forward ke SHA yang lebih baru.
