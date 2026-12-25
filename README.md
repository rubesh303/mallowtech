# Subscription billing and usage metering

A Laravel backend and merchant dashboard for multi-tenant plans, subscriptions, idempotent usage events, daily usage aggregation, and invoices. Monetary values in API requests and responses are integer cents; usage is integer units.

## Run locally

1. Install the project dependencies and configure a supported database in `.env`.
2. Run `php artisan migrate`.
3. Run a queue worker with `php artisan queue:work`.
4. Run the Laravel scheduler every minute (`php artisan schedule:work` locally, or configure the host scheduler to invoke `php artisan schedule:run` every minute).
5. Install frontend dependencies with `npm install`, then run `npm run dev` while developing or `npm run build` for production assets.

The scheduler dispatches a queued aggregation job that locks and processes at most 1,000 events per transaction and at most 10 batches per job run. It increments the matching daily aggregates and marks those events aggregated in the same transaction, then queues another bounded run if backlog remains. Due invoices are dispatched only after pending events are drained. Configure a persistent queue and shared cache store (for example, Redis) in production; the default local configuration is for development.

## API

All routes are prefixed with `/api`.

The root page (`/`) lets merchants create an account or sign in and provides links to customer portals. Merchant registration creates a workspace owned by that user. The authenticated merchant dashboard is at `/merchant/dashboard`; merchants can create plans and customer records there. Customer registration and sign-in are scoped to `/merchants/{merchant}/customers/register` and `/merchants/{merchant}/customers/login`. A customer account created by a merchant can be activated from that merchant's registration page.

| Method and path | Purpose |
| --- | --- |
| `GET, POST /merchant/register` | Create a merchant owner account and workspace |
| `GET, POST /merchant/login` | Sign in to a merchant account |
| `GET /merchant/dashboard` | Authenticated merchant dashboard |
| `GET, POST /merchants/{merchant}/customers/register` | Register or activate a customer account for the selected merchant |
| `GET, POST /merchants/{merchant}/customers/login` | Sign in to a merchant-scoped customer account |
| `GET /customer/dashboard` | Authenticated customer plan, subscription, and usage portal |
| `GET /merchants/{merchant}/plans` | List plans belonging to the merchant (merchant owner session) |
| `POST /merchants/{merchant}/plans` | Create a plan: `name`, `base_price_cents`, `billing_cycle` (`daily`, `weekly`, `monthly`, or `yearly`; `ten_minutes` for local/testing only), `included_units`, `overage_rate_cents` (merchant owner session) |
| `GET /merchants/{merchant}/customers` | List customers belonging to the merchant (merchant owner session) |
| `POST /merchants/{merchant}/customers` | Create a customer: `name`, `email` (merchant owner session) |
| `POST /merchants/{merchant}/subscriptions` | Subscribe a customer with `customer_id` and `plan_id` (merchant owner session) |
| `POST /subscriptions/{subscription}/change-plan` | Change a merchant-managed subscription immediately with `plan_id`; a billing-cycle change closes and invoices the current cycle before starting the selected cycle |
| `GET /customer/plans` | List plans available to the authenticated customer |
| `POST /customer/subscription` | Subscribe the authenticated customer to a same-merchant plan using `plan_id` |
| `POST /customer/subscription/change-plan` | Change the authenticated customer's plan at any time during the cycle using `plan_id`; changing billing cycles closes the current cycle immediately |
| `GET /customer/account` | Customer account, active plan, daily usage for the last 30 days, and the latest 12 invoices with line-level base/overage details |
| `POST /merchants/{merchant}/customers/login` | API login with `email`, `password`, and optional `device_name`; returns a 30-day bearer token |
| `DELETE /customer/token` | Revoke the bearer token used for the request |
| `POST /usage` | Record usage for the bearer-token customer: unique tenant-scoped `idempotency_key`, ISO-8601 `occurred_at`, positive `quantity`; merchant/customer identity comes from the token |
| `GET /merchants/{merchant}/dashboard` | Current-cycle totals, top customers with allowance percentage, daily trend, popular plan, projected overage cents, and churn-risk customers (merchant owner session) |

Merchant APIs and customer portal APIs use their corresponding browser sessions; browser POST requests include Laravel's CSRF token. Customer API login and `POST /usage` use bearer authentication instead. Send `Authorization: Bearer <access_token>`; the opaque token is returned only at login, stored as a SHA-256 hash, and expires after 30 days. `DELETE /customer/token` revokes it. The customer portal displays daily aggregates and invoice history; usage ingestion remains an API operation rather than a customer-editable form. Customer portal API requests returning a successful response are recorded as one usage unit when the customer has an active subscription. An optional `Idempotency-Key` header makes retries of those requests count only once. The explicit usage endpoint requires its `idempotency_key`; retries with the same key and payload return the original event, while reusing a key for different data returns `409`. Usage timestamps must be non-future and belong to a plan period in the customer's current billing cycle; new usage is rejected after that cycle has been invoiced. Usage ingestion is limited to 120 requests per customer per minute and 1,200 per IP; other customer API routes are limited to 120 requests per customer per minute.

Daily cycles run from midnight to midnight; weekly cycles run Monday midnight to the following Monday. Monthly and yearly cycles use calendar month/year boundaries. The local/testing-only `ten_minutes` cycle rolls forward from subscription start and is intended for invoice-flow testing; after the ten-minute period ends, the scheduler aggregates pending usage and queues invoice generation. Customers can choose any plan offered by their merchant. A same-cycle plan change takes effect immediately and is prorated on the normal cycle-end invoice. Changing to a different billing cycle closes the current cycle immediately, queues its prorated invoice, and starts the selected plan's billing cycle at once. Refresh the customer portal after the queue processes the invoice to see it in billing history. Base price is rounded to the nearest cent; included units are prorated down to a whole unit, and usage above that segment's allowance is charged at its snapshotted per-unit rate. Changing plans creates a new immutable pricing segment; invoices contain one line per segment. Invoice generation is transactional and unique per subscription/cycle.

Plan lookups are cached for ten minutes. Saving or deleting a plan invalidates its cache key; the TTL also bounds stale values if a write bypasses Eloquent model events. Subscription segments snapshot plan pricing, so a later plan edit cannot change a pending or historical invoice.

Dashboard values use daily aggregates and are eventually consistent with the usage queue. The UI formats integer cents as INR. Churn compares month-to-date usage against the same number of elapsed days in the previous month and flags customers whose usage is strictly more than 50% lower.

## Storage and scale

The schema is normalized around merchants, plans, customers, subscriptions, immutable subscription plan periods, raw usage events, daily aggregates, invoices, and invoice lines. Foreign keys enforce ownership relationships. `usage_events` is append-only and stores identifiers, timestamp, quantity, idempotency key, and aggregation state rather than customer/plan display data. `usage_daily` is the deliberate aggregate/denormalization boundary: it carries merchant/customer IDs to support dashboard reads without scanning raw events. Subscription-period rows and invoice lines snapshot plan pricing so billing history is independent of later plan edits. Important indexes include:

- Unique `(merchant_id, idempotency_key)` on raw events for concurrent-safe retries.
- `(aggregated_at, id)` for scanning unaggregated events in bounded batches.
- `(subscription_period_id, occurred_at)` for period-level event access.
- Unique `(subscription_period_id, usage_date)` plus `(merchant_id, usage_date, customer_id)` for aggregation and dashboard reads.
- Unique `(subscription_id, period_start, period_end)` for invoice idempotency.

At 50 lakh (5 million) events, this design keeps dashboard and invoice reads on the much smaller daily aggregate table; the event table is accessed by its unique idempotency key, period/time index, or bounded aggregation cursor rather than full scans. Five million rows are a reasonable relational-database workload with adequate storage, I/O, and connection/queue capacity, but production sizing should be benchmarked against actual event width, retention, and peak write rate. Keep raw events append-only and aggregate with bounded batches; archive or expire raw events according to audit and dispute-retention requirements. For sustained high write rates, use PostgreSQL or MySQL with a composite time-oriented index, tune connection/queue workers, and consider monthly range partitioning of `usage_events` by `occurred_at`. Keep the idempotency uniqueness guarantee compatible with the chosen partition key (for example, include the partition period in the key or maintain a separate idempotency registry). Daily aggregates stay unpartitioned initially; partition them by date only if dashboard retention/query volume justifies it. Avoid duplicating customer or plan display attributes in raw events; the period ID and its pricing snapshot provide stable billing attribution.

## Tests

Run `php artisan test`. Tests cover merchant and customer account flows, tenant-scoped bearer login and token expiry/revocation, automatic API metering, plan changes, mid-cycle base-price and allowance proration, overage boundaries, explicit usage idempotency, aggregation without duplicate counting, and generated invoice totals.
