# Module، RBAC و Menu پویا MVP پایهٔ حسابداری

تسک: `P0-04`
تاریخ: ۲۰۲۶-۱۱-۳۰
وضعیت: C10 (Catalog، Provider، Lifecycle، Guard و UI Contribution)، C11 (Permission، Role grant و enforcement) و C12 (منوی پویا و permission-aware) پیاده‌سازی شدند — `bf02c69`، `de071d4`، `a3cdb38`.
وابستگی: `P0-01`, `P0-03`
خروجی بعدی: `P0-05` — برنامهٔ نهایی مهاجرت و افتتاح داده‌ها

اصلاحیهٔ ممیزی: ۲۰۲۶-۱۱-۳۰ — قفل schema در سطح tenant، تفکیک عملیات تاریخی، freeze کردن Dual-write RBAC، نگاشت کامل ۲۶ capability و اصلاح قرارداد Menu/Provider.

این سند قرارداد Module Catalog، Provider، Lifecycle، Permission، Role و Menu پویا را قبل از کدنویسی تعیین می‌کند. هیچ کد، migration، Seeder یا رفتار runtime در این تسک تغییر نکرده است.

مراجع:

- `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`
- `.codex/platform-and-multi-industry-architecture.md`
- `.codex/MVP-BASE-IMPLEMENTATION-PLAN.md`

---

## ۱. اهداف و تصمیم‌های نهایی

1. یک codebase و دو deployment edition حفظ می‌شود؛ edition فقط allowlist و تنظیمات ماژول را تغییر می‌دهد، نه کد را fork نمی‌کند.
2. Catalog ماژول deployment-controlled است؛ مدیر tenant نمی‌تواند ZIP/PHP آپلود یا Provider دلخواه اجرا کند.
3. بسته‌بندی MVP: **modular monolith داخلی یا local Composer package**؛ نصب/ارتقای کد فقط توسط اپراتور/CI انجام می‌شود.
4. Manifest داده و versioned است؛ کد اجرایی فقط از Provider class allowlist‌شده می‌آید.
5. Store فقط ماژول‌های allowlist‌شده را install/enable/disable می‌کند؛ داده و سند تاریخی هرگز با disable/retire حذف نمی‌شوند.
6. Permissionها namespace دارند و در Route/Policy/Service کنترل می‌شوند؛ منو فقط نمایش‌دهنده است.
7. نقش‌های فعلی و capabilityهای آن‌ها بدون گسترش اختیار backfill می‌شوند.
8. Menu از server و بر اساس module فعال + permission مؤثر ساخته می‌شود؛ group بدون child visible حذف می‌شود.
9. هسته بدون هیچ Module اختیاری قابل اجرا و تست است.
10. Print Agent، طراح فاکتور/سربرگ و Industry Packهای صنفی همچنان خارج از دامنهٔ MVP هستند.
11. کد ماژول پایه canonical، `core` است؛ `core.accounting` فقط نام Account Pack است.
12. schema upgrade ماژول در سطح **tenant DB + module** قفل می‌شود؛ activation و settings در سطح Store می‌مانند.
13. عملیات جدید، مشاهدهٔ تاریخی و اصلاح تاریخی سه کلاس مستقل با سیاست Module Guard جدا هستند.
14. تا پایان Switch، multi-role/custom-role که در `users.role` قابل projection نیستند freeze می‌شوند.

---

## ۲. مبنای فعلی و شکاف‌ها

- Catalog فعلی فقط ماژول `pos` را دارد؛ `provider=null` است و `store_modules` فقط `store_id`, `module`, `enabled` دارد.
- Provider واقعی، migration/version checkpoint و lifecycle کامل وجود ندارد؛ disable ماژول `pos` هیچ مسیر HTTP یا Serviceای را مسدود نمی‌کند.
- نقش کاربر با enum `UserRole` و ۲۶ capability کنترل می‌شود؛ Role/Permission دیتابیسی و Gate/Policy وجود ندارد.
- پنج نقش فعلی `manager`, `accountant`, `cashier`, `warehouse` و `viewer` هستند.
- منوهای sidebar/topbar/quick action/settings با arrayهای ثابت TypeScript و بررسی literal نقش ساخته می‌شوند.
- دو ناسازگاری فعلی: نقش `warehouse` منوی Opening Inventory را می‌بیند ولی endpoint آن را با `canManageProducts()` می‌بندد؛ و Module Guard برای `/pos` وجود ندارد.
- تغییر نقش یا ماژول، Audit و parity پایدار برای مهاجرت RBAC ندارد.
- جدول‌های `modules`, `module_dependencies`, `roles`, `permissions`, `role_permissions`, `user_roles`, `menu_items` و `menu_item_permissions` فقط در ERD هدف هستند و فیزیکی نیستند.

---

## ۳. Catalog و Manifest ماژول

### ۳.۱ بسته‌بندی و edition

- هر edition یک فایل deployment allowlist دارد؛ دو edition از همان codebase و packageها استفاده می‌کنند.
- allowlist شامل `code`, نسخه‌های مجاز، Provider class و مسیر package است.
- Catalog دیتابیسی فقط projection قابل Audit از allowlist/manifest است؛ منبع حقیقت کد و نسخه، deployment است.
- آپلود ZIP توسط tenant، مسیر package قابل تنظیم توسط tenant و Provider class ورودی کاربر ممنوع است.
- ZIP امضاشده فقط تصمیم آیندهٔ deployment-time است و در MVP پیاده نمی‌شود.

قواعد نام:

```text
module code:    ^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$
permission code:^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$
version:        SemVer
```

### ۳.۲ نسخهٔ Manifest

Manifest یک JSON schema نسخه‌دار است؛ کلید ناشناخته، Provider قابل اجرا یا expression دلخواه پذیرفته نمی‌شود.

مثال:

```json
{
  "schema_version": 1,
  "code": "industry.warranty",
  "name": "ضمانت و خدمات پس از فروش",
  "version": "1.0.0",
  "core_constraint": "^1.0",
  "provider_class": "App\\Modules\\Warranty\\WarrantyServiceProvider",
  "dependencies": [
    {"code": "core", "constraint": "^1.0"}
  ],
  "capabilities": ["warranty.manage"],
  "permissions": [
    {
      "code": "industry.warranty.view",
      "label": "مشاهده ضمانت",
      "allowed_scopes": ["store", "branch", "own"]
    },
    {
      "code": "industry.warranty.post",
      "label": "ثبت ضمانت",
      "allowed_scopes": ["store", "branch"]
    }
  ],
  "menu_items": [
    {
      "code": "industry.warranty",
      "parent_code": "core.sales",
      "label": "ضمانت‌ها",
      "type": "item",
      "icon_key": "shield-check",
      "route_name": "warranty.index",
      "sort_order": 50,
      "permissions": ["industry.warranty.view"]
    }
  ],
  "migrations": ["database/migrations/2026_01_01_000000_create_warranty_tables.php"],
  "seeders": ["Database\\Seeders\\Modules\\WarrantySeeder"],
  "account_packs": ["industry.warranty@1.0.0"],
  "dimension_types": ["industry.warranty.service_type"],
  "party_roles": ["industry.warranty.service_center"],
  "events": {
    "listeners": ["App\\Modules\\Warranty\\Listeners\\WarrantyListener"],
    "jobs": [],
    "schedules": []
  },
  "settings_schema": {
    "type": "object",
    "properties": {
      "default_warranty_days": {"type": "integer", "minimum": 0}
    },
    "additionalProperties": false
  }
}
```

Manifest باید حداقل شامل باشد:

- شناسه، نام، نسخه و سازگاری core
- Provider class
- وابستگی‌ها و version constraint
- permission و scope مجاز
- menu/quick action
- migration/seeder
- Account Pack/Dimension/Party Role contribution
- event listener/job/schedule
- settings schema
- گزارش/export و UI contribution در صورت وجود

### ۳.۳ جداول Catalog

#### `modules`

- `id`, `code`, `label`
- `current_version_id nullable`
- `is_core`, `is_active`
- `source_key`
- یکتای `code`

#### `module_versions`

- `id`, `module_id`, `version`
- `provider_class nullable`, `core_constraint`
- `manifest_json`, `manifest_hash`
- `released_at`
- یکتای `(module_id, version)`
- نسخه‌ها immutable هستند؛ Catalog جدید با نسخهٔ جدید ساخته می‌شود.

#### `module_dependencies`

- `module_version_id`
- `dependency_module_code`
- `version_constraint`, `required`
- یکتای `(module_version_id, dependency_module_code)`

#### `module_schema_migrations`

- `id`, `module_version_id`
- `migration_name`, `checksum`, `batch`
- `status`: `applying | applied | failed | rolled_back`
- `applied_at`, `last_error`
- یکتای `(module_version_id, migration_name)`

این جدول در سطح tenant database است؛ migration ماژول یکبار برای DB اجرا می‌شود، نه یکبار برای هر Store.

#### `module_schema_upgrade_runs`

- `id` UUID، `module_id`, `from_module_version_id`, `to_module_version_id`
- `status`: `pending | running | succeeded | failed | rolled_back`
- `lock_owner`, `idempotency_key`, `request_hash`
- `started_at`, `finished_at`, `error_code`, `error_message`
- یکتای `(module_id, to_module_version_id, idempotency_key)`

این جدول مالک قفل و وضعیت ارتقای schema در سطح tenant است؛ `store_modules` فقط activation/version سازگاری هر Store را نگه می‌دارد.

#### `store_modules`

- `store_id`, `module_id`
- `installed_module_version_id nullable`, `target_module_version_id nullable`
- `status`: `installing | installed | enabling | enabled | disabling | disabled | upgrading | upgrade_pending | uninstalling | failed | retired`
- `settings_json`
- `installed_manifest_hash nullable`
- `installed_at`, `enabled_at`, `disabled_at`
- `lock_version`, `updated_by`
- `last_error_code`, `last_error_message`
- یکتای `(store_id, module_id)`

#### `module_lifecycle_operations`

- `id` UUID، `store_id`, `module_id`
- `operation`: `install | enable | disable | upgrade | uninstall | retire`
- `status`: `pending | running | succeeded | failed | rolled_back`
- `idempotency_key`, `request_hash`
- `from_status`, `to_status`, `from_version`, `to_version`
- `actor_id`, `error_code`, `error_message`
- `started_at`, `finished_at`
- یکتای `(store_id, module_id, idempotency_key)`

#### `module_lifecycle_events`

- `id`, `operation_id`, `store_id`, `module_id`
- `event`, `from_status`, `to_status`
- `actor`, `reason`, `created_at`

`module_lifecycle_operations` یک state row قابل transition است و هر تغییر آن Audit می‌شود؛ `module_lifecycle_events` append-only است. state، operation، Audit و Outbox باید اتمی باشند.

### ۳.۴ Discovery و Sync

فرمان طراحی‌شده:

```text
php artisan modules:sync --edition=... --dry-run
php artisan modules:validate --module=...
```

قواعد:

1. فقط package/Provider موجود در allowlist خوانده می‌شود.
2. manifest در برابر JSON schema اعتبارسنجی می‌شود.
3. نسخه و core constraint بررسی می‌شود.
4. وابستگی‌ها و چرخهٔ dependency بررسی می‌شوند.
5. Permission/Menu code تکراری و تداخل Account Pack متوقف می‌شود.
6. `manifest_hash` ثبت و در هر install/upgrade دوباره بررسی می‌شود.
7. sync idempotent است و رکورد موجود را بدون تغییر نسخه بازنویسی نمی‌کند.
8. ماژول پایهٔ `core` و نسخهٔ آن پیش از Permission/Menu/Account Pack seed می‌شود؛ `core.accounting` نام Account Pack است، نه کد Module.
9. `permissions.namespace` فقط پیشوند دامنه است (مثل `core.sales`) و مالکیت Permission با `module_id=core` کنترل می‌شود؛ namespace نباید به‌عنوان Module مستقل تفسیر شود.

### ۳.۵ Effective Enablement و خطا

```text
effectiveEnabled(module, store) =
    module در deployment allowlist
    && modules.is_active
    && manifest_hash نسخهٔ نصب‌شده با deployment برابر است
    && core constraint برقرار است
    && store_modules.status = enabled
    && dependency closure قابل enable است
```

- Core Module همیشه installed/enabled است و disable/uninstall آن ممنوع است.
- خطای جدول، state، hash یا version به global default فعال تبدیل نمی‌شود؛ نتیجه fail-closed است.
- Module اختیاری خراب quarantine و unavailable می‌شود؛ core همچنان boot می‌شود.
- Module فعالِ ناسازگار برای عملیات جدید بسته می‌شود، اما گزارش تاریخی باقی می‌ماند.
- `modules.enabled` فعلی فقط پیش‌فرض Seed است و kill-switch یا allowlist امن نیست.

---

## ۴. Provider و چرخهٔ حیات

### ۴.۱ قرارداد Provider

Provider باید interface عمومی core را implement کند و در allowlist باشد.

```text
register(ModuleDeploymentContext $context): void
boot(ModuleDeploymentContext $context): void
install(ModuleStoreContext $context): void
enable(ModuleStoreContext $context): void
disable(ModuleStoreContext $context): void
upgrade(ModuleStoreContext $context): void
uninstall(ModuleStoreContext $context): void
health(): ModuleHealthReport
```

قواعد:

- `register` و `boot` سراسری و deployment-wide هستند و Store/DB tenant را به‌عنوان state دائمی نمی‌گیرند؛ فقط binding، route، listener و contributor مجاز را ثبت می‌کنند.
- `ModuleDeploymentContext` شامل edition، core version، manifest و deployment revision است؛ نه Store.
- `ModuleStoreContext` شامل Store، Module version، settings، actor و request hash است و فقط در lifecycle/request/job ساخته می‌شود.
- `boot` route/controller/page/listener را برای package مجاز ثبت می‌کند؛ اجرای عملیات با Module Guard و Permission per-store کنترل می‌شود.
- Provider نباید مستقیماً JE یا InventoryMovement نهایی بسازد؛ فقط `PostingService` و `InventoryService` مجازند.
- Provider نباید نام Module اختیاری دیگر را import کند؛ وابستگی از manifest/resolver عبور می‌کند.
- core هرگز Provider class اختیاری را مستقیم instantiate نمی‌کند.

### ۴.۲ state machine

```text
Available
  -> installing -> Installed
  -> enabling   -> Enabled
  -> disabling  -> Disabled
  -> upgrading / upgrade_pending -> Installed | Enabled | Failed
  -> uninstalling -> Retired / tombstone
```

- `Available` نبودن رکورد `store_modules` است.
- `Installed` یعنی schema/settings آماده است اما عملیات جدید بسته است.
- `Enabled` یعنی عملیات جدید با permission و module guard مجاز است.
- `Disabled` تاریخچه و گزارش باقی می‌ماند.
- `Failed` یعنی عملیات کامل نشده و Module برای عملیات جدید بسته است.
- `Retired` یعنی کد/Catalog غیرفعال شده اما داده حذف نشده است.
- Core Module نمی‌تواند Disabled/Retired/Uninstalled شود.
- transitionهای ممنوع با lock_version و idempotency رد می‌شوند.
- Purge داده خارج از lifecycle معمولی و فقط پس از retention و نبود ارجاع مالی مجاز است.

### ۴.۳ Install

1. بررسی permission `modules.install` و allowlist edition.
2. lock Store و `store_modules`.
3. بررسی core constraint، dependency closure، settings و conflict.
4. dry-run migration/seeder و بررسی schema.
5. backup پیش از تغییر schema.
6. اجرای migration ماژول در tenant DB و ثبت `module_schema_migrations` و `module_schema_upgrade_runs`.
7. اجرای seeder مخصوص Store.
8. ساخت `store_modules` با وضعیت `installed`.
9. ثبت lifecycle event، Audit و Outbox.

Install تا پایان همهٔ مراحل، Module را Enabled نمی‌کند.

### ۴.۴ Enable

1. بررسی permission `modules.enable`.
2. همهٔ dependencyهای لازم باید Enabled باشند.
3. settings باید در برابر schema معتبر باشد.
4. permission و menu contribution باید بدون تداخل materialize شوند.
5. Provider و health check باید موفق باشند.
6. تغییر وضعیت به `enabled` و ثبت event/Audit/Outbox در همان Transaction.

هیچ permission جدیدی به‌صورت خودکار به Roleها grant نمی‌شود.

### ۴.۵ Disable و سه کلاس عملیات

- پیش از تغییر وضعیت، reverse dependencyهای Enabled بررسی می‌شوند؛ وابستگیِ لازمِ یک Module فعال نمی‌تواند بدون هماهنگی disable شود.
- وضعیت در Transaction به `disabled` تغییر می‌کند و Module Guard برای عملیات جدید اعمال می‌شود.
- schedule و listenerهای عملیات جدید متوقف می‌شوند.
- menu مربوط پنهان می‌شود.
- jobهای در حال اجرا که اثر مالی ایجاد می‌کنند، یا پیش از disable کامل می‌شوند یا به dead-letter می‌روند؛ skip خاموش مجاز نیست.
- hook پایدارسازی پس از commit خطا دهد، Module در حالت disabled می‌ماند و هشدار ثبت می‌شود.

سه کلاس عملیات باید جدا شوند:

| کلاس | نیاز به Module Enabled | Permission | رفتار |
|---|---|---|---|
| `new_write` | بله | Permission عملیات | پس از disable ممنوع |
| `historical_read` | خیر؛ فقط Module/Route deployed | `*.history.view` یا permission گزارش | مجاز با scope و Audit خواندن |
| `historical_correction` | خیر؛ فقط Module/Route deployed | `*.history.correct` یا `*.reverse` + دلیل | فقط اصلاح/معکوس اثر موجود، بدون عملیات تجاری جدید |

قواعد:

- `ModuleGuard::requireEnabled` فقط برای `new_write` است؛ برای read/correction از `requireDeployed` استفاده می‌شود.
- manifest می‌تواند `allow_when_module_disabled=true` را فقط برای read/correction اعلام کند، نه new_write.
- اگر کد/Route ماژول retired شده باشد، اصلاح از مسیر adjustment core با Audit و تأیید مالک محصول انجام می‌شود.
- گزارش‌ها و سندهای تاریخی هرگز با disable حذف یا از دسترس خارج نمی‌شوند.

### ۴.۶ Upgrade

ارتقای schema و ارتقای activation دو مرحلهٔ جدا هستند:

**الف) ارتقای schema در سطح tenant**

1. کد/نسخهٔ جدید فقط با deployment منتشر می‌شود.
2. `module_schema_upgrade_runs` قفل `(tenant_db, module)` را می‌گیرد؛ lock در سطح Store کافی نیست.
3. همهٔ Storeهای Enabled و dependencyها از نظر سازگاری preflight می‌شوند.
4. backup و checksum گرفته می‌شود و maintenance window برای Storeهای تحت تأثیر فعال می‌شود.
5. migrationهای جدید یک‌بار در tenant DB با checkpoint اجرا می‌شوند.
6. `module_schema_migrations`، `module_versions` و manifest hash به‌روزرسانی می‌شوند.
7. در خطا، `module_schema_upgrade_runs.status=failed` و error code پایدار ثبت می‌شود؛ Module فعال نمی‌شود.

**ب) فعال‌سازی نسخه در سطح Store**

1. هر Store وضعیت `upgrade_pending` می‌گیرد و `target_module_version_id` را می‌بیند.
2. seeder/settings/compatibility adapter مخصوص Store اجرا می‌شود.
3. parity اسناد، Permission و Menu همان Store بررسی می‌شود.
4. وضعیت قبلی Enabled/Disabled بازسازی می‌شود.
5. Storeهایی که schema جدید برایشان ناسازگار است، تا اصلاح در حالت disabled می‌مانند.

DDL در MySQL/MariaDB لزوماً transactional نیست؛ بنابراین migration runner باید checkpoint، lock tenant-level و rollback script داشته باشد و بر اجرای کامل تکیه نکند. `store_modules.installed_module_version_id` فقط projection سازگاری است، نه مجوز مستقل برای schema skew.

### ۴.۷ Retire و Uninstall

- Tenant فقط Disable می‌کند؛ حذف کد/Catalog توسط اپراتور انجام می‌شود.
- retire، `modules.is_active=false` و Store status=`retired` می‌کند.
- جدول‌ها، اسناد، Audit، Outbox و Permission/Menu تاریخی حذف نمی‌شوند.
- Purge فقط فرمان جداگانه با retention، backup و تأیید مالک محصول است.

### ۴.۸ Event، Job و Schedule

- listener/job/schedule فقط از package مجاز ثبت می‌شود.
- handler قبل از اثر جدید، Module State همان Store رویداد را بررسی می‌کند.
- disable، dispatch جدید را متوقف می‌کند.
- jobهای reconciliation/retention می‌توانند با `allow_during_disable=true` ادامه دهند.
- job مالی ناتمام باید نتیجهٔ قابل Audit داشته باشد؛ از skip خاموش یا double posting جلوگیری شود.
- Outbox at-least-once است و consumer idempotent/inbox-aware خواهد بود.

### ۴.۹ جداسازی فیزیکی Module اختیاری از Core

امروز `pos` منطقاً Module است اما فیزیکی در core قرار دارد. C10 باید پیش از ادعای «core بدون Module اختیاری» موارد زیر را برطرف کند:

- وابستگی unconditional `CustomerReceiptService` به `PosTender`.
- وابستگی `UserManagementService` به `pos_sessions`.
- فرض migrationهای core به وجود جداول `pos_sessions/pos_tenders`.
- نام concrete `PosSession` در گزارش فعالیت شخصی.
- وابستگی route/controller/service به فراخوانی مستقیم POS.

قواعد طراحی:

- Core فقط قرارداد عمومی می‌شناسد؛ نام Module/POS را import نمی‌کند.
- دسترسی به دادهٔ Module از repository/event adapter مربوطه عبور می‌کند.
- migration core بدون جدول‌های Module اختیاری اجرا می‌شود.
- `PostingAuthorizationContext` به‌عنوان seam مثبت حفظ و گسترش می‌یابد.
- تست `core_without_optional_modules` باید با کد/جدول‌های POS غیرفعال سبز شود.
- استخراج فیزیکی POS یا جایگزینی وابستگی‌های آن، شرط Acceptance C10 است، نه افزودن یک toggle بی‌اثر.

### ۴.۱۰ کدهای خطای پایدار

```text
MODULE_NOT_ALLOWLISTED
MODULE_HASH_MISMATCH
MODULE_INCOMPATIBLE_CORE
MODULE_QUARANTINED
DEPENDENCY_MISSING
DEPENDENCY_CYCLE
DEPENDENCY_DISABLED
REVERSE_DEPENDENCY_BLOCKS
VERSION_MISMATCH
TRANSITION_NOT_ALLOWED
MIGRATION_CHECKSUM_MISMATCH
UPGRADE_FAILED
OPERATION_IN_PROGRESS
MODULE_DISABLED
RBAC_LEGACY_PROJECTION_UNSUPPORTED
```

خطا باید fail-closed باشد؛ پیام فنی می‌تواند redacted شود، اما code و operation id برای Audit باقی می‌ماند.

### ۴.۱۱ Event Contract

Lifecycle eventها در همان Transaction با state، operation، Audit و Outbox ثبت می‌شوند:

```text
module.installed
module.enabled
module.disabled
module.upgraded
module.uninstalled
module.lifecycle_failed
```

Payload پایدار:

```text
schema_version
operation_id
store_id
module_id
from_version/to_version
manifest_hash
actor_id
```

Business eventها الگوی `<module>.<aggregate>.<action>` دارند. listener/idempotent و at-least-once هستند؛ event ثبت‌شده پس از disable بی‌صدا drop نمی‌شود و یا پردازش می‌شود یا quarantine قابل Audit دارد.

---

## ۵. مدل RBAC

### ۵.۱ اصول

- Permission یک capability پایدار و namespace‌دار است؛ Role قالب grant و Assignment محدودهٔ مؤثر را تعیین می‌کند.
- `permission_scopes` allowable set، `role_permissions.scope` حداکثر grant و Assignment scope نهایی را مشخص می‌کند.
- مجوزها additive هستند؛ deny اختصاصی، precedence یا Manager bypass خودکار در MVP وجود ندارد.
- wildcard `*` مجاز نیست؛ Manager نیز Permission صریح دارد.
- Module Guard، Permission، Scope و Policy باید همگی موفق باشند.
- `own` شرط مالکیت است و بدون ownership resolver صریح هرگز allow نمی‌شود.
- Permission غیرفعال/منقضی، Assignment revoked/expired و Module غیرفعال، عملیات جدید را deny می‌کنند.
- تصمیم حساس در MVP cache نمی‌شود؛ revocation باید در request بعدی مؤثر باشد.

### ۵.۲ Scope

| Scope | معنا |
|---|---|
| `global` | همهٔ Storeهای tenant DB؛ فقط نقش سیستم/مدیر ارشد |
| `store` | Store جاری و همهٔ Branchهای آن |
| `branch` | Branch متصل به User Role assignment |
| `own` | منبع ایجادشده توسط کاربر یا Party/مالک تعریف‌شده در Service |

- Role Permission می‌تواند scope را محدودتر کند، نه فراتر از `permission_scopes` مجاز.
- Assignment می‌تواند grant را narrow کند؛ effective scope، اشتراک grant و assignment است.
- User می‌تواند چند Role فعال داشته باشد؛ نتیجه، union Permissionهای مؤثر است.
- Branch grant فقط Branch خود را می‌دهد و Store grant را revoke نمی‌کند.
- `own` نیازمند ownership resolver صریح در Service است.

| Grant | Assignment | Effective |
|---|---|---|
| global | global | global |
| global | store S | store S |
| global | branch B در S | branch B |
| store | store S | store S |
| store | branch B در S | branch B |
| branch | store S | branchهای S |
| branch | branch B | branch B |
| own | global/store/branch | own در محدودهٔ assignment |

### ۵.۳ جداول

#### `permissions`

- `id`, `module_id`, `namespace`, `permission_key`, `code`
- `label`, `description`
- `is_system`, `is_active`, `version`
- `introduced_in nullable`, `removed_in nullable`
- یکتای `code` و `(module_id, permission_key)`
- `code = namespace + '.' + permission_key`؛ Permission core نیز به Module `core` متصل است.

#### `permission_scopes`

- `permission_id`, `scope`
- کلید اصلی `(permission_id, scope)`
- هر Permission فعال حداقل یک scope مجاز دارد؛ این invariant در Service/Trigger و تست کنترل می‌شود.

#### `roles`

- `id`, `store_id nullable`, `store_scope_id`, `code`, `label`, `description`
- `is_system`, `is_active`, `version`
- `created_by`, `updated_by`
- یکتای `(store_scope_id, code)`؛ `store_scope_id = COALESCE(store_id, 0)`

#### `role_permissions`

- `role_id`, `permission_id`, `scope`
- `created_by nullable`
- یکتای `(role_id, permission_id)`
- FK مرکب `(permission_id, scope)` به `permission_scopes`

#### `user_roles`

- `id`, `user_id`, `role_id`
- `store_id nullable`, `branch_id nullable`
- `is_active`, `active_scope_key nullable`
- `valid_from`, `valid_to nullable`
- `assigned_by nullable`, `assigned_at`
- `revoked_at nullable`, `revoked_by nullable`, `revocation_reason nullable`
- `version`

قواعد:

- Role سراسری `store_id=NULL` فقط توسط سیستم ساخته می‌شود.
- User Role سراسری فقط با Role سراسری و مجوز صریح مجاز است.
- Assignment باید با Store/Branch کاربر و Role سازگار باشد؛ FK مرکب Branch/Store الزامی است.
- بازه‌های فعال یک User/Role/Scope نباید هم‌پوشانی داشته باشند.
- `active_scope_key` برای فقط یک assignment فعال در هر Scope استفاده می‌شود؛ مقدارهای `global`, `store:<id>` و `branch:<store>:<branch>` دارند.
- expiration/revocation در query اعمال می‌شود و به job پاک‌سازی تکیه نمی‌کند.

#### `authorization_commands`

- `actor_key`, `operation`, `idempotency_key`, `request_hash`
- `resource_type`, `resource_id nullable`
- `status`, `response_json`, `audit_log_id nullable`
- `expires_at`, `purged_at nullable`
- یکتای `(actor_key, operation, idempotency_key)`
- `response_json` فقط ID/status/metadata غیرحساس دارد؛ token، password و secret مجاز نیستند.
- `expires_at` حداقل از پنجرهٔ retry بیشتر است؛ purge فقط پس از retention و با Audit انجام می‌شود.

#### `rbac_backfill_runs` و `rbac_backfill_rows`

- run: `mapping_version`, `catalog_hash`, `source_high_water_mark`, `status`, counts، actor/system و زمان
- row: `user_id`, `source_role`, `source_branch_id`, `source_user_version`, `payload_hash`, `target_assignment_id`, `status`, `error`
- یکتای `(run_id, user_id)` و `(user_id, payload_hash)` برای rerun بی‌اثر

#### `rbac_capability_mappings`

- `legacy_capability`, `permission_id`, `scope`
- `mapping_version`, `catalog_hash`, `is_required`
- یکتای `(mapping_version, legacy_capability, permission_id)`
- این جدول منبع parity پنج نقش × ۲۶ capability است و بدون آن backfill اجرا نمی‌شود.

### ۵.۴ نقش‌های فعلی و backfill

پنج نقش فعلی و تمام ۲۶ capability `UserRole` باید به Role/Permission نگاشت شوند.

| Role | دسترسی پایه |
|---|---|
| `manager` | همهٔ capabilityهای سیستم و core |
| `accountant` | عملیاتی/مالی/view، بستن دوره و تعویض شعبه؛ بدون مدیریت کاربر/تنظیمات/reopen/Audit |
| `cashier` | `sales.manage`؛ دسترسی POS فعلی از همین capability مشتق می‌شود |
| `warehouse` | `inventory.reports.view`, `inventory.counts.manage`, `inventory.transfers.manage`؛ بدون Opening Inventory |
| `viewer` | هیچ capabilityی |

#### نگاشت کامل ۲۶ capability

این جدول مرجع parity است؛ نام Permissionها قابل تغییر است، اما نگاشت نسخه‌دار و نتیجهٔ دسترسی باید بدون گسترش اختیار باقی بماند.

| # | Capability فعلی | Permission جدید | Scope پیشنهادی |
|---:|---|---|---|
| ۱ | `canApproveJournalEntries` | `core.accounting.journal.post`, `core.accounting.journal.reverse` | branch/store/global |
| ۲ | `canViewFinancialReports` | `core.reporting.financial.view`, `core.reporting.financial.export` | branch/store/global |
| ۳ | `canManageParties` | `core.parties.profile.view/create/update` | store/global |
| ۴ | `canManageProducts` | `core.catalog.product.view/create/update`, `core.catalog.category.manage`, `core.catalog.tracking.manage`, `core.inventory.opening.create` | product/category: store/global؛ tracking/opening: branch/store/global |
| ۵ | `canViewInventoryReports` | `core.inventory.report.view`, `core.inventory.alert.acknowledge` | branch/store/global |
| ۶ | `canViewInventoryCosts` | `core.inventory.cost.view` | branch/store/global |
| ۷ | `canManageStockCounts` | `core.inventory.count.view/create`, `update_own/delete_own`, `update_any/delete_any` | view/create: branch/store/global؛ own: own؛ any: branch/store/global |
| ۸ | `canPostStockCounts` | `core.inventory.count.post` + `core.accounting.journal.post` | branch/store/global |
| ۹ | `canTransferInventory` | `core.inventory.transfer.create` | branch/store/global |
| ۱۰ | `canManageSales` | `core.sales.invoice.view/create/update/delete`, `core.sales.lookup.use`, `core.sales.print.queue`, `pos.session.open/close`, `pos.sale.checkout` | branch/store/global |
| ۱۱ | `canConfirmSales` | `core.sales.invoice.confirm`, `core.sales.return.create/update/confirm/delete` + `core.accounting.journal.post` | branch/store/global |
| ۱۲ | `canManageReceipts` | `core.treasury.receipt.view/create` + `core.accounting.journal.post` | branch/store/global |
| ۱۳ | `canManagePurchases` | `core.purchasing.invoice.view/create/update/delete/confirm`, `core.purchasing.return.create/update/confirm/delete` + `core.accounting.journal.post` | branch/store/global |
| ۱۴ | `canManagePayments` | `core.treasury.payment.view/create` + `core.accounting.journal.post` | branch/store/global |
| ۱۵ | `canManageChecks` | `core.treasury.check.view/create/update/cancel/settle/bounce`, `pos.check.resolve` | branch/store/global |
| ۱۶ | `canManageTreasury` | `core.treasury.account.view/create/update/status` | branch/store/global |
| ۱۷ | `canManageUsers` | `core.identity.user.view/create/update/deactivate` | store/global |
| ۱۸ | `canManageFiscalYears` | `core.accounting.fiscal_year.create/current` | store/global |
| ۱۹ | `canManageStoreSettings` | `core.accounting.account.manage`, `core.printing.settings.manage`, `core.printing.station.manage` | account: store/global؛ printing: branch/store/global |
| ۲۰ | `canManageBranches` | `core.organization.branch.manage` | store/global |
| ۲۱ | `canSwitchBranches` | `core.organization.branch.switch` | store/global |
| ۲۲ | `canCloseAccountingPeriods` | `core.accounting.period.close` | store/global |
| ۲۳ | `canReopenAccountingPeriods` | `core.accounting.period.reopen` | store/global |
| ۲۴ | `canCloseFiscalYears` | `core.accounting.fiscal_year.close` | store/global |
| ۲۵ | `canReopenFiscalYears` | `core.accounting.fiscal_year.reopen` | store/global |
| ۲۶ | `canViewAuditLogs` | `core.audit.logs.view/export` | store/global؛ رکورد `store_id=NULL` فقط global |

Permissionهای پایه خارج از ۲۶ capability:

- `core.platform.dashboard.view`
- `core.identity.profile.self.manage`
- `core.identity.security.self.manage`
- `core.audit.activity.self.view`
- `core.authorization.role.manage`
- `core.authorization.assignment.manage`
- `core.modules.lifecycle.manage`

قواعد نگاشت:

- این جدول باید در `rbac_capability_mappings` با `mapping_version` و `catalog_hash` ثبت شود.
- هر Permission باید `permission_scopes` سازگار داشته باشد.
- `canManageStockCounts` به `update_any/delete_any` و `update_own/delete_own` تفکیک می‌شود؛ Roleهای فعلی نباید `any` را خودکار بگیرند.
- `canConfirmSales` و `canManagePurchases` علاوه بر Permission دامنه، `core.accounting.journal.post` را لازم دارند.
- `pos.sale.post_own` فقط به Cashier و از مسیر مالکیت session/invoice معتبر است؛ Manual Journal را باز نمی‌کند.

Permissionهای view و action باید جدا باشند؛ например `accounting.fiscal-years.view` برای accountant، اما close/reopen سال فقط manager. اشتباه فعلی منوی Opening Inventory برای warehouse نیز با seed درست اصلاح می‌شود، نه با حفظ خطای UI.

قواعد backfill:

1. هر enum role به یک Role با کد یکسان نگاشت می‌شود.
2. هر capability به یک یا چند Permission با نگاشت versionدار تبدیل می‌شود.
3. `users.role` و `users.branch_id` تا پایان Switch حفظ می‌شوند.
4. backfill سادهٔ «همهٔ Managerها global، همهٔ Accountantها store» مجاز نیست؛ scope فعلی ناهمگن است و می‌تواند اختیار را گسترش دهد.
5. grantها در سه bundle محافظه‌کارانه گروه‌بندی می‌شوند:
   - Branch bundle روی Branch معتبر کاربر یا Branch پیش‌فرض فعال.
   - MAIN store bundle برای عملیات Store-wide مانند دوره/تنظیمات.
   - Tenant admin bundle فقط برای Manager و فقط User/Audit management.
6. کاربر با Branch نامعتبر/ناموجود quarantine می‌شود؛ auto-enable یا حدس scope ممنوع است.
7. Role Permissionها دقیقاً union capabilityهای قبلی هستند؛ هیچ اختیار تازه‌ای اضافه نمی‌شود.
8. Permissionهای جدید Module بدون grant صریح، به Roleهای موجود اضافه نمی‌شوند.
9. parity برای ۵ نقش × ۲۶ capability، routeهای baseline و scopeهای global/store/branch/own اجرا می‌شود.
10. حداقل یک Manager فعال با coverage کافی برای هر Store الزامی است؛ last-manager با lock و Transaction کنترل می‌شود.
11. bundleهای compatibility می‌توانند Role سیستم موقت باشند و پس از parity/تأیید، در Roleهای نهایی ادغام شوند.
12. invariant «آخرین مدیر» باید expiration و revocation را هم ببیند: User فعال، Role فعال، Assignment فعال، `valid_from <= now <= valid_to`، `revoked_at=null`، Scope معتبر و Permission مدیریت مؤثر. انقضای خودکار یا تغییر Scope نباید آخرین Manager مؤثر هر Store را حذف کند.
13. expiration هم در query و هم در job دوره‌ای اعمال می‌شود؛ job تنها مرجع نیست. تغییر `valid_to`، revoke، deactivate کاربر و تغییر scope نیز در همان Transaction با lock کنترل می‌شود.

### ۵.۵ الگوی Authorization

```text
ResolveTenant
  -> EnsureUserIsActive + auth/verified
  -> Module Guard
  -> Permission Gate
  -> Scope resolver
  -> Policy/domain rules
  -> Service authorization پیش از mutation
  -> Transaction + idempotency + Audit
```

`AccessTarget` باید server-side از Resource ساخته شود:

```text
store_id
branch_id nullable
owner_user_id nullable
module_code
operation_type
```

ID خام request مرجع authorization نیست؛ route-bound resource از Model.resolve می‌شود.

اجرا در همهٔ لایه‌ها:

- Route middleware برای deny زودهنگام و metadata امنیتی.
- Gate ability با نام کامل Permission code.
- Policy برای مالکیت، نوع Resource، status و قواعد دامنه.
- هر public Service command حتی بدون HTTP، ActorContext صریح می‌گیرد و پیش از side effect authorize می‌کند.
- برای عملیات حساس، authorization پس از lock و پیش از mutation دوباره بررسی می‌شود.
- list/report/export scope در SQL اعمال می‌شود؛ detail خارج از scope `404` و mutation خارج از scope `403` می‌دهد.
- `active_branch_id` در session فقط UI preference است و منبع اختیار نیست.
- UI و Menu فقط نمایش‌دهنده‌اند.

عملیات ترکیبی:

| عملیات | Permissionهای لازم |
|---|---|
| Sales confirm | `core.sales.invoice.confirm` + `core.accounting.journal.post` |
| Purchase confirm | `core.purchasing.invoice.confirm` + `core.accounting.journal.post` |
| Stock Count post | `core.inventory.count.post` + `core.accounting.journal.post` |
| Receipt/Payment | Permission treasury مربوط + `core.accounting.journal.post` |
| POS Cashier | `pos.sale.checkout` + `pos.sale.post_own`؛ بدون `core.accounting.journal.post` |

شکاف‌های فعلی که C11 باید ببندد:

- Viewer می‌تواند Stock Count بسازد یا Inventory Transfer را مستقیم از Service اجرا کند.
- Accountant می‌تواند User/Branch/Module lifecycle را مستقیم از Service تغییر دهد.
- Refund و POS check resolve در Service scope Store/Branch ندارند.
- Opening Inventory از Branch پیش‌فرض استفاده می‌کند، نه BranchContext کاربر.
- Permission دامنه‌ای در بسیاری از Serviceها فقط با `canApproveJournalEntries` جایگزین شده است.

### ۵.۶ Contribution ماژول

- Permission در Catalog sync با `module_id`, `namespace`, `permission_key`, `code`, scopeها و نسخه ساخته می‌شود.
- Permission core متعلق به Module `core` است و هیچ Moduleی نمی‌تواند آن را override کند.
- `code/module_id/namespace/permission_key` پس از اولین استفاده immutable است؛ حذف فیزیکی Permission مرجع‌دار ممنوع است.
- Install/Enable Permission را materialize می‌کند، اما Role grant نمی‌دهد.
- Disable، Permission و Role grant را حذف نمی‌کند؛ Module Guard دسترسی جدید را می‌بندد.
- Retire، Permission را برای عملیات جدید غیرفعال می‌کند، اما تاریخچه باقی می‌ماند.
- Actor نمی‌تواند Role/Permission گسترده‌تر از effective scope خودش را assign کند.
- Store manager نمی‌تواند global role/permission اعطا کند؛ آخرین Manager مؤثر هر Store قابل حذف نیست.
- تغییر Permission/Role/Grant با Audit، version و cache invalidation ثبت می‌شود.
- Authorization commandها request-hash controlled هستند؛ replay همان پاسخ و بدون Audit دوم را برمی‌گرداند.

### ۵.۷ Audit، Idempotency و Cache

رویدادهای اجباری Audit:

```text
role_created / role_updated
role_permission_granted / role_permission_revoked
user_role_assigned / user_role_revoked / user_role_expired
permission_synced / permission_deactivated
module_permission_synced
authorization_denied
rbac_backfill_started / completed / failed
```

هر event شامل actor صریح و snapshot، target، Store/Branch/global scope، old/new، reason، correlation/request ID و timestamp واقعی است. Actor از ActorContext می‌آید، نه فقط `Auth::user()`؛ رمز، token و secret در Audit ذخیره نمی‌شود.

- RBAC mutation اگر Audit نوشته نشود rollback/fail می‌شود.
- deny همیشه deny می‌ماند؛ failure در ثبت deny به allow تبدیل نمی‌شود.
- تصمیم حساس cache نمی‌شود؛ cache فقط effective permission view/menu/dashboard با کلید tenant/user/authorization و module/menu version است.
- grant/revoke/role change باید در request بعدی مؤثر باشد و به TTL/logout وابسته نباشد.
- cache فعلی Dashboard که فقط `user.role` دارد باید حذف شود.

---

## ۶. Menu پویا

### ۶.۱ جداول

#### `menu_items`

- `id`, `store_id`
- `module_id nullable`
- `code`, `label`
- `type`: `group | item | separator`
- `icon_key nullable`, `tone nullable`, `badge_icon_key nullable`
- `route_name nullable`؛ `uri` در MVP غیرفعال است
- `is_active`
- `permission_logic`: `any | all`
- `visibility_conditions_json nullable`
- `source_version`, `version`
- یکتای `(store_id, code)`

#### `menu_item_placements`

- `id`, `menu_item_id`
- `surface`: `sidebar | topbar | quick_actions | settings`
- `parent_menu_item_id nullable`, `parent_scope_key = COALESCE(parent_menu_item_id, 0)`
- `sort_order`
- `is_active`
- یکتای `(menu_item_id, surface)` و `(surface, parent_scope_key, sort_order)`

#### `menu_item_permissions`

- `menu_item_id`, `permission_id`
- یکتای `(menu_item_id, permission_id)`؛ منطق any/all روی `menu_items` است

#### `menu_item_overrides`

- `menu_item_id`, `placement_id nullable`
- `placement_scope_key = COALESCE(placement_id, 0)`
- `label`, `icon_key`, `tone`, `badge_icon_key`, `sort_order`, `is_active`
- `updated_by`, `version`
- یکتای `(menu_item_id, placement_scope_key)`

Overrideها customization Tenant را از upgrade ماژول جدا نگه می‌دارند. Placement جدا اجازه می‌دهد یک Item در sidebar و topbar Parent/ترتیب متفاوت داشته باشد. override مخصوص Placement بر override سراسری اولویت دارد؛ هر سطح حداکثر یک override دارد.

#### `store_navigation_state`

- `store_id` PK
- `menu_version`, `permission_version`, `module_state_version`
- `updated_at`

هر mutation در Role/Permission/Module/Menu، نسخهٔ مربوط را در همان Transaction افزایش می‌دهد؛ Cache key از همین جدول ساخته می‌شود.

### ۶.۲ قواعد ساختار

- `group` و `separator` route/uri ندارند؛ `item` دقیقاً یک target معتبر دارد.
- external link در MVP غیرفعال است؛ `uri` خام، `javascript:`, HTML و مسیر قابل تنظیم توسط tenant مجاز نیست.
- icon و badge_icon فقط از allowlist انتخاب می‌شوند و server هیچ className/SVG خام ارسال نمی‌کند.
- `tone` فقط از enum `primary | success | warning | info | neutral | violet` پذیرفته می‌شود.
- Parent placement باید همان Store و در صورت cross-module، dependency فعال داشته باشد.
- چرخهٔ Parent، orphan و عمق بیش از دو سطح مجاز نیست.
- `sort_order` عدد صحیح غیرمنفی است؛ tie-break نهایی `code ASC` است.
- visibility condition فقط `feature_flag`, `setting_equals`, `branch_mode` و `profile` را می‌پذیرد.
- Module ownership از Catalog/Module Guard می‌آید، نه JSON condition دلخواه.
- separator فقط بین دو عضو visible حفظ می‌شود؛ leading/trailing/consecutive separator حذف می‌شود.
- اگر visibility خودِ group fail شود، کل subtree حذف می‌شود و child به root منتقل نمی‌شود.

### ۶.۳ الگوی ساخت Menu

1. Authentication و کاربر فعال بررسی می‌شود.
2. Store، Branch و کاربر مؤثر مشخص می‌شود.
3. Permissionهای مؤثر و Module state یک‌بار resolve می‌شوند.
4. Menu Item و Placementهای core/Module فعال بارگذاری می‌شوند.
5. Overrideهای Tenant اعمال می‌شوند.
6. Permission و visibility conditions به‌صورت recursive ارزیابی می‌شوند.
7. route/URL فقط از Menu Target Allowlist resolve می‌شود.
8. group خالی، separator یتیم و subtree ماژول غیرفعال حذف می‌شوند.
9. response فقط آیتم‌های visible را برای هر surface برمی‌گرداند.

surfaceهای MVP:

```text
sidebar
topbar
quick_actions
settings
```

منوی حساب/هویت در مرحلهٔ اول chrome امنیتی باقی می‌ماند و Moduleها اجازهٔ contribution به آن ندارند.

### ۶.۴ Route و Icon Allowlist

فایل مرکزی طراحی‌شده: `config/navigation.php`.

Menu target فقط routeهای `GET/HEAD`، بدون required parameter و غیرعملیاتی است:

```text
dashboard
parties.index
products.index
product-categories.index
inventory.cardex
stock-counts.index
inventory-openings.index
inventory-transfers.index
purchases.index
sales.index
receipts.index
receipts.create
payments.index
payments.create
checks.index
treasury-accounts.index
accounts.index
journals.index
fiscal-years.index
reports.index
reports.operations
reports.analytics
print-settings.edit
users.index
audit-logs.index
profile.edit
security.edit
appearance.edit
my-activity.index
pos.index
```

routeهای checkout/export/download/lookup/logout/setup و Print Agent API در Menu Target Allowlist نیستند.

قرارداد contribution ماژول:

- `config/navigation.php` allowlist پایه و مرز امنیتی Core است و tenant نمی‌تواند آن را تغییر دهد.
- `NavigationRegistry` در deployment، routeهای اعلام‌شده در manifest ماژول تأییدشده را با route registry واقعی تطبیق می‌دهد: GET/HEAD، بدون required parameter، مالکیت route با همان module، و permission معتبر.
- route contribution فقط از manifest دارای hash/allowlist می‌آید؛ route دلخواه یا URI خام از DB/tenant پذیرفته نمی‌شود.
- icon key فقط از map typed Core انتخاب می‌شود؛ افزودن icon جدید نیازمند release Core/allowlist است، نه manifest دلخواه.
- menu item ماژول فقط به route خودش یا dependency فعال مجاز اشاره می‌کند.

`icon_key` فقط به map ثابت و typed frontend نگاشت می‌شود؛ map اولیه شامل `layout-grid`, `users-round`, `package-search`, `shopping-bag`, `shopping-cart`, `landmark`, `book-open`, `bar-chart-3`, `user-cog`, `briefcase-business`, `monitor`, `wallet`, `arrow-down`, `arrow-up`, `user-plus`, `package-plus`, `file-text`, `user-round`, `shield-check`, `palette`, `history`, `user-round-pen`, `sliders-horizontal` و `activity` است.

### ۶.۵ API و Inertia

```text
GET /navigation/menu
```

این endpoint باید در `routes/web.php` با `auth + verified` و session/cookie ثبت شود. مسیر اصلی، shared prop در Inertia است و endpoint همان resolver/presenter را استفاده می‌کند. `/api/menu` فقط پس از تعریف API auth مستقل مجاز است؛ در MVP استفاده نمی‌شود.

```json
{
  "data": {
    "surfaces": {
      "sidebar": [
        {
          "code": "core.sales",
          "label": "فروش",
          "type": "group",
          "icon_key": "shopping-cart",
          "children": [
            {
              "code": "core.sales.invoices",
              "label": "فاکتورها",
              "type": "item",
              "icon_key": "file-text",
              "url": "/sales/invoices"
            }
          ]
        }
      ],
      "topbar": [],
      "quick_actions": [
        {
          "code": "pos.workspace",
          "label": "صندوق فروش",
          "type": "item",
          "icon_key": "monitor",
          "url": "/pos",
          "tone": "primary"
        }
      ],
      "settings": []
    }
  },
  "meta": {
    "schema_version": 1,
    "menu_version": 12,
    "permission_version": 7,
    "module_state_version": 4,
    "context": {"store_id": 1, "branch_id": 1, "locale": "fa"}
  }
}
```

response نباید شامل role، permission، grant، آیتم hidden، provider class، manifest، DB ID یا settings داخلی باشد. `Cache-Control: private, no-store` است.

### ۶.۶ Cache و invalidation

- Cache key شامل Store، Branch، کاربر، `store_navigation_state.permission_version`, `module_state_version`, `menu_version` و locale است؛ فقط role کافی نیست.
- تغییر Role/Permission/Module/Menu باید cache را invalidate کند.
- پاسخ منو هرگز مجوز endpoint را جایگزین نمی‌کند.
- Module disabled، همهٔ Itemهای آن را پنهان می‌کند حتی اگر Role grant باقی مانده باشد.
- guest پاسخ `null` دارد؛ unverified/inactive با `401/403` کنترل می‌شود و خطای config منو با `503 NAVIGATION_CONFIGURATION_ERROR` مشخص است.

---

## ۷. مهاجرت و Backfill

### ۷.۱ منبع حقیقت

| دامنه | پیش از Switch | پس از Switch |
|---|---|---|
| Catalog/نسخه کد | deployment allowlist + manifest | همان |
| وضعیت Module فروشگاه | `store_modules` | `store_modules` |
| Permission/Role | `UserRole` + capability | DB RBAC |
| Menu | arrayهای TypeScript | DB Menu |
| گزارش مجوز | capability adapter | Permission مؤثر DB |

پیش از high-water mark، legacy منبع حقیقت است؛ پس از آن DB RBAC/Menu منبع حقیقت و adapter فقط compatibility است.

### ۷.۲ مراحل

1. **Preflight:** backup، golden matrix پنج نقش × ۲۶ capability، routeهای baseline، scopeهای MAIN/Branch، منوها، Moduleهای فعال و تداخل کد.
2. **Catalog Sync:** ساخت `modules/module_versions/module_dependencies/module_schema_migrations/module_schema_upgrade_runs` از manifest و allowlist؛ dry-run.
3. **Expand Lifecycle/RBAC/Menu:** جداول operation/event، Permission/Role/UserRole و Menu/Placement/Override.
4. **Seed:** ابتدا Module/Version پایهٔ `core`، سپس پنج نقش، جدول کامل capability mappings، Permissionهای baseline self/dashboard و منوهای core با placementهای sidebar/topbar/quick_actions/settings.
5. **Backfill کاربران:** `users.role` و branch با bundleهای محافظه‌کارانه Branch/MAIN/Tenant admin؛ بدون گسترش scope.
6. **Backfill Module:** رکوردهای `store_modules.module='pos'` به Module/Version نگاشت؛ رکورد unknown quarantine.
7. **Dual-write:** `module+module_id` و `enabled+status`، User+UserRole+`users.role`، Menu DB+adapter در همان Transaction.
8. **Parity:** ۱۳۰ تصمیم capability، routeهای named، global/store/branch/own، Module disable، historical read و هر چهار Menu surface.
9. **Switch:** Module Guard، Route/Policy/Service/UI و Menu resolver از DB استفاده کنند.
10. **Contract:** حذف `store_modules.module/enabled`، `users.role`، capability hard-code و arrayهای منو فقط پس از parity و backup.

قرارداد Dual-write RBAC تا Switch:

- multi-role، Role سفارشی، Assignment چندگانه و global role برای کاربران legacy با feature flag خاموش می‌مانند.
- `users.role` فقط وقتی projection قطعی دارد که دقیقاً یک Role فعال سازگار با enum و Scope قابل نمایش وجود داشته باشد.
- هر تغییر غیرقابل‌نمایش با `RBAC_LEGACY_PROJECTION_UNSUPPORTED` رد می‌شود؛ حدس‌زدن نقش یا گسترش دسترسی ممنوع است.
- پس از Switch، `users.role` فقط read-only/deprecated است و دیگر منبع حقیقت نیست.
- تغییر Permission/Role که در legacy قابل نمایش نیست، تا بعد از Switch queue یا reject می‌شود.

### ۷.۳ قواعد Backfill

- هیچ مجوز یا scope‌ای در مهاجرت گسترش نمی‌یابد؛ نقش/منوی قدیمی با کد پایدار نگاشت می‌شود.
- Module فعال فعلی به `enabled` و نسخهٔ نصب‌شده نگاشت می‌شود؛ کد/نسخهٔ نامشخص quarantine.
- کاربر با Branch نامعتبر یا بدون Branch معتبر/default فعال quarantine می‌شود.
- دادهٔ بدون نگاشت unambiguous به quarantine می‌رود؛ auto-enable یا حدس scope ممنوع است.
- backfill هیچ JE، تاریخ، actor یا Audit جعلی نمی‌سازد.
- فرمان backfill idempotent، batchدار و دارای run/row provenance است.

---

## ۸. امنیت و Invariantها

- Catalog/Provider فقط deployment-controlled و allowlisted است.
- Manifest hash، JSON schema و version constraint اجباری‌اند.
- Tenant نمی‌تواند PHP، route، icon یا permission code دلخواه تزریق کند.
- Permission code تکراری، Role grant خارج از allowed scope و User Role با Store/Branch نامتناسب رد می‌شود.
- Module نمی‌تواند Permission core را override یا Role را بدون grant صریح تغییر دهد.
- Disable/Retire داده و سند مالی را حذف نمی‌کند.
- Enable بدون dependency/settings/health موفق انجام نمی‌شود.
- Upgrade بدون backup/checkpoint/parity انجام نمی‌شود.
- Menu مخفی، دسترسی endpoint را مسدود نمی‌کند؛ Route/Policy/Service اجباری‌اند.
- هسته بدون Module اختیاری اجرا می‌شود.
- تغییر Module/Role/Permission/Menu با Audit ثبت می‌شود.
- عملیات lifecycle و backfill idempotent و request-hash کنترل‌شده هستند.

---

## ۹. طرح تست و Parity

| ID | معیار |
|---|---|
| MOD-01 | manifest معتبر، hash پایدار و کلید ناشناخته رد می‌شود |
| MOD-02 | Provider خارج از allowlist و dependency cycle رد می‌شود |
| MOD-03 | install/enable/disable/upgrade/retire idempotent و Auditدار هستند |
| MOD-04 | disable سند تاریخی را حذف یا از گزارش خارج نمی‌کند |
| MOD-05 | upgrade ناموفق، Module را Enabled نمی‌کند و checkpoint/rollback دارد |
| MOD-06 | هسته بدون Module اختیاری اجرا و تست می‌شود |
| MOD-07 | قفل schema upgrade در tenant DB است و دو Store نمی‌توانند هم‌زمان migration را اجرا کنند |
| MOD-08 | Disable فقط new_write را می‌بندد؛ historical_read/correction با permission مستقل کار می‌کنند |
| RBAC-01 | golden matrix پنج نقش × ۲۶ capability و routeهای baseline parity دارند |
| RBAC-02 | Permission ماژول بدون grant صریح به Role اضافه نمی‌شود |
| RBAC-03 | Route/Policy/Service/SQL-scope همگی Permission و Module Guard را enforce می‌کنند |
| RBAC-04 | scopeهای global/store/branch/own، expired/revoked و last-manager درست اعمال می‌شوند |
| RBAC-05 | Viewer/Cashier مستقیم از Service عملیات غیرمجاز را انجام نمی‌دهند؛ Accountant User/Branch/Module را تغییر نمی‌دهد |
| RBAC-06 | POS Cashier فقط `pos.sale.post_own` را دارد و Manual Journal/post کاربر دیگر را deny می‌کند |
| RBAC-07 | grant/revoke/replay با Actor صریح Audit و بدون mutation/Audit دوم ثبت می‌شود |
| RBAC-08 | انقضا/revoke/deactivate/تغییر scope نمی‌تواند آخرین Manager مؤثر هر Store را حذف کند |
| MENU-01 | منو فقط Module فعال و Permission مؤثر را نشان می‌دهد |
| MENU-02 | group بدون child visible و separator یتیم/ابتدای/پایان/متوالی حذف می‌شود |
| MENU-03 | route/icon/condition نامعتبر و depth/cycle/orphan رد می‌شوند |
| MENU-04 | placementهای sidebar/topbar/quick_actions/settings و override Tenant پس از upgrade حفظ می‌شوند |
| MENU-05 | hidden menu به‌تنهایی endpoint را مسدود نمی‌کند؛ تست دسترسی مستقیم لازم است |
| MENU-06 | warehouse منوی Opening Inventory را نمی‌بیند و POS disable همهٔ surfaceها را پنهان می‌کند |
| MENU-07 | tone/badge/override uniqueness و نسخه‌های `store_navigation_state` معتبرند |
| SEC-01 | tenant نمی‌تواند Provider/PHP/ZIP/route دلخواه تزریق کند |
| DB-01 | نتایج منطقی SQLite و MariaDB/MySQL یکسان است |

Gate انتشار: هیچ گسترش اختیار، هیچ ماژول نیمه‌فعال، هیچ منوی نامعتبر و هیچ اختلاف parity مجاز نیست.

---

## ۱۰. معیار پذیرش P0-04

- [x] قرارداد Manifest، Catalog، Provider و Dependency تعریف شد.
- [x] state machine و قواعد Install/Enable/Disable/Upgrade/Retire مشخص شد.
- [x] migration checkpoint، rollback و lifecycle Audit طراحی شد.
- [x] مدل فیزیکی Permission/Role/UserRole و scopeها تعریف شد.
- [x] نگاشت کامل ۲۶ capability به Permission و Scope تعریف شد.
- [x] backfill پنج نقش و ۲۶ capability بدون گسترش اختیار طراحی شد.
- [x] قفل schema upgrade در tenant DB و activation در Store تفکیک شد.
- [x] عملیات new_write/historical_read/historical_correction تفکیک شدند.
- [x] Dual-write RBAC تا Switch برای حالت‌های غیرقابل projection freeze شد.
- [x] Route/Policy/Service/SQL-scope authorization و Audit/Idempotency تفکیک شدند.
- [x] مدل فیزیکی Menu، Placement/surface، Permission visibility، Override و Cache طراحی شد.
- [x] الگوی response چندsurfaceی و حذف group/separator نامعتبر مشخص شد.
- [x] امنیت Catalog/Provider و ممنوعیت آپلود کد توسط tenant تثبیت شد.
- [x] وابستگی‌های فعلی Core به POS و شرط جداسازی فیزیکی C10 ثبت شد.
- [x] برنامهٔ backfill، parity و تست بدون تغییر کد/schema مستند شد.

---

## ۱۱. شواهد کد

- Catalog و Manifest: `config/modules.php`, `app/Modules/ModuleManifest.php`, `app/Modules/ModuleRegistry.php`
- Module Manager و Lifecycle: `app/Modules/ModuleManager.php`, `app/Modules/ModuleLifecycleService.php`
- Store Module: `app/Models/StoreModule.php`, `database/migrations/2026_11_25_000009_create_store_modules.php`
- Bootstrap و Provider: `bootstrap/providers.php`, `app/Providers/AppServiceProvider.php`
- Role و User: `app/Enums/UserRole.php`, `app/Models/User.php`
- Route و middleware: `routes/web.php`, `bootstrap/app.php`, `app/Http/Middleware/`
- Scope: `app/Services/Branches/BranchContextService.php`
- Service authorization: `app/Services/Accounting/PostingService.php`, `app/Services/Pos/PosSessionService.php`, `app/Services/Pos/PosCheckoutService.php`, `app/Services/Inventory/StockCountService.php`
- Audit: `app/Services/Audit/AuditLogService.php`, `app/Observers/AuditObserver.php`, `config/audit.php`
- Menu frontend: `resources/js/composables/useMainNavigation.ts`, `resources/js/composables/useQuickActions.ts`, `resources/js/types/navigation.ts`
- Inertia shared props: `app/Http/Middleware/HandleInertiaRequests.php`
- POS و Core isolation: `app/Services/Sales/CustomerReceiptService.php`, `app/Services/Users/UserManagementService.php`, `app/Services/Reporting/PersonalActivityReportService.php`
- ERD هدف: `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`
- معماری چندصنفی: `.codex/platform-and-multi-industry-architecture.md`
