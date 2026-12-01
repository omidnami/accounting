# Dimension، Party Role و قراردادهای تسویه MVP پایهٔ حسابداری

تسک: `P0-03`
تاریخ: ۲۰۲۶-۱۱-۲۸
وضعیت: طراحی نهایی؛ اجرایی‌نشده
وابستگی: `P0-01`, `P0-02`
خروجی بعدی: `P0-04` — قرارداد Module، Permission و Menu

این سند مدل فیزیکی Dimension و Party Role و اصلاحات مالی ممیزی‌شده را قبل از کدنویسی تعیین می‌کند. هیچ migration، Model، Service یا رفتار runtime در این تسک تغییر نکرده است.

مراجع مرتبط:

- `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`
- `.codex/MVP-CODING-ACCOUNT-PACK-AND-POSTING-MATRIX.md`
- `.codex/MVP-BASE-IMPLEMENTATION-PLAN.md`

---

## ۱. نتیجهٔ ممیزی و تعیین تکلیف

| یافتهٔ ممیزی | تصمیم نهایی | محل |
|---|---|---|
| اختلاف نرخ واقعی هنگام تسویه مشخص نیست | سود/زیان تسعیر تحقق‌یافته در `4203/5203` ثبت می‌شود؛ گرد کردن در `5202` جدا می‌ماند | بند ۵ |
| دو حالت Netting اشتباه بودند | Netting فقط AR/AP یا Customer Advance/Supplier Advance را کاهش می‌دهد؛ reclassification خارج از Netting است | بند ۵.۴ |
| on-account با advance_application خلط می‌شد | `on_account_application` نوع مستقل با سقف مبدأ/مقصد و JE فقط در صورت FX است | بند ۵.۲ تا ۵.۵ |
| اتصال Dimension به Warehouse/TreasuryAccount ناقص است | Valueهای source-backed با FK مرکب، Branch مشتق‌شده و snapshot منبع مدل می‌شوند | بند ۳ |
| `document_party_roles` فاقد `party_id` است | `party_id`, assignment، snapshot نقش/هویت، تاریخ سند و provenance اجباری می‌شوند | بند ۴.۴ |
| تغییر ارز پایه و precision کنترل نشده بود | ارز پایه پس از اولین GL قفل می‌شود؛ precision و rounding صریح شد | بند ۵.۱ |
| Opening برای شعب/انبارهای دیررس ناقص بود | `opening_scope` و lifecycle فعال‌سازی/zero-opening تعریف شد | بند ۶ |
| Dual-write منبع حقیقت مشخص نداشت | high-water mark، یک writer، یک transaction، یک JE و mismatch gate تعریف شد | بند ۷ |

معماری کلی P0-01 حفظ می‌شود. این اصلاحات گسترش دامنه MVP نیستند و Print Agent، طراح فاکتور/سربرگ، ماژول‌های صنفی و تخصصی همچنان خارج از دامنه‌اند.

---

## ۲. مبنای فعلی

- Party هویت مشترک است و Customer/Supplier پروفایل مالی/عملیاتی همان Party هستند.
- یک Party می‌تواند هم‌زمان Customer و Supplier باشد، اما Request/Controller/UI هنوز نقش‌ها را hard-code می‌کنند.
- `journal_entry_lines.party_id` مستقیماً به Party وصل است؛ Dimension Party فیزیکی وجود ندارد.
- snapshot هویت Party روی Invoice، Receipt، Payment، Check، ReturnRefund و JE Line وجود دارد؛ snapshot نقش وجود ندارد.
- Warehouse و TreasuryAccount هر دو Branch-scoped و کدشان داخل Branch یکتاست.
- هیچ جدول فیزیکی برای Dimension، Party Role، Currency، Opening Batch یا Treasury Document هدف وجود ندارد.
- Receipt/Payment فعلی فقط direct allocation دارند و مبلغ سند از مجموع allocationها می‌آید.
- AR/AP جدول open-item مستقل ندارد و گزارش‌های outstanding/status/aging می‌توانند بعد از refund متفاوت شوند.
- PostingService، Transaction، Audit append-only و Outbox موجودند و باید حفظ شوند.

---

## ۳. مدل فیزیکی Dimension

### ۳.۱ اصول

1. Party Role جایگزین Dimension Party نیست؛ Party هویت قابل تجمیع است و Role رابطهٔ تجاری/عملیاتی روی همان Party.
2. Store، Branch، Fiscal Year و Period ابعاد تحلیلی نمی‌شوند و native باقی می‌مانند.
3. هر Party، Warehouse و TreasuryAccount حداکثر یک Dimension Value از نوع مربوط دارد.
4. Valueهای Warehouse/TreasuryAccount Branch را به‌صورت مشتق‌شده از منبع دارند.
5. گزارش تاریخی از snapshot JE Line استفاده می‌کند، نه نام/کد فعلی Value.
6. دادهٔ master استفاده‌شده hard-delete نمی‌شود؛ deactivate/expire می‌شود.
7. Valueهای source-backed در MVP leaf-only هستند.

ابعاد اولیه:

```text
party
cost_center
profit_center
project
treasury_account
warehouse
```

### ۳.۲ `dimension_types`

| فیلد | نوع/قید |
|---|---|
| `id` | PK |
| `code` | `varchar(80)`، یکتا، ماژولی namespace‌دار |
| `name` | `varchar(150)` |
| `source_kind` | `party \| warehouse \| treasury_account \| custom` |
| `store_id` | nullable؛ Type سیستم با NULL |
| `module_code` | nullable؛ provenance تا P0-04 |
| `is_system` | boolean |
| `is_active` | boolean |
| `version` | optimistic lock |

قواعد:

- `UNIQUE(code)` و `UNIQUE(id, source_kind)`.
- Type اختصاصی Store فقط در همان Store Value می‌پذیرد.
- `code`, `source_kind` و `store_id` پس از ایجاد Value قابل تغییر نیستند.
- غیرفعال‌سازی Type دادهٔ تاریخی را حذف نمی‌کند.

### ۳.۳ `dimension_values`

| فیلد | نوع/قید |
|---|---|
| `id` | PK |
| `dimension_type_id` | FK |
| `store_id` | FK |
| `branch_id` | nullable |
| `branch_scope_id` | `COALESCE(branch_id, 0)` |
| `source_kind` | باید با Type یکسان باشد |
| `code`, `name` | snapshot-friendly |
| `parent_id` | nullable؛ همان Type/Store/Branch scope |
| `party_id` | nullable FK |
| `warehouse_id` | nullable FK |
| `treasury_account_id` | nullable FK |
| `is_active` | boolean |
| `valid_from`, `valid_to` | بازهٔ اعتبار |
| `version` | optimistic lock |

قید backing:

```text
party:
  party_id NOT NULL
  warehouse_id IS NULL
  treasury_account_id IS NULL
  branch_id IS NULL

warehouse:
  warehouse_id NOT NULL
  party_id IS NULL
  treasury_account_id IS NULL
  branch_id = warehouse.branch_id

treasury_account:
  treasury_account_id NOT NULL
  party_id IS NULL
  warehouse_id IS NULL
  branch_id = treasury_account.branch_id

custom:
  party_id IS NULL
  warehouse_id IS NULL
  treasury_account_id IS NULL
  branch_id nullable
```

یکتایی:

```text
UNIQUE(dimension_type_id, store_id, branch_scope_id, code)
UNIQUE(dimension_type_id, party_id)
UNIQUE(dimension_type_id, warehouse_id)
UNIQUE(dimension_type_id, treasury_account_id)
UNIQUE(id, dimension_type_id, store_id, branch_scope_id)
UNIQUE(id, dimension_type_id, store_id)
```

`branch_scope_id` برای سازگاری SQLite/MariaDB/MySQL لازم است تا چند NULL در Branch، کد Store-wide را تکراری نکند.

FKهای مرکب هدف:

```text
(dimension_type_id, source_kind) -> dimension_types(id, source_kind)
(store_id) -> stores(id)
(branch_id, store_id) -> branches(id, store_id)
(party_id, store_id) -> parties(id, store_id)
(warehouse_id, branch_id, store_id) -> warehouses(id, branch_id, store_id)
(treasury_account_id, branch_id, store_id) -> treasury_accounts(id, branch_id, store_id)
```

برای این FKها باید uniqueهای مرکب زیر additive اضافه شوند:

```text
parties(id, store_id)
branches(id, store_id)
accounts(id, store_id)
warehouses(id, branch_id, store_id)
treasury_accounts(id, branch_id, store_id)
```

قواعد:

- `valid_to` یا NULL است یا بعد از `valid_from`.
- `code` پس از استفاده در JE Line قابل تغییر نیست؛ `name` با Audit قابل تغییر است.
- Parent باید همان Type/Store/Branch scope و بدون چرخه باشد.
- Value باید در تاریخ JE فعال و معتبر باشد؛ reversal تاریخی از snapshot اصل استفاده می‌کند.
- Party Value شرکت‌گستر و بدون Branch است؛ مانده و گردش Party از `journal_entry_lines.branch_id` و `open_items.branch_id` به تفکیک شعبه محاسبه می‌شود.
- Warehouse و TreasuryAccount Value از منبع خود Branch می‌گیرند و در JE باید با Branch همان ردیف سازگار باشند.

### ۳.۴ `account_dimension_requirements`

| فیلد | نوع/قید |
|---|---|
| `id` | PK |
| `account_id`, `store_id` | FK مرکب |
| `dimension_type_id` | FK |
| `required` | boolean |
| `default_dimension_value_id` | nullable؛ همان Type/Store |
| `version` | نسخهٔ requirement |
| `effective_from`, `effective_to` | بازهٔ اعتبار |
| `created_by` | FK کاربر |

قواعد:

- `UNIQUE(account_id, dimension_type_id, version)`.
- `UNIQUE(account_id, dimension_type_id, effective_from)`.
- requirement استفاده‌شده update نمی‌شود؛ نسخهٔ جدید ساخته می‌شود.
- بازه‌های یک Account/Type نباید هم‌پوشانی داشته باشند.
- requirement مؤثر بر اساس `JE.entry_date` انتخاب می‌شود.
- `accounts.requires_party` به requirement نسخهٔ ۱ Dimension Party backfill می‌شود.
- Default برای Warehouse/TreasuryAccount نمی‌تواند ثابت و Store-wide باشد؛ انتخاب Branch-specific در posting context انجام می‌شود.

### ۳.۵ `journal_entry_line_dimensions`

| فیلد | نوع/قید |
|---|---|
| `journal_entry_line_id` | FK |
| `dimension_type_id` | FK |
| `dimension_value_id` | FK |
| `dimension_type_code_snapshot` | snapshot |
| `value_code_snapshot` | snapshot |
| `value_name_snapshot` | snapshot |
| `value_version_snapshot` | snapshot |
| `snapshot_source` | `live \| document \| backfill_audit \| legacy_current` |

قواعد:

- `UNIQUE(journal_entry_line_id, dimension_type_id)`.
- FK مرکب Value/Type.
- Value باید هم‌Store و در صورت Branch-scoped، هم‌Branch JE باشد.
- Type/Value در تاریخ سند معتبر باشند.
- پس از Posted شدن JE، pivot immutable است.
- reversal، pivot و snapshotهای خط اصل را کپی می‌کند و Value فعلی را دوباره capture نمی‌کند.

### ۳.۶ قاعدهٔ استخراج Dimension بر اساس عملیات

| عملیات/حساب | Dimension مطلوب | منبع |
|---|---|---|
| AR/AP و Advance | Party | Party سند یا Document Party Role |
| Inventory و COGS | Warehouse | InventoryMovement مبدأ/مقصد |
| وجه واقعی Treasury | TreasuryAccount | TreasuryDocumentLeg |
| Check Receivable/Payable | Party اختیاری؛ TreasuryAccount فقط در Settlement | Check و سند مبدأ |
| Expense/Other Income | Cost/Profit Center طبق requirement؛ Party فقط اگر Payee واقعی باشد | ورودی سند |
| Capital | Party اجباری ندارد؛ Owner/Investor فقط اگر نقش واقعی وجود دارد | Document Party Role |
| Opening | Party/Warehouse/TreasuryAccount از Opening Balance Line | Opening Batch |

اگر یک JE Line تجمیعی چند Warehouse را پوشش دهد، باید به چند خط با Warehouse مجزا شکسته شود.

### ۳.۷ سازگاری `party_id` قدیمی

در Dual-write:

- اگر `journal_entry_lines.party_id` موجود است، Value Party متناظر ساخته/یافت می‌شود و pivot Party ثبت می‌گردد.
- اگر pivot Party موجود است، `party_id` از Value مشتق می‌شود.
- هر دو مقدار باید دقیقاً یکسان باشند؛ mismatch کل posting را rollback می‌کند.
- reversal باید `party_id`، snapshot و pivot اصل را حفظ کند.
- پس از parity، گزارش‌ها فقط pivot/snapshot می‌خوانند و `party_id`/`requires_party` طبق Contract حذف می‌شوند.

---

## ۴. مدل فیزیکی Party Role

### ۴.۱ `party_roles`

| فیلد | نوع/قید |
|---|---|
| `id` | PK |
| `code` | `varchar(80)`، یکتا |
| `name` | `varchar(150)` |
| `store_id` | nullable |
| `module_code` | nullable؛ بعد از P0-04 به `module_id` تبدیل می‌شود |
| `is_system` | boolean |
| `is_active` | boolean |
| `profile_schema_json` | فقط پروفایل غیرمالی |
| `version` | optimistic lock |

نقش‌های سیستم اولیه: `customer`, `supplier`.

قواعد:

- Role سراسری `store_id=NULL` دارد.
- Role اختصاصی Store فقط در همان Store assignment می‌پذیرد.
- کد Role سیستم immutable است.
- Role استفاده‌شده حذف نمی‌شود؛ deactivate می‌شود.
- نقش‌های ماژولی namespace‌دار هستند.

### ۴.۲ `party_role_entity_types`

```text
party_role_id
entity_type: individual | organization
PRIMARY KEY(party_role_id, entity_type)
```

این جدول جایگزین JSON آزاد `allowed_entity_types` است و اعتبارسنجی نوع Party را قابل اتکا می‌کند.

### ۴.۳ `party_role_assignments`

| فیلد | نوع/قید |
|---|---|
| `id` | PK |
| `party_id`, `store_id` | FK مرکب |
| `party_role_id` | FK |
| `is_active` | boolean |
| `active_role_id` | helper؛ وقتی فعال، برابر `party_role_id` |
| `valid_from`, `valid_to` | بازهٔ اعتبار |
| `profile_json` | فقط غیرمالی |
| `assigned_by` | FK کاربر |
| `version` | optimistic lock |

قواعد:

- `UNIQUE(party_id, party_role_id, valid_from)`.
- `UNIQUE(party_id, active_role_id)` برای فقط یک assignment فعال هر Role.
- Party.store_id باید با assignment.store_id برابر باشد.
- Role Store-scoped باید هم‌Store باشد.
- `party.entity_type` باید در `party_role_entity_types` مجاز باشد.
- بازه‌های Assignment برای یک Party/Role هم‌پوشانی ندارند.
- پروفایل مالی `credit_limit`, `payment_terms`, `sales_notes`, `lead_time_days` و `purchasing_notes` در Customer/Supplier باقی می‌ماند.
- extension tableهای مالی آینده بهتر است به `party_role_assignment_id` متصل شوند، نه فقط `party_id`.

نقش مؤثر برای عملیات جدید:

```text
Party active
AND Role active
AND Assignment active
AND document_date within assignment validity
AND entity_type allowed
AND module enabled, if module-contributed
AND financial profile active, for customer/supplier
```

این بررسی در یک `PartyRoleService` متمرکز انجام می‌شود، نه در Controller/UI.

### ۴.۴ `document_party_roles`

| فیلد | نوع/قید |
|---|---|
| `document_type`, `document_id` | سند چندریختی |
| `store_id` | FK |
| `party_id` | اجباری و صریح |
| `party_role_id` | FK |
| `party_role_assignment_id` | nullable برای legacy labeled |
| `is_primary` | boolean |
| `primary_party_id` | helper برای یک Primary Party در سند |
| `party_role_snapshot` | JSON immutable |
| `party_snapshot` | JSON immutable |
| `assignment_valid_from`, `assignment_valid_to` | snapshot |
| `document_date` | تاریخ مؤثر سند |
| `captured_at`, `captured_by` | زمان/actor واقعی capture |
| `capture_source` | `live \| legacy_document_type \| backfill_audit` |
| `provenance_json` | شاهد backfill |

قواعد:

- `UNIQUE(document_type, document_id, party_id, party_role_id)`.
- `UNIQUE(document_type, document_id, primary_party_id)`.
- `party_id` باید با Party اصلی سند از مسیر Customer/Supplier/Party مستقیم یکسان باشد.
- سند باید موجود، هم‌Store و از نوع allowlist باشد.
- snapshot فقط هنگام نهایی‌شدن سند نوشته می‌شود؛ Draft قابل ویرایش، Posted immutable است.
- همهٔ Roleهای مؤثر Party snapshot می‌شوند؛ Role اصلی با `is_primary=true` مشخص می‌شود.
- Role ثانویه می‌تواند در همان سند حضور داشته باشد، مانند Party دو‌نقش روی Invoice.
- Expense/Other Income/Capital بدون Party واقعی، Role مصنوعی نمی‌سازند.

نگاشت تاریخ سند در registry/metadata:

```text
Invoice -> invoice_date
Receipt -> receipt_date
Payment -> payment_date
Check -> due_date
ReturnRefund -> refund_date
JournalEntry -> entry_date
```

### ۴.۵ snapshot و provenance

`party_role_snapshot` حداقل شامل:

```text
schema_version
party_id
party_role_id
role_version
code/name
store_id/module_code
allowed_entity_types
is_system
assignment_id/version/validity
profile_json
```

`party_snapshot` از قرارداد فعلی هویت Party استفاده می‌کند و در سند نهایی immutable است.

برای دادهٔ legacy:

- `capture_source=legacy_document_type` فقط نقش را از نوع سند استنتاج و labeled می‌کند.
- `party_role_assignment_id=NULL` و ادعای assignment مؤثر در گذشته ممنوع است.
- دادهٔ بدون شاهد هویت، quarantine می‌شود.

### ۴.۶ سخت‌سازی تدریجی Party

پس از preflight و cleanup:

- `customers.party_id` و `suppliers.party_id` به `NOT NULL` تبدیل می‌شوند.
- Individual به `national_id` و Organization به `tax_id` نیاز دارد.
- duplicateهای legacy پیش از unique شدن quarantine می‌شوند.
- برای unique مشروط، helper key زیر استفاده می‌شود:

```text
national_id_scope_key = store_id + ':' + national_id  // فقط Individual
tax_id_scope_key     = store_id + ':' + tax_id      // فقط Organization
```

این سخت‌گیری ناگهانی پیش از backfill مجاز نیست.

---

## ۵. قراردادهای تسویه ارزی و Allocation

### ۵.۱ ارز، precision و TreasuryAccount

- مبلغ اصلی `decimal(24,4)`؛ مبلغ پایه `decimal(24,2)`؛ نرخ `decimal(28,8)`.
- MVP فقط ارزهای پول با precision بین ۰ تا ۴ را پشتیبانی می‌کند.
- گرد کردن half-up و بدون float انجام می‌شود.
- نرخ `base_per_quote` است: `base_amount = original_amount × exchange_rate_snapshot`.
- `rate_source_snapshot`, `rate_effective_at_snapshot` و `currency_rate_id nullable` ثبت می‌شوند.
- تغییر ارز پایه پس از اولین Posted JE در MVP ممنوع است.
- `IRT` کد ISO نیست و در backfill خودکار با `IRR` یکی فرض نمی‌شود؛ نیازمند تصمیم/تأیید صریح است.
- TreasuryAccount در MVP یک `currency_id` دارد؛ Receipt/Payment باید هم‌ارز TreasuryAccount باشد.
- Check و ReturnRefund نیز ارز، مبلغ اصلی، مبلغ پایه و نرخ snapshot دارند.
- Invoice fields موجود به‌عنوان base حفظ می‌شوند؛ fields اصلی مانند `original_total`, `original_tax_total` و line equivalents اضافه می‌شوند.

### ۵.۲ تفکیک on-account و Advance

| حالت | GL هنگام دریافت/پرداخت | تخصیص بعدی |
|---|---|---|
| on-account | Dr Cash / Cr AR یا Dr AP / Cr Cash | کاهش open item روی AR/AP؛ Advance لمس نمی‌شود |
| advance | Dr Cash / Cr Customer Advance یا Dr Supplier Advance / Cr Cash | انتقال Advance ↔ AR/AP با JE مستقل |

`on_account_application` نوع مستقل Allocation است و هرگز به `advance_application` تبدیل نمی‌شود.

### ۵.۳ ساختار فیزیکی `treasury_allocations`

| گروه | فیلدها |
|---|---|
| Scope | `store_id`, `branch_id`, `party_id` |
| رویداد | `treasury_document_id`, `invoice_id nullable`, `source_treasury_document_id nullable`, `counter_treasury_document_id nullable`, `source_settlement_lot_id nullable`, `target_settlement_lot_id nullable` |
| نوع | `allocation_kind`: `direct \| on_account_application \| advance_application \| netting` |
| جفت Netting | `allocation_role`: `primary \| counter`، `counter_allocation_id nullable` |
| مبدأ | `source_currency_id`, `source_original_amount`, `source_exchange_rate_snapshot`, `source_carrying_amount` |
| مقصد | `target_currency_id`, `target_original_amount`, `target_exchange_rate_snapshot`, `target_carrying_amount` |
| FX | `fx_gain_amount`, `fx_loss_amount` |
| اتصال GL | `source_journal_entry_line_id`, `target_journal_entry_line_id`, `fx_journal_entry_line_id` |
| وضعیت | `allocation_date`, `status`, `application_journal_entry_id nullable`, `reversal_of_id nullable` |
| Idempotency | `idempotency_key`, `request_hash`, `compatibility_key nullable` |

قواعد:

- مبدأ و مقصد در MVP هم‌Store، هم‌Party و هم‌ارز هستند.
- Direct Allocation به JE اصلی Receipt/Payment متصل است و JE دوم ندارد.
- On-account Application بدون FX، JE ندارد؛ با FX، JE مستقل دارد.
- Advance Application همیشه JE انتقال Advance ↔ AR/AP دارد.
- `unique(receipt_id, invoice_id)` فعلی به‌صورت کورکورانه منتقل نمی‌شود؛ چند application جزئی به یک Invoice مجاز است.
- Allocationهای Posted immutable هستند و reversal، available balances را در همان Transaction بازمی‌گرداند.

### ۵.۴ ماتریس اصلاح‌شدهٔ Netting

| رویداد مجاز | بدهکار | بستانکار |
|---|---|---|
| تهاتر AR/AP همان Party | AP به carrying amount فاکتور خرید | AR به carrying amount فاکتور فروش |
| تهاتر Customer Advance/Supplier Advance همان Party | Customer Advance به carrying amount | Supplier Advance به carrying amount |

اختلاف carrying amount در هر دو حالت به `realized_fx_gain/loss` می‌رود.

این موارد Netting نیستند:

| انتقال مانده | چرا Netting نیست |
|---|---|
| AP ↔ Customer Advance | هر دو بدهی‌اند؛ فقط reclassification بدهی است |
| Supplier Advance ↔ AR | هر دو دارایی‌اند؛ فقط reclassification دارایی است |

در صورت نیاز آینده، این انتقال‌ها با قرارداد جداگانه `balance_reclassification` بررسی می‌شوند؛ در MVP به‌عنوان Netting ثبت نمی‌شوند.

### ۵.۵ فرمول و ثبت realized FX

برای سمت Customer، شامل Receipt، On-account Application، Advance Application، دریافت چک و AR در Netting:

```text
fx_gain_base = source_carrying_amount - target_carrying_amount
```

برای سمت Supplier، شامل Payment، On-account Application، Advance Application، پرداخت چک و AP در Netting:

```text
fx_gain_base = target_carrying_amount - source_carrying_amount
```

- `fx_gain_amount` و `fx_loss_amount` هر دو غیرمنفی‌اند و در هر Allocation حداکثر یکی nonzero است.
- مقدار مثبت فرمول: Credit `realized_fx_gain` / `4203`.
- مقدار منفی فرمول: Debit `realized_fx_loss` / `5203`.
- اختلاف ناشی از گرد کردن، پیش از محاسبهٔ FX جدا شده و به `currency_rounding_difference` / `5202` می‌رود.
- خط FX در Cash Flow `non_cash` است؛ وجه واقعی Category عملیات را دارد.
- period-end revaluation خارج از MVP است.

مثال:

- Invoice ۱۰۰ دلاری با نرخ ۸۰٬۰۰۰: AR = ۸٬۰۰۰٬۰۰۰.
- Receipt ۱۰۰ دلاری با نرخ ۹۰٬۰۰۰: Dr Bank ۹٬۰۰۰٬۰۰۰ / Cr AR ۸٬۰۰۰٬۰۰۰ / Cr realized_fx_gain ۱٬۰۰۰٬۰۰۰.

### ۵.۶ open-item و settlement lot

AR/AP هدف به open-item projection نیاز دارد تا outstanding، status و aging یک منبع مشترک داشته باشند.

#### `open_items`

- یک ردیف به‌ازای هر Invoice AR/AP.
- `store_id`, `branch_id`, `party_id`, `invoice_id`, `currency_id`.
- `original_amount`, `base_carrying_amount`, `settled_original`, `settled_base`, `status`, `due_date`.
- حرکات issue/return/refund/allocation/reversal به‌صورت immutable event ثبت و projection در همان Transaction به‌روزرسانی می‌شود؛ علامت حرکت: issue مثبت، return credit منفی، refund مثبت، allocation منفی و reversal معکوس حرکت اصل.
- گزارش‌های AR/AP، Aging و Party Statement باید از همین projection بخوانند.
- ماندهٔ Party به تفکیک `branch_id` گزارش می‌شود؛ هویت Party همچنان Store-wide است.
- Open Item Adjustment فقط از اسناد تخصصی (سند تعدیل طرف‌حساب، برگشت، Refund) ساخته می‌شود؛ سند دستی اجازهٔ ساخت Open Item ندارد.
- سند تعدیل طرف‌حساب یک حرکت immutable با `source_type=party_adjustment` و دلیل اجباری می‌سازد.

#### `settlement_lots` و `treasury_document_balances`

- هر Receipt/Payment on-account، Advance و Check یک lot با ارز، نرخ تاریخی و carrying amount دارد.
- `available_original` و `available_base` با Allocation/Reversal به‌روزرسانی می‌شوند.
- constraint غیرمنفی‌بودن available و lock رکورد، سقف مبدأ را تضمین می‌کند.
- Invoice مقصد نیز outstanding original/base خود را زیر lock دوباره محاسبه می‌کند.

فرمول سقف:

```text
source_available_original = source.original_amount - Σ active applications - Σ posted source_refunds
source_available_base     = source.base_amount     - Σ active applications - Σ posted source_refunds

target_available_original = invoice.original_total - Σ active return_credits + Σ posted refunds - Σ active applications
target_available_base     = invoice.base_total     - Σ active return_credits + Σ posted refunds - Σ active applications
```

ترتیب lock باید قطعی و یکسان باشد، مثلاً بر اساس `(entity_type, id)`؛ سپس available amounts دوباره زیر lock محاسبه شوند.

### ۵.۷ reversal و bounce

- reversal، currency، rate، original amount، carrying amount، mapping snapshot و JE Lineهای اصل را حفظ می‌کند.
- reversal Allocation، source/target available balances و open-item را هم‌زمان بازمی‌گرداند.
- bounce چک، Allocation و FX مرتبط را نیز معکوس/غیرفعال می‌کند؛ فقط JE بانکی کافی نیست.
- retry با key/hash یکسان همان نتیجه را برمی‌گرداند؛ key یکسان با hash متفاوت conflict می‌دهد.

---

## ۶. چرخهٔ Opening برای شعب و انبارهای دیررس

### ۶.۱ `opening_scope`

| Scope | تاریخ | شرایط | یکتایی |
|---|---|---|---|
| `fiscal_year` | اولین روز نخستین FiscalYear | قبل از Posted Activity Store | Store/Branch/FiscalYear |
| `branch_inception` | `branch.activated_on` | شعبهٔ جدید، قبل از Posted Activity همان شعبه | Store/Branch |
| `warehouse_inception` | `warehouse.activated_on` | انبار جدید، قبل از اولین Movement خودش | Store/Warehouse |
| `legacy_compatibility` | تاریخ JE تاریخی | فقط backfill؛ بدون JE جدید | provenance مبدأ |

سال مالی بعدی Opening دستی ندارد؛ Balance Sheet از GL تجمعی و Closing سال قبل ادامه می‌یابد.

### ۶.۲ lifecycle شعب و انبار

Branch:

```text
pending_activation -> active
opening_status: pending | zero_opening | posted
activated_on
opening_completed_at
```

Warehouse:

```text
pending_initialization -> empty | initialized -> active
activated_on
```

قواعد:

- تا Opening Posted یا اعلام صریح zero/empty، هیچ سند عملیاتی برای شعبه/انبار ساخته نمی‌شود.
- zero opening یک `opening_batches` با `status=zero` و `journal_entry_id=null` دارد؛ هیچ JE یا خط صفر ساخته نمی‌شود.
- sequenceهای FiscalYearهای Open باید پیش از فعال‌سازی شعبه provision شوند.
- activity شامل Posted JE، Invoice تأییدشده، Receipt/Payment Posted، InventoryMovement، StockCount و POS است؛ فعالیت Draft را block نمی‌کند.
- ترتیب همان روز با `posted_at`/sequence کنترل می‌شود، نه فقط `entry_date`.
- Opening در دوره Closed بدون reopen صریح مجاز نیست.

### ۶.۳ سناریوهای مجاز

| سناریو | رفتار |
|---|---|
| شعبهٔ جدید صفر | `zero_opening`؛ بدون JE |
| شعبهٔ جدید با دارایی/بدهی | `branch_inception`؛ یک JE متوازن |
| انبار جدید خالی | `empty`؛ بدون JE |
| انتقال از انبار همان Store | Inventory Transfer؛ بدون Opening و بدون JE |
| انتقال از شعبهٔ دیگر | در MVP نیازمند in-transit/migration تأییدشده؛ دو Opening ممنوع |
| موجودی فیزیکی خارجی | `warehouse_inception` با شاهد و origin |
| فعالیت قبلی در همان scope | Opening استاندارد رد شود |

Opening Inventory یک ردیف JE به‌ازای هر Warehouse دارد، چون یک JE Line فقط یک Dimension Warehouse می‌پذیرد.

---

## ۷. قرارداد Dual-write و منبع حقیقت

### ۷.۱ منبع حقیقت بر اساس دامنه

| دامنه | منبع حقیقت | projection/compatibility |
|---|---|---|
| GL | `journal_entries` و `journal_entry_lines` | هیچ GL موازی |
| موجودی و بهای تمام‌شده | `inventory_movements` | `inventory_balances` |
| Opening جدید | `opening_batches` و `opening_balance_lines` | Manual/InventoryOpening قدیمی |
| Party و Role | Party + `party_role_assignments` پس از Switch | Customer/Supplier و `party_id` |
| AR/AP open item | Invoice + Allocation events | `open_items` |
| Treasury available | TreasuryDocument + Allocation events | `settlement_lots/treasury_document_balances` |
| گزارش تحلیلی | JE Line + Dimension snapshot | گزارش legacy تا Cutover |
| انتشار رویداد | Outbox | فقط delivery؛ نه منبع حقیقت مالی |

پیش از high-water mark، legacy منبع حقیقت دادهٔ تاریخی است. پس از آن، مدل هدف منبع حقیقت اسناد جدید و legacy فقط projection سازگاری است.

### ۷.۲ Transaction مشترک

هر command موفق در یک DB transaction و یک connection:

1. lock aggregate، Branch/Warehouse، FiscalYear و Period.
2. بررسی idempotency و business uniqueness.
3. نوشتن مدل هدف.
4. نوشتن compatibility key/model.
5. ساخت Movement و به‌روزرسانی projection.
6. فراخوانی یکبار `PostingService`.
7. نوشتن Dimensionها و pivot Movement↔JELine.
8. نوشتن Audit و Outbox.
9. اجرای postconditionهای parity.
10. commit؛ اثر بیرونی فقط `afterCommit`.

هر خطا کل Transaction را rollback می‌کند. Outbox جایگزین هیچ‌یک از مراحل ۳ تا ۹ نیست.

### ۷.۳ هویت رویداد و جلوگیری از double GL

- `journal_entries.event_type` اجباری است.
- `UNIQUE(store_id, source_type, source_id, event_type, branch_id)`.
- target و compatibility دارای `event_id` و `compatibility_key` مشترک هستند.
- Outbox دارای `dedupe_key` یکتا است و تحویل آن at-least-once فرض می‌شود؛ consumer باید idempotent/inbox-aware باشد.
- Dimension، Party Role، Assignment، Document Party Role، Branch و Warehouse در Audit ثبت می‌شوند.
- فقط `PostingService` مجاز به ساخت JE است.
- `opening_batches.journal_entry_id` و `treasury_documents.journal_entry_id` یکتا هستند.
- Inventory Opening جدید JE مستقل ندارد.
- backfill هرگز JE جدید نمی‌سازد.
- در Cutover هر Store فقط یک writer mode دارد.

### ۷.۴ mismatch detection

پیش از commit:

- Dr = Cr و دقیقاً یک JE برای event.
- Opening Inventory Items = Movements = JE Inventory Lines.
- هر Movement به یک JE Line درست متصل است.
- Dimension Warehouse با Movement و Dimension Party با `party_id` برابر است.
- target/compatibility از نظر count و hash برابرند.
- Audit و Outbox وجود دارند.

در سطح Cutover:

- count + event identity + business uniqueness، نه فقط اختلاف خالص.
- Movement بدون JE، JE Inventory بدون Movement و Movement متصل به دو JE Line.
- parity به‌تفکیک Store/Branch/FY/Warehouse/Account/Party.
- double GL حتی وقتی `difference=0.00` است تشخیص داده شود.
- نتیجه در `reconciliation_runs/reconciliation_mismatches` ثبت شود.

هر mismatch، Cutover را متوقف می‌کند؛ اصلاح خودکار با JE دوم ممنوع است.

---

## ۸. مهاجرت، backfill و parity

### ۸.۱ Preflight

- backup و baseline هر Store.
- بررسی Party/Customer/Supplier orphan و `party_id` nullable.
- بررسی Warehouse/TreasuryAccount با Store/Branch نامتناسب.
- بررسی duplicate national/tax و کد Dimension آینده.
- بررسی Openingهای چندگانه، activity و دورهٔ بسته.
- شناسایی `IRT` و دادهٔ ارزی بدون نرخ تاریخی.

### ۸.۲ Expand و Seed

1. uniqueهای مرکب جداول مبدأ و FKهای Store/Branch/GL.
2. `dimension_types`, `dimension_values`, `account_dimension_requirements`, `journal_entry_line_dimensions`.
3. `party_roles`, `party_role_entity_types`, `party_role_assignments`, `document_party_roles`.
4. seed شش Dimension Type و Roleهای Customer/Supplier.
5. seed Valueهای Party/Warehouse/TreasuryAccount.
6. seed Assignmentهای Customer/Supplier و requirement Party برای AR/AP/Advance.

### ۸.۳ Backfill

| منبع | مقصد | قاعده |
|---|---|---|
| Party | Dimension Value Party | یک Value برای هر Party؛ `valid_from=created_at` فقط provenance فنی |
| Customer/Supplier | Party Role Assignment | Party دو‌نقش دو Assignment؛ بدون تاریخ/actor حدسی |
| JE Line `party_id` | Dimension Party pivot | ترجیح با snapshot سند/Audit؛ نبود شاهد quarantine |
| Invoice/Receipt/Payment/Check | Document Party Role | نقش از نوع سند labeled؛ assignment تاریخی فقط با شاهد |
| Warehouse/TreasuryAccount | Dimension Value source-backed | Branch و Store مشتق‌شده |
| `accounts.requires_party` | Dimension Requirement نسخه ۱ | بدون تغییر GL |
| Invoice/Receipt/Payment ارزی | settlement lots | نرخ تاریخی فقط؛ نرخ مفقود quarantine |
| Opening JE تاریخی | Batch سازگاری | همان JE؛ بدون JE تازه |

هیچ backfill خودکار برای دادهٔ بدون شواهد انجام نمی‌شود.

### ۸.۴ Dual-write و Switch

- Party/Role/Dimension در همان Transaction با مدل قدیمی نوشته شوند.
- snapshot Role هنگام نهایی‌شدن سند ثبت شود.
- reversal، snapshot و pivot اصل را کپی کند.
- گزارش‌ها پیش از Switch از snapshot/pivot با fallback labeled استفاده کنند.
- پس از parity، گزارش‌ها فقط snapshot/pivot می‌خوانند.
- Contract حذف `requires_party`، `journal_entry_lines.party_id` و fallbackهای legacy را فقط پس از backup و parity انجام می‌دهد.

### ۸.۵ Parity Test

| ID | معیار |
|---|---|
| DIM-01 | هر Party/Warehouse/TreasuryAccount دقیقاً یک Value معتبر دارد |
| DIM-02 | دو Warehouse با کد یکسان در دو Branch بدون تداخل ثبت می‌شوند |
| DIM-03 | Value از Store/Branch دیگر در DB و Service رد می‌شود |
| DIM-04 | `party_id` و Dimension Party در dual-write همیشه یکسان‌اند |
| DIM-05 | reversal با Party/Value غیرفعال از snapshot اصل استفاده می‌کند |
| DIM-06 | تغییر نام Value/Role گزارش گذشته را تغییر نمی‌دهد |
| ROLE-01 | Party دو‌نقش و Role ثالث بدون تغییر schema/core پشتیبانی می‌شود |
| ROLE-02 | `document_party_roles.party_id` صریح، اجباری و هم‌Store است |
| ROLE-03 | Roleهای مؤثر و Role اصلی در سند snapshot می‌شوند |
| FX-01 | تسویه ارزی با نرخ بالاتر/پایین‌تر، سود/زیان درست می‌سازد |
| FX-02 | on-account و advance_application هرگز خلط نمی‌شوند |
| FX-03 | سقف original/base مبدأ و مقصد هم‌زمان کنترل می‌شود |
| FX-04 | rounding difference از realized FX جدا است |
| NET-01 | AP/Customer Advance و Supplier Advance/AR به‌عنوان Netting رد می‌شوند |
| OPEN-01 | شعبه/انبار دیررس با تاریخ activation و بدون backdate افتتاح می‌شود |
| OPEN-02 | zero opening بدون JE و transfer داخلی بدون Opening است |
| DUAL-01 | fault injection در target/compatibility/Dimension/Audit/Outbox کل Transaction را rollback می‌کند |
| DUAL-02 | double GL حتی با اختلاف خالص صفر تشخیص داده می‌شود |
| DB-01 | نتیجهٔ منطقی SQLite و MariaDB/MySQL یکسان است |

---

## ۹. معیار پذیرش P0-03

- [x] مدل فیزیکی Dimension Type/Value/Requirement/Line تعریف شد.
- [x] اتصال Value به Party، Warehouse و TreasuryAccount با Store/Branch و FK مرکب مشخص شد.
- [x] سازگاری `party_id` قدیمی با Dimension Party و reversal تعیین شد.
- [x] مدل فیزیکی Party Role، Assignment و Document Party Role با `party_id` صریح تکمیل شد.
- [x] سیاست snapshot، provenance و نقش مؤثر تعیین شد.
- [x] سیاست realized FX، precision، قفل ارز پایه و TreasuryAccount currency مشخص شد.
- [x] on_account_application از advance_application تفکیک و سقف مبدأ/مقصد تعریف شد.
- [x] Netting اشتباه اصلاح و reclassification از آن تفکیک شد.
- [x] Opening شعب/انبارهای دیررس و zero-opening تعریف شد.
- [x] منبع حقیقت، Transaction مشترک و mismatch detection در Dual-write مشخص شد.
- [x] برنامهٔ backfill و parity test بدون تغییر کد/schema مستند شد.
- [x] Audit مدل‌های جدید و idempotency مصرف‌کنندهٔ Outbox در قرارداد Dual-write لحاظ شد.

---

## ۱۰. شواهد کد

- Party و Customer/Supplier: `app/Models/Party.php`, `app/Models/Customer.php`, `app/Models/Supplier.php`
- Warehouse: `app/Models/Warehouse.php`
- TreasuryAccount: `app/Models/TreasuryAccount.php`
- Party Snapshot: `app/Services/Parties/PartySnapshotService.php`
- JE Line و Posting: `app/Models/JournalEntryLine.php`, `app/Services/Accounting/PostingService.php`
- Receipt/Payment و Allocation: `app/Services/Sales/CustomerReceiptService.php`, `app/Services/Purchasing/SupplierPaymentService.php`
- AR/AP: `app/Services/Sales/CustomerReceivableService.php`, `app/Services/Purchasing/SupplierPayableService.php`
- Branch و Opening: `app/Services/Branches/BranchManagementService.php`, `app/Services/Inventory/OpeningInventoryService.php`
- FiscalYear و Closing: `app/Services/Accounting/FiscalYearSetupService.php`, `app/Services/Accounting/YearEndClosingService.php`
- Outbox و Audit: `app/Services/Events/DomainEventService.php`, `app/Services/Audit/AuditLogService.php`
- ERD و ماتریس ثبت: `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`, `.codex/MVP-CODING-ACCOUNT-PACK-AND-POSTING-MATRIX.md`
