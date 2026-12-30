# Webhooks

Админка: **Settings → Webhooks** (`/admin/settings/webhooks`).  
Нужна роль с capability `settings.write` (обычно `admin`).

Исходящие HTTP POST на ваш endpoint при изменениях контента. Тело подписано **HMAC-SHA256** (`X-HCMS-Signature`). До ответа клиенту Event Bus сохраняет намерения доставки в `cms_webhook_deliveries`. HTTP-процесс не отправляет эти события и не ждёт повторов. Для доставки настройте **`php cms webhooks:run`**. Кнопка Test и синхронные request hooks работают без очереди.

## Запуск и обновление

После установки или обновления примените системные миграции, включая `024_webhook_queue.sql`, до переключения HTTP-процессов. Штатное обновление выполняет их автоматически. Для ручного развёртывания используйте `php scripts/apply-pending-migrations.php`.

В панели shared-хостинга создайте задание cron с PHP CLI 8.3+ от пользователя приложения. Настройте абсолютные пути к PHP и проекту. Постоянный процесс и отдельный брокер не нужны.

```cron
* * * * * cd /home/user/hcms && /usr/bin/php cms webhooks:run --limit=10
```

За запуск обработчик разбирает до `--limit` готовых попыток (по умолчанию 10), включая восстановление и отмену, затем завершается. Без регулярного запуска доставки остаются в `pending`. Интервалы 1 и 2 секунды отсчитываются от предыдущего отказа. Обработчик не ждёт наступления срока, поэтому с минутным cron повтор обычно произойдёт на следующей минуте. Для меньших задержек запускайте команду чаще. Разрешены параллельные запуски. Синхронизируйте системное время на узлах.

- Каждая подписка обрабатывает события одной записи в порядке постановки, включая повторы. Остальные записи могут обрабатываться независимо.
- После прерывания аренда истекает через 30 секунд. Следующий запуск отмечает неизвестный результат как неудачную попытку и, если остались попытки, планирует повтор. Получатель мог уже обработать запрос. После проверки подписи дедуплицируйте по `X-HCMS-Event-Id`, общему для всех адресатов и попыток одного события. `X-HCMS-Delivery-Id` обозначает отдельную попытку.
- Если к моменту отправки подписка отключена, событие исключено или изменились URL, ресурс, формат, заголовки либо секрет, обработчик завершает старое задание с ошибкой без отправки. Удаление подписки удаляет её журнал и задания.
- Запись контента и постановка в очередь выполняются раздельно. При отказе записи очереди CMS сохраняет результат уже выполненной операции и пишет `Webhook enqueue failed` в журнал PHP. Такое событие автоматически не восстановится.
- Для отката приостановите запись контента, дождитесь завершения очереди (`SELECT COUNT(*) FROM cms_webhook_deliveries WHERE status = 'pending' AND available_at IS NOT NULL` вернёт 0), выключите cron и верните предыдущую версию. Дополнительные nullable-колонки оставьте. Старые и ручные попытки без срока запуска обработчик пропускает. Старые HTTP-процессы продолжают доставлять синхронно после ответа, поэтому для сохранения порядка избегайте смешанной записи во время переключения.

## UI

1. **Создать** webhook: имя, URL, секрет (можно сгенерировать), **preset** (опционально), события, опционально фильтр ресурса, статус.
2. Пресеты ISR/CDN подставляют `events` + `payloadMode` (можно потом поменять вручную).
3. Оставить `status=active`.
4. Нажать **Test** — синхронный POST с событием `webhook.test` (без ретраев).
5. Клик по имени → лог **Deliveries** (event, status, attempt, HTTP code, duration).
6. Enable/Disable без удаления; Delete — с confirm.

| поле | описание |
|------|----------|
| `name` | название в админке (≤120) |
| `url` | `http(s)://…` endpoint (≤2048) |
| `secret` | ключ HMAC; при create пустой → авто `64` hex; при edit пустой → не менять |
| `preset` | `null` / `vercel_deploy` / `netlify_build` / `cloudflare_purge` / `fastly_purge` |
| `payloadMode` | `hcms` (полный JSON) \| `empty` (`{}` для build hooks) \| `surrogate_keys` (`tags` + `surrogate_keys` из `slug`) |
| `headers` | доп. HTTP-заголовки (object string→string); `X-HCMS-*` игнорируются |
| `events` | один или несколько из whitelist |
| `resourceId` | `null` = все ресурсы; иначе только этот resource |
| `status` | `active` \| `disabled` |

### Пресеты (revalidation)

| preset | payloadMode | типичные events | куда указывать URL |
|--------|-------------|-----------------|-------------------|
| `vercel_deploy` | `empty` | create/update/delete/published | Vercel Deploy Hook |
| `netlify_build` | `empty` | то же | Netlify Build Hook |
| `cloudflare_purge` | `surrogate_keys` | update/delete/published | Cloudflare purge API; в `headers` — `Authorization: Bearer …` |
| `fastly_purge` | `surrogate_keys` | то же | Fastly purge; auth в `headers` |
| custom | `hcms` | на выбор | ваш handler |

Surrogate keys совпадают с заголовком `Surrogate-Key: {slug}` на public GET ([api.md](api.md)).

## События

| event | когда |
|-------|--------|
| `entry.created` | create записи (admin или Content API) |
| `entry.updated` | update / restore revision |
| `entry.deleted` | delete / bulk delete |
| `entry.submitted` | workflow: статус → `in_review` |
| `entry.published` | workflow: статус → `published` |
| `entry.unpublished` | workflow: статус → `draft` (и прочие не-published) |
| `resource.published` | publish ресурса (создание таблицы) |
| `webhook.test` | только кнопка Test / `POST …/test` (не выбирается в форме) |

Фильтр: webhook `active` + event ∈ `events` + (`resourceId` пуст или совпадает).

## Доставка

- Method: `POST`
- Timeout: **5s**
- Success: HTTP **2xx**
- Retries: до **3** попыток, backoff `0s / 1s / 2s` (test — 1 попытка)
- Body: JSON (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`)

### Заголовки

Ручной тест не содержит `X-HCMS-Event-Id`.

```http
Content-Type: application/json; charset=utf-8
X-HCMS-Event: entry.created
X-HCMS-Signature: sha256=<hmac_hex>
X-HCMS-Event-Id: b84a8882749f6bba05cc097ad80526d2
X-HCMS-Delivery-Id: 42
User-Agent: HCMS-Webhooks/1.0
```

Подпись: `sha256=` + `HMAC-SHA256(raw_body, secret)` в hex. Считать по **точному** сырому body, не по пересериализованному JSON.

## Payload

### `entry.created` / `entry.updated`

```json
{
  "resourceId": 12,
  "slug": "demo_articles",
  "entry": {
    "id": 42,
    "title": "Hello",
    "slug": "hello",
    "createdAt": "2026-09-07T12:00:00+00:00",
    "updatedAt": "2026-09-07T12:00:00+00:00"
  }
}
```

`entry` — полный объект записи из query layer (поля ресурса + системные).

В payload также есть `meta`:

```json
{
  "ip": "203.0.113.10",
  "userAgent": "Mozilla/5.0 …",
  "origin": "https://site.example",
  "source": "public"
}
```

`source`: `public` | `admin` | `inbound`.

Если запись пришла через кастомный API ресурса (`/api/{slug}/{apiSlug}`), в payload добавляется `apiSlug` — и в `entry.created` / `entry.updated`, и в `entry.deleted`. Сам `entry` при этом ограничен проекцией полей этого API.

### `entry.deleted`

```json
{
  "resourceId": 12,
  "slug": "demo_articles",
  "entryId": 42
}
```

### `resource.published`

```json
{
  "resourceId": 12,
  "resource": {
    "id": 12,
    "key": "demo_articles",
    "label": "Articles",
    "status": "published"
  }
}
```

### `webhook.test`

```json
{
  "test": true,
  "webhookId": 1,
  "resourceId": null,
  "sentAt": "2026-09-07T12:00:00+00:00"
}
```

## Admin API

Bearer admin-токен. Capability: `settings.write`.

```http
GET    /admin/api/webhooks
POST   /admin/api/webhooks
GET    /admin/api/webhooks/{id}
PATCH  /admin/api/webhooks/{id}
DELETE /admin/api/webhooks/{id}
GET    /admin/api/webhooks/{id}/deliveries
POST   /admin/api/webhooks/{id}/test
```

⚠️ В ответах CRUD **secret отдаётся целиком** (не masked) — храните аккуратно.

### Создать

```bash
curl -X POST https://api.2js.ru/admin/api/webhooks \
  -H "Authorization: Bearer <admin_token>" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Production sync",
    "url": "https://example.com/hooks/hcms",
    "secret": "replace-me-with-long-secret",
    "events": ["entry.created", "entry.updated", "entry.deleted"],
    "resourceId": null,
    "status": "active"
  }'
```

```js
const res = await fetch('https://api.2js.ru/admin/api/webhooks', {
  method: 'POST',
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    Authorization: 'Bearer <admin_token>',
  },
  body: JSON.stringify({
    name: 'Production sync',
    url: 'https://example.com/hooks/hcms',
    secret: 'replace-me-with-long-secret',
    events: ['entry.created', 'entry.updated', 'entry.deleted'],
    resourceId: null,
    status: 'active',
  }),
})
const { data } = await res.json()
// data.id, data.secret, …
```

Только один ресурс:

```json
{
  "name": "Articles only",
  "url": "https://example.com/hooks/articles",
  "events": ["entry.created", "entry.updated"],
  "resourceId": 12,
  "status": "active"
}
```

(`secret` можно не слать — сгенерируется.)

### Обновить / выключить

```bash
curl -X PATCH https://api.2js.ru/admin/api/webhooks/1 \
  -H "Authorization: Bearer <admin_token>" \
  -H "Content-Type: application/json" \
  -d '{ "status": "disabled" }'
```

Пустой `secret` в PATCH → секрет не меняется.

### Test

```bash
curl -X POST https://api.2js.ru/admin/api/webhooks/1/test \
  -H "Authorization: Bearer <admin_token>"
```

```js
const res = await fetch('https://api.2js.ru/admin/api/webhooks/1/test', {
  method: 'POST',
  headers: {
    Accept: 'application/json',
    Authorization: 'Bearer <admin_token>',
  },
})
const { data } = await res.json()
// { id, event: 'webhook.test', status: 'success'|'failed', responseCode, … }
```

### Deliveries

```bash
curl -s https://api.2js.ru/admin/api/webhooks/1/deliveries \
  -H "Authorization: Bearer <admin_token>"
```

Лимит по умолчанию ~50 (cap 200). Поля: `event`, `status` (`pending`/`success`/`failed`), `attempt`, `responseCode`, `durationMs`, `errorMessage`, `createdAt`.

## Приёмник: проверка подписи

Отвечайте **2xx быстро**. Тяжёлую работу — в очередь. Иначе CMS сделает до 3 ретраев.

### Node.js (Express)

```js
import express from 'express'
import crypto from 'node:crypto'

const SECRET = process.env.HCMS_WEBHOOK_SECRET
const app = express()

// нужен raw body — не parse JSON до проверки
app.post(
  '/hooks/hcms',
  express.raw({ type: 'application/json' }),
  (req, res) => {
    const body = req.body.toString('utf8')
    const expected =
      'sha256=' +
      crypto.createHmac('sha256', SECRET).update(body, 'utf8').digest('hex')
    const got = req.get('X-HCMS-Signature') || ''

    const a = Buffer.from(expected)
    const b = Buffer.from(got)
    if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) {
      return res.status(401).send('invalid signature')
    }

    const event = req.get('X-HCMS-Event')
    const deliveryId = req.get('X-HCMS-Delivery-Id')
    const payload = JSON.parse(body)

    // ack сразу
    res.status(200).json({ ok: true })

    switch (event) {
      case 'entry.created':
      case 'entry.updated':
        // payload.slug, payload.entry
        break
      case 'entry.deleted':
        // payload.entryId
        break
      case 'resource.published':
        // payload.resource
        break
      case 'webhook.test':
        break
    }

    console.log('delivery', deliveryId, event)
  },
)

app.listen(3000)
```

### PHP

```php
<?php
$secret = getenv('HCMS_WEBHOOK_SECRET');
$body = file_get_contents('php://input');
$got = $_SERVER['HTTP_X_HCMS_SIGNATURE'] ?? '';
$expected = 'sha256=' . hash_hmac('sha256', $body, $secret);

if (!hash_equals($expected, $got)) {
    http_response_code(401);
    exit('invalid signature');
}

$event = $_SERVER['HTTP_X_HCMS_EVENT'] ?? '';
$payload = json_decode($body, true);

http_response_code(200);
header('Content-Type: application/json');
echo json_encode(['ok' => true]);

// дальше — очередь / обработка $event + $payload
```

### Локальный debug (webhook.site / ngrok)

1. Поднимите публичный URL на localhost (`ngrok http 3000`).
2. Создайте webhook с этим URL и нужными events.
3. **Test** в админке → смотрите headers + body.
4. Создайте/обновите entry в ресурсе → `entry.*`.

## Типичные сценарии

**Инвалидация кэша сайта** — `entry.updated` + `entry.deleted` на конкретный `resourceId`, в handler сбросить CDN/ISR по `slug`/`entry.id`.

**Поиск / индекс** — `entry.created|updated` upsert в Elasticsearch/Meilisearch; `entry.deleted` — delete by `entryId`.

**Синк в другую систему** — все `entry.*` без фильтра ресурса; идемпотентность по `X-HCMS-Event-Id`.

## Ошибки Admin API

| код | HTTP | когда |
|-----|------|--------|
| `VALIDATION_ERROR` | 422 | пустой name/url/events, битый URL, неизвестный event/resource |
| `UNAUTHORIZED` | 401 | нет admin-токена |
| `FORBIDDEN` | 403 | нет `settings.write` |
| `NOT_FOUND` | 404 | неизвестный `{id}` |

## Audit

В audit log: `webhook.created` / `updated` / `deleted` / `tested`.
