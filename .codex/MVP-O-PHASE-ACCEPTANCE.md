# پذیرش فاز O — استقرار، Backup و پذیرش

تاریخ: ۲۰۲۶-۱۲-۱۳
کامیت کد: `e7a4e79`
وضعیت کلی: `O01`، `O03`، `O04` و `O05` انجام شده‌اند؛ `O02` به‌دلیل تصمیم‌های دادهٔ واقعی و blockerهای محلی، آمادهٔ Cutover نهایی نیست.

---

## وضعیت تسک‌ها

| ID | تسک | وضعیت | شواهد |
|---|---|---|---|
| O01 | مدیریت Backup از پنل | ✅ | صفحهٔ `settings/backups`، جدول `backup_runs`، وضعیت/تاریخچه/هشدار، اجرای دستی، Restore فقط CLI، ۵ تست |
| O02 | مهاجرت و افتتاح داده‌ها | 🟡 | فرمان read-only `accounting:migration:preflight` و تطبیق کامل ساخته شد؛ Cutover واقعی به‌دلیل blockerهای داده نیازمند تصمیم مالک محصول است |
| O03 | تطبیق مالی و عملیاتی | ✅ | سرویس/صفحه/فرمان `accounting:reconcile` با ۱۲ بررسی GL، انبار، لایه، کالای در راه، AR/AP، VAT، خزانه، بانک، POS |
| O04 | پذیرش Chrome و Firefox | ✅ | Playwright روی Chrome و Firefox؛ ۱۵ route اصلی؛ ۲ تست سبز |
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

### ساخته‌شده

- `php artisan accounting:migration:preflight --store=MAIN --as-of=YYYY-MM-DD [--json]`
- بررسی‌های read-only:
  - نتیجهٔ کامل `ReconciliationService` (GL، انبار، لایه، ۱۱۰۹، AR/AP، VAT، خزانه، بانک).
  - شیفت باز POS.
  - فاکتور نهایی بدون `party_snapshot`.
  - حرکت انبار بدون source.
- خروجی شامل `blockers`، `warnings`، `ready` و counts است.
- هیچ داده‌ای در preflight تغییر نمی‌کند.

### نتیجهٔ Preflight محلی

```text
open_pos_sessions: 1
missing_party_snapshots: 1  (فاکتور خرید PI-1405-000001)
unlinked_inventory_movements: 0
AR difference: -9,350,000.00
AP difference: -7,000,000.00
ready: false
```

### Blockerهای واقعی Cutover

1. **D-07**: یک شیفت POS باز است؛ باید بسته یا carry-over صریح با Audit تعریف شود.
2. **D-03**: فاکتور خرید `PI-1405-000001` بدون Party Snapshot است؛ backfill فقط با شاهد مجاز است.
3. **D-02**: اختلاف AR/AP موجود است و نیاز به تصمیم refund/on-account/netting/quarantine دارد.
4. تصمیم‌های D-01 تا D-05 و D-11 همچنان Gate هستند و با اصلاح خودکار بسته نمی‌شوند.
5. Backfill نهایی باید روی clone واقعی، همراه Backup و تأیید مالک محصول اجرا شود.

> O02 عمداً سبز نشد؛ چون «انتقال دادهٔ واقعی» بدون تصمیم‌های مالی و تأیید مالک محصول مجاز نیست.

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

نتیجهٔ محلی: **۹ سالم، ۳ هشدار، ۰ خطا**. هشدارها همان D-02 و D-07 هستند و در O02 ثبت شده‌اند.

---

## O04 — پذیرش Chrome و Firefox

- `playwright.config.ts` با دو project: Chrome نصب‌شده و Playwright Firefox.
- `e2e/smoke.spec.ts`: Login مدیر، سپس ۱۵ مسیر اصلی شامل فروش، خرید، کالا، انبار، انتقال، دریافت، پرداخت، گزارش‌ها، تطبیق، مالیات، کاردکس، Audit، تنظیمات شرکت و Backup.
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

- `php artisan test`: ۹۸۷ تست، ۹۷۸ موفق، ۹ skipped، ۷۵۰۵ assertion
- `composer test`: ۹۷۸/۹۷۸ موفق
- MariaDB Integration: ۹/۹ موفق، ۳۵ assertion
- Pint، PHPStan، TypeScript، `npm run check`، `npm run build`: سبز
- Playwright Chrome/Firefox: ۲/۲ سبز
- Deployment drill: سبز

## باقی‌ماندهٔ باز

- O02 واقعی تا تصمیم D-01/D-02/D-03/D-05/D-07/D-11 و تأیید مالک محصول باز است.
- گزارش‌های مالی شعبه‌ای فعلی برای `1109` مبتنی بر `journal_entries.branch_id` هستند؛ تطبیق ۱۱۰۹ در O03 پوشش داده شد، اما گزارش رسمی شعبه‌ای باید در طراحی گزارش‌های بعدی Dimension-aware شود.
