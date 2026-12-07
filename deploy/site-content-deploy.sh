#!/usr/bin/env bash
set -Eeuo pipefail
umask 0007

root=${DEPLOY_ROOT:-/srv/site-content}
[[ "$root" =~ ^/[a-zA-Z0-9_/-]+$ && "$root" != / ]] || exit 2
[[ -f "$root/shared/deploy.conf" ]] || { echo 'Missing shared/deploy.conf' >&2; exit 1; }
# This file is maintained by the deployment user on the server.
source "$root/shared/deploy.conf"
health_url=${HEALTH_URL:?Set HEALTH_URL in shared/deploy.conf}
fpm_service=${PHP_FPM_SERVICE:-php8.5-fpm}
[[ "$health_url" == https://* || "$health_url" == http://* ]] || exit 2
[[ "$fpm_service" =~ ^php[0-9]+\.[0-9]+-fpm$ ]] || exit 2
repository="$root/repository"

mkdir -p "$root/releases" "$root/shared/var/log"
exec 9>"$root/.deploy.lock"
flock -w 300 9

deploy_log="$root/shared/var/log/deploy-site-content-$(date -u +%Y%m%d%H%M%S)-$$.log"
touch "$deploy_log"
chmod 640 "$deploy_log"
exec > >(tee -a "$deploy_log") 2>&1
echo "Deployment log: $deploy_log"
git -C "$repository" fetch origin master
commit=$(git -C "$repository" rev-parse 'FETCH_HEAD^{commit}')
release_id="$commit-$(date -u +%Y%m%d%H%M%S)-$$"
release="$root/releases/$release_id"
[[ -f "$root/shared/.env.local" ]] || { echo 'Missing shared/.env.local' >&2; exit 1; }
[[ ! -e "$release" ]] || { echo 'Release already exists' >&2; exit 1; }
[[ ! -e "$root/current" || -L "$root/current" ]] || { echo "current must be a symlink" >&2; exit 1; }
previous=''
if [[ -L "$root/current" ]]; then
    previous=$(readlink -f "$root/current")
fi
switched=false

reload_php() {
    sudo -n /usr/bin/systemctl reload "$fpm_service"
}

recover() {
    local status=$?
    trap - ERR
    if [[ "$switched" == true ]]; then
        if [[ -n "$previous" && -d "$previous" ]]; then
            ln -s "$previous" "$root/.rollback-$release_id"
            mv -Tf "$root/.rollback-$release_id" "$root/current"
            reload_php || true
            echo "Restored previous release: $previous" >&2
        else
            rm -f "$root/current"
            reload_php || true
            echo 'First deployment failed; no previous release exists.' >&2
        fi
    fi
    echo 'Deployment failed. Database migrations are not rolled back.' >&2
    exit "$status"
}
trap recover ERR

mkdir "$release"
git -C "$repository" archive "$commit" | tar -x -C "$release"
# .env is not tracked here; Symfony Dotenv needs a base file even when all
# settings live in .env.local.
if [[ ! -f "$release/.env" ]]; then
    printf '%s\n' 'APP_ENV=prod' 'APP_DEBUG=0' > "$release/.env"
fi
cd "$release"

# Remove development-only files before preparing the production release.
rm -rf -- "$release/REST" "$release/rest" "$release/.idea" "$release/deploy" "$release/tests" \
    "$release/.phpunit.cache" "$release/var/cache" "$release/var/log"
rm -f -- "$release/phpunit.dist.xml" "$release/bin/phpunit" "$release/.env.test" "$release/.env.dev" \
    "$release/.env.example" "$release/env.example" "$release/.env.test.example"
ln -s "$root/shared/.env.local" "$release/.env.local"
mkdir -p "$release/var/cache"
ln -s "$root/shared/var/log" "$release/var/log"
chmod -R g+rX,g-w,o-rwx "$release"
# Never follow the shared log link when configuring a new release.
chmod -R g+rwX "$release/var"
setfacl -RPm u:www-data:rwX "$release/var"
setfacl -dm u:www-data:rwx "$release/var" "$release/var/cache"
# Only the owner (or root) can chmod/setfacl a file, so skip files PHP-FPM owns.
find -P "$root/shared/var" -user "$(id -un)" ! -type l \
    -exec chmod g+rwX {} + \
    -exec setfacl -m u:deploy:rwX,u:www-data:rwX {} +
find -P "$root/shared/var" -user "$(id -un)" -type d \
    -exec setfacl -dm u:deploy:rwx,u:www-data:rwx {} +
export APP_ENV=prod APP_DEBUG=0
composer install --no-dev --prefer-dist --no-interaction --no-progress \
    --no-scripts --optimize-autoloader --classmap-authoritative
composer check-platform-reqs --no-dev
php bin/console cache:clear --env=prod --no-debug
php bin/console assets:install public --env=prod --no-debug
php bin/console doctrine:migrations:migrate --env=prod --no-interaction --allow-no-migration

ln -s "$release" "$root/.current-$release_id"
mv -Tf "$root/.current-$release_id" "$root/current"
switched=true
reload_php
http_status=$(curl --fail --silent --show-error --retry 8 --retry-delay 2 --retry-all-errors \
    --connect-timeout 5 --max-time 10 --output /dev/null --write-out '%{http_code}' "$health_url")
[[ "$http_status" =~ ^2[0-9]{2}$ ]]
trap - ERR
echo "Deployed $release_id"
