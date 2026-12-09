# مدل دامنه و ERD هدف MVP پایهٔ حسابداری

تسک: `P0-01` (با اصلاحات طراحی `P0-02` تا `P0-04`)
تاریخ: ۲۰۲۶-۱۱-۳۰
وضعیت: نهایی‌شده؛ اصلاح‌شده در P0-02/P0-03/P0-04
خروجی بعدی: `P0-05` — برنامهٔ نهایی مهاجرت و افتتاح داده‌ها
مرجع Coding و ماتریس ثبت: `.codex/MVP-CODING-ACCOUNT-PACK-AND-POSTING-MATRIX.md`
مرجع Dimension و Party Role: `.codex/MVP-DIMENSION-PARTY-ROLE-AND-SETTLEMENT-CONTRACTS.md`
مرجع Module، RBAC و Menu: `.codex/MVP-MODULE-RBAC-AND-DYNAMIC-MENU-CONTRACTS.md`

## ۱. هدف این سند

این سند مدل دادهٔ هدف را پیش از تغییر schema و کدنویسی خزانه‌داری تعیین می‌کند تا موارد زیر بعداً دوباره‌کاری نشوند:

- Coding و ساختار حساب‌ها
- تفصیلی شناور و مرکز هزینه/سود
- نقش‌های قابل توسعهٔ طرف‌حساب
- ارز و ارز پایه
- مدل یکپارچهٔ خزانه، Advance، تخصیص و تهاتر
- مانده‌های اولیه
- موتور ماژول، مجوز و منوی پویا
- واحدهای اندازه‌گیری و گزارش مالیات

این سند مجوز migration یا تغییر کد نیست؛ قرارداد طراحی است.

---

## ۲. اصول طراحی

1. **هسته بدون fork صنفی:** Industry Packها روی core سوار می‌شوند.
2. **بدون hard-code:** کد حساب، نوع سند، نقش، مجوز و منو از داده/قرارداد قابل تنظیم می‌آیند.
3. **اسناد قطعی immutable و قابل ابطال:** حذف فیزیکی ممنوع؛ اصلاح فقط با reversal متصل و Auditدار که GL و زیرسیستم را هم‌زمان معکوس می‌کند.
4. **GL همیشه متوازن:** ثبت نهایی فقط از `PostingService`.
5. **حرکت وجه یکتا:** تخصیص و تهاتر گردش نقدی تکراری نمی‌سازند.
6. **Party هویت واحد است:** Customer/Supplier و نقش‌های آینده پروفایل همان Party هستند.
7. **ابعاد تحلیلی عمومی:** Party فقط یک Dimension Type است؛ Cost/Profit Center و Project نیز ابعادند.
8. **Snapshot تاریخی:** هویت Party، نرخ ارز، نرخ مالیات، واحد و قیمت در سند نهایی snapshot می‌شوند.
9. **Tenant با دیتابیس جدا:** `tenant_id` به جداول دامنه اضافه نمی‌شود.
10. **Module disable داده را حذف نمی‌کند:** فقط عملیات جدید را متوقف می‌کند.
11. **منو جایگزین Authorization نیست:** مجوز در Gate/Policy و Service کنترل می‌شود.
12. **Print Agent و طراح فاکتور خارج از دامنهٔ MVP هستند.**

---

## ۳. وضعیت فعلی در یک نگاه

| دامنه | وضعیت فعلی | شکاف اصلی |
|---|---|---|
| حساب‌ها | درخت دو سطحی Group/Subsidiary، کد چهاررقمی | Account Pack، Class، mapping و Coding رسمی وجود ندارد |
| سازمان | Store و Branch؛ عملیات فعلی عملاً تک‌شعبه | چندشعبه، سال مالی مشترک و ماندهٔ شعبه‌ای کامل نیست |
| انبار | موجودی و انتقال داخل شعبه با میانگین موزون | لایهٔ هزینه، FIFO، شناسایی ویژه، رزرو و کالای در راه ندارد |
| اسناد GL | JournalEntry و JournalEntryLine، reversal، Audit و Outbox | Dimension عمومی، ارز و Opening یکپارچه ندارد |
| طرف‌حساب | Party + Customer/Supplier | نقش‌های پویا و snapshot نقش‌ها وجود ندارد |
| خزانه | Receipt/Payment و allocation مستقیم | Advance، تخصیص بعدی، تهاتر، انتقال و هزینه اختصاصی ندارد |
| Opening | GL Opening و InventoryOpening جدا | دو مسیر مستقل و ناسازگار |
| ارز | فقط `stores.currency` | Currency، نرخ تسعیر و مبلغ پایه وجود ندارد |
| واحد | رشتهٔ آزاد `products.unit` | Registry، واحد پایه و تبدیل وجود ندارد |
| مالیات | snapshot نرخ/مبلغ در InvoiceItem | TaxCode/Rate تاریخ‌دار و گزارش مالیات وجود ندارد |
| ماژول | config registry + `store_modules` | provider، lifecycle، permission و menu contribution کامل نیست |
| RBAC | enum `UserRole` و متدهای `can...` | Role/Permission دیتابیسی و Gate/Policy وجود ندارد |
| منو | array ثابت TypeScript | منوی server-side و ماژول‌محور وجود ندارد |

---

# ۴. ERD هدف

## ۴.۱ هستهٔ سازمانی و حسابداری

```mermaid
erDiagram
    TENANT ||..o{ STORE : "separate database"
    CURRENCY ||--o{ STORE : "base currency"
    STORE ||--o{ BRANCH : has
    STORE ||--o{ FISCAL_YEAR : has
    FISCAL_YEAR ||--o{ ACCOUNTING_PERIOD : contains
    STORE ||--o{ STORE_ACCOUNT_PACK : installs
    ACCOUNT_PACK ||--o{ STORE_ACCOUNT_PACK : applied
    ACCOUNT_PACK ||--o{ ACCOUNT_PACK_ITEM : defines
    ACCOUNT_PACK_ITEM ||..o{ ACCOUNT : materializes
    ACCOUNT_PACK ||--o{ ACCOUNT_MAPPING : defines
    STORE ||--o{ ACCOUNT : owns
    ACCOUNT ||--o{ ACCOUNT : parent
    STORE ||--o{ JOURNAL_ENTRY : scopes
    BRANCH ||--o{ JOURNAL_ENTRY : scopes
    FISCAL_YEAR ||--o{ JOURNAL_ENTRY : scopes
    ACCOUNTING_PERIOD ||--o{ JOURNAL_ENTRY : scopes
    JOURNAL_ENTRY ||--o{ JOURNAL_ENTRY_LINE : contains
    JOURNAL_ENTRY ||--o{ JOURNAL_ENTRY : reversal_of
    ACCOUNT ||--o{ JOURNAL_ENTRY_LINE : posts
    PARTY ||--o{ JOURNAL_ENTRY_LINE : optional_party
    JOURNAL_ENTRY_LINE ||--o{ JOURNAL_LINE_DIMENSION : has
    DIMENSION_VALUE ||--o{ JOURNAL_LINE_DIMENSION : value
    DIMENSION_TYPE ||--o{ JOURNAL_LINE_DIMENSION : type
    STORE ||--o{ OPENING_BATCH : opens
    OPENING_BATCH ||--o{ OPENING_BALANCE_LINE : contains
    ACCOUNT ||--o{ OPENING_BALANCE_LINE : account
    PARTY ||--o{ OPENING_BALANCE_LINE : optional_party
    TREASURY_ACCOUNT ||--o{ OPENING_BALANCE_LINE : optional_treasury
    INVOICE ||--o{ OPENING_BALANCE_LINE : optional_invoice
    JOURNAL_ENTRY ||--o| OPENING_BATCH : posts
```

## ۴.۲ طرف‌حساب، نقش و ابعاد

```mermaid
erDiagram
    STORE ||--o{ PARTY : owns
    PARTY ||--o{ PARTY_ROLE_ASSIGNMENT : has
    PARTY_ROLE ||--o{ PARTY_ROLE_ASSIGNMENT : defines
    PARTY_ROLE ||--o{ PARTY_ROLE_ENTITY_TYPE : allows
    PARTY ||--o| CUSTOMER : customer_profile
    PARTY ||--o| SUPPLIER : supplier_profile
    MODULE ||..o{ PARTY_ROLE : may_contribute
    STORE ||--o{ DIMENSION_TYPE : defines
    DIMENSION_TYPE ||--o{ DIMENSION_VALUE : values
    DIMENSION_VALUE ||--o{ DIMENSION_VALUE : parent
    PARTY ||--o{ DIMENSION_VALUE : party_backed_value
    WAREHOUSE ||--o{ DIMENSION_VALUE : warehouse_backed_value
    TREASURY_ACCOUNT ||--o{ DIMENSION_VALUE : treasury_backed_value
    ACCOUNT ||--o{ ACCOUNT_DIMENSION_REQUIREMENT : requires
    DIMENSION_TYPE ||--o{ ACCOUNT_DIMENSION_REQUIREMENT : type
    PARTY ||--o{ DOCUMENT_PARTY_ROLE : historical_roles
    PARTY_ROLE ||--o{ DOCUMENT_PARTY_ROLE : role_snapshot
```

## ۴.۳ خزانه، تخصیص و تسویه

```mermaid
erDiagram
    STORE ||--o{ TREASURY_DOCUMENT : scopes
    BRANCH ||--o{ TREASURY_DOCUMENT : scopes
    FISCAL_YEAR ||--o{ TREASURY_DOCUMENT : scopes
    ACCOUNTING_PERIOD ||--o{ TREASURY_DOCUMENT : scopes
    PARTY ||--o{ TREASURY_DOCUMENT : optional_party
    TREASURY_DOCUMENT ||--o{ TREASURY_DOCUMENT_LEG : contains
    TREASURY_ACCOUNT ||--o{ TREASURY_DOCUMENT_LEG : account
    ACCOUNT ||--o{ TREASURY_DOCUMENT_LEG : gl_account
    TREASURY_DOCUMENT ||--o{ TREASURY_ALLOCATION : allocates
    INVOICE ||--o{ TREASURY_ALLOCATION : settles
    PARTY ||--o{ OPEN_ITEM : owns
    INVOICE ||--o| OPEN_ITEM : opens
    TREASURY_DOCUMENT ||--o{ SETTLEMENT_LOT : creates
    SETTLEMENT_LOT ||--o{ TREASURY_ALLOCATION : consumed_by
    JOURNAL_ENTRY ||--o| TREASURY_DOCUMENT : posts
    JOURNAL_ENTRY_LINE ||..o{ TREASURY_DOCUMENT_LEG : gl_link
    TREASURY_DOCUMENT ||--o{ TREASURY_DOCUMENT : reverses
    TREASURY_ACCOUNT ||--o{ TREASURY_BALANCE : projection
    CHECK ||--o{ TREASURY_DOCUMENT : check_event
    POS_TENDER ||--o| TREASURY_DOCUMENT : payment_document
    RETURN_REFUND ||--o| TREASURY_DOCUMENT : refund_document
```

## ۴.۴ کالا، انبار، واحد و مالیات

```mermaid
erDiagram
    STORE ||--o{ BRANCH : has
    BRANCH ||--o{ WAREHOUSE : has
    PRODUCT_CATEGORY ||--o{ PRODUCT : classifies
    PRODUCT ||--o{ PRODUCT : parent_variant
    UNIT_OF_MEASURE ||--o{ PRODUCT_UNIT : defines
    PRODUCT ||--o{ PRODUCT_UNIT : units
    UNIT_OF_MEASURE ||--o{ UNIT_CONVERSION : from_unit
    UNIT_OF_MEASURE ||--o{ UNIT_CONVERSION : to_unit
    PRODUCT ||--o{ PRODUCT_BATCH : batches
    PRODUCT ||--o{ PRODUCT_SERIAL : serials
    WAREHOUSE ||--o{ INVENTORY_BALANCE : stock
    PRODUCT ||--o{ INVENTORY_BALANCE : stock
    WAREHOUSE ||--o{ INVENTORY_MOVEMENT : movements
    PRODUCT ||--o{ INVENTORY_MOVEMENT : movements
    INVENTORY_MOVEMENT ||--o{ INVENTORY_MOVEMENT_BATCH : batch_allocations
    PRODUCT_BATCH ||--o{ INVENTORY_MOVEMENT_BATCH : batch
    INVENTORY_MOVEMENT ||--o{ INVENTORY_MOVEMENT_SERIAL : serial_allocations
    PRODUCT_SERIAL ||--o{ INVENTORY_MOVEMENT_SERIAL : serial
    JOURNAL_ENTRY_LINE ||..o{ JOURNAL_ENTRY_LINE_INVENTORY_MOVEMENT : gl_allocations
    INVENTORY_MOVEMENT ||..o{ JOURNAL_ENTRY_LINE_INVENTORY_MOVEMENT : gl_allocations
    INVOICE ||--o{ INVOICE_ITEM : lines
    PRODUCT ||--o{ INVOICE_ITEM : product
    UNIT_OF_MEASURE ||--o{ INVOICE_ITEM : unit_snapshot
    TAX_CODE ||--o{ TAX_RATE : rates
    INVOICE ||--o{ INVOICE_TAX_LINE : taxes
    TAX_RATE ||--o{ INVOICE_TAX_LINE : rate_snapshot
    INVOICE_ITEM ||--o| INVOICE_TAX_LINE : item_tax
    STORE ||--o{ TAX_ACCOUNT_MAPPING : scopes
    ACCOUNT_PACK ||--o{ TAX_ACCOUNT_MAPPING : maps
    ACCOUNT ||--o{ TAX_ACCOUNT_MAPPING : gl_account
```

## ۴.۵ ماژول، مجوز و منو

```mermaid
erDiagram
    MODULE ||--o{ MODULE_VERSION : versions
    MODULE_VERSION ||--o{ MODULE_DEPENDENCY : depends_on
    MODULE_VERSION ||--o{ MODULE_SCHEMA_MIGRATION : schema_ledger
    MODULE ||--o{ MODULE_SCHEMA_UPGRADE_RUN : schema_upgrade
    MODULE ||--o{ STORE_MODULE : installed_state
    MODULE_VERSION ||..o{ STORE_MODULE : installed_version
    STORE ||--o{ STORE_MODULE : enables
    STORE_MODULE ||--o{ MODULE_LIFECYCLE_OPERATION : operations
    MODULE_LIFECYCLE_OPERATION ||--o{ MODULE_LIFECYCLE_EVENT : events
    MODULE ||--o{ PERMISSION : contributes
    PERMISSION ||--o{ PERMISSION_SCOPE : allows
    PERMISSION ||--o{ RBAC_CAPABILITY_MAPPING : mapped
    ROLE ||--o{ ROLE_PERMISSION : grants
    PERMISSION ||--o{ ROLE_PERMISSION : permission
    USER ||--o{ USER_ROLE : assigned
    ROLE ||--o{ USER_ROLE : role
    STORE ||--o{ USER_ROLE : scope
    BRANCH ||--o{ USER_ROLE : optional_scope
    MODULE ||--o{ MENU_ITEM : contributes
    MENU_ITEM ||--o{ MENU_ITEM_PLACEMENT : surfaces
    MENU_ITEM ||--o{ MENU_ITEM_PERMISSION : visibility
    PERMISSION ||--o{ MENU_ITEM_PERMISSION : permission
    MENU_ITEM ||--o{ MENU_ITEM_OVERRIDE : customized
    MENU_ITEM_PLACEMENT ||..o{ MENU_ITEM_OVERRIDE : placement_override
    STORE ||--o| STORE_NAVIGATION_STATE : navigation_state
```

---

# ۵. موجودیت‌های جدید و قراردادهای آن‌ها

## ۵.۱ Currency و Exchange Rate

### `currencies`
- `code` یکتا
- `name`
- `symbol`
- `precision`
- `is_active`

### `currency_rates`
- `base_currency_id`
- `quote_currency_id`
- `rate`
- `effective_at`
- `source`
- یکتای `(base_currency_id, quote_currency_id, effective_at)`

### فیلدهای هدف
- `stores.base_currency_id`
- در اسناد تجاری و خزانه: `currency_id`، `exchange_rate_snapshot`، `original_amount`، `base_amount`
- در `journal_entry_lines`: `currency_id`، `exchange_rate_snapshot`، `original_debit`، `original_credit`؛ `debit/credit` مبلغ ارز پایه است
- در `journal_entries`: `event_type` برای هویت رویداد مستقل از `entry_kind`
- در `journal_entry_lines`: `mapping_key_snapshot` و `account_pack_version_snapshot`

قواعد:
- GL همیشه در ارز پایه ثبت می‌شود.
- نرخ به شکل `base_per_quote` است: `base_amount = original_amount × exchange_rate_snapshot`.
- نرخ تسعیر در زمان سند snapshot می‌شود.
- مبلغ اصلی `decimal(24,4)`، مبلغ پایه `decimal(24,2)` و نرخ `decimal(28,8)` است؛ گرد کردن half-up و بدون float انجام می‌شود.
- اختلاف گرد کردن در خط مجزا `currency_rounding_difference` ثبت می‌شود.
- اختلاف نرخ واقعی تسویه/تخصیص/تهاتر در `realized_fx_gain/loss` ثبت می‌شود و با گرد کردن خلط نمی‌شود.
- تغییر ارز پایه پس از اولین Posted JE در MVP ممنوع است.
- برای IRR نرخ پایه برابر ۱ است.
- بازارش مجدد ارز و revaluation مانده‌ها خارج از MVP است؛ تسویه معاملات ارزی داخل MVP است.

## ۵.۲ Account Pack و Coding

### `account_packs`
- `code`
- `name`
- `version`
- `is_system`
- `is_active`
- `manifest_hash`
- یکتای `(code, version)`

### `account_pack_items`
- `account_pack_id`
- `item_key`
- `code`, `name`, `type`, `level`, `parent_code`
- `normal_balance`, `requires_party`, `is_contra`, `posting_policy`
- `is_optional`, `sort_order`
- یکتای `(account_pack_id, item_key)` و `(account_pack_id, code)`

### `store_account_packs`
- `store_id`, `account_pack_id`
- `applied_at`, `applied_by`, `is_active`
- یکتای `(store_id, account_pack_id)`

### `account_mappings`
- `store_id`
- `account_pack_id`
- `mapping_key`
- `account_id`
- `is_active`, `effective_from`, `created_by`, `version`
- یکتای `(store_id, mapping_key)`؛ `account_pack_id` منبع contribution است، نه بخشی از کلید یکتایی

نمونه mapping:

```text
cash
bank
card
accounts_receivable
accounts_payable
customer_advances
supplier_advances
checks_receivable
checks_payable
inventory
cogs
sales
sales_returns
sales_discounts
services_expense
purchase_return_difference
inventory_adjustment_gain
inventory_adjustment_loss
vat_receivable
vat_payable
prepaid_expenses
fixed_assets
accrued_expenses
capital
retained_earnings
opening_balance_equity
drawings
other_income
interest_income
realized_fx_gain
realized_fx_loss
misc_expense
rent_expense
payroll_expense
utilities_expense
bank_fees_expense
currency_rounding_difference
```

قواعد:
- هیچ کد حساب در Serviceها hard-code نمی‌شود.
- Account Pack می‌تواند توسط Profile یا Module contribute شود؛ کلید تکراری بین Packهای فعال بدون migration رسمی مجاز نیست.
- تغییر Account Pack پس از گردش، فقط با Pack version جدید و migration/نگاشت رسمی انجام می‌شود.
- `accounts.is_contra` و `posting_policy` جای فهرست ثابت contra و سیاست‌های نهفته در کد را می‌گیرند.
- Coding سه‌سطحی، فهرست ۵۱ حساب و ۳۸ کلید mapping در `P0-02` نهایی شده‌اند.

## ۵.۳ Dimension و تفصیلی شناور

### `dimension_types`
- `code`, `name`
- `source_kind`: `party | warehouse | treasury_account | custom`
- `store_id nullable`, `module_code nullable`
- `is_system`, `is_active`, `version`
- یکتای `(code)` و `(id, source_kind)`

### `dimension_values`
- `dimension_type_id`, `store_id`
- `branch_id nullable`, `branch_scope_id = COALESCE(branch_id, 0)`
- `source_kind`
- `code`, `name`, `parent_id nullable`
- `party_id nullable`, `warehouse_id nullable`, `treasury_account_id nullable`
- `is_active`, `valid_from`, `valid_to nullable`, `version`
- یکتای `(dimension_type_id, store_id, branch_scope_id, code)`
- یکتای `(dimension_type_id, party_id)`, `(dimension_type_id, warehouse_id)` و `(dimension_type_id, treasury_account_id)`
- FKهای مرکب Type/Source و Store/Branch/منبع

### `account_dimension_requirements`
- `account_id`, `store_id`, `dimension_type_id`
- `required`, `default_dimension_value_id nullable`
- `version`, `effective_from`, `effective_to nullable`, `created_by`
- یکتای `(account_id, dimension_type_id, version)`

### `journal_entry_line_dimensions`
- `journal_entry_line_id`, `dimension_type_id`, `dimension_value_id`
- `dimension_type_code_snapshot`, `value_code_snapshot`, `value_name_snapshot`
- `value_version_snapshot`
- `snapshot_source`: `live | document | backfill_audit | legacy_current`
- یکتای `(journal_entry_line_id, dimension_type_id)`

ابعاد اولیهٔ MVP:

```text
party
cost_center
profit_center
project
treasury_account
warehouse
```

قواعد:
- `store_id`, `branch_id`, `fiscal_year_id`, `accounting_period_id` ابعاد ساختاری native باقی می‌مانند.
- Party Value در Store و بدون Branch است؛ Warehouse/TreasuryAccount Value Branch مشتق‌شده از منبع دارند.
- `journal_entry_lines.party_id` و Dimension Party در dual-write باید دقیقاً یکسان باشند.
- requirement بر اساس تاریخ JE نسخه‌دار است و retroactive اعمال نمی‌شود.
- reversal snapshot و pivot اصل را کپی می‌کند و Value فعلی را دوباره capture نمی‌کند.
- Cost Center و Profit Center از همین موتور استفاده می‌کنند، نه ستون‌های جدا.
- ماژول‌ها می‌توانند Dimension Type جدید contribute کنند.

## ۵.۴ Party Roles

### `party_roles`
- `code`, `name`
- `store_id nullable`, `module_code nullable`
- `is_system`, `is_active`
- `profile_schema_json nullable`, `version`

### `party_role_entity_types`
- `party_role_id`
- `entity_type`: `individual | organization`
- کلید اصلی `(party_role_id, entity_type)`

### `party_role_assignments`
- `party_id`, `party_role_id`, `store_id`
- `is_active`, `active_role_id nullable`
- `valid_from`, `valid_to nullable`
- `profile_json nullable`, `assigned_by nullable`, `version`
- یکتای `(party_id, party_role_id, valid_from)` و `(party_id, active_role_id)`

### `document_party_roles`
- `document_type`, `document_id`, `store_id`
- `party_id`, `party_role_id`, `party_role_assignment_id nullable`
- `is_primary`, `primary_party_id nullable`
- `party_role_snapshot`, `party_snapshot`
- `assignment_valid_from nullable`, `assignment_valid_to nullable`
- `document_date`, `captured_at nullable`, `captured_by nullable`
- `capture_source`: `live | legacy_document_type | backfill_audit`
- `provenance_json nullable`
- یکتای `(document_type, document_id, party_id, party_role_id)` و `(document_type, document_id, primary_party_id)`

قواعد:
- Customer و Supplier به assignment نقش تبدیل می‌شوند، اما extension tableهای مالی آن‌ها حفظ می‌شوند.
- یک Party می‌تواند چند نقش فعال داشته باشد.
- نقش‌های صنفی از ماژول می‌آیند؛ `module_code` در P0-03 provenance است و پس از P0-04 به FK تبدیل می‌شود.
- snapshot سند نهایی باید هویت Party، نقش‌های مؤثر، assignment و Role اصلی را نگه دارد.
- `document_party_roles.party_id` اجباری است و با Party اصلی سند تطبیق داده می‌شود.
- `national_id/tax_id` پس از preflight، مشروط به entity_type و unique در Store می‌شوند؛ جزئیات در `P0-03` نهایی شده‌اند.

## ۵.۵ Treasury یکپارچه

مدل فعلی Receipt/Payment به یک قرارداد منطقی مشترک منتقل می‌شود؛ migration به‌صورت expand/contract انجام خواهد شد.

### `treasury_documents`
- `store_id`, `branch_id`, `fiscal_year_id`, `accounting_period_id`
- `document_number`
- `document_type`:
  - `receipt`
  - `payment`
  - `advance_receipt`
  - `advance_payment`
  - `transfer`
  - `expense`
  - `other_income`
  - `pos_cash_adjustment`
  - `capital_contribution`
  - `capital_withdrawal`
  - `netting`
  - `opening`
- `purpose`: `invoice_settlement | advance | on_account | non_invoice`
- `party_id nullable`
- `party_snapshot nullable`
- `currency_id`
- `exchange_rate_snapshot`
- `amount`
- `base_amount`
- `status`: `pending | posted | reversed | cancelled`
- `journal_entry_id nullable`
- `idempotency_key`
- `request_hash`
- `reversal_of_id nullable`
- `check_id nullable`, `check_event nullable`: `recognition | settlement | bounce | cancellation`
- `compatibility_key nullable` برای Receipt/Payment قدیمی
- `created_by`, `posted_by`, `posted_at`

### `treasury_document_legs`
- `treasury_document_id`
- `treasury_account_id nullable`
- `gl_account_id`
- `journal_entry_line_id`؛ برای legهای Posted اجباری و یکتا
- `direction`: `debit | credit`
- `currency_id`, `amount`, `exchange_rate_snapshot`, `base_amount`
- `cashflow_category`: `operating | investing | financing | internal_transfer | non_cash | opening`
- `description`

### `treasury_allocations`
- `store_id`, `branch_id`, `party_id`
- `treasury_document_id`
- `invoice_id nullable`
- `source_treasury_document_id nullable`
- `counter_treasury_document_id nullable`
- `source_settlement_lot_id nullable`, `target_settlement_lot_id nullable`
- `allocation_kind`: `direct | on_account_application | advance_application | netting`
- `allocation_role`: `primary | counter`
- `counter_allocation_id nullable` برای جفت Netting
- `source_currency_id`, `source_original_amount`, `source_exchange_rate_snapshot`, `source_carrying_amount`
- `target_currency_id`, `target_original_amount`, `target_exchange_rate_snapshot`, `target_carrying_amount`
- `fx_gain_amount`, `fx_loss_amount`
- `source_journal_entry_line_id nullable`, `target_journal_entry_line_id nullable`, `fx_journal_entry_line_id nullable`
- `allocation_date`
- `status`: `pending | posted | reversed`
- `application_journal_entry_id nullable`
- `reversal_of_id nullable`
- `compatibility_key nullable`
- `idempotency_key`
- `request_hash`

### `open_items`
- `store_id`, `branch_id`, `party_id`, `invoice_id`
- `kind`: `receivable | payable`
- `currency_id`, `original_amount`, `base_carrying_amount`
- `settled_original`, `settled_base`, `status`, `due_date`
- projection قابل بازسازی از Invoice و Allocation/Return/Refund events

### `settlement_lots`
- `store_id`, `branch_id`, `party_id`, `treasury_document_id nullable`, `invoice_id nullable`
- `lot_kind`: `invoice | on_account | advance | check`
- `currency_id`, `original_amount`, `exchange_rate_snapshot`, `carrying_amount`
- `available_original`, `available_base`, `status`

### `treasury_balances`
- projection قابل بازسازی از GL و Treasury legs
- `treasury_account_id`
- `balance`
- `last_reconciled_at`

قواعد:
- `direct allocation` هنگام صدور Receipt/Payment انجام می‌شود و JE اضافه ندارد.
- `on_account_application` مستقل از Advance است و فقط در صورت FX واقعی JE جداگانه دارد.
- `advance application` JE انتقال Advance ↔ AR/AP دارد.
- `netting` فقط AR/AP یا Customer Advance/Supplier Advance را کاهش می‌دهد و هیچ TreasuryAccount یا گردش وجه ندارد.
- `transfer` فقط یک JE دارد و در Cash Flow به‌عنوان internal transfer دسته‌بندی می‌شود.
- Expense/Other Income/Capital از Customer/Supplier مصنوعی استفاده نمی‌کنند.
- Receipt/Paymentهای فعلی به‌عنوان compatibility child باقی می‌مانند تا migration کامل شود.
- Check، POS Tender و ReturnRefund به Treasury Document متصل می‌شوند؛ Check می‌تواند برای Recognition، Settlement و Bounce چند Document داشته باشد.
- Netting دقیقاً دو Allocation با نقش `primary/counter` دارد؛ مبلغ رویداد از Treasury Document خوانده می‌شود تا در گزارش دو بار شمرده نشود.
- Treasury leg فقط با `journal_entry_line_id` به GL متصل است و Cash Flow از همین رابطه بازسازی می‌شود.
- available مبدأ و outstanding مقصد هم در ارز اصلی و هم در ارز پایه زیر lock کنترل می‌شوند.
- اختلاف نرخ واقعی به realized FX و اختلاف گرد کردن به currency rounding می‌رود.

## ۵.۶ Opening Balance یکپارچه

### `opening_batches`
- `store_id`, `branch_id`, `fiscal_year_id`, `accounting_period_id`
- `opening_scope`: `fiscal_year | branch_inception | warehouse_inception | legacy_compatibility`
- `warehouse_id nullable`
- `opening_date`
- `status`: `draft | posted | zero | reversed | cancelled`
- `journal_entry_id nullable` unique
- `source_type nullable`, `source_id nullable` برای provenance
- `idempotency_key`
- `request_hash`
- `created_by`, `posted_by`, `posted_at`

### `opening_balance_lines`
- `opening_batch_id`
- `account_id`
- `party_id nullable`
- `invoice_id nullable`
- `treasury_account_id nullable`
- `warehouse_id nullable`
- `debit`
- `credit`
- `party_snapshot nullable`
- `description`
- `sort_order`

### اتصال انبار و lifecycle
- `inventory_openings.opening_batch_id` unique
- `inventory_openings.accounting_period_id`, `posted_at`, `posted_by`
- `inventory_opening_items` منبع خطوط Inventory Opening هستند.
- Branch: `activation_status`, `activated_on`, `opening_status`, `opening_completed_at`
- Warehouse: `initialization_status`, `activated_on`

قواعد:
- برای Opening جدید، یک Batch فعال برای هر scope مجاز است: `(store_id, branch_id, fiscal_year_id)` برای `fiscal_year`، `(store_id, branch_id)` برای `branch_inception` و `(store_id, warehouse_id)` برای `warehouse_inception`.
- `fiscal_year` فقط اولین روز نخستین سال مالی و قبل از Posted Activity Store است.
- `branch_inception` در `branch.activated_on` و قبل از اولین Posted Activity همان شعبه مجاز است، حتی اگر Store فعالیت تاریخی داشته باشد.
- `warehouse_inception` فقط Inventory و قبل از اولین Movement انبار جدید است؛ انتقال از انبار دیگر باید با Inventory Transfer انجام شود.
- شعبه/انبار جدید پیش از فعال‌سازی در حالت pending است و باید Opening Posted یا اعلام صریح `zero_opening/empty` داشته باشد؛ zero opening یک Batch با `status=zero` و `journal_entry_id=null` دارد و هیچ JE صفر نمی‌سازد.
- Openingهای تاریخی چندگانه به Batchهای سازگاری متصل به JE اصلی خود backfill می‌شوند و GL تاریخی ادغام یا بازنویسی نمی‌شود.
- فقط حساب‌های Balance Sheet.
- Inventory فقط از مسیر Inventory Opening.
- AR/AP نیازمند Party و در صورت لازم Invoice reference.
- خطوط Treasury نیازمند TreasuryAccount هم‌Branch.
- یک JE متوازن برای کل Opening؛ Manual Opening و Inventory Opening جداگانه Retained Earnings credit نمی‌کنند.
- Posted immutable؛ reversal متصل.
- POS Opening Cash فقط شمارش است؛ وجه واقعی افتتاح باید از Treasury/Opening/Capital ثبت شود.

## ۵.۷ Unit of Measure

### `units_of_measure`
- `code`
- `name`
- `dimension`: `quantity | weight | volume | length | time | custom`
- `precision`
- `is_active`

### `product_units`
- `product_id`
- `unit_of_measure_id`
- `is_base`
- `is_purchase`
- `is_sales`
- `conversion_factor_to_base`

### `unit_conversions`
- `from_unit_id`
- `to_unit_id`
- `factor`
- `product_id nullable`
- یکتای `(product_id, from_unit_id, to_unit_id)`

### Snapshot در InvoiceItem و InventoryMovement
- `unit_of_measure_id`
- `unit_name_snapshot`
- `conversion_factor_snapshot`
- `base_quantity`

قواعد:
- Inventory همیشه در واحد پایه محصول نگه‌داری می‌شود.
- واحد خرید/فروش می‌تواند متفاوت باشد.
- تاریخچه بدون وابستگی به unit فعلی خوانده می‌شود.

## ۵.۸ Tax

### `tax_codes`
- `code`
- `name`
- `kind`: `vat | withholding | other`
- `is_active`

### `tax_rates`
- `tax_code_id`
- `rate`
- `effective_from`
- `effective_to nullable`
- `is_inclusive`

### `invoice_tax_lines`
- `invoice_id`
- `invoice_item_id nullable`
- `tax_code_id`
- `tax_rate_id`
- `taxable_amount`
- `tax_amount`
- `effect`: `sale | purchase | sales_return | purchase_return | expense | other_income | adjustment`

### `tax_account_mappings`
- `store_id`
- `account_pack_id`
- `tax_code_id`
- `effect`
- `account_id`
- یکتای `(store_id, tax_code_id, effect)`؛ `account_pack_id` منبع contribution است

قواعد:
- نرخ مؤثر در تاریخ سند انتخاب و snapshot می‌شود.
- Tax Report یک read model است، نه جدول تراکنشی.
- اتصال به سامانهٔ مؤدیان خارج از MVP است.

---

## ۵.۹ چندشعبه، ارزش‌گذاری، رزرو و کالای در راه

### `branches` (فیلدهای جدید)
- `valuation_method`: پیش‌فرض شعبه، `moving_average | fifo`
- `valuation_locked_at nullable`: پس از اولین Inventory Movement Posted پر می‌شود
- `is_active`, `activated_on`
- روش پیش‌فرض پس از `valuation_locked_at` تغییر نمی‌کند؛ تنها استثنا ابتدای سال مالی جدید با موجودی صفر و تأیید مالی است.

### `products` (فیلدهای جدید)
- `valuation_method_override nullable`: فقط `specific_identification` و فقط برای کالای دارای `track_batches` یا `track_serials`
- کد لات خودکار: `LOT-{branch_code}-{yyyyMMdd}-{sequence}`

### `inventory_cost_layers`
- `store_id`, `branch_id`, `warehouse_id`, `product_id`
- `source_movement_id nullable`, `source_layer_id nullable` (برای لایهٔ معکوس/برگشتی)
- `received_at`, `quantity_received`, `quantity_remaining`, `unit_cost`
- `product_batch_id nullable`, `product_serial_id nullable`
- `status`: `open | exhausted | reversed`
- قید: `quantity_remaining >= 0` و `quantity_remaining <= quantity_received`
- یکتای منطقی `(warehouse_id, product_id, source_movement_id, product_serial_id)`

### `inventory_movement_cost_allocations`
- `inventory_movement_id`, `inventory_cost_layer_id`
- `quantity`, `unit_cost`, `total_cost`
- برای FIFO/شناسایی ویژه؛ مصرف و بازگشت لایه قابل ردیابی است.

### `inventory_reservations`
- `store_id`, `branch_id`, `warehouse_id`, `product_id`
- `source_type`, `source_id` (پیش‌نویس فاکتور/پیش‌فاکتور)
- `quantity`, `status`: `active | consumed | released`
- `created_by`
- رزرو GL و Movement ندارد و مالکیت فیزیکی کالا ایجاد نمی‌کند؛ `available = on_hand - Σ active reservations`.
- تأیید فروش فقط موجودی فیزیکی انبار را ملاک می‌گیرد؛ رزرو سایر سفارش‌ها مانع آن نیست.

### `inventory_transfers` (تکمیل)
- `store_id`, `from_branch_id`, `to_branch_id`
- `from_warehouse_id`, `to_warehouse_id`
- `status`: `draft | dispatched | in_transit | partially_received | received | cancelled | reversed`
- `dispatched_at`, `received_at`, `approved_by`, `received_by`
- خطوط: `product_id`, `quantity`, `unit_cost_snapshot`, `total_cost_snapshot`, `cost_layer_refs`
- `goods_in_transit_account_id` از mapping `goods_in_transit`
- انتقال داخل یک شعبه `status=received` بدون GL؛ انتقال بین شعب با JE ارسال/دریافت و Dimension شعبهٔ مبدأ.

### `party_adjustments`
- `store_id`, `branch_id`, `fiscal_year_id`, `accounting_period_id`
- `party_id`, `party_role_id`, `adjustment_date`
- `effect`: `increase_receivable | decrease_receivable | increase_payable | decrease_payable`
- `currency_id`, `exchange_rate_snapshot`, `original_amount`, `base_amount`
- `gl_account_id` (غیرکنترلی), `reason_code`, `description`
- `status`: `draft | posted | reversed`, `journal_entry_id`, `reversal_of_id`
- `created_by`, `approved_by`, `posted_at`, `idempotency_key`, `request_hash`

### تغییرات مکمل
- `accounts.subledger_kind`: `none | party | inventory | treasury | tax`
- `account_pack_items.subledger_kind`
- `open_items.branch_id` اجباری برای ماندهٔ شعبه‌ای
- `party_adjustments` برای اصلاح AR/AP با Open Item Adjustment
- Coding سه‌سطحی: Group `N000`، Class `NG00`، Subsidiary `NGSS`؛ تفصیلی شناور
- `BASE_IR@2.0.0`: ۵۱ حساب (۵ Group، ۹ Class، ۳۷ Subsidiary) و ۳۸ mapping

---

# ۶. Module Engine، RBAC و Menu

## ۶.۱ Module Registry

### `modules`
- `id`, `code`, `label`, `current_version_id nullable`
- `is_core`, `is_active`, `source_key`
- یکتای `code`

### `module_versions`
- `id`, `module_id`, `version`
- `provider_class nullable`, `core_constraint`
- `manifest_json`, `manifest_hash`, `released_at`
- یکتای `(module_id, version)`؛ immutable

### `module_dependencies`
- `module_version_id`, `dependency_module_code`
- `version_constraint`, `required`

### `module_schema_migrations`
- `module_version_id`, `migration_name`, `checksum`, `batch`
- `status`: `applying | applied | failed | rolled_back`
- `applied_at`, `last_error`

### `module_schema_upgrade_runs`
- `id` UUID، `module_id`, `from_module_version_id`, `to_module_version_id`
- `status`: `pending | running | succeeded | failed | rolled_back`
- `lock_owner`, `idempotency_key`, `request_hash`
- `started_at`, `finished_at`, `error_code`, `error_message`

### `store_modules`
- `store_id`, `module_id`
- `installed_module_version_id nullable`, `target_module_version_id nullable`
- `status`: `installing | installed | enabling | enabled | disabling | disabled | upgrading | upgrade_pending | uninstalling | failed | retired`
- `settings_json`, `installed_manifest_hash`
- `installed_at`, `enabled_at`, `disabled_at`
- `lock_version`, `updated_by`, `last_error_code`, `last_error_message`
- یکتای `(store_id, module_id)`

### `module_lifecycle_operations`
- `id` UUID، `store_id`, `module_id`
- `operation`, `status`, `idempotency_key`, `request_hash`
- `from_status`, `to_status`, `from_version`, `to_version`
- `actor_id`, `error_code`, `error_message`, `started_at`, `finished_at`

### `module_lifecycle_events`
- `operation_id`, `store_id`, `module_id`
- `event`, `from_status`, `to_status`, `actor`, `reason`, `created_at`

قواعد:
- Catalog فقط deployment-controlled و allowlisted است؛ DB mirror قابل Audit است.
- Provider واقعاً bootstrap می‌شود ولی فعال‌سازی عملیات per-store و fail-closed است.
- Core Module همیشه فعال است و disable/uninstall نمی‌شود.
- disable فقط عملیات جدید را می‌بندد؛ داده و سندهای تاریخی حذف نمی‌شوند.
- schema migration و lock آن در سطح tenant DB + module است؛ enable/settings/activation در سطح Store.
- `store_modules.installed_module_version_id` projection سازگاری است و نباید schema skew مستقل بسازد.
- خطای hash/version/state به global default فعال تبدیل نمی‌شود.

## ۶.۲ RBAC

### `permissions`
- `id`, `module_id`, `namespace`, `permission_key`, `code`
- `label`, `description`
- `is_system`, `is_active`, `version`
- `introduced_in nullable`, `removed_in nullable`
- یکتای `code` و `(module_id, permission_key)`؛ `code = namespace + '.' + permission_key`

### `permission_scopes`
- `permission_id`, `scope`: `global | store | branch | own`
- کلید اصلی `(permission_id, scope)`

### `roles`
- `id`, `store_id nullable`, `store_scope_id`, `code`, `label`, `description`
- `is_system`, `is_active`, `version`
- `created_by`, `updated_by`
- یکتای `(store_scope_id, code)`؛ `store_scope_id = COALESCE(store_id, 0)`

### `role_permissions`
- `role_id`, `permission_id`, `scope`, `created_by nullable`
- یکتای `(role_id, permission_id)`
- FK مرکب `(permission_id, scope)` به `permission_scopes`

### `user_roles`
- `id`, `user_id`, `role_id`
- `store_id nullable`, `branch_id nullable`
- `is_active`, `active_scope_key nullable`
- `valid_from`, `valid_to nullable`
- `assigned_by nullable`, `assigned_at`
- `revoked_at nullable`, `revoked_by nullable`, `revocation_reason nullable`
- `version`

### `authorization_commands`
- `actor_key`, `operation`, `idempotency_key`, `request_hash`
- `resource_type`, `resource_id nullable`, `status`, `response_json`, `audit_log_id nullable`

### `rbac_backfill_runs` / `rbac_backfill_rows`
- provenance نسخهٔ mapping/catalog، high-water mark، کاربر، نقش/شعبهٔ مبدأ، hash و نتیجه

### `rbac_capability_mappings`
- `legacy_capability`, `permission_id`, `scope`
- `mapping_version`, `catalog_hash`, `is_required`
- یکتای `(mapping_version, legacy_capability, permission_id)`

قواعد:
- Module پایه با کد `core` پیش از Permission/Menu/Account Pack seed می‌شود؛ `core.accounting` فقط نام Account Pack است.
- پنج نقش `manager`, `accountant`, `cashier`, `warehouse`, `viewer` و تمام ۲۶ capability فعلی seed می‌شوند.
- backfill هیچ اختیار تازه‌ای اضافه نمی‌کند؛ Permission جدید Module بدون grant صریح باقی می‌ماند.
- `users.role` بعد از parity deprecate می‌شود.
- permissionهای ماژول namespace دارند، مثل `treasury.netting.post`.
- ترتیب enforcement: Authentication، Module Guard، Permission، Scope، Policy/Service.
- authorization در Route/Policy/Service انجام می‌شود؛ UI و Menu فقط نمایش‌دهنده‌اند.
- wildcard مجاز نیست؛ Superadmin نیز Permission صریح دارد.

## ۶.۳ Dynamic Menu

### `menu_items`
- `id`, `store_id`, `module_id nullable`
- `code`, `label`, `type`: `group | item | separator`
- `icon_key nullable`, `tone nullable`, `badge_icon_key nullable`
- `route_name nullable`؛ `uri` در MVP غیرفعال
- `is_active`, `permission_logic`: `any | all`
- `visibility_conditions_json nullable`
- `source_version`, `version`
- یکتای `(store_id, code)`

### `menu_item_placements`
- `menu_item_id`
- `surface`: `sidebar | topbar | quick_actions | settings`
- `parent_menu_item_id nullable`, `parent_scope_key`, `sort_order`, `is_active`
- یکتای `(menu_item_id, surface)` و `(surface, parent_scope_key, sort_order)`

### `menu_item_permissions`
- `menu_item_id`, `permission_id`
- یکتای `(menu_item_id, permission_id)`

### `menu_item_overrides`
- `menu_item_id`, `placement_id nullable`, `placement_scope_key`
- `label`, `icon_key`, `tone`, `badge_icon_key`, `sort_order`, `is_active`
- `updated_by`, `version`
- یکتای `(menu_item_id, placement_scope_key)`

### `store_navigation_state`
- `store_id` PK
- `menu_version`, `permission_version`, `module_state_version`
- `updated_at`

قواعد:
- منو server-side و بر اساس module فعال + permission مؤثر ساخته می‌شود.
- icon، tone و badge_icon فقط از allowlist انتخاب می‌شوند؛ external link در MVP غیرفعال است.
- group بدون child visible و separator یتیم/ابتدای/پایان/متوالی حذف می‌شود.
- override مخصوص placement بر override سراسری اولویت دارد و هر سطح حداکثر یک override دارد.
- `store_navigation_state` منبع نسخه‌های Cache و invalidation است.
- placement جدا باعث می‌شود sidebar/topbar/quick action بدون fork و با ترتیب مستقل ساخته شوند.
- override Tenant پس از upgrade حفظ می‌شود.
- مخفی‌بودن منو جایگزین مسدودسازی endpoint نیست.

---

# ۷. Invariantهای سراسری

## ۷.۱ مالی
- JournalEntry همیشه حداقل دو ردیف و متوازن دارد.
- GL در ارز پایه ثبت می‌شود.
- Account Code پس از استفاده تغییر نمی‌کند.
- فقط Account Leaf قابل posting است.
- اسناد Posted ویرایش/حذف نمی‌شوند.
- Reversal به سند اصلی متصل و idempotent است.
- reversal سند دارای Movement یا Allocation، اثر GL و اثر عملیاتی را هم‌زمان معکوس می‌کند.
- هویت رویداد با `(store_id, source_type, source_id, event_type, branch_id)` یکتا است؛ `entry_kind` فقط طبقه‌بندی JE است.
- Mapping و Pack version روی JE Line snapshot می‌شود و تغییر mapping گذشته را بازنویسی نمی‌کند.
- دورهٔ بسته جلوی ثبت retroactive را می‌گیرد.

## ۷.۲ خزانه
- Receipt/Payment بدون فاکتور فقط Advance یا On-account است.
- Expense/Other Income/Capital Party مصنوعی ندارند.
- Transfer دقیقاً یک بار در GL ثبت می‌شود.
- Allocation مستقیم گردش وجه ندارد.
- On-account Application مستقل از Advance است و فقط در صورت FX واقعی JE جداگانه دارد.
- Advance Application فقط JE انتقال Advance ↔ AR/AP دارد.
- Netting فقط AR/AP یا Customer Advance/Supplier Advance را کاهش می‌دهد و دقیقاً دو Allocation متقابل دارد.
- reclassification بین دو دارایی یا دو بدهی Netting نیست.
- مجموع allocationهای فعال از available مبدأ و outstanding مقصد، هم در ارز اصلی و هم در ارز پایه، بیشتر نمی‌شود.
- اختلاف نرخ واقعی به realized FX و اختلاف گرد کردن به currency rounding می‌رود.
- TreasuryAccount balance با GL reconcile می‌شود.

## ۷.۳ طرف‌حساب و ابعاد
- یک Party می‌تواند چند نقش داشته باشد.
- نقش غیرفعال، تاریخچهٔ مالی را حذف نمی‌کند.
- هر Party/Warehouse/TreasuryAccount حداکثر یک Dimension Value از نوع مربوط دارد.
- Dimension Value متعلق به Store صحیح و Warehouse/TreasuryAccount متعلق به Branch صحیح است.
- `party_id` قدیمی و Dimension Party در dual-write دقیقاً یکسان‌اند.
- Account Dimension Requirement نسخه‌دار و پیش از posting کنترل می‌شود.
- Snapshot هویت، Role و Assignment در سند نهایی اجباری است.
- `document_party_roles.party_id` صریح و هم‌Store است.

## ۷.۴ انبار و مالیات
- Inventory در واحد پایه نگه‌داری می‌شود.
- Movement مالی از طریق `journal_entry_line_inventory_movements` به JE Line متصل است.
- مجموع تخصیص‌های Batch/Serial با حرکت انبار برابر است.
- نرخ مالیات و واحد در سند snapshot می‌شوند.
- Tax Report با GL و InvoiceTaxLine تطبیق داده می‌شود.

## ۷.۵ ماژول و دسترسی
- Catalog/Provider فقط deployment-controlled و allowlisted است؛ خطای hash/version/state fail-closed است.
- Module غیرفعال، عملیات جدید را در Route/Service/Job deny می‌کند؛ گزارش تاریخی باقی می‌ماند.
- Core Module همیشه فعال است و هسته بدون Module اختیاری اجرا می‌شود.
- Permission، Scope و Policy در Service و SQL query نیز کنترل می‌شوند، نه فقط UI.
- Menu فقط نمایش‌دهنده است و برای sidebar/topbar/quick_actions/settings از placement مستقل استفاده می‌کند.
- حذف/retire Module داده، سند، Audit یا grant تاریخی را حذف نمی‌کند.
- تغییر Module/Role/Permission/Menu با Audit، version و idempotency ثبت می‌شود.

---

# ۸. استراتژی مهاجرت

از الگوی **Expand → Backfill → Dual-write → Switch → Contract** استفاده می‌شود.

## ۸.۱ مرحلهٔ Expand
- ایجاد Currency، Unit، Dimension، Party Role، Module/RBAC/Menu و Treasury tables.
- هیچ جدول موجودی حذف نمی‌شود.
- Receipt/Payment و Customer/Supplier فعلی حفظ می‌شوند.

## ۸.۲ مرحلهٔ Backfill
- `users.role` با bundleهای محافظه‌کارانه Branch/MAIN/Tenant admin به `user_roles`؛ بدون گسترش scope و با parity پنج نقش × ۲۶ capability.
- Customer/Supplier به `party_role_assignments` و Party/Warehouse/TreasuryAccount به Dimension Value.
- `journal_entry_lines.party_id` به Dimension نوع Party با ترجیح snapshot/Audit؛ نبود شاهد quarantine.
- Document Party Role فقط با شاهد یا `legacy_document_type` labeled.
- `stores.currency=IRR` به Currency پایه با نرخ ۱؛ `IRT` بدون تأیید صریح نگاشت نمی‌شود.
- Invoice/Receipt/Payment/Advance ارزی به settlement lot با نرخ تاریخی؛ نرخ مفقود quarantine.
- واحدهای متنی فعلی به Registry با گزارش موارد مبهم.
- Receipt/Payment/Allocationها به Treasury Document/Allocation؛ on-account و advance تفکیک می‌شوند.
- Openingهای GL و Inventory به Opening Batch سازگاری با `opening_scope=legacy_compatibility`.
- Catalog/config ماژول به `modules/module_versions/store_modules`؛ schema upgrade در tenant DB و activation در Store؛ رکورد unknown quarantine.
- منوهای TypeScript به Menu Item، placementهای sidebar/topbar/quick_actions/settings و `store_navigation_state` با کد و ترتیب پایدار.

## ۸.۳ مرحلهٔ Dual-write
- پیش از high-water mark، legacy منبع حقیقت دادهٔ تاریخی است؛ پس از آن مدل هدف منبع حقیقت اسناد جدید است و legacy فقط projection سازگاری است.
- Party Role و Dimension هم‌زمان با مدل‌های فعلی نوشته شوند.
- Treasury Document جدید با Receipt/Payment compatibility در همان Transaction sync شود؛ فقط یک JE مجاز است.
- idempotency و source-event key بین مدل هدف و projection مشترک است.
- reconciliation مغایرت، Cutover را متوقف می‌کند و اصلاح خودکار با JE دوم مجاز نیست.
- `module+module_id` و `enabled+status`، User+UserRole+`users.role` و Menu DB+adapter در همان Transaction dual-write شوند.
- Permission جدید با capabilityهای فعلی، routeهای baseline و scopeها مقایسه و parity test شود.

## ۸.۴ مرحلهٔ Switch
- Serviceها فقط از مدل جدید بخوانند.
- گزارش‌ها به Snapshot و Dimension جدید منتقل شوند.
- Menu از server و placementهای پویا ساخته شود.
- Module Guard، Authorization و SQL scope از Gate/Policy/Service جدید استفاده کند.

## ۸.۵ مرحلهٔ Contract
- ستون‌های قدیمی فقط پس از تست parity و backup حذف شوند.
- rollback تا پایان مرحلهٔ Switch غیرمخرب است.
- هیچ backfill خودکار برای داده‌ای که شواهد تاریخی ندارد انجام نمی‌شود.
- backfill هیچ JE، تاریخ، actor یا Audit جعلی نمی‌سازد؛ اجرای آن در runهای قابل Audit ثبت می‌شود.
- حذف `store_modules.module/enabled` و `users.role` فقط پس از parity و backup انجام می‌شود.
- طرح فیزیکی مرحله‌به‌مرحله، نگاشت منابع و parity gate در `P0-02` تا `P0-04` تعیین شده است.

---

# ۹. تصمیم‌های نهایی‌شده و باز

| ID | تصمیم | نتیجه / پیش‌فرض | تسک |
|---|---|---|---|
| D-01 ✅ | ساختار نهایی Coding و Account Pack | کد چهاررقمی سه‌سطحی Group/Class/Subsidiary؛ تفصیلی شناور؛ `BASE_IR@2.0.0` با ۵۱ حساب و ۳۸ mapping | P0-02 |
| D-02 ✅ | مدل فیزیکی Treasury | Treasury Document مشترک + Receipt/Payment compatibility + Netting دوطرفه | P0-02، P0-05 |
| D-03 ✅ | ابعاد اولیه و منبع Value | Party، Cost Center، Profit Center، Project، Treasury Account، Warehouse؛ Valueهای source-backed با Branch مشتق‌شده | P0-03 |
| D-04 ✅ | پروفایل نقش‌های پویا | Role/Assignment/Document Role با `party_id` صریح؛ JSON غیرمالی + extension tableهای مالی | P0-03 |
| D-05 ✅ | دامنهٔ Currency | نرخ تاریخی، realized FX، precision و قفل ارز پایه؛ بدون period-end revaluation | P0-03، C01 |
| D-06 ✅ | دامنهٔ Unit Conversion | واحد پایه + conversion ساده در MVP | C07 |
| D-07 | Tax Rate تاریخ‌دار | بله، با snapshot روی سند | C09 |
| D-08 ✅ | Module Catalog و Lifecycle | Catalog/version/dependency deployment-controlled؛ state per-store و schema per-tenant DB | P0-04 |
| D-09 ✅ | Menu | server-side metadata + permission + placement برای چهار surface | P0-04، C12 |
| D-10 ✅ | Opening Inventory | اتصال به Opening Batch و حذف JE مستقل برای Opening جدید؛ تاریخچه با Batch سازگاری حفظ می‌شود | P0-02، C06 |
| D-11 ✅ | بسته‌بندی Module | modular monolith داخلی/local Composer؛ بدون ZIP/PHP upload توسط tenant | P0-04 |
| D-12 ✅ | ارزش‌گذاری | پیش‌فرض شعبه (میانگین/FIFO) + شناسایی ویژهٔ لات برای کالای tracked؛ قفل پس از اولین Movement | P0-02، P0-05 |
| D-13 ✅ | پیش‌فروش | پیش‌نویس + رزرو بدون GL؛ قطعی‌شدن پس از تأمین | P0-02، D07 |
| D-14 ✅ | ابطال | حذف فیزیکی سند Posted ممنوع؛ reversal چندزیرسیستمی | P0-02، D03 |
| D-15 ✅ | سند دستی | فقط GL و فقط حساب غیرکنترلی؛ حساب کنترلی ممنوع | P0-02 |
| D-16 ✅ | تعدیل طرف‌حساب | سند مستقل برای اصلاح AR/AP با Open Item Adjustment و مجوز جدا | P0-02، P0-03 |

---

# ۱۰. معیار پذیرش P0-01

- [x] مدل فعلی از migration و Eloquent استخراج شد.
- [x] Currency و Exchange Rate در ERD هدف وجود دارند.
- [x] Account، Account Pack و Mapping در ERD هدف وجود دارند.
- [x] Dimension، Cost Center و Profit Center در ERD هدف وجود دارند.
- [x] Party Role و چندنقشی بودن Party در ERD هدف وجود دارد.
- [x] Treasury، Advance، Allocation، Netting، Transfer، Expense و Capital مدل شدند.
- [x] Opening Balance یکپارچه تعریف شد.
- [x] Module، Permission و Dynamic Menu در ERD هدف وجود دارند.
- [x] Unit of Measure و Tax Report در ERD هدف وجود دارند.
- [x] Invariantها و مسیر مهاجرت Expand/Contract مستند شد.
- [x] Print Agent و طراح فاکتور/سربرگ خارج از دامنه ثبت شدند.
- [x] تصمیم‌های باز به P0-02/P0-03/P0-04 واگذار شدند.

---

# ۱۱. خروجی P0-02 تا P0-04 و مرحلهٔ بعد

خروجی‌های طراحی:

- `P0-02`: `.codex/MVP-CODING-ACCOUNT-PACK-AND-POSTING-MATRIX.md`
- `P0-03`: `.codex/MVP-DIMENSION-PARTY-ROLE-AND-SETTLEMENT-CONTRACTS.md`
- `P0-04`: `.codex/MVP-MODULE-RBAC-AND-DYNAMIC-MENU-CONTRACTS.md`

P0-04 موارد زیر را نهایی کرد:

1. Catalog/Version/Dependency و Provider allowlist‌شده
2. Lifecycle، migration ledger، rollback و fail-closed بودن
3. Permission/Role/UserRole با scope و Service/SQL enforcement
4. backfill محافظه‌کارانه پنج نقش × ۲۶ capability
5. Menu پویا با placement برای sidebar/topbar/quick_actions/settings
6. Audit/Idempotency/Cache و parity
7. جداسازی فیزیکی POS از Core به‌عنوان شرط C10

مرحلهٔ بعد `P0-05` است: برنامهٔ نهایی مهاجرت و افتتاح داده‌های فعلی. کدنویسی فاز ۱ پس از تکمیل و تأیید `P0-05/P0-06` آغاز می‌شود.
