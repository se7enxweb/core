set -e; T=$PWD/tool/check; mkdir -p out; C="composer --no-interaction --no-scripts"; A=$PWD/a; ROOT=$PWD
i=ignores/.github/actions/composer-install/configure-audit-ignores.sh
cd a
grep -q 'PKSA-' composer.json || [ ! -e ../$i ] || bash ../$i "$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
use(){ $C config repositories.checked "{\"type\":\"path\",\"url\":\"$ROOT/$1\",\"options\":{\"symlink\":false,\"versions\":{\"se7enxweb/doctrine-migrations\":\"$VERSION\"}}}"; }
use package-a; $C require --no-update "se7enxweb/doctrine-migrations:$VERSION" "se7enxweb/doctrine-schema:$SCHEMA"
[ $REPO$LINE != user6 ] || $C require --no-update se7enxweb/exponential-platform-dxp-core:6.x-dev
for p in package-a package-b; do echo "$p: $(git -C ../$p log -1 --format=%h)"; done
$C update --no-progress; diff -rq ../package-a/src vendor/se7enxweb/doctrine-migrations/src
cp composer.lock ../out/lock-a.json; cd ..; cp -r a b; cd b
use package-b; $C update --no-progress se7enxweb/doctrine-migrations; diff -rq ../package-b/src vendor/se7enxweb/doctrine-migrations/src
cp composer.lock ../out/lock-b.json; cd ..
n(){ php -r 'foreach(["packages","packages-dev"] as $k) foreach(json_decode(file_get_contents($argv[1]),true)[$k] as $p) echo $p["name"]," ",$p["version"],"\n";' $1 | sort; }
diff <(n out/lock-a.json) <(n out/lock-b.json) && echo "PASS The two installations have the same packages at the same versions, apart from the content of doctrine-migrations." || echo "The installations differ in more than doctrine-migrations."
