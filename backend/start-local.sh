#!/bin/sh
set -eu

# Run from any directory; keep uploaded videos within the application's 100MB limit.
task_backend_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$task_backend_dir/public"
exec php -d upload_max_filesize=100M -d post_max_size=110M \
    -S 127.0.0.1:8000 \
    "$task_backend_dir/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
