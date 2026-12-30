# Schema

Fields are first-class entities in `cms_fields` with stable numeric `id`.

## Admin API

```text
GET  /admin/api/field-types
GET  /admin/api/resources/:id/fields
PUT  /admin/api/resources/:id/fields   # replace full schema
POST /admin/api/resources/:id/fields
PATCH /admin/api/fields/:id
DELETE /admin/api/fields/:id
```

`GET /admin/api/field-types` returns rich descriptors:

```json
[
  {
    "name": "string",
    "label": "string",
    "widget": "text",
    "defaultConfig": { "maxLength": 255 },
    "configSchema": {}
  }
]
```

Built-in types: string, text, richtext, integer, float, boolean, date, datetime, email, url, uuid, json, enum, slug, image, file, relation, blocks.

### Relations

For a `relation` field, set `config.relatedSlug` to the target resource slug.
`config.cardinality` defaults to `manyToOne`. The optional `config.labelField` selects
the target field used for display (schema default: `id`).

| `cardinality` | Other required `config` keys | Storage |
| --- | --- | --- |
| `manyToOne` | `relatedSlug` | Indexed `BIGINT UNSIGNED` column holding the target ID |
| `oneToOne` | `relatedSlug` | `BIGINT UNSIGNED` column with a `UNIQUE` index |
| `oneToMany` | `relatedSlug`, `foreignKey` | Virtual inverse relation with no local column. The server enforces `writable: false`. |
| `manyToMany` | `relatedSlug` | Join table `res_{ownerSlug}_{field}` with `left_id` (owner) and `right_id` (target) |

For example, if `articles.author_id` points to `authors`, define the inverse field
on `authors` with `{ "cardinality": "oneToMany", "relatedSlug": "articles", "foreignKey": "author_id" }`
in `config`. Change the link by writing `author_id` on the article.

Publish the target before saving a relation through the admin field endpoints.
A missing or unpublished target returns `422` with an `error.fields` key of
`fields.<index>.config.relatedSlug` for `PUT` or `config.relatedSlug` for `POST` and `PATCH`.
Package import reports these targets in `warnings` so resources can be imported in any order.

### Blocks

`config.components` maps component type → nested field specs. Legacy form is a bare array; preferred form includes a label:

```json
{
  "components": {
    "hero": {
      "label": "Hero",
      "fields": [
        { "name": "title", "type": "string", "required": true, "nullable": false, "config": { "maxLength": 120 } },
        { "name": "body", "type": "richtext", "required": false }
      ]
    }
  }
}
```

Values are `[{ "type": "hero", "title": "…", "body": "…" }, …]`. Nested `blocks` are forbidden. Validation errors use paths `field.index.nested` (e.g. `content.0.title`).

Schema Builder UI: drag & drop reorder, inline settings, Save schema → `PUT .../fields`.

## Plugin field types (no marketplace)

Extend without editing the core registry constructor:

1. **`extensions/<name>/manifest.php`** — `require_once` your class file and `return [Fully\Qualified\Type::class]`.
2. **`composer.json` → `extra.hcms.field-types`** — list of class-strings (must be autoloadable).

Implement `Cms\Fields\FieldType` (usually extend `AbstractFieldType`):

- `name()`, `label()`, `widget()`
- `sqlType($config)` — SQL fragment or `null` (virtual)
- `usesCustomCast()` + `castValue()` for validation
- `defaultConfig()` / `validateConfig()` / `configSchema()`

Example shipped in-tree: [`extensions/color`](../extensions/color) (`type: color`, hex `#RGB` / `#RRGGBB`).

Admin UI: unknown plugin types use a JSON config editor and a JSON/text value control (no iframe widgets).

## Migrations

Publish / `POST /admin/api/resources/:id/migrate` creates or alters `res_{slug}` from the field schema.

Both publish and migrate check the full plan for the resource before any DDL.
If the plan contains `drop_field`, `change_type` or `drop_m2m_join` (deleting a join
table and its links), the request requires `{ "confirmDestructive": true }`.

With confirmation omitted or false, a destructive plan returns `422 VALIDATION_ERROR`.
No steps run, including non-destructive ones, and `schema_version` stays unchanged.
Previously saved field definitions remain in place. Review the schema before retrying
with confirmation. Once execution starts, MySQL DDL can commit individual steps
even if a later step fails.
