#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
for target in minimal no-zip no-gd full old-php; do
    image="hcms-installer:$target"
    if [ "$target" = old-php ]; then
        image=php:8.2-cli-bookworm
    else
        docker build --target "$target" -t "$image" - < Dockerfile
    fi
    docker run --rm --network none -e HCMS_TEST_OFFLINE=1 --user 1000:1000 \
        -v "$PWD/install.php:/fixture/install.php:ro" \
        -v "$PWD/src:/fixture/src:ro" \
        -v "$PWD/tests/installer:/fixture/tests/installer:ro" \
        "$image" sh /fixture/tests/installer/smoke.sh "$target"
done
