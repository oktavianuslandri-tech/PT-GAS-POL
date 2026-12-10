# ms_07 Supplier (PHP)

Supplier master data, supplier product offers, and the purchase-order lifecycle. Requires PHP 8.1+, PDO MySQL, and MySQL 8.0.16+ (for enforced `CHECK` constraints). The outbox relay also requires PHP cURL.

## Setup

1. Import [`database/schema.sql`](database/schema.sql) into MySQL, or run `php bin/setup-database.php`.
2. If `.env` does not exist, generate it with `php bin/generate-env.php`. The script refuses to overwrite an existing file. Set database credentials, `SUPPLIER_ADMIN_ID` to the supplier UUID, and `EVENT_PUBLISH_URL`. Keep `.env` private and never commit it.
3. Configure Apache to allow `.htaccess` overrides and enable `mod_rewrite`, or run `php -S 127.0.0.1:8086 index.php` for local development.
4. Configure the gateway `UPSTREAM_SUPPLIER` URL to point at this service. The gateway forwards trusted `X-Role` and `X-Supplier-Id` headers; set `TRUST_GATEWAY_HEADERS=true` only when this service is reachable exclusively through a trusted gateway/network. Direct requests can use the configured bearer tokens; set `SUPPLIER_ADMIN_ID` to bind the direct supplier-admin token to exactly one supplier.

### Windows scheduled publisher

Run the relay periodically, for example every minute with Windows Task Scheduler:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "bin\publish-outbox.ps1"
```

Configure the task to run from the project directory and enable task history or
redirect output to a protected log location so failures are visible.

All API responses are JSON. Admin users have role `SUPPLIER_ADMIN`; their requests must be scoped with `X-Supplier-Id`. Events use a separate `EVENT_CONSUMER_TOKEN`.

## Production readiness

- Serve the API over HTTPS. If `TRUST_GATEWAY_HEADERS=true`, restrict network
  access so only the trusted gateway can reach this service; otherwise use the
  direct bearer-token configuration.
- Use a dedicated database account with only the permissions the service needs,
  restrict database network access, and establish backups with a tested restore
  procedure.
- Generate long random tokens, keep `.env` out of source control, and rotate
  credentials when access changes.
- Schedule the outbox publisher and monitor pending events and `last_error`.
  Delivery is at-least-once, so the receiving service must deduplicate by event
  ID.

  ```sql
  SELECT status, COUNT(*) AS event_count
  FROM outbox_events
  GROUP BY status;

  SELECT id, event_type, attempts, available_at, last_error
  FROM outbox_events
  WHERE status = 'PENDING'
  ORDER BY available_at, created_at;
  ```

- Before enabling end-to-end cancellation, update the Warehouse consumer and
  migrate existing Warehouse databases to support the `CANCELLED` purchase
  request status.

## Endpoints

| Method | Path | Authorization |
|---|---|---|
| GET, POST | `/suppliers` | OWNER |
| GET, PUT, PATCH, DELETE | `/suppliers/{id}` | OWNER |
| GET, POST | `/supplier-products` | OWNER, SUPPLIER_ADMIN |
| GET, PUT, PATCH, DELETE | `/supplier-products/{id}` | OWNER, SUPPLIER_ADMIN |
| GET | `/supplier-products?commodity_id=` | WAREHOUSE_MANAGER |
| GET | `/purchase-orders`, `/purchase-orders/{id}` | SUPPLIER_ADMIN, WAREHOUSE_MANAGER, OWNER |
| POST | `/purchase-orders/{id}/confirm` | SUPPLIER_ADMIN |
| PATCH | `/purchase-orders/{id}/ship` | SUPPLIER_ADMIN |
| PATCH | `/purchase-orders/{id}/deliver` | SUPPLIER_ADMIN |
| POST | `/purchase-orders/{id}/cancel` | SUPPLIER_ADMIN, WAREHOUSE_MANAGER |
| POST | `/events` | EVENT_CONSUMER_TOKEN |
| GET | `/health` | Public |

Supplier admins can only access their own catalog and purchase orders. Warehouse managers must supply `commodity_id` when querying offers. Suppliers with purchase orders cannot be deleted; deleting a supplier without orders cascades to its catalog.

## Event contract

The consumer accepts `po.requested` with the event envelope used by the warehouse service:

```json
{
  "event_id": "unique-upstream-event-id",
  "event_type": "po.requested",
  "payload": {
    "purchase_request_id": "warehouse-request-id",
    "supplier_id": "supplier-code-or-uuid",
    "items": [
      {"warehouse_id": "warehouse-uuid", "product_id": "SKU-1", "quantity": 20}
    ]
  }
}
```

The supplier resolves its ID/code, snapshots current catalog prices into PO lines, and records the event ID transactionally. A duplicate event is acknowledged without creating another PO. A different event for an already-used `purchase_request_id` returns a conflict. Warehouse IDs are retained per line so requests containing multiple warehouses can be represented; the PO header `warehouse_id` is set when all lines target the same warehouse.

Confirm, ship, deliver, and cancel operations atomically update PO status and add `po.confirmed`, `po.shipped`, `po.delivered`, or `po.cancelled` to the outbox. Allowed transitions are `CREATED → CONFIRMED → SHIPPED → DELIVERED`; only `CREATED` can be cancelled.

End-to-end cancellation requires the Warehouse consumer in `ms_06_warehouse` to handle `po.cancelled` and mark its request terminal. Existing warehouse databases need a migration that adds `CANCELLED` to the purchase-request status; new installs need the status in their schema.

Set `EVENT_PUBLISH_URL` and run `php bin/publish-outbox.php` periodically. Failed deliveries are retried with exponential backoff; the receiver should deduplicate using the outbox event ID because HTTP delivery is at-least-once.

## Integration tests

Run `php tests/auth.php` for authentication and authorization checks; it does
not require a database.

Run `php tests/run.php` with MySQL available and a database user allowed to
create databases. The runner creates and resets `db_supplier_test` by default,
or the database named by `TEST_DB_NAME` when it ends in `_test`. It drops the
test tables before rebuilding them, so use a disposable test database and never
point `TEST_DB_NAME` at a database containing data you need to keep. The
integration checks cover price snapshots, duplicate events and requests,
legal/illegal PO transitions, cancellation outbox events, and supplier
isolation.
