# برنامهٔ نهایی مهاجرت و افتتاح داده‌های MVP پایهٔ حسابداری

تسک: `P0-05`
تاریخ: ۲۰۲۶-۱۱-۳۰
وضعیت: طراحی اجرایی؛ اجرایی‌نشده
وابستگی: `P0-01` تا `P0-04`
خروجی بعدی: `P0-06` — تأیید نهایی دامنهٔ MVP

این سند مسیر انتقال داده‌های فعلی به مدل هدف و برنامهٔ افتتاحیه را تعیین می‌کند. هیچ migration، Seeder، Service یا تغییری در دادهٔ واقعی در این تسک انجام نمی‌شود.

مراجع:

- `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`
- `.codex/MVP-CODING-ACCOUNT-PACK-AND-POSTING-MATRIX.md`
- `.codex/MVP-DIMENSION-PARTY-ROLE-AND-SETTLEMENT-CONTRACTS.md`
- `.codex/MVP-MODULE-RBAC-AND-DYNAMIC-MENU-CONTRACTS.md`
- `.codex/PROJECT-CONTEXT.md`
- `.codex/project-audit-and-roadmap.md`

---

## ۱. هدف و اصول

1. دادهٔ تاریخی بدون جعل تاریخ، actor، JE یا Audit منتقل می‌شود.
2. GL فعلی منبع حقیقت مالی است؛ backfill سند مالی جدید نمی‌سازد.
3. هر ردیف مهاجرت idempotent، batchدار و قابل resume است.
4. دادهٔ بدون شاهد حدس زده نمی‌شود؛ به quarantine می‌رود.
5. Expand قبل از Backfill، Backfill قبل از Dual-write، Switch بعد از parity و Contract فقط بعد از backup/تأیید.
6. Opening تاریخی حفظ می‌شود؛ Opening جدید یکپارچه و بدون JE مستقل Inventory است.
7. هر Store مستقل parity دارد؛ در tenant چندStore، schema upgrade در سطح tenant و activation در سطح Store است.
8. Print Agent، طراح فاکتور/سربرگ و ماژول‌های صنفی خارج از دامنهٔ این مهاجرت‌اند.
9. دادهٔ واقعی فقط پس از dry-run، backup، restore drill و تأیید مالک محصول لمس می‌شود.
10. اجرای مهاجرت با حساب‌های production/test جدا و حداقل یک clone از دادهٔ واقعی آزموده می‌شود.

---

## ۲. وضعیت مبنا و دامنهٔ مهاجرت

- پروژهٔ فعلی single-tenant است؛ هر استقرار دیتابیس مستقل دارد.
- Store/Branch/Warehouse/FiscalYear/Period و sequenceها موجودند.
- GL، Invoice، Receipt/Payment/Allocation، Check، Inventory، Opening و Audit موجودند.
- مدل هدف شامل Currency، Account Pack، Dimension، Party Role، Treasury Document، Opening Batch، Module/RBAC/Menu است.
- بخشی از دادهٔ فعلی در ستون‌های legacy است و باید compatibility شود، نه حذف فوری.
- P0-05 فقط برنامه و Gate است؛ اجرای واقعی در O02 انجام می‌شود.

### ۲.۱ نگاشت کلی منبع به مقصد

| منبع فعلی | مقصد هدف | حالت |
|---|---|---|
| `accounts` | `accounts` + `account_pack_items` | حفظ ID/code؛ افزودن policy |
| `config/accounting.php` | `account_mappings` | seed per-store |
| `stores.currency` | `currencies` + `stores.base_currency_id` | نرخ ۱ برای IRR |
| `parties/customers/suppliers` | Dimension Party + Party Role | backfill + compatibility |
| `journal_entry_lines.party_id` | Dimension Party pivot | dual-write |
| `receipts/payments` | `treasury_documents/legs` | compatibility key |
| `receipt_allocations/payment_allocations` | `treasury_allocations` | direct، بدون JE جدید |
| `checks/pos_tenders/return_refunds` | Treasury Document links | فقط با شاهد GL |
| `inventory_openings/items` | `opening_batches/lines` | Batch سازگاری |
| `store_modules` | `modules/module_versions/store_modules` | expand + status |
| `users.role` | `roles/user_roles` | bundle محافظه‌کارانه |
| arrayهای TypeScript منو | `menu_items/placements` | seed + override |
| `products.unit` | Unit Registry | فقط نگاشت یکتا |

### ۲.۲ Opening فعلی و شکاف‌ها

| موضوع | وضعیت فعلی | اثر بر مهاجرت |
|---|---|---|
| Manual Opening | فقط اولین سال Store، اولین روز FY، فقط Balance Sheet، بدون idempotency | برای `branch_inception` کافی نیست؛ تاریخی باید حفظ شود |
| Inventory Opening | هر تاریخ داخل سال باز، بدون بررسی Activity، چند Opening مجاز | نمی‌تواند مستقیم Opening جدید هدف باشد |
| JEها | Manual و Inventory هرکدام JE مستقل `entry_kind=opening` | مدل هدف یک Batch/یک JE دارد؛ تاریخی باید compatibility شود |
| Inventory Opening JE | Dr Inventory / Cr Retained Earnings | خط تاریخی حفظ؛ reclass خودکار ممنوع |
| `inventory_openings` | `opening_batch_id`, `posted_at/by` ندارد | Expand لازم است |
| `inventory_opening_items` | account/party/warehouse مستقل ندارد | Warehouse از Opening و Account از خط JE می‌آید |
| Branch/Warehouse | activation/opening lifecycle ندارد | Expand لازم است |
| AR/AP Opening | فقط در GL و Party Statement دیده می‌شود؛ در Invoice outstanding/Aging نیست | Parity باید GL + Opening + Invoice را ترکیب کند |
| Account Seeder | ۳۱ حساب و ۱۸ mapping | هدف ۵۱ حساب/۳۸ mapping؛ افزودن Additive |
| Reversal | Reversal GL عمومی؛ Reversal Inventory Opening ندارد | Cutover/Reversal باید محدود یا با Restore باشد |
| Audit | Observer در Backfill می‌تواند Audit با تاریخ امروز بسازد | Backfill باید raw/Context-controlled باشد |
| Outbox | dedupe ندارد | Backfill نباید Event جعلی/تکراری بسازد |

### ۲.۳ وضعیت schema فعلی

- دیتابیس محلی: ۷۵ migration در ۲۸ batch و ۵۹ جدول.
- هیچ‌یک از جداول هدف P0-01..P0-04 فیزیکی نیست.
- آمار دیتابیس محلی فقط برای smoke/اعتبارسنجی schema است، نه production.
- ۲۸ حساب در DB محلی و ۳۱ حساب در Seeder؛ Pack هدف `BASE_IR@2.0.0` ۵۱ حساب دارد: ۵ Group، ۹ Class و ۳۷ Subsidiary.
- Coding هدف سه‌سطحی است؛ کدهای چهاررقمی فعلی بدون renumber به Subsidiary تبدیل می‌شوند و فقط `parent_id` آن‌ها به Class جدید تغییر می‌کند.
- `receipts/payments` ستون `journal_entry_id` ندارند؛ JE فقط از morph `journal_entries.source_type/source_id` پیدا می‌شود.
- `receipts/payments.status=bounced` معادل مستقیم در `treasury_documents.status` ندارد.
- `checks` در recognition JE ندارد؛ فقط settlement/bounce JE دارد.
- `return_refunds` نوع سند هدف صریحی در `treasury_documents.document_type` ندارد.
- `inventory_movements` به JE Line وصل نیست.
- `store_modules` در DB محلی خالی است، اما config ماژول `pos` را enabled می‌داند.
- `journal_entries.event_type` و فیلدهای ارزی/Dimension/pivot وجود ندارند.
- `inventory_openings` فیلد `opening_batch_id`, `accounting_period_id`, `posted_at/by` ندارد.
- `document_sequences` انواع سند Treasury هدف را ندارد.
- `accounts.requires_party` فقط boolean است؛ `3103` وجود ندارد.
- `users.role` enum و منوها TypeScript ثابت‌اند.

این شکاف‌ها باید در Waveهای Expand و Backfill پوشش داده شوند؛ هیچ‌کدام مجوز تغییر مستقیم دادهٔ production در P0-05 نیستند.

### ۲.۴ تصمیم‌های نگاشت ویژه

| مورد | تصمیم P0-05 |
|---|---|
| Receipt/Payment بدون `journal_entry_id` | JE از morph `journal_entries.source_type/source_id` پیدا می‌شود؛ صفر یا چند JE → quarantine |
| Receipt/Payment `bounced` | فقط با شاهد JE/رویداد bounce به `reversed`؛ در غیر این صورت quarantine، نه حدس |
| Check recognition | یک Treasury Document با `document_type` برابر `receipt` یا `payment`، `check_event=recognition`, `journal_entry_id=null`؛ settlement/bounce از JE موجود |
| Check cancellation | Document با `check_event=cancellation`، بدون JE |
| ReturnRefund | Customer refund → `document_type=payment`، Supplier refund → `receipt`، `purpose=non_invoice`، `source=ReturnRefund` |
| `store_modules` خالی | برای هر Store از config default `pos` یک رکورد `enabled` با provenance بساز؛ fallback پنهان در runtime ممنوع |
| `event_type` نامشخص | فقط با شاهد source/check_event/invoice type؛ در غیر این صورت `legacy.unknown` + quarantine، نه حدس |
| Inventory Movement بدون شاهد GL | حذف نمی‌شود؛ unlinked گزارش می‌شود |
| Party غیرفعال با پروفایل فعال | Assignment فعال نمی‌شود؛ Document Role تاریخی با snapshot/legacy label حفظ می‌شود |
| Accountهای Missing | فقط از Pack هدف Additive ساخته می‌شوند؛ ID/code موجود تغییر نمی‌کند |
| Document Sequence | شماره‌های موجود حفظ؛ انواع جدید فقط برای سند جدید، نه Backfill |

### ۲.۵ Snapshot دیتابیس محلی

این snapshot از MariaDB 10.11 محلی است و فقط برای smoke/اعتبارسنجی schema است، نه production. SQLite محلی خالی است.

- ۱ Store (`MAIN`, IRR)، ۲ Branch، ۲ FiscalYear، ۱ User (`manager`, `branch_id=null`).
- ۲۸ Account، ۱۶ JournalEntry، ۴۸ JournalEntryLine، ۲۰۹ AuditLog.
- ۱۱ Invoice، ۵ Receipt، ۳ Payment، ۱ Check.
- ۲ Party، ۲ Customer، ۱ Supplier، ۳ TreasuryAccount.
- ۲ Product، ۲ Warehouse، ۸ InventoryMovement، ۰ InventoryOpening، ۰ ReturnRefund.
- ۰ `store_modules`، ۶ PosSession، ۲ PosSale، ۳ PosTender.

ناهنجاری‌های نمونه که باید در Preflight واقعی بررسی شوند:

- Party غیرفعال با Customer/Supplier فعال.
- `store_modules` خالی در برابر `config.modules.enabled=['pos']`.
- Check با وضعیت `cancelled` و بدون JE.
- ۱۶ JE محلی همه `posted/system` و بدون `event_type` هدف.
- ۰ InventoryOpening؛ بنابراین backfill Opening در محیط محلی قابل smoke نیست.
- همهٔ Receipt/Payment محلی `confirmed`؛ مسیر `bounced` در دادهٔ واقعی باید جدا بررسی شود.

در production ممکن است دادهٔ بیشتری وجود داشته باشد؛ Preflight باید روی clone واقعی اجرا شود.

### ۲.۶ یافته‌های واقعی Preflight روی MariaDB محلی

این یافته‌ها از baseline محلی MariaDB 10.11 است؛ SQLite محلی خالی است و مبنای معتبر نیست.

| ID | یافته | شدت | تصمیم لازم |
|---|---|---|---|
| D-01 | صندوق `CASH` منفی **−۳۱۲,۶۵۰,۰۰۰** | **Critical** | بررسی شاهد پرداخت‌ها؛ اصلاح با reversal/سرمایه/قرض یا quarantine؛ JE جعلی ممنوع |
| D-02 | AR یک Party **−۹,۳۵۰,۰۰۰** پس از فروش/برگشت کامل بدون refund | **High** | refund، on-account، یا netting با AP؛ انتخاب خودکار ممنوع |
| D-03 | ۷ JE Line و چند سند نهایی بدون Party snapshot | **High** | backfill از Audit/سند؛ نبود شاهد → `legacy_current` یا quarantine |
| D-04 | ۲ ردیف کالای انباری بدون Cost snapshot (PI item 1، PR item 11) | **High** | پر کردن از Movement با Audit؛ بازمحاسبهٔ تاریخی ممنوع |
| D-05 | حساب‌های `4104`, `5107`, `5108` در DB موجود نیستند | **High / go-live blocker** | Pack Additive apply؛ هیچ کد/ID موجود تغییر نکند |
| D-06 | Branch 2 فعال ولی بدون TreasuryAccount/JE؛ Branch 1 صندوق default ندارد؛ ۲ FY باز | **Medium** | Branch 2 disable یا Opening صریح؛ default صندوق اصلاح شود |
| D-07 | POS Session 6 باز است | **Medium** | قبل از Cutover بسته یا carry-over صریح تعریف شود |
| D-08 | `posted_by` هفت JE خالی است | **Medium** | null با label `legacy_actor_unknown`؛ بازسازی فقط با شاهد |
| D-09 | دو Party فردی بدون `national_id` | **Medium** | تکمیل یا استثنای صریح قبل از unique/required شدن |
| D-10 | orphan/duplicate/unbalanced/scope/allocation/GL-Inventory/AR-AP/Treasury/Sequence در baseline پاک | — | queryها معتبرند؛ باید روی clone واقعی دوباره اجرا شوند |
| D-11 | ردیف دستی AR/AP با `party_id` ولی بدون Open Item | **High** | backfill Open Item Adjustment از GL با Audit یا quarantine |
| D-12 | نبود لایهٔ هزینه برای تغییر روش به FIFO/شناسایی ویژه | **High** | روش بعد از اولین حرکت قفل؛ استثنای سال جدید فقط با موجودی صفر و تأیید مالی |
| D-13 | شعبهٔ دارای سابقه بدون `valuation_method` ثبت‌شده | **Medium** | هنگام فعال‌سازی شعبه روش اجباری؛ پیش‌فرض فقط برای دادهٔ موجود |

### ۲.۷ ارزش‌گذاری و چندشعبه در مهاجرت

1. همهٔ شعبه‌های موجود با `moving_average` ادامه می‌دهند و `valuation_locked_at` از اولین Movement Posted پر می‌شود؛ شناسایی ویژه فقط برای کالای لات/سریال‌دار و در سطح لات است.
2. هیچ لایهٔ هزینه‌ای برای دادهٔ تاریخی بازسازی نمی‌شود؛ FIFO/شناسایی ویژه برای دادهٔ موجود خارج از MVP است.
3. Opening موجودی با روش میانگین و بهای snapshot انجام می‌شود؛ ستون‌های لایه خالی می‌مانند.
4. شعبهٔ جدید از ابتدا روش پیش‌فرض خود (میانگین یا FIFO) را انتخاب می‌کند؛ کالای دارای لات/سریال می‌تواند شناسایی ویژه داشته باشد.
5. `open_items.branch_id` از شعبهٔ فاکتور/سند منبع backfill می‌شود؛ نبود شعبهٔ قطعی → quarantine.
6. رزرو و انتقال بین شعب برای دادهٔ تاریخی ساخته نمی‌شود؛ فقط وضعیت فعلی موجودی منتقل می‌شود.
7. پارتی: روش ارزش‌گذاری هر شعبه، ارزش موجودی و COGS همان شعبه را تولید می‌کند؛ گزارش تجمیعی جمع شعبه‌هاست.

این موارد در O02 باید به‌صورت blocker/quarantine ثبت شوند؛ P0-05 فقط تصمیم و مسیر را تعیین می‌کند.

---

## ۳. طبقه‌بندی داده

| کلاس | مثال | رفتار |
|---|---|---|
| `authoritative` | JE، Invoice، Receipt/Payment، Movement، Opening | حفظ و backfill؛ بدون بازنویسی |
| `derived` | InventoryBalance، AR/AP open item، Treasury balance | بازسازی از منبع؛ parity اجباری |
| `configuration` | Account Mapping، Module state، RBAC، Menu | seed/backfill کنترل‌شده |
| `reference` | Party، Product، Warehouse، TreasuryAccount | حفظ ID/code؛ تکمیل فیلدهای هدف |
| `compatibility` | receipt_allocations، payment_allocations، users.role، store_modules.module/enabled | dual-write و سپس Contract |
| `quarantine` | دادهٔ مبهم/ناسازگار | توقف و تأیید دستی |

---

## ۴. موج‌های Expand

### ۴.۱ Wave 0 — Preflight

- backup کامل + checksum + restore drill.
- توقف نوشتن یا maintenance mode.
- baseline هر Store/Branch/FiscalYear/Account.
- بررسی migration status، disk، queue، scheduler و نسخهٔ DB.
- اجرای dry-run همهٔ backfillها.
- ثبت `migration_runs` و شاخص‌های baseline.

### ۴.۲ Wave 1 — حساب، ارز و Event Identity

1. `currencies`, `currency_rates`, `stores.base_currency_id`.
2. `account_packs`, `account_pack_items`, `store_account_packs`, `account_mappings`.
3. `accounts.is_contra`, `posting_policy`, `pack_item_id`, `subledger_kind`.
4. Classهای `1100`, `1200`, `2100`, `3100`, `3200`, `4100`, `4200`, `5100`, `5200` و حساب `1109` به‌صورت additive؛ اصلاح `parent_id` معین‌ها به Class.
5. `branches.valuation_method` و `valuation_locked_at`.
6. `journal_entries.event_type` و فیلدهای ارزی JE/Invoice/Treasury.
7. snapshot mapping/pack version روی JE Line.
8. uniqueهای مرکب لازم برای FKهای هدف.

Gate: حساب‌های موجود بدون تغییر ID/code، Classها و `1109` ایجادشده، `parent_id` معتبر، mappingهای required معتبر، GL بدون تغییر.

### ۴.۳ Wave 2 — Dimension و Party Role

1. `dimension_types`, `dimension_values`, `account_dimension_requirements`, `journal_entry_line_dimensions`.
2. `party_roles`, `party_role_entity_types`, `party_role_assignments`, `document_party_roles`.
3. `journal_entry_line_inventory_movements`.
4. `inventory_cost_layers`, `inventory_movement_cost_allocations`, `inventory_reservations`؛ ستون‌های انتقال بین شعب روی `inventory_transfers`.
5. unique/FKهای مرکب Store/Branch/Warehouse/TreasuryAccount.

Gate: هر Value هم‌Store/هم‌Branch معتبر؛ Party Dimension با `party_id` هماهنگ؛ لایه‌های هزینه برای دادهٔ تاریخی خالی و بدون GL جدید.

### ۴.۴ Wave 3 — Treasury

1. `treasury_documents`, `treasury_document_legs`, `treasury_allocations`.
2. `open_items`, `settlement_lots`, `treasury_balances`؛ `open_items.branch_id` از سند منبع backfill می‌شود.
3. `compatibility_key` برای Receipt/Payment/Allocation.
4. `journal_entry_id`/`journal_entry_line_id` یکتا.
5. `check_id/check_event`, POS Tender و Return Refund links.

Gate: مبلغ/تعداد/status/outstanding/Cash Flow برابر baseline؛ هیچ JE جدید.

### ۴.۵ Wave 4 — Opening

1. `opening_batches` شامل `opening_scope`, `journal_entry_id unique`, `source_type/source_id` و status.
2. `opening_balance_lines` شامل account/party/invoice/treasury/warehouse/debit/credit/snapshot.
3. `inventory_openings.opening_batch_id unique`, `accounting_period_id`, `posted_at/by`.
4. Branch/warehouse lifecycle fields.
5. `opening_scope` و status `zero`.

Gate: هر Opening JE تاریخی به یک Batch سازگاری متصل؛ مبلغ/equity/inventory بدون تغییر.

### ۴.۶ Wave 5 — Module، RBAC و Menu

1. `modules`, `module_versions`, `module_dependencies`, `module_schema_migrations`, `module_schema_upgrade_runs`, `store_modules` target fields, `module_lifecycle_operations/events`.
2. `permissions`, `permission_scopes`, `roles`, `role_permissions`, `user_roles`, `authorization_commands`, `rbac_backfill_runs/rows`, `rbac_capability_mappings`.
3. `menu_items`, `menu_item_placements`, `menu_item_permissions`, `menu_item_overrides`, `store_navigation_state`.

Gate: Module `core` و Permissionها seed شده؛ ۲۶ capability mapping کامل؛ RBAC parity.

### ۴.۷ ترتیب فایل‌های migration

نام‌ها و timestamp نهایی در پیاده‌سازی تثبیت می‌شوند؛ ترتیب منطقی ثابت است:

```text
E01 currency + base currency
E02 account packs/items/store packs/mappings + account policy fields
E03 journal event/currency/mapping snapshot fields
E04 dimension tables + line dimensions
E05 party roles/assignments/document roles
E06 journal-entry-line inventory movement pivot
E07 treasury documents/legs/allocations + open items/lots/balances
E08 opening batches/lines + inventory opening link + lifecycle fields
E09 modules/versions/dependencies/schema migrations/upgrade runs/store modules
E10 permissions/scopes/roles/role permissions/user roles/authorization commands
E11 rbac capability mappings/backfill runs/rows
E12 menu items/placements/permissions/overrides/store navigation state
```

قواعد:

- هر migration فقط additive است؛ drop/rename در Expand ممنوع.
- FKهای مرکب بعد از uniqueهای مبدأ اضافه می‌شوند.
- migrationهای داده‌ای از migration schema جدا می‌شوند.
- backfill در command/Service اجرا می‌شود، نه در migration یک‌بارمصرف.
- migration ناموفق با checkpoint و گزارش، نه rollback کور، مدیریت می‌شود.

---

## ۵. Backfill Stages

| Stage | دامنه | منبع | مقصد | Gate |
|---|---|---|---|---|
| B01 | Account Pack/Mapping | accounts/config | pack/items/mappings | required mapping کامل |
| B02 | Currency | stores.currency + سند | currency/base fields | نرخ مفقود quarantine |
| B03 | Party Dimension | parties/customers/suppliers | dimension values/assignments | Store/Branch معتبر |
| B04 | JE Party Dimension | JE Line/party snapshot/Audit | line dimensions | شاهد یا quarantine |
| B05 | Document Party Roles | Invoice/Receipt/Payment/Check | document_party_roles | نقش labeled |
| B06 | Inventory-GL Link | movements/JE | pivot | فقط شاهد GL |
| B07 | Treasury Documents | receipts/payments/checks/refunds | treasury_documents | count/amount/status |
| B08 | Allocations/Open Items | allocations/invoices | treasury_allocations/open_items | outstanding/caps |
| B09 | Opening Batches | opening JEs/inventory openings | opening_batches/lines | JE/equity حفظ |
| B10 | RBAC/Menu/Module | UserRole/config/menus/store_modules | target RBAC/Menu/Module | ۱۳۰ parity |

قواعد:

- هر Stage dry-run، run id، mapping version، input hash و row provenance دارد.
- هر Stage قبل از Stage بعدی باید Gate سبز داشته باشد.
- اجرای مجدد همان Stage هیچ ردیف/JE تکراری ایجاد نمی‌کند.
- خطا در یک ردیف، کل Batch را به‌صورت غیرقابل‌تشخیص خراب نمی‌کند؛ quarantine + resume.
- هیچ Stage مجاز نیست JE جدید بسازد.
- در MariaDB/MySQL از lock/high-water mark استفاده می‌شود؛ DDL تراکنشی نیست، پس checkpoint و rollback script لازم است.
- Backfill نباید از Eloquent Observer برای Insert تاریخی استفاده کند؛ `BackfillContext` یا مسیر raw کنترل‌شده لازم است تا Audit با تاریخ امروز ساخته نشود.
- Backfill تاریخی Outbox جدید با تاریخ امروز/سند جعلی نمی‌سازد؛ در صورت نیاز، event با `dedupe_key` و provenance جدا ثبت می‌شود.
- `InventoryService::receive` برای Opening تاریخی بعد از Movementهای بعدی مجاز نیست؛ مسیر migration باید Movement موجود را فقط link کند.

### ۵.۱ قرارداد فرمان‌ها

```text
php artisan accounting:migrate:preflight --store=... --dry-run
php artisan accounting:migrate:expand --store=... --stage=... --dry-run
php artisan accounting:backfill --store=... --stage=... --dry-run --batch-size=...
php artisan accounting:opening:audit --store=... --dry-run
php artisan accounting:opening:backfill --store=... --dry-run
php artisan accounting:parity --store=... --baseline=...
php artisan accounting:cutover --store=... --mode=dual-write|switch|rollback
```

هر فرمان:

- `run_id`, `input_hash`, `mapping_version` و خروجی قابل ثبت تولید می‌کند.
- قبل از نوشتن، idempotency و high-water mark را بررسی می‌کند.
- در dry-run هیچ نوشتن مالی/ساختاری انجام نمی‌دهد.
- خطا را به row-level quarantine یا run failure با code پایدار تبدیل می‌کند.
- اجرای مجدد همان ورودی، همان نتیجه را برمی‌گرداند.
- فقط با actor/مجوز عملیاتی اجرا می‌شود؛ job/console بدون ActorContext مجاز نیست.

---

## ۶. برنامهٔ Opening

### ۶.۱ Opening تاریخی

- هر JE با `entry_kind=opening` به یک `opening_batches` سازگاری با `opening_scope=legacy_compatibility` متصل می‌شود.
- `journal_entry_id` همان JE تاریخی است؛ JE جدید ساخته نمی‌شود.
- خطوط Manual Opening و Inventory Opening کپی می‌شوند؛ خط Balancing و Retained Earnings تاریخی حفظ می‌شود.
- `inventory_openings.opening_batch_id` به Batch مربوطه متصل می‌شود.
- چند Opening تاریخی برای یک Branch/FiscalYear در Batchهای جدا حفظ می‌شوند؛ invariant یک Batch فعال فقط برای Opening جدید است.
- تاریخ، actor، شماره و مبلغ تغییر نمی‌کند.

نگاشت خطوط:

| منبع | مقصد | قاعده |
|---|---|---|
| JE Line | opening_balance_lines | account_id، debit/credit، description، sort_order حفظ |
| JE Line.party | opening_balance_lines.party_id/snapshot | فقط با شاهد؛ Party هم‌Store |
| InventoryOpeningItem | opening line/warehouse_id | فقط از Inventory Opening؛ بهای snapshot |
| GL Inventory line | inventory line | فقط از مسیر Inventory Opening؛ نه Manual |
| TreasuryAccount GL | treasury_account_id | هم‌Store/هم‌Branch |
| Invoice reference | invoice_id | فقط با شاهد مستقیم |
| Balancing equity | opening_balance_equity | خط تاریخی حفظ؛ reclass خودکار ممنوع |

- `opening_batch_id` روی `inventory_openings` یکتا و متصل به همان JE است.
- `opening_batches.status` برای دادهٔ تاریخی `posted` و `journal_entry_id` همان JE است.
- `opening_scope=legacy_compatibility` هرگز در invariant «یک Opening فعال» جدید شمرده نمی‌شود.
- اگر Opening تاریخی فاقد شاهد کافی برای Party/Warehouse/Treasury است، خط حفظ و Dimension آن quarantine می‌شود؛ GL بازنویسی نمی‌شود.

### ۶.۲ Opening جدید

| Scope | تاریخ | شرایط |
|---|---|---|
| `fiscal_year` | اولین روز نخستین FiscalYear | قبل از Posted Activity Store |
| `branch_inception` | `branch.activated_on` | قبل از Posted Activity همان Branch |
| `warehouse_inception` | `warehouse.activated_on` | فقط Inventory و قبل از اولین Movement |
| `legacy_compatibility` | تاریخ JE تاریخی | فقط backfill |

- Opening جدید فقط Balance Sheet است.
- Inventory فقط از Inventory Opening.
- AR/AP نیازمند Party و در صورت نیاز Invoice.
- TreasuryAccount باید هم‌Store/هم‌Branch باشد.
- یک JE متوازن برای کل Batch؛ `opening_balance_equity` برای اختلاف.
- Zero opening یک Batch با `status=zero` و `journal_entry_id=null` دارد؛ JE صفر ساخته نمی‌شود.
- شعبه/انبار جدید تا Opening Posted یا zero/empty فعال نمی‌شود.
- سال مالی بعدی Opening دستی ندارد؛ Balance Sheet از Closing منتقل می‌شود.

### ۶.۳ Opening Activity و ترتیب

- activity شامل Posted JE، Invoice تأییدشده، Receipt/Payment Posted، InventoryMovement، StockCount و POS است.
- Draft مانع Opening نیست.
- ترتیب همان روز با `posted_at`/sequence کنترل می‌شود.
- Opening در دورهٔ Closed بدون reopen صریح مجاز نیست.
- reversal Opening باید Batch، JE، Movement، Dimension و status را هم‌زمان معکوس کند.

### ۶.۴ قرارداد OpeningService واحد

مسیر جدید باید یک `OpeningService` داشته باشد و دو مسیر فعلی به آن delegate شوند:

| مسیر فعلی | رفتار هدف |
|---|---|
| `ManualJournalService` Opening | فقط `manual` را نگه دارد یا به `OpeningService` delegate کند |
| `OpeningInventoryService` | فقط Inventory lines را آماده کند؛ JE مستقل نسازد |
| `PeriodClosingService` | Opening Batch سال بعد را از Manual Opening تفکیک کند |
| `InventoryService` | برای Opening جدید قبل از Movement مجاز؛ برای Backfill تاریخی از مسیر migration بدون بازنویسی استفاده شود |
| `Aging/Receivable/Payable` | Opening AR/AP را در Parity با GL ترکیب کنند |

جریان:

1. idempotency و scope check.
2. validation خطوط/Balance Sheet/Inventory/Party/Treasury.
3. ساخت Batch و Lines.
4. Movementهای Inventory با `source=OpeningBatch` و کلید idempotent.
5. یک JE نهایی با `event_type=opening.post` و `source=OpeningBatch`.
6. postconditionها و reconciliation.
7. Audit/Outbox پس از commit.

تغییرات لازم قبل از Cutover (در C06/C10، نه در P0-05):

- `opening_batches` و `opening_balance_lines` فیزیکی شوند.
- `inventory_openings.opening_batch_id` و period/posting fields اضافه شوند.
- `ManualJournalService` مسیر Opening جدا را به سرویس واحد منتقل کند.
- `OpeningInventoryService` JE مستقل نسازد.
- `PeriodClosingService` Guard را اصلاح کند.
- `InventoryService` برای Backfill تاریخی مسیر امن داشته باشد؛ استفادهٔ مستقیم از `receive` بعد از Movementهای بعدی مجاز نیست.
- `AuditObserver` در Backfill با `BackfillContext` کنترل شود؛ Audit جعلی با تاریخ امروز ممنوع است.
- Outbox برای Backfill یا خاموش باشد یا `dedupe_key`/event تاریخی کنترل‌شده داشته باشد.
- Reversal کامل Opening (GL + Movement + Batch) یا محدودیت صریح تا Restore تعریف شود.

---

## ۷. Data Quality و Quarantine

### ۷.۱ متادیتای مهاجرت

#### `migration_runs`

- `id` UUID، `stage`, `mapping_version`, `catalog_hash`
- `source_checksum`, `target_checksum`, `high_water_mark`, `dry_run`
- `status`: `pending | running | succeeded | failed | rolled_back`
- `counts_json`, `started_at`, `finished_at`, `actor_key`
- `error_code`, `error_message`

#### `migration_rows`

- `run_id`, `domain`, `source_key`, `target_key nullable`
- `payload_hash`, `status`: `migrated | quarantined | skipped`
- `error_code`, `error_message`, `evidence_json`
- یکتای `(run_id, domain, source_key)`

#### `migration_mismatches`

- `run_id`, `domain`, `source_key`, `field`
- `expected`, `actual`, `severity`, `resolution`

این جداول provenance مهاجرت هستند و جای Audit مالی را نمی‌گیرند؛ هیچ Audit جعلی با نام کاربر یا تاریخ امروز ساخته نمی‌شود.

### ۷.۲ موارد الزامی Quarantine

هر مورد زیر قبل از backfill بررسی و در صورت ابهام quarantine می‌شود:

- Party/Customer/Supplier orphan یا `party_id` خالی.
- Warehouse/TreasuryAccount با Store/Branch ناسازگار.
- Account parent/type/store mismatch یا کد تکراری.
- JE نامتوازن، Line بدون Subsidiary، یا Party الزامی خالی.
- JE source-event تکراری یا source مبهم.
- Allocation بیش از مبلغ Receipt/Payment یا outstanding فاکتور.
- Invoice/Receipt/Payment/Check بدون Party snapshot در سند نهایی.
- InventoryMovement بدون Store/Branch/Warehouse معتبر.
- InventoryOpening بدون JE یا چند Opening فعال.
- Opening پس از activity یا در دورهٔ بسته.
- Check/POS/Refund بدون link معتبر.
- Currency نامشخص/`IRT`/نرخ تاریخی مفقود.
- Unit متنی مبهم.
- `store_modules` با Module ناشناخته.
- `users.role` نامعتبر یا Manager پوشش‌داده‌نشده.

قواعد:

- quarantine ردیف را حذف نمی‌کند.
- هیچ auto-fix مالی بدون تأیید مالک محصول انجام نمی‌شود.
- هر quarantine دلیل، source key، payload hash و owner دارد.
- Gate انتشار بدون تأیید صریح همهٔ quarantineهای مالی بسته نمی‌شود.

### ۷.۳ Preflight Query Pack

| ID | بررسی | نتیجهٔ قابل قبول |
|---|---|---|
| DQ-01 | Account store/parent/type/leaf/active | صفر mismatch؛ Missing فقط Additive |
| DQ-02 | Mappingهای ۱۸ کلید فعلی و ۳۷ کلید هدف | هیچ required mapping گم‌شده |
| DQ-03 | JE balance، period/year، source-event، entry number | صفر JE ناتراز/بدون دوره/تکراری |
| DQ-04 | Opening JE/source/Batch/Inventory link | هر JE یک Batch؛ صفر چند Batch فعال |
| DQ-05 | Party/Customer/Supplier orphan و Role | صفر orphan؛ Party غیرهم‌Store quarantine |
| DQ-06 | Receipt/Payment/Check/Refund JE link و status | هر سند JE یکتا یا quarantine |
| DQ-07 | Allocation مبلغ/outstanding/Store/Branch/Party | صفر over-allocation |
| DQ-08 | Movement Store/Branch/Warehouse/source | صفر scope mismatch؛ unlinked گزارش |
| DQ-09 | Currency/Unit/Tax snapshot | فقط نگاشت یکتا؛ مبهم quarantine |
| DQ-10 | Module/RBAC/UserRole/Menu | ۵ نقش × ۲۶ capability؛ Module ناشناخته quarantine |
| DQ-11 | Duplicate source/event/number | صفر duplicate تأییدنشده |
| DQ-12 | Audit/Outbox/Idempotency | هیچ Audit/Event جعلی یا تکراری |
| DQ-13 | Negative Cash/AR/AP | هر مانده منفی طبقه‌بندی یا quarantine شود |
| DQ-14 | Snapshot/Cost/Account Mapping | هیچ snapshot/cost/mapping الزامی غایب نماند |

### ۷.۴ تصمیم‌های الزامی قبل از Cutover

| موضوع | گزینه‌های مجاز | ممنوع |
|---|---|---|
| صندوق منفی D-01 | reversal پرداخت اشتباه؛ آورده/قرض با سند؛ Opening اصلاحی؛ quarantine | JE جعلی، دستکاری مستقیم GL |
| AR منفی D-02 | refund؛ on-account/advance؛ netting با AP؛ quarantine | حذف فاکتور/تخصیص، صفرکردن مصنوعی |
| Party snapshot D-03 | snapshot سند/Audit؛ `legacy_current`؛ quarantine | استفاده از هویت فعلی به‌عنوان تاریخی |
| Cost snapshot D-04 | snapshot Movement با Audit؛ بازمحاسبهٔ مستند | حدس قیمت/هزینه |
| حساب‌های غایب D-05 | Pack Additive apply | تغییر کد/ID حساب موجود |
| Branch 2 D-06 | disable؛ Opening با activation؛ quarantine | Branch فعال بدون خزانه/Opening |
| POS Session D-07 | close؛ carry-over صریح با Audit | رهاکردن Session باز |
| posted_by D-08 | null + label؛ شاهد/Audit | actor جعلی |
| national_id D-09 | تکمیل؛ استثنای صریح | unique اجباری بدون cleanup |
| Sequence | `max_used+1` | reset/شماره تکراری |

---

## ۸. Parity Gate

| ID | حوزه | معیار |
|---|---|---|
| MIG-01 | GL | تعداد JE/Line، Dr/Cr و مانده هر Account/Store/Branch/FY برابر |
| MIG-02 | Event Identity | source/event/date/number/reversal/status بدون تغییر |
| MIG-03 | AR/AP | GL 1103/2101 = Invoice outstanding + Opening AR/AP + Advance؛ Party Statement برابر |
| MIG-04 | Treasury | Receipt/Payment/Check/Refund/Allocation و Cash Flow برابر |
| MIG-05 | Inventory | Movement، quantity، average/cost، لایه‌های هزینه و Warehouse value برابر؛ روش شعبه ثبت‌شده |
| MIG-06 | Opening | هر JE تاریخی به Batch متصل؛ Inventory/Equity حفظ |
| MIG-07 | Dimension | Party/Warehouse/Treasury الزامی برای GL جدید؛ قدیمی quarantine |
| MIG-08 | VAT | Invoice Tax Line و GL VAT برابر |
| MIG-09 | RBAC | ۵ نقش × ۲۶ capability، route/scope parity |
| MIG-10 | Module/Menu | Module state، Permission، Menu tree چهارسطحی برابر |
| MIG-11 | Idempotency | rerun هیچ ردیف/JE تکراری ایجاد نمی‌کند |
| MIG-12 | Double GL | count + event identity؛ حتی اختلاف خالص صفر |
| MIG-13 | Cross-DB | SQLite و MariaDB/MySQL نتیجهٔ منطقی یکسان |
| MIG-14 | Backup | restore clone و checksum تأییدشده |
| MIG-15 | Manual Subledger | هر ردیف دستی AR/AP یک Open Item Adjustment دارد؛ Missing → D-11 |
| MIG-16 | Valuation | `sum(layer value) = inventory_value` برای FIFO/شناسایی ویژه و `average_cost × qty = value` برای میانگین |

### ۸.۱ Parity اختصاصی Opening

1. تعداد JEهای `entry_kind=opening` قبل و بعد برابر است.
2. جمع Dr/Cr JEهای Opening قبل و بعد برابر است.
3. تعداد/جمع `inventory_openings` و `inventory_opening_items` برابر است.
4. `inventory_openings.total_cost` = جمع items = JE Inventory Debit = جمع Opening Movement total_cost.
5. `OpeningInventoryService::reconciliation()` برابر صفر است.
6. هر `opening_batches.journal_entry_id` به JE Posted موجود اشاره می‌کند؛ هیچ JE Opening بدون Batch و هیچ Batch بدون JE (به‌جز `zero`) نیست.
7. جمع `opening_balance_lines.debit` با `credit` هر Batch برابر است.
8. `party_snapshot` هر Opening Line با شاهد سند/Audit برابر است؛ Missing → quarantine.
9. `inventory_balances` با Movementهای Opening و بعدی سازگار است.
10. Cash/Bank Opening در Cash Flow به‌عنوان مانده ابتدایی نمایش داده می‌شود، نه Inflow.
11. AR/AP Opening در GL + Party Statement + Invoice Outstanding + Aging به‌صورت ترکیبی تطبیق داده می‌شود.

---

## ۹. Cutover و Rollback

### ۹.۱ ترتیب Cutover

1. Backup و checksum نهایی.
2. Maintenance/read-only و drain queue.
3. Expand waves.
4. Backfill dry-run و apply stage-by-stage.
5. Parity و بازبینی quarantine.
6. Dual-write/shadow با high-water mark.
7. Switch per-store.
8. Smoke test و بازگشایی نوشتن.
9. پایش و parity مجدد.

پیش از Switch، blockerهای D-01 تا D-05 و D-11 باید تعیین تکلیف شده باشند؛ هیچ‌کدام با اصلاح خودکار یا JE دوم بسته نمی‌شوند. D-12 با ممنوعیت تغییر روش در MVP بسته می‌شود و D-13 باید برای هر شعبهٔ فعال ثبت شده باشد.

### ۹.۲ Checklist Cutover

| زمان | اقدام | Gate |
|---|---|---|
| T-7 | clone دادهٔ واقعی، dry-run کامل، restore drill | baseline و backup تأییدشده |
| T-1 | backup نهایی، checksum، drain queue، maintenance | هیچ job در حال mutation |
| T0 | Expand، Backfill dry-run، Apply stage-by-stage | هر Stage Gate سبز |
| T0+ | parity، quarantine review، dual-write/shadow | صفر mismatch تأییدنشده |
| Switch | per-store writer/read switch | smoke test و permission/module/menu سبز |
| T+1 | پایش، parity مجدد، بازبینی خطاها | هیچ خطای مالی/تکراری |
| T+7 | Contract فقط با تأیید | backup + signoff |

### ۹.۳ Rollback

- قبل از Switch: rollback به legacy با feature flag و بدون حذف دادهٔ target.
- پس از Switch: forward-fix یا restore کنترل‌شده؛ حذف کور جداول ممنوع.
- DDL غیرتراکنشی با checkpoint و backup جبران می‌شود.
- هیچ down migration داده‌دار بدون guard اجرا نمی‌شود.
- Opening/Batch/Allocation/RBAC داده‌دار حذف نمی‌شوند.

| نقطه | Rollback مجاز |
|---|---|
| R0 قبل از Expand | Restore کامل backup |
| R1 بعد از Expand، قبل از Backfill | Drop فقط جداول/ستون‌های target-only همان Wave؛ legacy حفظ |
| R2 بعد از Backfill، قبل از Switch | Feature flag به legacy؛ دادهٔ target حفظ و read-only |
| R3 بعد از Switch | Forward-fix یا Restore؛ حذف کور ممنوع |

### ۹.۴ Signoff

- مالک محصول: تأیید دامنه، quarantine و Cutover.
- فنی: backup/restore، migration، parity.
- مالی: GL/AR/AP/Inventory/VAT/Opening.
- امنیت: RBAC/Module/Menu.
- پذیرش دستی Chrome/Firefox همچنان جداگانه است.

---

## ۱۰. معیار پذیرش P0-05

- [x] دامنه و اصول مهاجرت مشخص شد.
- [x] موج‌های Expand و وابستگی‌ها تعریف شد.
- [x] Stageهای Backfill و Gateها تعریف شد.
- [x] Opening تاریخی و جدید تعریف شد.
- [x] Data Quality و Quarantine تعریف شد.
- [x] Parity، Cutover و Rollback تعریف شد.
- [x] وضعیت ۷۵ migration/۵۹ جدول و شکاف‌های schema فعلی ثبت شد.
- [x] OpeningService واحد و تغییرات لازم قبل از Cutover مشخص شد.
- [x] قواعد Audit/Outbox/Backfill بدون جعل تاریخ تعریف شد.
- [x] یافته‌های واقعی Preflight و blockerهای D-01 تا D-05 ثبت شدند.
- [x] هیچ کد، migration، Seeder یا دادهٔ واقعی تغییر نکرد.
- [x] مسیر بدون جعل تاریخ/Audit و با حفظ GL مشخص شد.

---

## ۱۱. شواهد و مراجع

- `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`
- `.codex/MVP-CODING-ACCOUNT-PACK-AND-POSTING-MATRIX.md`
- `.codex/MVP-DIMENSION-PARTY-ROLE-AND-SETTLEMENT-CONTRACTS.md`
- `.codex/MVP-MODULE-RBAC-AND-DYNAMIC-MENU-CONTRACTS.md`
- `.codex/PROJECT-CONTEXT.md`
- `.codex/project-audit-and-roadmap.md`
- `app/Services/Accounting/ManualJournalService.php`
- `app/Services/Inventory/OpeningInventoryService.php`
- `app/Services/Accounting/PostingService.php`
- `app/Services/Inventory/InventoryService.php`
- `database/migrations/`
