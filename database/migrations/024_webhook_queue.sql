ALTER TABLE cms_webhook_deliveries
    ADD COLUMN event_id CHAR(32) NULL,
    ADD COLUMN object_key VARCHAR(64) NULL,
    ADD COLUMN first_delivery_id BIGINT UNSIGNED NULL,
    ADD COLUMN available_at BIGINT UNSIGNED NULL,
    ADD COLUMN lease_token CHAR(32) NULL,
    ADD COLUMN target_hash CHAR(64) NULL,
    ADD INDEX idx_webhook_due (status, available_at, id),
    ADD INDEX idx_webhook_order (webhook_id, object_key, status, first_delivery_id);
