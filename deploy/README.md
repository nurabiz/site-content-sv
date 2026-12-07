# Manual deployment from the server

Log in as `deploy` and run:

```bash
site-content-deploy
```

The command gets `master`, installs production dependencies from `composer.lock`,
runs production migrations and switches the application to a new release.
PHPUnit is not run on the server. Docker, GitHub Actions and GitHub secrets are
not required. It works like `support-deploy`, in its own directory
`/srv/site-content`.

## One-time setup

First commit the deployment files to `master` and push them to GitHub. All commands
below run on the production server. Steps already done for `support-deploy` on the
same server are marked; skip them there.

### 1. As root: tools and permissions

PHP 8.5 CLI/FPM, Nginx and MySQL are assumed to be configured already.

Already done if `support-deploy` is set up on this server:

```bash
apt-get update
apt-get install -y git composer curl acl php8.5-mysql php8.5-xml php8.5-mbstring
usermod -aG www-data deploy
```

Recommended by Symfony for this service (it warns without it):

```bash
apt-get install -y php8.5-intl
systemctl reload php8.5-fpm
```

The sudo rule for reloading PHP-FPM is the same as for `support-deploy`. Create it
only if `/etc/sudoers.d/support-deploy` does not exist:

```bash
printf '%s\n' \
  'deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.5-fpm' \
  > /etc/sudoers.d/site-content-deploy
chown root:root /etc/sudoers.d/site-content-deploy
chmod 440 /etc/sudoers.d/site-content-deploy
visudo -c
```

Always, for this service:

```bash
install -d -o deploy -g www-data -m 2770 /srv/site-content
install -d -o deploy -g www-data -m 2770 /srv/site-content/releases /srv/site-content/shared
setfacl -Rm u:deploy:rwX,u:www-data:rX /srv/site-content
setfacl -dm u:deploy:rwx,u:www-data:rx /srv/site-content /srv/site-content/releases /srv/site-content/shared

su - deploy
```

### 2. As deploy: access to GitHub

The server needs read-only access to this private repository. A GitHub deploy key
is tied to one repository, so the key used for `support-sv` cannot be reused.
Create a separate key and an SSH host alias for it:

```bash
install -d -m 700 ~/.ssh
if [ ! -f ~/.ssh/site_content_deploy ]; then
  ssh-keygen -t ed25519 -C 'site-content-server' -f ~/.ssh/site_content_deploy -N ''
fi
cat >> ~/.ssh/config <<'CONF'

Host github-site-content
  HostName github.com
  User git
  IdentityFile ~/.ssh/site_content_deploy
  IdentitiesOnly yes
CONF
chmod 600 ~/.ssh/config
cat ~/.ssh/site_content_deploy.pub
```

Add that public key to the `site-content-sv` repository under **Settings → Deploy
keys → Add deploy key**. Leave write access disabled. Keep the private key on the
server.

```bash
git clone --branch master --single-branch \
  github-site-content:nurabiz/site-content-sv.git /srv/site-content/repository
```

On the first connection verify GitHub's SSH host fingerprint before accepting it.

The project uses the Satis repository `https://satis.g-type.net`. Composer's auth
settings for `deploy` (`composer config --global --auth`) are shared with
`support-deploy`; add Satis credentials there only if it requires them.

### 3. As deploy: application settings

```bash
if [ ! -f /srv/site-content/shared/.env.local ]; then
  install -m 640 /srv/site-content/repository/deploy/production.env.example \
    /srv/site-content/shared/.env.local
fi
nano /srv/site-content/shared/.env.local
```

Set the real `DEFAULT_URI`, `APP_SECRET` (for example `openssl rand -hex 32`) and
`DATABASE_URL`. Set `serverVersion` to the actual MySQL version. The database and its
user must already exist, with permission to run migrations. URL-encode special
characters in credentials. To move existing content, import a dump of the current
database before the first deployment.

Create the deployment settings, replacing the example domain with the real one:

```bash
cat > /srv/site-content/shared/deploy.conf <<'CONF'
HEALTH_URL='https://YOUR_DOMAIN/'
PHP_FPM_SERVICE=php8.5-fpm
CONF
chmod 600 /srv/site-content/shared/deploy.conf
```

Configure Nginx using `nginx.conf.example` with the real domain and enable HTTPS.
Its document root must be `/srv/site-content/current/public`; its FPM socket must be
`/run/php/php8.5-fpm.sock`. Validate Nginx configuration before reloading it.

**Restrict access.** The API has no authentication: whoever reaches it can create,
change and delete documents and news. The example denies everyone except the
listed addresses. Allow the servers that call the API (backoffice, website) and
this server's own public IP: the health check requests `HEALTH_URL`, which resolves
to it. `/` returns the current time and needs no database.

### 4. As root: install the deployment command

Leave the `deploy` shell with `exit` to return to root, then run:

```bash
chown deploy:www-data /srv/site-content/shared/.env.local
chmod 640 /srv/site-content/shared/.env.local

cat > /usr/local/bin/site-content-deploy <<'SCRIPT'
#!/usr/bin/env bash
set -euo pipefail
if [[ $(id -un) != deploy ]]; then
  echo 'Run this command as deploy, not root.' >&2
  exit 1
fi
exec flock -w 300 /srv/site-content/.deploy-command.lock bash -c '
  set -e
  git -C /srv/site-content/repository pull --ff-only origin master
  exec bash /srv/site-content/repository/deploy/site-content-deploy.sh
'
SCRIPT
chown root:root /usr/local/bin/site-content-deploy
chmod 755 /usr/local/bin/site-content-deploy
```

### 5. Point the backoffice at the new service

In the backoffice `.env.local`, set `SITE_CONTENT_URL` to this service's URL.

## Each release

Run PHPUnit locally before pushing changes to `master`. Server deployment installs
only production dependencies and performs an HTTP health check after activation.
Back up the database before deploying schema changes.

When a release changes the API that the backoffice uses, deploy this service first,
then the backoffice.

From your workstation, log in as for `support-deploy`:

```bash
ssh -i ~/.ssh/support-deploy deploy@209.38.201.54
```

Then, on the server:

```bash
site-content-deploy
```

No Composer update is performed: the exact versions in `composer.lock` are
installed. The command reports the deployed commit in its release ID.

After extracting the source, the deployment script deletes `REST`, `.idea`, `deploy`,
`tests`, `phpunit.dist.xml`, `bin/phpunit` and environment example files from the
new release. These files stay in `/srv/site-content/repository`. The deployment
command runs from that checkout. `.env` is not tracked in this repository, so the
script creates a base `.env` (`APP_ENV=prod`, `APP_DEBUG=0`) and links the server's
production `.env.local` and shared logs.

## Logs

Each deployment writes its console output to
`/srv/site-content/shared/var/log/deploy-site-content-<timestamp>-<pid>.log`,
including failed attempts. Deployment logs are retained until manually removed.

```bash
ls -lt /srv/site-content/shared/var/log/
```

In production the application logs errors to `php://stderr` as JSON (Monolog), so
they appear in the PHP-FPM log, not in `var/log`. Nginx and PHP-FPM have their own
system logs.

## Recovery

Releases live in `/srv/site-content/releases`; `current` points to the active
release. Settings and logs are shared; cache and dependencies are separate for each
release. If preparation fails, the active release stays untouched. If FPM reload or
the HTTP check fails after switching, the script restores the previous link and
attempts to reload FPM again. A failed first deployment removes `current`.

Migrations are not rolled back. New migrations must remain compatible with the
previous release during deployment. Old releases are retained for manual inspection
and cleanup.

To restore an earlier release manually as `deploy`, replace the placeholder:

```bash
cd /srv/site-content
flock -w 300 .deploy.lock bash -c '
  set -e
  ln -s /srv/site-content/releases/PREVIOUS_RELEASE .rollback-manual
  mv -Tf .rollback-manual current
  sudo -n /usr/bin/systemctl reload php8.5-fpm
'
```

Check the application afterwards. This restores code only, not the database.
