# Manual release

The production server cannot run Composer or npm. Everything it needs, including `vendor/` and the built assets, is prepared on a development computer and uploaded as one ZIP.

`vendor/` must ship with every release. A release that only copies `composer.lock` leaves the old packages running, so security updates never arrive.

## 1. Build the ZIP

Needs PHP 8.2 with the `zip` extension, Composer, Node.js and Git.

```sh
php scripts/build-release.php            # packages the last commit
php scripts/build-release.php v1.4.0     # or any commit, branch or tag
```

The result is `scratch/releases/release-<commit>.zip`, with its SHA-256 on the last line. The script:

- packages committed files only, so `.env`, local files and unfinished work never enter the ZIP;
- installs the packages without development tools and refuses them if they need a PHP version newer than 8.2 (packages built this way run on PHP 8.2 and 8.3);
- builds the assets from the same commit and checks that every file in the manifest exists;
- leaves out demo seeders and `public/index.php`, because the server has its own.

## 2. Install it on the server

Back up the database first. Upload the ZIP to the home directory, extract it, then run:

```sh
cd ~
PHP=/usr/local/bin/ea-php83 sh release-<commit>/apply-release.sh release-<commit>
```

Add `MIGRATE=1` in front when the release contains approved migrations. The portal is then in maintenance mode from the code switch until the migrations finish.

```sh
MIGRATE=1 PHP=/usr/local/bin/ea-php83 sh release-<commit>/apply-release.sh release-<commit>
```

After the server moves to PHP 8.2, use `/usr/local/bin/ea-php82`. The defaults `APPPATH=$HOME/supplierportal` and `WEBPATH=$HOME/public_html` can be set the same way.

The script stops before it changes anything when the release is incomplete or the PHP version is too old. Otherwise it:

1. moves the current code and `vendor/` to `~/supplierportal/previous-<time>/`;
2. adds the new hashed files to `public_html/build/assets` and keeps the old ones for 30 days, so a page that is still open can load its own version;
3. removes the cached package list, rebuilds all caches, runs `menu:sync` and restarts the queue workers.

It never touches `.env`, `storage/`, `public_html/index.php` or `public_html/.htaccess`. cPanel stores the selected PHP version in `.htaccess`; when the release has a different copy, the script says so and you compare the two by hand. The first release after 30 December 2026 needs this once: copy the `build/manifest.json` rule into the server's file.

Finish with the smoke checks in [CPANEL-PERFORMANCE-RUNTIME.md](CPANEL-PERFORMANCE-RUNTIME.md) §9.

## 3. Go back to the previous version

The last line of the output contains the command:

```sh
PHP=/usr/local/bin/ea-php83 sh ~/supplierportal/previous-<time>/apply-release.sh ~/supplierportal/previous-<time>
```

Migrations are not undone. See CPANEL-PERFORMANCE-RUNTIME.md §3.1 for schema rollback.

Each `previous-<time>` directory contains a full `vendor/`. Delete the older ones by hand after the release is accepted.

## 4. Without a terminal

If only File Manager and Cron are available, upload and extract the ZIP in the home directory, then run the command from section 2 once as a Cron job and remove that job. Do not extract the ZIP over the running application: removed views and packages would stay behind, and `view:cache` can fail on them.
