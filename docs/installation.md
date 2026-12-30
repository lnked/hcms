# Installation

## Requirements

Перед скачиванием откройте `/install.php` или запросите `GET /install.php?action=status`.
Мастер проверяет **веб-версию PHP**. CLI может использовать другой `php.ini`.
После изменений перезапустите PHP-FPM/Apache либо примените настройки в панели и нажмите **Check again**.

| Проверка | Обязательность | Debian/Ubuntu с PHP 8.3 | RHEL/Fedora | Alpine | Что произойдёт без неё |
|---|---|---|---|---|---|
| PHP ≥ 8.3 | required | php8.3 | php | php83 | Мастер предложит обновление |
| PDO MySQL | required | php8.3-mysql | php-mysqlnd | php83-pdo_mysql | Нельзя подключиться к MySQL/MariaDB |
| JSON | required | php8.3-common | php-common | php83 | Встроен в PHP 8, нужны json_encode и json_decode |
| mbstring | required | php8.3-mbstring | php-mbstring | php83-mbstring | Недоступна обработка строк |
| ZipArchive | required | php8.3-zip | php-pecl-zip | php83-zip | Мастер заблокирует скачивание и распаковку |
| cURL или HTTPS streams | required | php8.3-curl | php-common | php83-curl | Нужен доступ к релизам GitHub |
| Запись и проход по каталогам | required | — | — | — | Мастер перечислит недоступные пути |
| GD | optional | php8.3-gd | php-gd | php83-gd | Недоступны resize, crop и оптимизация |
| fileinfo | optional | php8.3-common | php-common | php83-fileinfo | Загрузка медиа отключена до включения серверной проверки MIME |
| WebP / AVIF | optional | php8.3-gd | php-gd | php83-gd | Нет кодирования в соответствующий формат без libwebp / libavif |

Примеры для репозиториев с PHP 8.3. Выберите пакеты той же версии, что и обработчик сайта.
Для RHEL/Fedora сначала выберите поток PHP ≥ 8.3, для других версий замените суффиксы пакетов.

```bash
# Debian / Ubuntu
sudo apt install php8.3 php8.3-common php8.3-mysql php8.3-mbstring php8.3-zip php8.3-curl php8.3-gd
# RHEL / Fedora
sudo dnf install php php-common php-mysqlnd php-mbstring php-pecl-zip php-gd
# Alpine
apk add php83 php83-pdo_mysql php83-mbstring php83-zip php83-curl php83-gd php83-fileinfo
# macOS (Homebrew)
brew install php@8.3
```

На shared-хостинге выберите PHP 8.3+ для домена и включите модули в панели PHP Extensions.
Если доступны динамические модули, в `php.ini` используйте, например, `extension=pdo_mysql`,
`extension=mbstring`, `extension=zip`, `extension=curl`. При отсутствии cURL нужны OpenSSL,
обёртка `https` и `allow_url_fopen=On`. Готовый релиз не требует Composer и Node.js.
Для сборки из исходников Composer дополнительно требует ext-curl.

PHP нужны права записи и прохода в каталоге установки. Если его имя совпадает с выбранным
веб-каталогом, те же права нужны в родительском каталоге для переноса файлов. Для `public`,
`public_html`, `www` и `htdocs` мастер определяет это автоматически. В обоих местах проверьте
существующие `storage/`, `storage/cache/`, `storage/logs/`, `storage/uploads/` и ограничения `open_basedir`.
Если PHP работает от владельца, для каждого недоступного каталога на Linux/macOS примените
`chmod u+wx -- DIR`, заменив DIR на путь из отчёта. В других случаях настройте группу или ACL
с администратором хостинга. Не давайте всем пользователям права записи.

`requirements.checks` сохраняет булевы значения обязательных проверок. В `requirements.details`
по каждому ID есть `label`, `severity`, `ok`, `actual`, `impact`, `remediation` по платформам и `docs`.
`requirements.ok` учитывает только required. При блокировке мастер возвращает HTTP 422
с `error.code=REQUIREMENTS_FAILED` и отчётом. Если БД недоступна, проверьте host, port, имя БД
и права пользователя через `test-connection` до установки.

Разработчикам. После изменения `src/Core/RequirementsChecker.php` запустите
`php scripts/sync-installer.php` для обновления автономного файла. Тест проверяет совпадение правил.
`sh tests/installer/smoke.sh` запускает временную копию на localhost:18734 без установки.
`sh tests/installer/matrix.sh` последовательно проверяет Docker-образы с минимумом модулей,
без zip, без GD, полную конфигурацию Compose и PHP 8.2. Контейнеры выполняют HTTP-проверки без внешней сети.

## Ideal layout

HTTP **document root** = CMS web folder (`public/` or `public_html/`).  
Код (`src/`, `vendor/`, `.env`, `storage/`) лежит **рядом**, не внутри web root.

```text
/var/www/hcms/           # or /home/user/domain/
  install.php
  src/
  vendor/
  storage/
  .env
  public_html/           # ← document root (CMS_PUBLIC_DIR)
    index.php
    admin/
    .htaccess
```

Admin URL: **`/admin`** (не `/public_html/admin`).

## Shared hosting (`public_html`)

### Вариант A — залили прямо в `public_html` (типичный хостинг)

1. Распакуй релиз **внутрь** `…/public_html/` (рядом окажутся `install.php`, `src/`, `public/`).
2. Открой `/install.php`.
3. Web root folder должен быть **`public_html`** (installer подставит сам, если cwd уже так называется).
4. На complete installer:
   - содержимое `public/` переносит **в текущий** `public_html/` (`index.php`, `admin/`, …);
   - `src/`, `vendor/`, `storage/`, `.env`, `install.php`, … поднимает **на уровень выше** `public_html/`;
   - **не** создаёт вложенный `public_html/public_html`.
5. Document root хостинга остаётся `…/public_html` — менять не нужно.

Итог:

```text
/home/user/domain/
  src/ vendor/ storage/ .env install.php …
  public_html/          # ← docroot
    index.php admin/ .htaccess
```

### Вариант B — проект рядом, web-папка внутри

1. Залей релиз так, чтобы рядом с `src/` была папка `public`.
2. На шаге Application укажи **Web root folder** = `public_html`.
3. Installer переименует `public/` → `public_html/` и пропишет `CMS_PUBLIC_DIR` в `.env`.
4. В панели хостинга document root = `…/public_html`.

Если document root нельзя сменить и он уже = каталог проекта (не `public_html`), корневой `.htaccess` проксирует в `CMS_PUBLIC_DIR` — лучше всё же выставить docroot на web folder.

## Local skip-download

Если клонировал репозиторий и `src/bootstrap.php` есть на диске, шаг Download не качает GitHub.

После `complete` инсталлятор может отправить анонимный ping (version / PHP / OS). Opt-out и приёмник: [install-telemetry.md](install-telemetry.md).

### PHP GD / AVIF

Для ресайза, crop и `encodeFormat` / Optimize → WebP|AVIF нужен PHP extension **gd**.
AVIF (`imageavif` / `imagecreatefromavif`) — только если GD собран с **libavif**; без него UI не предлагает AVIF (`GET /admin/api/media/capabilities`), а прямой запрос даёт 422, не fatal. WebP — аналогично (`imagewebp`).

Проверка: `php -r 'var_export(function_exists("imageavif"));'` или `gd_info()["AVIF Support"]`.
На Debian/Ubuntu часто нужен пакет вроде `php8.3-gd` собранный с libavif, либо свой PHP build `--with-avif`. Shared-хостинг без libavif → используй WebP.

```bash
composer install
npm run build --prefix frontend
# optional: CMS_PUBLIC_DIR=public_html npm run build --prefix frontend
php -S 127.0.0.1:8080 -t public public/router.php
```
