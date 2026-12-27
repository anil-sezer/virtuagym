# GymBilling - Membership Invoice Payment API

A focused, production-minded membership invoice payment API built with **PHP 8.5**, **minimal Symfony 7.4 LTS** (5 bundles, zero Twig/Forms/AssetMapper bloat), **Doctrine ORM 3 / DBAL 4**, and **PostgreSQL 18**.

Designed to be read end-to-end in 40-60 minutes while demonstrating transactional payment integrity, multi-tenant authorization, idempotency, structured redacted logging, and automated testing.

---

## Live Demo & Interactive API Docs

A live public demo is deployed on Kubernetes (TLS via `cert-manager` + Traefik) and pre-seeded with the demo accounts listed below so you can test the API directly from Scalar UI or `curl`:

- **Base URL:** `https://gymapi.anilsezer.net`
- **Interactive API Reference (Scalar):** https://gymapi.anilsezer.net/docs/ (local: `http://localhost:8080/docs/`)
- **OpenAPI 3.1 Specification:** https://gymapi.anilsezer.net/openapi.yaml (source: `public/openapi.yaml`)
- **Health Summary:** https://gymapi.anilsezer.net/health

---

## Request Entry & Response Exit

For the primary end-to-end flow (`POST /api/invoices/{invoiceId}/payments`):

| Stage | File | Class / Function |
|---|---|---|
| **HTTP Request Entry** | `public/index.php` | Symfony Runtime closure -> `App\Kernel` (`src/Kernel.php`) -> `HttpKernel::handle()` |
| **Correlation ID** | `src/EventListener/RequestIdListener.php` | `RequestIdListener::onKernelRequest()` |
| **Authentication (401)** | `src/Security/JwtAuthenticator.php` | `JwtAuthenticator::authenticate()` (and `start()` / `onAuthenticationFailure()`) |
| **Controller & Validation** | `src/Controller/PaymentController.php` | `PaymentController::pay()` with `#[MapRequestPayload]` -> `PayInvoiceRequest` |
| **Transactional Use Case** | `src/AppService/ProcessPaymentHandler.php` | `ProcessPaymentHandler::handle()` -> `executePaymentTransaction()` inside `EntityManager::wrapInTransaction()` |
| **Row Lock & Authorization** | `src/Repository/InvoiceRepository.php` & `src/Security/InvoiceVoter.php` | `InvoiceRepository::findForUpdate()` (`SELECT ... FOR UPDATE`) -> `InvoiceVoter::voteOnAttribute()` (`INVOICE_PAY`) |
| **HTTP Response Exit (Success)** | `src/Controller/PaymentController.php` | `PaymentController::pay()` returning `JsonResponse` (`201 Created` or `200 OK` on idempotent replay) |
| **HTTP Response Exit (Error)** | `src/EventListener/ApiExceptionListener.php` | `ApiExceptionListener::onKernelException()` returning safe JSON errors (`400`/`401`/`403`/`404`/`409`/`422`/`502`/`500`) |
| **Response Correlation Header** | `src/EventListener/RequestIdListener.php` | `RequestIdListener::onKernelResponse()` setting `X-Request-Id` |

Other endpoints follow the same lifecycle:
- `POST /api/auth/login`: `src/Controller/AuthController.php` (`AuthController::login()`) -> `src/AppService/LoginHandler.php` (`LoginHandler::handle()`)
- `GET /api/invoices/{invoiceId}`: `src/Controller/PaymentController.php` (`PaymentController::show()`) -> `src/AppService/GetInvoiceHandler.php` (`GetInvoiceHandler::handle()`)
- `GET /health/live`, `/health/ready`, `/health`: `src/Controller/HealthController.php` (`live()`, `ready()`, `summary()`)

---

## Exposed Endpoints

| Method & Path | Auth | Authorization | Purpose |
|---|---|---|---|
| `GET /docs/` | Public (static) | None | Interactive Scalar API documentation |
| `GET /openapi.yaml` | Public (static) | None | OpenAPI 3.1 contract |
| `GET /health/live` | Public (`health` firewall) | None | Kubernetes liveness probe (zero DB dependency) |
| `GET /health/ready` | Public (`health` firewall) | None | Kubernetes readiness probe (`SELECT 1`, returns `200` or `503`) |
| `GET /health` | Public (`health` firewall) | None | Non-leaking health summary with DB latency & server clock diagnostics |
| `POST /api/auth/login` | Public (`login` firewall) | Email + Argon2id/bcrypt password check | Issues signed stateless HS256 JWT |
| `GET /api/invoices/{invoiceId}` | Bearer JWT (`api` firewall) | `InvoiceVoter::VIEW` | Inspect invoice state (club + owner/admin scoped) |
| `POST /api/invoices/{invoiceId}/payments` | Bearer JWT (`api` firewall) | `InvoiceVoter::PAY` | Lock invoice, enforce idempotency, charge PSP, commit payment + outbox event |

---

## Code Walkthrough Map

- **Error handling:** `src/EventListener/ApiExceptionListener.php` + typed domain exceptions in `src/Domain/Exception/` (`ApiException` hierarchy). Maps domain, validation, and HTTP exceptions to stable error codes; unexpected exceptions return a generic `500` with `request_id` and never leak stack traces or SQL details.
- **Error logging & PII redaction:** `config/packages/monolog.yaml` (JSON lines to `php://stderr`) + `src/Logging/RedactingProcessor.php` (attaches `request_id` and recursively scrubs sensitive keys such as `password`, `token`, `authorization`, `secret`, `dsn`, `email`, `card_number`, `cvv`). DTOs carrying credentials also implement `__debugInfo()`.
- **Database credentials & secrets:** Injected via environment variables (`DATABASE_URL`, `JWT_SECRET`, `APP_SECRET`) through `compose.yml` in local dev and Kubernetes `Secret`/`ConfigMap` in production (`APP_RUNTIME_OPTIONS='{"disable_dotenv":true}'` in `Dockerfile` disables `.env` loading in prod). No real secrets are committed.
- **Authentication & authorization:**
  - Firewalls & password hashing (`auto` -> Argon2id/bcrypt): `config/packages/security.yaml`
  - Login & transparent password rehashing (`needsRehash()`): `src/AppService/LoginHandler.php`
  - Stateless JWT signing/verification (`firebase/php-jwt` HS256): `src/Security/JwtTokenService.php` & `src/Security/JwtAuthenticator.php`
  - Tenant (`club_id`) + owner (`member_id`) + role (`ROLE_CLUB_ADMIN` / `ROLE_MEMBER`) policy preventing cross-club and same-club IDOR: `src/Security/InvoiceVoter.php`
- **Database access & concurrency:**
  - 100% parameterized Doctrine ORM/DBAL queries (`src/Repository/`).
  - Transactional payment flow in `src/AppService/ProcessPaymentHandler.php`: acquires `LockMode::PESSIMISTIC_WRITE` (`SELECT ... FOR UPDATE`), checks `InvoiceVoter::PAY`, enforces club-scoped idempotency on `(club_id, idempotency_key)`, charges `PaymentGatewayInterface`, persists `Payment`, marks `Invoice` paid, and writes `OutboxEvent` atomically.
  - Database-level safety net in `migrations/Version20261224190901.php`: partial unique index preventing more than one `SUCCEEDED` payment per invoice, plus unique `(club_id, idempotency_key)`.
- **Clean code & OO design:** `declare(strict_types=1)` across all files, PHP 8.5 `public readonly` / `public private(set)` entity properties, integer minor units via `src/Domain/ValueObject/Money.php` (never floats), backed enums (`src/Domain/Enum/`), explicit request/response DTOs (`src/Controller/Dto/`), and thin controllers delegating to application handlers (`src/AppService/`).

---

## Local Quick Start (Docker Compose)

```bash
# 1. Start PHP 8.5 + Apache and PostgreSQL 18
docker compose up -d --build

# 2. Install dependencies, run migrations, and seed demo data
docker compose exec app composer install
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console app:seed
```

Local URLs:
- Scalar API Docs: `http://localhost:8080/docs/`
- OpenAPI Spec: `http://localhost:8080/openapi.yaml`
- Health Summary: `http://localhost:8080/health`

### Quick `curl` Smoke Test (Login -> Pay Invoice -> Idempotent Replay)

Works against both the live demo (`https://gymapi.anilsezer.net`) and a local Docker Compose instance (`http://localhost:8080`). After seeding (`app:seed`), Alice's open December invoice is ID `1` (`4999` cents, `EUR`):

```bash
BASE_URL="https://gymapi.anilsezer.net" # or http://localhost:8080 for local Docker Compose

# 1. Log in as Alice and extract the Bearer JWT (requires jq, or copy access_token manually)
TOKEN=$(curl -sS -X POST "$BASE_URL/api/auth/login" \
  -H "Content-Type: application/json" \
  -d '{"email":"alice@amsterdamfit.test","password":"MemberPass123!"}' | jq -r '.access_token')

# 2. Pay invoice #1 (returns 201 Created, idempotent_replay: false)
curl -i -X POST "$BASE_URL/api/invoices/1/payments" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"amount_cents":4999,"currency":"EUR","payment_method":"card","idempotency_key":"demo-alice-inv1-001"}'

# 3. Replay the exact same request with the same idempotency_key (returns 200 OK, idempotent_replay: true)
curl -i -X POST "$BASE_URL/api/invoices/1/payments" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"amount_cents":4999,"currency":"EUR","payment_method":"card","idempotency_key":"demo-alice-inv1-001"}'
```

### Seeded Demo Accounts (`bin/console app:seed`)

| Email | Password (demo only) | Role | Club |
|---|---|---|---|
| `alice@amsterdamfit.test` | `MemberPass123!` | `ROLE_MEMBER` | Amsterdam Fit Club |
| `bob@amsterdamfit.test` | `MemberPass123!` | `ROLE_MEMBER` | Amsterdam Fit Club |
| `admin@amsterdamfit.test` | `AdminPass123!` | `ROLE_CLUB_ADMIN` | Amsterdam Fit Club |
| `charlie@rotterdamiron.test` | `MemberPass123!` | `ROLE_MEMBER` | Rotterdam Iron Gym |
| `admin@rotterdamiron.test` | `AdminPass123!` | `ROLE_CLUB_ADMIN` | Rotterdam Iron Gym |

To test a gateway decline and transaction rollback, pass `"payment_method": "card_declined"` to `POST /api/invoices/{invoiceId}/payments` (`502 PAYMENT_GATEWAY_DECLINED`, invoice remains `OPEN`).

---

## Testing & Static Analysis

```bash
# Run PHPStan (level 8), PHPUnit 13.5 (Unit + PostgreSQL 18 Integration), and composer audit
docker compose exec app composer check
```

Individual commands:
- `docker compose exec app composer stan` - PHPStan level 8 across `src/` and `tests/`
- `docker compose exec app composer test` - Unit tests (`tests/Unit/`) + full HTTP integration tests against real PostgreSQL 18 (`tests/Integration/PaymentApiFlowTest.php`)
- `docker compose exec app composer audit` - Dependency vulnerability check against `composer.lock`

---

## CI & Deployment

- **GitHub Actions CI (`.github/workflows/ci.yml`):** Runs on every `push` and `pull_request` using PHP 8.5 (`pdo_pgsql`) and a `postgres:18-alpine` service container (`gymbilling_test`), executing `composer validate --strict`, `composer install`, test migrations, `composer stan` (PHPStan level 8), `composer test` (PHPUnit 13.5 Unit + Integration), and `composer audit`.
- **Hardened Multi-Stage `Dockerfile`:** Separates `base`, `dev`, `vendor` (`--no-dev`), and `prod` stages. The `prod` image runs Apache + PHP 8.5 as non-root `www-data` on port `8080` with OPcache enabled, pre-warmed Symfony caches, and `APP_RUNTIME_OPTIONS='{"disable_dotenv":true}'` so `.env` files are never read in production.
- **Kubernetes Manifests (`k8s/`):** Kustomize bundle (`k8s/kustomization.yaml`) defining the `gymbilling` `Namespace`, non-root `Deployment` (with `/health/live` and `/health/ready` probes), `Service`, `Ingress` (`cert-manager` TLS), and `NetworkPolicy` rules restricting ingress/egress to PostgreSQL. Runtime configuration is injected from `k8s/configmap.yaml` (`gymbilling-config`), while `DATABASE_URL`, `APP_SECRET`, and `JWT_SECRET` are injected from a Kubernetes `Secret` (`gymbilling-secrets`, modeled in `k8s/secret.example.yaml`; real secret manifests are gitignored).

---

## Honest Trade-Offs & What I Would Change for Production

1. **External PSP call inside the DB transaction:** Holding a `SELECT ... FOR UPDATE` row lock while calling an external payment gateway is acceptable for a simulated adapter in a demo, but risky under real network latency (connection pool exhaustion). In production, I would split this into a two-phase flow: commit a `PENDING` payment attempt and release the lock, call the PSP with a provider idempotency key, and finalize via signed webhooks + a reconciliation job.
2. **Stateless JWT without revocation:** Tokens expire after 15 minutes (`JWT_TTL_SECONDS=900`), which keeps auth stateless, but forced logout or compromised credentials cannot be revoked early. In production, I would add refresh token rotation and a Redis-backed revocation list.
3. **Outbox table without a bundled relay worker:** `outbox_events` is persisted atomically in PostgreSQL, ready for Debezium / Kafka Connect or a polling relay worker; omitting a broker keeps the repository small enough for a 40-60 minute review.
4. **No rate limiting on `/api/auth/login`:** Production should add IP + account throttling (e.g., Symfony RateLimiter backed by Redis or API gateway rate limits) and brute-force alerting.
5. **Public `/docs/` and `/health` endpoints:** Exposed publicly here for the live demo; in production, `/docs/`, `/openapi.yaml`, and `/health` should be restricted to internal ingress / VPN / forward-auth (while keeping `/health/live` and `/health/ready` cluster-internal for kubelet probes).
6. **Exact single-currency full payment only:** Real gym billing adds partial payments, SEPA Direct Debit async settlement states, refunds, and credit notes.
