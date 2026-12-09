FROM postgres:17-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends pgbackrest \
 && rm -rf /var/lib/apt/lists/* \
 && groupmod -g 2999 postgres \
 && usermod -u 2999 -g 2999 postgres \
 && mkdir -p /var/log/pgbackrest /var/lib/pgbackrest /var/spool/pgbackrest /tmp/pgbackrest \
 && chown -R postgres:postgres /var/lib/postgresql /var/run/postgresql /var/log/pgbackrest /var/lib/pgbackrest /var/spool/pgbackrest /tmp/pgbackrest
