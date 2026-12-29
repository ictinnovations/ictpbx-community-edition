#!/bin/bash
# Wait until MariaDB and PostgreSQL accept connections, then run the command.
# supervisord cannot express that one program depends on another, so without
# this the first API requests fail with "connection refused". Gives up after a
# minute and starts anyway: a readable error beats a silent hang.
set -u

for _ in $(seq 1 60); do
  if (exec 3<>/dev/tcp/127.0.0.1/3306) 2>/dev/null && (exec 3<>/dev/tcp/127.0.0.1/5432) 2>/dev/null; then
    break
  fi
  sleep 1
done

exec "$@"
