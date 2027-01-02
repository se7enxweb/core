#!/usr/bin/env bash
# Starts the server and makes an empty database with a user of its own.
set -euo pipefail

wait_for() {
    for try in $(seq 1 90); do
        "$@" > /dev/null 2>&1 && return 0
        sleep 2
    done
    echo "::error::The database does not answer"
    docker logs --tail 40 database
    exit 1
}

case $ENGINE in
sqlserver)
    docker run -d --name database -p 1433:1433 -e ACCEPT_EULA=Y -e MSSQL_SA_PASSWORD=Testdb-2022 mcr.microsoft.com/mssql/server:2022-latest
    sql() { docker exec -i database /opt/mssql-tools18/bin/sqlcmd -C -b -S 127.0.0.1 -U sa -P Testdb-2022 "$@"; }
    wait_for sql -Q 'SELECT 1'
    sql <<'SQL'
SELECT @@VERSION;
GO
CREATE DATABASE site;
GO
ALTER DATABASE site SET READ_COMMITTED_SNAPSHOT ON;
ALTER DATABASE site SET RECOVERY SIMPLE;
GO
CREATE LOGIN site WITH PASSWORD = 'A-long-Passw0rd';
GO
USE site;
CREATE USER site FOR LOGIN site;
ALTER ROLE db_owner ADD MEMBER site;
GO
SQL
    ;;
oracle)
    docker run -d --name database -p 1521:1521 -e ORACLE_PASSWORD=oracle gvenzl/oracle-free:23-slim-faststart
    wait_for docker exec database healthcheck.sh
    docker exec -i database sqlplus -S -L system/oracle@127.0.0.1:1521/FREEPDB1 <<'SQL'
WHENEVER SQLERROR EXIT 1
SELECT banner_full FROM v$version;
CREATE USER site IDENTIFIED BY "a-long-password";
GRANT CREATE SESSION, CREATE TABLE, CREATE SEQUENCE, CREATE VIEW, CREATE TRIGGER, CREATE PROCEDURE TO site;
ALTER USER site DEFAULT TABLESPACE users QUOTA UNLIMITED ON users;
SQL
    ;;
*)
    echo "::error::No such database: $ENGINE"
    exit 1
    ;;
esac
