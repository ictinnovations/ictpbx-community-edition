#!/bin/bash
# Wait until MariaDB and PostgreSQL accept connections, then run the command.
# supervisord cannot express that one program depends on another, so without
# this the first API requests fail with "connection refused". Gives up after a
# minute and starts anyway: a readable error beats a silent hang.
#
# With --php-fpm, also wait for php-fpm's socket, so httpd never serves the
# panel while /api still answers 503.
set -u

wait_fpm=0
if [ "${1:-}" = "--php-fpm" ]; then
  wait_fpm=1
  shift
fi

for _ in $(seq 1 60); do
  if (exec 3<>/dev/tcp/127.0.0.1/3306) 2>/dev/null && (exec 3<>/dev/tcp/127.0.0.1/5432) 2>/dev/null; then
    break
  fi
  sleep 1
done

if [ "$wait_fpm" = 1 ]; then
  for _ in $(seq 1 60); do
    [ -S /run/php-fpm/www.sock ] && break
    sleep 1
  done
fi

exec "$@"
