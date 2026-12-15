#!/bin/sh
set -eu
export APP_ENV=production DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=1 DB_URL=''
# Boot only. No connection to a database is required.
for user in '' root ADMIN postgres sa dba '*' '%' url; do
    export DB_USERNAME="$user"
    if [ "$user" = url ]; then
        export DB_URL='mysql://%72oot@127.0.0.1:1/isolated'
    fi
    if result=$(php artisan --version 2>&1) || ! echo "$result" | grep -q 'dedicated non-administrative'; then
        echo "Unexpected production boot result for '$user'" >&2
        exit 1
    fi
done
DB_URL='' DB_USERNAME=tms_export php artisan --version
echo '9 unsafe configurations refused and dedicated username accepted'
