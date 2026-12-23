# Store Syria — setting up a server

For a new server, or to check an old one against this list. An update of a running installation is
`deploy.sh`; going back is `ROLLBACK.md`.

| File here | What it is |
|---|---|
| `check-server.sh` | Looks at a server and says what is not ready. Changes nothing |
| `env.production.example` | The settings that must differ from `.env.example` |
| `php.ini.example`, `crontab.example`, `systemd/storesyria-queue.service` | To copy, after setting the paths |
| `backup.sh` | Database and uploaded files; run by cron every night, and by `deploy.sh` for the database |
| `deploy.sh` | An update: backup, maintenance mode, code, migrations, caches, check |

**Decide these first. They are the owner's, and this guide does not do them:** moving the live site, changing
`APP_KEY` or the database password, and the open security incident (P1-SEC-40). The key and the old database password
are in this repository's history: until they are changed, treat both as known.

## 1. Software

Linux, MariaDB 10.11 or MySQL 8, nginx or Apache, git, composer, cron, and PHP 8.2 or newer (tested with 8.3) with
`curl dom fileinfo gd iconv intl mbstring openssl pdo_mysql simplexml sodium tokenizer xmlreader xmlwriter zip`, both
for the web server and for the command line. Copy `php.ini.example` beside the web server's PHP settings.

## 2. Code

Run everything below as **one user, the one PHP runs as in the web server** (here `www-data`), never as root.
Files that root makes under `storage` stop the site hours later.

```bash
git clone --branch <branch> <repository> /var/www/storesyria && cd /var/www/storesyria
composer install --no-dev --optimize-autoloader --prefer-dist
```

## 3. Settings

```bash
cp .env.example .env && chmod 640 .env
```

Say that this server needs no web installer, before it can be reached from outside. Without this file every sign-in
page leads to the installer, which lets whoever comes first choose the settings:

```bash
touch storage/installed
```

Then set what `env.production.example` lists. Keep a copy of `.env` in a password manager: no backup holds it, and
without `APP_KEY` and `KYC_DOCUMENT_KEY` a restored database cannot be fully read.

## 4. Database

**Moving an existing shop:** restore its dump into the empty database, put its `uploads/` and `storage/app/` back,
use **its** `APP_KEY`, then `php artisan migrate --force`. Never run a seeder on it.

**A new, empty installation only:**

```bash
php artisan migrate --force
php artisan db:seed --force
```

The seeder makes an operator and a merchant whose password is `1234`. **Before the site can be reached from outside**,
give every account a random one, then use "forgot password" or set your own:

```bash
php artisan tinker --execute='foreach (App\Models\User::all() as $u) { $u->password = Hash::make($p = Str::random(24)); $u->save(); echo $u->email, "  ", $p, PHP_EOL; }'
```

## 5. Web server

The document root is **the repository itself**, not `public/`: the shops' pictures and theme files are served from
there. So the web server must be told what not to give away, or it hands out internal documents and, on some setups,
the settings file.

- **Apache**: the rules are in the repository's `.htaccess`. They work only with `AllowOverride All` and `mod_rewrite`.
  To put them in the site's own configuration instead, use `docs/security/p1-sec-40-apache-deny.conf`.
- **nginx**: paste `docs/security/p1-sec-40-nginx-deny.conf` into the `server` block **before** the
  `location ~ \.php$` block. nginx does not read `.htaccess`, so without this nothing is protected.

`/install` and `/update` belong to the web installer. The application now refuses them to everybody but the operator;
a site that still runs an older version should refuse both in the web server today, because there `/update/database`
runs migrations and the seeder for any visitor.

Serve https only. `check-server.sh` asks the real address for such files and says which ones came back.

## 6. Last steps of the application

```bash
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

After any change to `.env`: `php artisan config:cache`. **Never `cache:clear` on a live site**: the same store holds
the claims that stop a payment from being taken twice.

## 7. Work in the background

`crontab.example` has two lines: the scheduler, on which campaigns, basket reminders, scheduled reports,
identity-paper expiry, app builds and the Lynomia connection all hang, and the nightly backup. The queue worker
(`systemd/`) sends the lottery's e-mails; everything else is sent at once.

Copy `/var/backups/storesyria` to another machine every day, and once a month restore one into an empty database.
A backup that was never restored is a hope.

## 8. App Builder (optional)

Building a customer app needs the generator as one program. Make it on any Linux machine with Flutter 3.47.7, in a
**copy** of the template, because the build leaves files behind:

```bash
cp -r mobile/white-label /tmp/generator && cd /tmp/generator
flutter pub get --enforce-lockfile
dart compile exe tool/generate_merchant_source.dart -o storesyria-generator
```

Put the program outside the document root (for example `/opt/storesyria/generator`), then set
`APP_STUDIO_GENERATOR_COMMAND=/opt/storesyria/generator` and run `php artisan config:cache` and
`php artisan app-studio:register-template`. The template starts as a draft; the operator publishes it. Without all
this the rest of the platform works and a build is refused with a clear reason.

Selling or handing out the generated source stays off (`APP_STUDIO_INTERNAL_DOWNLOAD_ENABLED=false`) until the owner
decides.

## 9. Check

```bash
./deployment/check-server.sh
```

Then, by hand: sign in as the operator and as a merchant, open a shop in Arabic and in English, place a
cash-on-delivery order, find it in the merchant's orders and in the merchant app, and cancel it. Payment gateways and
plan payments are tested with the provider's own test account, one at a time, before they are switched on.
