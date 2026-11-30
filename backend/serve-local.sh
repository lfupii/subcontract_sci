#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/public"
exec php \
  -d upload_max_filesize=64M \
  -d post_max_size=70M \
  -d memory_limit=1024M \
  -S "${SCI_SUBCONT_HOST:-127.0.0.1}:${SCI_SUBCONT_PORT:-8000}" \
  ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
