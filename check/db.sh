# db.sh start IMAGE | new NAME | file NAME FILE ; "url NAME" prints the address
set -e; M="mysql -h127.0.0.1 -uroot -proot"; export PGPASSWORD=postgres; P="psql -h 127.0.0.1 -U postgres -v ON_ERROR_STOP=1 -q"
case $1 in
start) case $2 in postgres*) docker run -d --name db -p 5432:5432 -e POSTGRES_PASSWORD=postgres $2;; *) docker run -d --name db -p 3306:3306 -e MYSQL_ROOT_PASSWORD=root -e MARIADB_ROOT_PASSWORD=root $2;; esac
  for i in $(seq 90); do if [ $DB = postgres ]; then $P -c 'select 1' >/dev/null 2>&1 && exit 0; else $M -e 'select 1' >/dev/null 2>&1 && exit 0; fi; sleep 2; done; docker logs db | tail; exit 1;;
url) if [ $DB = sqlite ]; then echo "sqlite://i@i//tmp/$2.db"; else printf "$URL\n" $2; fi;;
new) case $DB in sqlite) [ ! -e /tmp/$2.db ] || rm /tmp/$2.db;; postgres) $P -c "drop database if exists $2" -c "create database $2" 2>/dev/null;; *) $M -e "drop database if exists $2; create database $2 character set utf8mb4 collate utf8mb4_unicode_520_ci" 2>/dev/null;; esac;;
file) case $DB in sqlite) sqlite3 -bail /tmp/$2.db < $3;; postgres) $P -d $2 -f $3 >/dev/null;; *) $M --default-character-set=utf8mb4 $2 < $3;; esac;;
esac
