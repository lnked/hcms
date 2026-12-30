#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
target=${1:-local}
site=$(mktemp -d)
root="$site/public_html"
mkdir -p "$root/storage"
cp install.php "$root"
server=
cleanup() {
    if [ -n "$server" ]; then kill "$server" || true; fi
    chmod u+w "$site"
    rm -rf "$site"
}
trap cleanup EXIT
start_server() {
    if [ -n "$server" ]; then kill "$server"; wait "$server" || true; fi
    php "$@" -S 127.0.0.1:18734 -t "$root" > "$site/server.log" 2>&1 &
    server=$!
    sleep 1
    kill -0 "$server" || { cat "$site/server.log"; exit 1; }
}
probe() {
    php tests/installer/probe.php "$1" "$site" || { cat "$site/server.log"; exit 1; }
}
case "$target" in
    minimal) start_server -n ;;
    no-gd) start_server -d disable_functions=curl_exec,set_time_limit -d disable_classes=finfo ;;
    *) start_server ;;
esac
probe "$target"
cp -R src "$root/"
probe "$target"
if [ "$target" = full ] || [ "$target" = local ]; then
    touch "$site/storage"
    probe destination
    rm "$site/storage"
    mkdir "$site/storage"
    chmod a-w "$site/storage"
    probe destination
    chmod u+w "$site/storage"
    rmdir "$site/storage"
    chmod a-w "$site" "$root/storage"
    probe readonly
    chmod u+w "$root/storage"
    touch "$root/storage/installed.lock"
    probe installed
    rm "$root/storage/installed.lock"
    chmod u+w "$site" "$root/storage"
    probe "$target"
    start_server -d disable_functions=curl_init -d allow_url_fopen=0
    probe offline
    start_server -d disable_functions=is_executable
    probe no-executable
    start_server -d disable_functions=json_encode
    probe no-json
    touch "$root/.installer-fixture"
    for format in png jpeg gif webp avif; do
        if php -r '
            $write = "image" . $argv[1];
            if (!function_exists($write) || !function_exists("imagecreatefrom" . $argv[1])) exit(1);
            $write(imagecreatetruecolor(8, 8), $argv[2]);
        ' "$format" "$root/fixture.$format"; then
            php -d disable_functions="imagecreatefrom$format" tests/installer/no-gd.php "$root" "$format"
            php -d disable_functions="image$format" tests/installer/no-gd.php "$root" "$format"
        elif [ "$target" = full ]; then
            echo "Missing $format codec" >&2
            exit 1
        fi
    done
    for operation in imagecreatetruecolor imagecopyresampled imagecopy imageflip imagerotate \
        imagealphablending imagesavealpha imagecolorallocatealpha imagefilledrectangle \
        imagesx imagesy getimagesize ob_start ob_get_clean; do
        php -d disable_functions="$operation" tests/installer/no-gd.php "$root" png "$operation"
    done
    if [ -f "$root/fixture.png" ]; then
        cp tests/installer/target-codec.php "$root/"
        start_server -d disable_functions=imagecreatefromjpeg,imagecreatefromwebp,imagecreatefromavif
        php tests/installer/target-codec.php "$root/fixture.png" || { cat "$site/server.log"; exit 1; }
    fi
    mkdir -p "$root/public"
    touch "$root/public/index.php"
    php tests/installer/relocation.php "$root"
fi
