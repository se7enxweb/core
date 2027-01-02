#!/usr/bin/env bash
# One database for Exponential and the platform: Exponential's setup makes it, the platform joins it, both work in it.
# Every step has to succeed. The PHP scripts print the number of their checks, which is compared with the one here:
# a check that is left out is a failure.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
export RESULTS=${GITHUB_WORKSPACE:-$PWD}/results
mkdir -p "$RESULTS"

step() {
    local start=$SECONDS
    echo "== $1"
    shift
    "$@" || { echo "::error::Failed after $((SECONDS - start)) s: $*"; exit 1; }
    echo "== done in $((SECONDS - start)) s"
}

# checks <number> <command>: it has to end well, and to have made exactly this number of checks
checks() {
    local number=$1 out
    shift
    out=$(mktemp)
    "$@" 2>&1 | tee "$out" | cut -c1-600 || return 1
    grep -qx "CHECKS $number" "$out" || { echo "::error::Not $number successful checks"; return 1; }
}

exponential() {
    cd "$EXPONENTIAL_DIR"
    STEP=$1 php bin/php/ezexec.php --siteaccess=admin "$here/exponential.php"
}

platform() {
    cd "$PROJECT_DIR"
    STEP=$1 php "$here/platform.php"
}

console() {
    (cd "$PROJECT_DIR" && php bin/console "$@")
}

refused() {
    ! console exponential:install --no-interaction exponential-oss
}

setup() {
    cd "$EXPONENTIAL_DIR"
    # The manuals are made in the background for half an hour, and are not part of this test
    grep -q '^BuildOnInstall=enabled$' settings/exphelp.ini
    sed -i 's/^BuildOnInstall=enabled$/BuildOnInstall=disabled/' settings/exphelp.ini
    local options=(--db=oracle --db-host=127.0.0.1 --db-name=FREEPDB1 --db-user=site) password=a-long-password
    if [ "$ENGINE" = sqlserver ]; then
        options=(--db=sqlserver --db-host=127.0.0.1 --db-name=site --db-user=site --db-trust-server-certificate)
        password=A-long-Passw0rd
    fi
    # No cron job: the queue of Exponential would write to the tables while they are compared
    # The bar of the setup is one line that is written again and again
    EXP_INSTALL_DB_PASSWORD=$password php bin/php/install.php --apply "${options[@]}" --language=eng-GB --no-crontab \
        --url=http://127.0.0.1:8001 --password=A-long-Admin-2027 > "$RESULTS/setup.log" 2>&1 \
        || { tr '\r' '\n' < "$RESULTS/setup.log" | grep -v '^\[kickstart\] Installing' | tail -80; return 1; }
    tr '\r' '\n' < "$RESULTS/setup.log" | grep -v '^\[kickstart\] Installing' | tail -30
}

configure() {
    cd "$PROJECT_DIR"
    printf '%s\n' APP_ENV=prod APP_DEBUG=0 "APP_SECRET=$(openssl rand -hex 32)" "DATABASE_URL=\"$DATABASE_URL\"" \
        MESSENGER_TRANSPORT_DSN=sync:// MAILER_DSN=null://null SEARCH_ENGINE=legacy > .env.local
    # The storage directory and the languages come from Exponential: doc/exponential-settings.md
    sed -i -e '/^            var_dir: var\/site$/d' -e '/^            languages: \[eng-GB\]$/d' config/packages/ibexa.yaml
    ! grep -nE '^ *(var_dir|languages):' config/packages/ibexa.yaml
    printf 'ibexa:\n    shared_database:\n        exponential_root: %s\n        announce_changes: true\n' \
        "$EXPONENTIAL_DIR" > config/packages/shared_database.yaml
    # [ContentSettings] SharedWithPlatform: Exponential looks for changes of the platform
    sed -i '1a\\n[ContentSettings]\nSharedWithPlatform=enabled\n' "$EXPONENTIAL_DIR/settings/override/site.ini.append.php"
    head -6 "$EXPONENTIAL_DIR/settings/override/site.ini.append.php"
}

tables() {
    (cd "$PROJECT_DIR" && STEP=tables php "$here/platform.php") > "$RESULTS/$1"
    echo "$(wc -l < "$RESULTS/$1") tables"
}

serve() {
    PHP_CLI_SERVER_WORKERS=2 php -d variables_order=EGPCS -S 127.0.0.1:8000 -t "$PROJECT_DIR/public" "$here/router.php" > "$RESULTS/platform.log" 2>&1 &
    (cd "$EXPONENTIAL_DIR" && PHP_CLI_SERVER_WORKERS=2 exec php -S 127.0.0.1:8001 -t "$EXPONENTIAL_DIR" "$here/router.php") > "$RESULTS/exponential.log" 2>&1 &
    sleep 3
}

pages() {
    php "$here/pages.php" "$@"
}

step "Exponential's setup" setup
step 'Exponential makes content, also in its 62nd language' checks 6 exponential make
step 'The settings of the platform' configure
step 'The settings read from Exponential' console exponential:settings:show
step 'The tables before the adoption' tables before.txt
step 'An installation over it is refused' refused
step 'The adoption' console exponential:database:adopt --apply --backup-exists --no-interaction
step 'The tables after it' tables after.txt
step 'No table and no row is lost' checks 2 php "$here/compare-tables.php" "$RESULTS/before.txt" "$RESULTS/after.txt"
step 'The database after it' console exponential:database:check
step 'The search index' console exponential:reindex --processes=1
step 'The caches' console cache:clear
step 'The platform reads and writes' checks 11 platform work
step 'Exponential reads that and writes' checks 9 exponential check
# A script of the platform does not look for changes of Exponential; its pages do, see below
step 'The cache of the platform is cleared' console cache:pool:clear --all
step 'The platform reads that' checks 5 platform last

serve
step 'The pages of both, now in their caches' checks 2 pages 'Written by both' 'Written by both'
step 'The platform changes the name' checks 1 platform rename
sleep 3
step 'Exponential shows the change' checks 2 pages 'Renamed by the platform' 'Renamed by the platform'
step 'Exponential changes the name' checks 1 exponential rename
sleep 3
step 'The platform shows the change' checks 2 pages 'Renamed by Exponential' 'Renamed by Exponential'
step 'The database at the end' console exponential:database:check
echo "All steps are done on $ENGINE"
