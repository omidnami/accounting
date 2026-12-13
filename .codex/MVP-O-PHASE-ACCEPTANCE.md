# پذیرش فاز O — استقرار، Backup و پذیرش

تاریخ: ۲۰۲۶-۱۲-۱۳
کامیت کد: `ad39ea0`
وضعیت کلی: `O01` تا `O05` انجام شده‌اند. O02 روی دادهٔ آزمایشی با Backup، Audit و Preflight تکمیل شد؛ اجرای همین Gate روی دادهٔ واقعی production همچنان نیازمند تأیید مالک محصول است.

---

## وضعیت تسک‌ها

| ID | تسک | وضعیت | شواهد |
|---|---|---|---|
| O01 | مدیریت Backup از پنل | ✅ | صفحهٔ `settings/backups`، جدول `backup_runs`، وضعیت/تاریخچه/هشدار، اجرای دستی، Restore فقط CLI، ۵ تست |
| O02 | مهاجرت و افتتاح داده‌ها | ✅ | Preflight سطح‌سند، صفحهٔ Cutover Readiness، خروجی JSON، Backfill امن Party Snapshot، بستن POS، اصلاح AR/AP و اجرای موفق Gate روی دادهٔ آزمایشی |
| O03 | تطبیق مالی و عملیاتی | ✅ | سرویس/صفحه/فرمان `accounting:reconcile` با ۱۲ بررسی GL، انبار، لایه، کالای در راه، AR/AP، VAT، خزانه، بانک، POS |
| O04 | پذیرش Chrome و Firefox | ✅ | Playwright روی Chrome و Firefox؛ ۱۶ route اصلی؛ ۲ تست سبز |
| O05 | drill استقرار و rollback | ✅ | `scripts/deployment-drill.sh` سبز: migrate/seed/preflight/backup/restore/rollback/forward |

---

## O01 — Backup

- جدول `backup_runs`: وضعیت `running/succeeded/failed`، trigger، actor، فایل، حجم، checksum، شروع/پایان، خطا.
- `BackupService::create` برای هر تلاش موفق/ناموفق رکورد ثبت می‌کند؛ اسکریپت زمان‌بندی و پنل هر دو از همین مسیر استفاده می‌کنند.
- پنل Manager:
  - آخرین Backup موفق، زمان‌بندی روزانه، retention، هشدار stale بیش از ۲۶ ساعت.
  - تاریخچهٔ صفحه‌بندی‌شده با وضعیت، مدت، اجراکننده، فایل، حجم و خطا.
  - اجرای دستی با throttle.
  - Restore عمداً از پنل حذف شده و فقط با `php artisan backup:restore ...` انجام می‌شود.
- تست‌ها: `tests/Feature/Backup/BackupPanelTest.php` و توسعهٔ `BackupRestoreTest.php`.

---

## O02 — مهاجرت و افتتاح داده‌ها

### ابزارهای ساخته‌شده

- `php artisan accounting:migration:preflight --store=MAIN --as-of=YYYY-MM-DD [--json]`
- `php artisan accounting:repair:party-snapshots [--dry-run|--apply]`
- صفحهٔ Manager: `settings/cutover-readiness`
- خروجی JSON قابل دانلود: `settings/cutover-readiness/export`
- `MigrationPreflightService`: خروجی سطح‌سند و سطح‌Issue، نه فقط شمارش کلی.

هر Issue شامل این فیلدهاست:

```text
code, severity, category, entity_type, entity_id,
reference, message, amount, resolution, details
```

نمونه‌ها:

- شیفت POS: `entity_type=pos_session`, `entity_id`, شعبه، کاربر، انبار، زمان بازشدن، اقدام پیشنهادی.
- Party Snapshot: نوع سند، `entity_id`، شمارهٔ سند، طرف‌حساب فعلی، دستور Backfill.
- حرکت انبار: `entity_type=inventory_movement`، کالا، انبار، تاریخ، مقدار، اقدام.
- اختلاف Parity: کد بررسی، مقدار، انتظار، اختلاف و جزئیات شعبه/انبار.

### اصلاح دادهٔ آزمایشی با مسیرهای کنترل‌شده

1. **Backup اولیه** با `backup:run` گرفته شد.
2. **شیفت POS شمارهٔ 7** با `PosSessionService::close` بسته شد:
   - expected = counted = ۲٬۰۰۰٬۰۰۰
   - difference = ۰
   - Audit ثبت شد.
3. **۵ Party Snapshot ناقص** با `accounting:repair:party-snapshots --apply` پر شد:
   - `PI-1405-000001`
   - `RC-1405-000001` تا `RC-1405-000003`
   - `PY-1405-000001`
   - Snapshot با `legacy_current=true` و Audit جداگانه ثبت شد؛ تاریخ/هویت جعلی ساخته نشد.
4. **پرداخت‌های آزمایشی ۲ و ۳** که به فاکتور برگشت‌خورده تخصیص یافته بودند با `TreasuryReversalService` ابطال شدند.
   - در همین بررسی یک **باگ واقعی MySQL** پیدا شد: ستون `payments.status` مقدار `reversed` را نمی‌پذیرفت و فقط در SQLite تست‌ها دیده نمی‌شد.
   - Migration additive برای افزودن `reversed` به `receipts.status` و `payments.status` اضافه شد.
5. **بستانکاری ۹٬۳۵۰٬۰۰۰ ریالی مشتری** ناشی از فروش برگشت‌خوردهٔ تسویه‌شده با `PartyAdjustmentService` به «پیش‌دریافت مشتریان» منتقل شد.
   - برای این مسیر، حساب‌های GL دارای Party Dimension هم با ثبت `party_id` روی خط مجاز شدند.
   - سند تعدیل با شماره `ADJ-1405-000001` و Audit ثبت شد.

### نتیجهٔ نهایی Preflight

```json
{
  "ready": true,
  "blockers": [],
  "warnings": [],
  "counts": {
    "issues": 0,
    "blockers": 0,
    "warnings": 0,
    "open_pos_sessions": 0,
    "missing_party_snapshots": 0,
    "unlinked_inventory_movements": 0
  },
  "parity": {"ok": 12, "warning": 0, "failed": 0, "healthy": true}
}
```

> روی دادهٔ production، همین Preflight باید قبل از Cutover اجرا شود و تا `ready=true` نشود Switch مجاز نیست. O02 روی دادهٔ آزمایشی مجاز و کامل شد.

---

## O03 — تطبیق مالی و عملیاتی

صفحهٔ `reports/reconciliation`، فرمان `accounting:reconcile` و سرویس `ReconciliationService`.

بررسی‌ها:

| بررسی | رفتار |
|---|---|
| تراز دفتر کل | خطا در اختلاف Dr/Cr |
| اسناد ناتراز | خطا در هر JE ناتراز |
| موجودی ۱۱۰۴ و Movement | خطا در اختلاف GL/زیرسیستم به تفکیک شعبه |
| لایه‌های FIFO | خطا در اختلاف `value_remaining` و `inventory_value` |
| کالای در راه ۱۱۰۹ | خطا در اختلاف GL و باقی‌ماندهٔ انتقال‌های باز |
| AR/AP و Aging | هشدار؛ اختلاف می‌تواند Opening/سند دستی باشد |
| VAT خرید/فروش | هشدار در اختلاف گزارش مالیات و GL |
| نگاشت حساب‌ها | خطا در mapping مفقود |
| منفی‌بودن خزانه | خطا در نقض سیاست شعبه |
| Bank Reconciliation | هشدار برای خطوط تطبیق‌نشده |
| POS باز | هشدار |
| تراز کلی | `healthy` فقط با صفر خطای مالی |

نتیجهٔ محلی پس از اصلاح داده: **۱۲ سالم، ۰ هشدار، ۰ خطا**.

---

## O04 — پذیرش Chrome و Firefox

- `playwright.config.ts` با دو project: Chrome نصب‌شده و Playwright Firefox.
- `e2e/smoke.spec.ts`: Login مدیر، سپس ۱۷ مسیر اصلی شامل فروش، خرید، کالا، انبار، انتقال، دریافت، پرداخت، گزارش‌ها، تطبیق، کالای در راه، مالیات، کاردکس، Audit، تنظیمات شرکت، Backup و Cutover Readiness.
- اجرای واقعی:

```text
bash scripts/e2e-smoke.sh
✓ chrome  — 1 passed
✓ firefox — 1 passed
2 passed
```

- دادهٔ E2E در SQLite موقت ساخته می‌شود؛ دادهٔ واقعی لمس نمی‌شود.
- چک‌لیست دستی کسب‌وکار برای UAT نهایی همچنان لازم است: ایجاد کالا، خرید، فروش، دریافت/پرداخت، شمارش، انتقال بین شعب، مغایرت، گزارش و Backup.

---

## O05 — Drill استقرار و Rollback

`scripts/deployment-drill.sh` روی SQLite موقت:

1. `migrate:fresh`
2. Seed پایه
3. `modules:sync`
4. `system:preflight`
5. `accounting:reconcile`
6. Backup رمزگذاری‌شده
7. بررسی `backup:status`
8. درج دادهٔ نشانگر
9. Restore دیتابیس و تأیید حذف نشانگر
10. `migrate:rollback --step=1`
11. `migrate` مجدد
12. تطبیق و Backup status مجدد

نتیجه:

```text
Deployment drill passed: install, migrate, seed, preflight, backup, restore, rollback and forward-migrate.
```

---

## گیت نهایی

- `php artisan test`: ۹۹۴ تست، ۹۸۵ موفق، ۹ skipped، ۷۵۷۷ assertion
- `composer test`: ۹۸۵/۹۸۵ موفق
- MariaDB Integration: ۹/۹ موفق، ۳۵ assertion
- Pint، PHPStan، TypeScript، `npm run check`، `npm run build`: سبز
- Playwright Chrome/Firefox: ۲/۲ سبز
- Deployment drill: سبز

## بستن بدهی‌های شناخته‌شده — `ad39ea0`

| بدهی | اصلاح |
|---|---|
| گزارش شعبه‌ای `1109` | صفحه/سرویس `reports/goods-in-transit`: ماندهٔ ۱۱۰۹ بر اساس Dimension شعبهٔ مبدأ، اختلاف با انتقال‌های باز، سن، خطوط انتقال و تفکیک شعبه |
| AUD-06 — Account Pack کانونیکال/چندفروشگاهی | `config/account_pack.php` به‌عنوان manifest کانونیکال ۵۱ حساب، `AccountPackProvisioningService`، provisioning همهٔ Storeها، فرمان `accounting:account-pack:sync` و حفظ customization |
| AUD-02 — Migration lock/rollback | قفل Cache سراسری deployment در `ModuleMigrationRunner`، rollback واقعی با `modules:migrate:rollback --force` و ثبت `rolled_back_at` |
| AUD-09 — Opening | گارد گردش بعدی کالا در ابطال Opening و انتخاب شعبهٔ غیرپیش‌فرض در UI |

## باقی‌ماندهٔ باز

- بدهی‌های قدیمی `AUD-01`/`AUD-03`/`AUD-04` همچنان جزئی هستند و به MVP پایه مسیرهای مالی فعلی مسدودکننده نیستند.
- UAT دستی کسب‌وکار در مرورگرها همچنان برای signoff نهایی لازم است.
